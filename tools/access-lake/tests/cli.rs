//! 从命令行把常用的命令各跑一遍。

mod common;

use std::path::Path;
use std::process::{Command, Output};

use common::*;
use serde_json::Value;

fn lake(config: &Path, args: &[&str]) -> Output {
    Command::new(env!("CARGO_BIN_EXE_access-lake"))
        .arg("--config")
        .arg(config)
        .args(args)
        .env("USER", "tester")
        .env_remove("SUDO_USER")
        .output()
        .unwrap()
}

fn ok(config: &Path, args: &[&str]) -> String {
    let output = lake(config, args);
    assert!(
        output.status.success(),
        "{args:?} failed\nstdout: {}\nstderr: {}",
        String::from_utf8_lossy(&output.stdout),
        String::from_utf8_lossy(&output.stderr)
    );
    String::from_utf8(output.stdout).unwrap()
}

fn fails(config: &Path, args: &[&str]) -> String {
    let output = lake(config, args);
    assert!(!output.status.success(), "{args:?} should fail");
    String::from_utf8(output.stderr).unwrap()
}

#[test]
fn the_usual_commands() {
    let env = Env::new();
    let config = env.config_file("");
    write_sample(&env.source_dir());
    let date = day().to_string();

    let check = ok(&config, &["check"]);
    for part in [
        "[好]   来源",
        "[好]   归档",
        "[好]   DuckDB",
        "[好]   对照表",
    ] {
        assert!(check.contains(part), "{check}");
    }

    let compact = ok(&config, &["compact", "--date", &date]);
    assert!(compact.contains("新批次 5 个，明细 9 行"), "{compact}");
    assert!(ok(&config, &["compact", "--date", &date]).contains("没有新批次"));

    let status: Vec<Value> = serde_json::from_str(&ok(
        &config,
        &["status", "--days", "3650", "--format", "json"],
    ))
    .unwrap();
    assert_eq!(status.len(), 1);
    assert_eq!(
        (&status[0]["dt"], &status[0]["rows"], &status[0]["rollup"]),
        (&date.as_str().into(), &9.into(), &"已算".into())
    );
    assert!(ok(&config, &["status", "--days", "3650"]).contains("Parquet"));

    let sites: Vec<Value> = serde_json::from_str(&ok(
        &config,
        &["report", "sites", "--date", &date, "--format", "json"],
    ))
    .unwrap();
    assert_eq!(sites[0]["site"], "youtube.com");
    let table = ok(
        &config,
        &["report", "services", "--date", &date, "--limit", "2"],
    );
    let lines: Vec<&str> = table.lines().collect();
    assert_eq!(lines[0], format!("{date} 到 {date}"));
    assert!(
        lines[1].starts_with("服务") && lines[1].contains("流量占比"),
        "{table}"
    );
    assert!(lines[3].starts_with("YouTube"), "{table}");
    assert_eq!(lines.len(), 5);

    let out = env.dir.path().join("user-7.csv");
    ok(
        &config,
        &[
            "user",
            "7",
            "--date",
            &date,
            "--format",
            "csv",
            "--out",
            out.to_str().unwrap(),
            "--note",
            "工单 123",
        ],
    );
    assert_eq!(std::fs::read_to_string(&out).unwrap().lines().count(), 5);
    assert!(
        ok(&config, &["user", "7", "--date", &date, "--view", "sites"]).contains("youtube.com")
    );

    assert_eq!(
        ok(
            &config,
            &[
                "sql",
                "SELECT count(*) AS n FROM access;",
                "--format",
                "csv"
            ]
        ),
        "n\n9\n"
    );
    let nested = ok(
        &config,
        &[
            "sql",
            "SELECT list(DISTINCT node ORDER BY node) AS nodes FROM access",
        ],
    );
    assert!(nested.contains("[hysteria-22, vless-1]"), "{nested}");
    assert!(fails(&config, &["sql", "SELECT * FROM nowhere"]).contains("可以用的表"));
    ok(&config, &["report", "users", "--date", &date]);

    // 查到个人的命令都留了记录，汇总报表不留。
    let audit = std::fs::read_to_string(env.dir.path().join("work/audit.log")).unwrap();
    let audit: Vec<Value> = audit
        .lines()
        .map(|l| serde_json::from_str(l).unwrap())
        .collect();
    let commands: Vec<&str> = audit
        .iter()
        .map(|a| a["command"].as_str().unwrap())
        .collect();
    assert_eq!(
        commands,
        ["user", "user", "sql", "sql", "sql", "report users"]
    );
    assert_eq!(audit[0]["operator"], "tester");
    assert_eq!(audit[0]["detail"]["user_id"], 7);
    assert_eq!(audit[0]["detail"]["note"], "工单 123");
    assert_eq!(audit[0]["rows"], 4);
    assert_eq!(audit[4]["detail"]["ok"], false);

    assert!(ok(&config, &["rollup", "--date", &date]).contains("汇总已重算"));
    assert!(fails(&config, &["rollup"]).contains("--date"));
    assert!(ok(&config, &["prune", "--dry-run"]).contains("过期的对象有 0 个"));
    ok(&config, &["nightly"]);
    // 夜间任务跑完，工作目录里不留临时文件。
    assert!(!env.dir.path().join("work/tmp").exists());
}

#[test]
fn today_is_left_alone_unless_asked() {
    let env = Env::new();
    let config = env.config_file("");
    let today = access_lake::compact::today(&env.cfg);
    let row = Row {
        user: 1,
        started: at(today, 0, 5),
        seconds: "1.0",
        udp: false,
        host: "example.com",
        port: 443,
        outbound: "direct",
        source: "192.0.2.1",
        up: 1,
        down: 2,
        finished: true,
    };
    write_batch(&env.source_dir(), today, NODE_A, 0, "x-00000001", &[row]);

    let output = lake(&config, &["compact", "--date", &today.to_string()]);
    assert!(output.status.success());
    assert!(String::from_utf8_lossy(&output.stderr).contains("--include-today"));
    assert!(String::from_utf8_lossy(&output.stdout).is_empty());
    ok(&config, &["nightly"]);
    assert!(!env.archive_dir().join("manifest").exists());

    let compact = ok(
        &config,
        &["compact", "--date", &today.to_string(), "--include-today"],
    );
    assert!(compact.contains("新批次 1 个"), "{compact}");
}

#[test]
fn one_writer_at_a_time_and_clear_config_errors() {
    let env = Env::new();
    let config = env.config_file("");
    std::fs::create_dir_all(env.dir.path().join("work")).unwrap();
    let lock = std::fs::File::create(env.dir.path().join("work/lock")).unwrap();
    lock.lock().unwrap();
    assert!(fails(&config, &["compact"]).contains("另一个 access-lake 正在跑"));
    // 只读的命令不受影响。
    ok(&config, &["status"]);
    drop(lock);
    ok(&config, &["compact"]);

    let broken = env.dir.path().join("broken.toml");
    std::fs::write(&broken, "retention = 3\n[archive]\npath = \"/x\"\n").unwrap();
    let error = fails(&broken, &["status"]);
    assert!(
        error.contains("出错了") && error.contains("broken.toml"),
        "{error}"
    );
    assert!(fails(&env.dir.path().join("missing.toml"), &["status"]).contains("读不到配置文件"));
}
