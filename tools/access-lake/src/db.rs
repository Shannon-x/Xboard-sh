//! 打开 DuckDB：限内存和线程、设时区、装上宏；归档在 S3 时再接上 httpfs。

use std::path::Path;

use anyhow::{Context, Result, bail};
use duckdb::Connection;

use crate::config::{Config, StoreConfig};

const MACROS: &str = include_str!("sql/macros.sql");

/// `file` 为空时开内存库；夜间合并数据量大，用工作目录里的临时库文件。
pub fn open(cfg: &Config, file: Option<&Path>) -> Result<Connection> {
    let tmp = cfg.tmp_dir().join("duckdb");
    std::fs::create_dir_all(&tmp).with_context(|| format!("建不了目录 {}", tmp.display()))?;
    let ext = cfg.extension_dir();
    std::fs::create_dir_all(&ext).with_context(|| format!("建不了目录 {}", ext.display()))?;

    let flags = duckdb::Config::default()
        .max_memory(&cfg.memory_limit)?
        .threads(i64::from(cfg.threads))?
        .with("temp_directory", tmp.to_string_lossy())?
        .with("extension_directory", ext.to_string_lossy())?;
    let conn = match file {
        Some(path) => Connection::open_with_flags(path, flags),
        None => Connection::open_in_memory_with_flags(flags),
    }
    .context("打不开 DuckDB")?;

    conn.execute_batch("SET preserve_insertion_order = false;")?;
    conn.execute_batch(&format!("SET TimeZone = {};", quote(cfg.timezone.name())))
        .context("DuckDB 设不了时区：这个 DuckDB 没带 ICU")?;
    conn.execute_batch(MACROS).context("装不上宏")?;
    Ok(conn)
}

/// 归档在 S3 时，让这个连接能直接读桶里的 Parquet。
pub fn attach_archive(conn: &Connection, cfg: &Config) -> Result<()> {
    let StoreConfig::S3(s3) = &cfg.archive else {
        return Ok(());
    };
    if conn.execute_batch("LOAD httpfs;").is_err() {
        let install = match &cfg.httpfs_extension {
            Some(path) => {
                if !path.is_file() {
                    bail!("httpfs_extension 指的文件不存在：{}", path.display());
                }
                format!("INSTALL {};", quote(&path.to_string_lossy()))
            }
            None => "INSTALL httpfs;".to_string(),
        };
        conn.execute_batch(&install).context(
            "装不上 DuckDB 的 httpfs 扩展。这台机器要能访问 extensions.duckdb.org，\
             或者在配置里用 httpfs_extension 指一个下载好的扩展文件",
        )?;
        conn.execute_batch("LOAD httpfs;")
            .context("加载不了 DuckDB 的 httpfs 扩展")?;
    }
    let sql = format!(
        "CREATE OR REPLACE SECRET access_lake_archive (TYPE s3, KEY_ID {}, SECRET {}, REGION {}, ENDPOINT {}, \
         URL_STYLE {}, USE_SSL {}, SCOPE {});",
        quote(&s3.access_key),
        quote(&s3.secret_key),
        quote(&s3.region),
        quote(s3.endpoint_host()),
        quote(if s3.path_style { "path" } else { "vhost" }),
        s3.use_ssl(),
        quote(&format!("s3://{}/{}", s3.bucket, s3.prefix)),
    );
    // 出错时不带原语句，免得密钥进日志。
    if let Err(e) = conn.execute_batch(&sql) {
        bail!(
            "DuckDB 里配不上归档桶的密钥：{}",
            first_line(&e.to_string())
        );
    }
    Ok(())
}

/// SQL 字符串字面量。
pub fn quote(value: &str) -> String {
    format!("'{}'", value.replace('\'', "''"))
}

/// SQL 的字符串列表字面量：`['a', 'b']`。
pub fn list_literal<S: AsRef<str>>(values: &[S]) -> String {
    let items: Vec<String> = values.iter().map(|v| quote(v.as_ref())).collect();
    format!("[{}]", items.join(", "))
}

fn first_line(text: &str) -> &str {
    text.lines().next().unwrap_or(text)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn quoting() {
        assert_eq!(quote("it's"), "'it''s'");
        assert_eq!(list_literal(&["a", "b'c"]), "['a', 'b''c']");
        assert_eq!(list_literal::<&str>(&[]), "[]");
    }
}
