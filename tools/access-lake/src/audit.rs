//! 查到个人的操作留一行记录：谁、什么时候、查了什么、出了多少行。

use std::io::Write;
use std::path::Path;

use anyhow::{Context, Result};
use chrono::Utc;
use serde_json::{Value, json};

/// 往审计文件追加一行 JSON。文件只让属主读写。
pub fn record(path: &Path, command: &str, detail: Value, rows: u64) -> Result<()> {
    if let Some(parent) = path.parent() {
        std::fs::create_dir_all(parent)
            .with_context(|| format!("建不了目录 {}", parent.display()))?;
    }
    let mut options = std::fs::OpenOptions::new();
    options.create(true).append(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.mode(0o600);
    }
    let mut file = options
        .open(path)
        .with_context(|| format!("写不了审计记录 {}", path.display()))?;
    let line = json!({
        "time": Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true),
        "operator": operator(),
        "command": command,
        "detail": detail,
        "rows": rows,
    });
    writeln!(file, "{line}").with_context(|| format!("写不了审计记录 {}", path.display()))?;
    Ok(())
}

/// 用 sudo 跑的时候记原来的账号。
fn operator() -> String {
    ["SUDO_USER", "USER", "LOGNAME"]
        .iter()
        .filter_map(|name| std::env::var(name).ok())
        .find(|value| !value.is_empty())
        .unwrap_or_else(|| "unknown".to_string())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn appends_one_json_line_per_call() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("sub/audit.log");
        record(&path, "user", json!({"user_id": 7}), 3).unwrap();
        record(&path, "sql", json!({"sql": "SELECT 1"}), 1).unwrap();
        let text = std::fs::read_to_string(&path).unwrap();
        let lines: Vec<Value> = text
            .lines()
            .map(|l| serde_json::from_str(l).unwrap())
            .collect();
        assert_eq!(lines.len(), 2);
        assert_eq!(lines[0]["command"], "user");
        assert_eq!(lines[0]["detail"]["user_id"], 7);
        assert_eq!(lines[1]["rows"], 1);
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            assert_eq!(
                std::fs::metadata(&path).unwrap().permissions().mode() & 0o777,
                0o600
            );
        }
    }
}
