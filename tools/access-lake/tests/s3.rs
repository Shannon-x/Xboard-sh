//! 来源和归档都在 S3 上的整条路：下载批次、上传 Parquet、DuckDB 经 httpfs 直接读桶。
//!
//! 需要一个 S3 兼容的服务，所以默认跳过。设了这些环境变量才跑：
//!
//! - `ACCESS_LAKE_TEST_S3_ENDPOINT`，比如 `http://127.0.0.1:5555`（moto 或 MinIO）
//! - `ACCESS_LAKE_TEST_S3_BUCKET`，已经建好的桶
//! - `ACCESS_LAKE_TEST_S3_ACCESS_KEY`、`ACCESS_LAKE_TEST_S3_SECRET_KEY`，可选
//! - `ACCESS_LAKE_TEST_HTTPFS`，可选：连不上 extensions.duckdb.org 时指一个下载好的 httpfs 扩展文件

mod common;

use std::sync::Arc;

use access_lake::archive;
use access_lake::compact::{self, Ctx};
use access_lake::config;
use access_lake::layout;
use access_lake::output::Format;
use access_lake::report::{Lake, ReportKind, ReportOptions, UserView};
use access_lake::services::Services;
use access_lake::store::Store;
use bytes::Bytes;
use common::*;
use serde_json::{Value, json};

#[test]
fn s3_source_and_archive() {
    let (Ok(endpoint), Ok(bucket)) = (
        std::env::var("ACCESS_LAKE_TEST_S3_ENDPOINT"),
        std::env::var("ACCESS_LAKE_TEST_S3_BUCKET"),
    ) else {
        eprintln!("没设 ACCESS_LAKE_TEST_S3_ENDPOINT 和 ACCESS_LAKE_TEST_S3_BUCKET，跳过");
        return;
    };
    let access_key =
        std::env::var("ACCESS_LAKE_TEST_S3_ACCESS_KEY").unwrap_or_else(|_| "testkey".into());
    let secret_key =
        std::env::var("ACCESS_LAKE_TEST_S3_SECRET_KEY").unwrap_or_else(|_| "testsecret".into());
    let httpfs = std::env::var("ACCESS_LAKE_TEST_HTTPFS")
        .map(|path| format!("httpfs_extension = \"{path}\"\n"))
        .unwrap_or_default();

    // 每次用不同的前缀，互不干扰。
    let run = format!(
        "t{}-{}",
        std::process::id(),
        chrono::Utc::now().timestamp_micros()
    );
    let dir = tempfile::tempdir().unwrap();
    let cfg = config::parse(&format!(
        "{httpfs}timezone = \"Asia/Shanghai\"\nwork_dir = \"{work}\"\nmemory_limit = \"1GB\"\nthreads = 2\ntransfers = 4\n\
         [archive]\nendpoint = \"{endpoint}\"\nregion = \"us-east-1\"\nbucket = \"{bucket}\"\nprefix = \"{run}/lake\"\n\
         access_key = \"{access_key}\"\nsecret_key = \"{secret_key}\"\n[source]\nprefix = \"{run}/access-logs\"\n",
        work = dir.path().join("work").display()
    ))
    .unwrap();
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
    let ctx = Ctx {
        cfg: &cfg,
        source: &source,
        archive: &archive,
        services: &services,
    };

    // 面板那一侧：把批次放进来源前缀。
    let mut groups: std::collections::BTreeMap<(&str, u32), Vec<Row>> = Default::default();
    for (node, hour, row) in sample_rows() {
        groups.entry((node, hour)).or_default().push(row);
    }
    for ((node, hour), rows) in &groups {
        let key = format!(
            "v1/dt={}/node={node}/hour={hour:02}/a1b2c3-00000001.tsv.gz",
            day()
        );
        source.put(&key, Bytes::from(encode(rows, &[]))).unwrap();
    }
    source
        .put("exports/1-abc.csv", Bytes::from_static(b"not a batch"))
        .unwrap();

    let report = compact::compact_day(&ctx, day(), false).unwrap();
    assert_eq!(
        (report.part, report.new_files, report.rows),
        (Some(0), 5, 9)
    );
    // 暂存的下载清掉了，明细在本机留了一份。
    assert!(!cfg.stage_dir().join(layout::source_day_dir(day())).exists());
    assert!(archive::cache_path(&cfg, day(), 0).is_file());

    let keys: Vec<String> = archive
        .list("")
        .unwrap()
        .into_iter()
        .map(|e| e.key)
        .collect();
    assert!(keys.contains(&layout::data_key(day(), 0)), "{keys:?}");
    assert!(keys.contains(&layout::manifest_key(day(), 0)));
    assert!(keys.contains(&layout::rollup_key("site_day", day())));
    assert_eq!(keys.len(), 15);

    let again = compact::compact_day(&ctx, day(), false).unwrap();
    assert_eq!((again.part, again.rollups_rebuilt), (None, false));

    // 迟到的批次：另成一份；本机那份第一天的明细丢了也能从桶里取回来重算汇总。
    std::fs::remove_dir_all(cfg.cache_dir()).unwrap();
    let late = Row {
        user: 8,
        up: 1,
        down: 9,
        ..sample_rows()[0].2.clone()
    };
    let key = format!(
        "v1/dt={}/node={NODE_A}/hour=22/a1b2c3-00000009.tsv.gz",
        day()
    );
    source.put(&key, Bytes::from(encode(&[late], &[]))).unwrap();
    let second = compact::compact_day(&ctx, day(), false).unwrap();
    assert_eq!((second.part, second.rows), (Some(1), 1));
    assert_eq!(
        archive::load_rollup_state(&archive, day())
            .unwrap()
            .unwrap()
            .parts,
        2
    );

    // 查询由 DuckDB 直接读桶里的 Parquet。
    let lake = Lake::open(&cfg, &archive).unwrap();
    let mut out = Vec::new();
    let opts = ReportOptions {
        from: day(),
        to: day(),
        by: None,
        node: None,
        limit: 10,
    };
    lake.report(ReportKind::Sites, &opts, Format::Json, &mut out)
        .unwrap();
    let sites: Vec<Value> = serde_json::from_slice(&out).unwrap();
    assert_eq!(
        (&sites[0]["site"], &sites[0]["conns"]),
        (&json!("youtube.com"), &json!(3))
    );

    let mut out = Vec::new();
    let rows = lake
        .user(
            7,
            UserView::Detail,
            day(),
            day(),
            None,
            100,
            Format::Csv,
            &mut out,
        )
        .unwrap();
    assert_eq!(rows, 4);
    let mut out = Vec::new();
    lake.sql(
        "SELECT count(*) AS n, count(DISTINCT dt) AS days FROM access",
        Format::Json,
        &mut out,
    )
    .unwrap();
    assert_eq!(
        serde_json::from_slice::<Vec<Value>>(&out).unwrap()[0],
        json!({"n": 10, "days": 1})
    );
    drop(lake);

    // 清理：把这次测试写的对象删掉。
    let mut all: Vec<String> = archive
        .list("")
        .unwrap()
        .into_iter()
        .map(|e| e.key)
        .collect();
    assert_eq!(archive.delete_many(&all).unwrap(), all.len());
    all = source
        .list("")
        .unwrap()
        .into_iter()
        .map(|e| e.key)
        .collect();
    assert_eq!(all.len(), 7);
    source.delete_many(&all).unwrap();
    assert!(archive.list("").unwrap().is_empty());
}
