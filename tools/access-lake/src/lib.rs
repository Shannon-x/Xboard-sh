//! access-lake：把面板收到的访问记录批次每天合成 Parquet 存进 S3，用 DuckDB 按需分析。
//!
//! 说明见仓库的 `docs/access-lake.md`。

pub mod archive;
pub mod audit;
pub mod cli;
pub mod compact;
pub mod config;
pub mod db;
pub mod layout;
pub mod output;
pub mod report;
pub mod rollup;
pub mod services;
pub mod store;
