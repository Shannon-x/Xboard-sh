//! 测试用的小工具：造面板格式的批次、搭一套用本机目录的配置。
#![allow(dead_code)]

use std::io::Write;
use std::path::{Path, PathBuf};
use std::sync::Arc;

use access_lake::compact::Ctx;
use access_lake::config::{self, Config};
use access_lake::output::Format;
use access_lake::report::Lake;
use access_lake::services::Services;
use access_lake::store::Store;
use chrono::{NaiveDate, TimeZone};
use flate2::Compression;
use flate2::write::GzEncoder;

pub const NODE_A: &str = "vless-1";
pub const NODE_B: &str = "hysteria-22";

#[derive(Debug, Clone)]
pub struct Row {
    pub user: u64,
    pub started: i64,
    pub seconds: &'static str,
    pub udp: bool,
    pub host: &'static str,
    pub port: u16,
    pub outbound: &'static str,
    pub source: &'static str,
    pub up: u64,
    pub down: u64,
    pub finished: bool,
}

impl Row {
    pub fn line(&self) -> String {
        format!(
            "{}\t{}\t{}\t{}\t{}\t{}\t{}\t{}\t{}\t{}\t{}\n",
            self.user,
            self.started,
            self.seconds,
            if self.udp { "udp" } else { "tcp" },
            self.host,
            self.port,
            self.outbound,
            self.source,
            self.up,
            self.down,
            u8::from(self.finished)
        )
    }
}

pub fn day() -> NaiveDate {
    NaiveDate::from_ymd_opt(2026, 12, 8).unwrap()
}

/// 上海时间某天某时某分的 Unix 秒。
pub fn at(dt: NaiveDate, hour: u32, minute: u32) -> i64 {
    chrono_tz::Asia::Shanghai
        .from_local_datetime(&dt.and_hms_opt(hour, minute, 0).unwrap())
        .unwrap()
        .timestamp()
}

/// 和节点一样：按用户 ID 分 32 组，每组一个 gzip 段，首尾相接。
pub fn encode(rows: &[Row], extra_lines: &[&str]) -> Vec<u8> {
    let mut data = Vec::new();
    for group in 0..32u64 {
        let mut text = String::new();
        for row in rows.iter().filter(|r| r.user % 32 == group) {
            text.push_str(&row.line());
        }
        if group == 0 {
            for line in extra_lines {
                text.push_str(line);
            }
        }
        if !text.is_empty() {
            let mut encoder = GzEncoder::new(&mut data, Compression::default());
            encoder.write_all(text.as_bytes()).unwrap();
            encoder.finish().unwrap();
        }
    }
    data
}

pub fn batch_path(source: &Path, dt: NaiveDate, node: &str, hour: u32, name: &str) -> PathBuf {
    source.join(format!(
        "v1/dt={dt}/node={node}/hour={hour:02}/{name}.tsv.gz"
    ))
}

pub fn write_batch(
    source: &Path,
    dt: NaiveDate,
    node: &str,
    hour: u32,
    name: &str,
    rows: &[Row],
) -> PathBuf {
    write_raw(source, dt, node, hour, name, &encode(rows, &[]))
}

pub fn write_raw(
    source: &Path,
    dt: NaiveDate,
    node: &str,
    hour: u32,
    name: &str,
    data: &[u8],
) -> PathBuf {
    let path = batch_path(source, dt, node, hour, name);
    std::fs::create_dir_all(path.parent().unwrap()).unwrap();
    std::fs::write(&path, data).unwrap();
    path
}

pub struct Env {
    pub dir: tempfile::TempDir,
    pub cfg: Config,
    pub rt: Arc<tokio::runtime::Runtime>,
    pub source: Store,
    pub archive: Store,
    pub services: Services,
}

impl Env {
    pub fn new() -> Self {
        Self::with("")
    }

    /// `extra` 是加在配置文件最前面的几行。
    pub fn with(extra: &str) -> Self {
        let dir = tempfile::tempdir().unwrap();
        std::fs::create_dir_all(dir.path().join("source")).unwrap();
        let cfg = config::parse(&config_text(dir.path(), extra)).unwrap();
        let rt = Arc::new(
            tokio::runtime::Builder::new_multi_thread()
                .worker_threads(2)
                .enable_all()
                .build()
                .unwrap(),
        );
        let source = Store::open(&cfg.source, rt.clone(), false).unwrap();
        let archive = Store::open(&cfg.archive, rt.clone(), true).unwrap();
        let services = Services::load(None).unwrap();
        Self {
            dir,
            cfg,
            rt,
            source,
            archive,
            services,
        }
    }

    pub fn ctx(&self) -> Ctx<'_> {
        Ctx {
            cfg: &self.cfg,
            source: &self.source,
            archive: &self.archive,
            services: &self.services,
        }
    }

    pub fn source_dir(&self) -> PathBuf {
        self.dir.path().join("source")
    }

    pub fn archive_dir(&self) -> PathBuf {
        self.dir.path().join("archive")
    }

    pub fn config_file(&self, extra: &str) -> PathBuf {
        let path = self.dir.path().join("config.toml");
        std::fs::write(&path, config_text(self.dir.path(), extra)).unwrap();
        path
    }

    /// 对归档跑一条 SQL，结果按 JSON 读回来。
    pub fn query(&self, sql: &str) -> Vec<serde_json::Value> {
        let lake = Lake::open(&self.cfg, &self.archive).unwrap();
        let mut out = Vec::new();
        lake.sql(sql, Format::Json, &mut out).unwrap();
        serde_json::from_slice(&out).unwrap()
    }
}

pub fn config_text(root: &Path, extra: &str) -> String {
    format!(
        "{extra}\ntimezone = \"Asia/Shanghai\"\nwork_dir = \"{root}/work\"\nmemory_limit = \"1GB\"\nthreads = 2\n\
         [archive]\npath = \"{root}/archive\"\n[source]\npath = \"{root}/source\"\n",
        root = root.display()
    )
}

/// 一天的样本：两个节点、四个用户，后面的测试按这些数字核对汇总。
pub fn sample_rows() -> Vec<(&'static str, u32, Row)> {
    let d = day();
    let row = |user, started, seconds, udp, host, port, outbound, source, up, down, finished| Row {
        user,
        started,
        seconds,
        udp,
        host,
        port,
        outbound,
        source,
        up,
        down,
        finished,
    };
    const MIB: u64 = 1024 * 1024;
    vec![
        (
            NODE_A,
            3,
            row(
                7,
                at(d, 3, 10),
                "30.5",
                false,
                "www.youtube.com",
                443,
                "direct",
                "198.51.100.7",
                100,
                20 * MIB,
                true,
            ),
        ),
        (
            NODE_A,
            3,
            row(
                7,
                at(d, 3, 11),
                "2.0",
                false,
                "rr1.googlevideo.com",
                443,
                "direct",
                "198.51.100.7",
                50,
                17 * MIB,
                true,
            ),
        ),
        (
            NODE_A,
            4,
            row(
                8,
                at(d, 4, 0),
                "1.0",
                false,
                "m.youtube.com",
                443,
                "direct",
                "198.51.100.8",
                10,
                500,
                true,
            ),
        ),
        (
            NODE_A,
            4,
            row(
                8,
                at(d, 4, 1),
                "5.0",
                false,
                "blocked.example.org",
                443,
                "warp",
                "198.51.100.8",
                300,
                0,
                true,
            ),
        ),
        (
            NODE_B,
            4,
            row(
                9,
                at(d, 4, 2),
                "10.0",
                true,
                "149.154.167.51",
                443,
                "-",
                "2001:db8:1:2::9",
                40,
                60,
                true,
            ),
        ),
        (
            NODE_B,
            4,
            row(
                9,
                at(d, 4, 3),
                "0.5",
                false,
                "lonely.example.net",
                8443,
                "direct",
                "2001:db8:1:2::9",
                5,
                5,
                true,
            ),
        ),
        (
            NODE_B,
            5,
            row(
                7,
                at(d, 4, 50),
                "600.0",
                false,
                "www.youtube.com",
                443,
                "direct",
                "203.0.113.50",
                1000,
                2000,
                false,
            ),
        ),
        (
            NODE_B,
            5,
            row(
                7,
                at(d, 4, 40),
                "1200.0",
                false,
                "long.example.com",
                443,
                "direct",
                "203.0.113.50",
                7,
                0,
                true,
            ),
        ),
        (
            NODE_A,
            23,
            row(
                10,
                at(d, 23, 59),
                "0.1",
                false,
                "a.b.shop.co.uk",
                80,
                "direct",
                "198.51.100.200",
                1,
                2,
                true,
            ),
        ),
    ]
}

/// 把样本按节点和小时写成批次，返回写了几个文件。
pub fn write_sample(source: &Path) -> usize {
    let rows = sample_rows();
    let mut groups: std::collections::BTreeMap<(&str, u32), Vec<Row>> = Default::default();
    for (node, hour, row) in rows {
        groups.entry((node, hour)).or_default().push(row);
    }
    for ((node, hour), rows) in &groups {
        write_batch(source, day(), node, *hour, "a1b2c3-00000001", rows);
    }
    groups.len()
}
