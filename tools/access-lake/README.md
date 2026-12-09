# access-lake

把面板存进 S3 的用户访问记录每晚合成 Parquet、算出每日汇总，按需用 DuckDB 出报表和查明细的命令行工具。独立于面板运行，用 Rust 写，动态链接 DuckDB 官方库。

安装、配置、命令、表结构和口径都在 [docs/access-lake.md](../../docs/access-lake.md)。

```bash
DUCKDB_DOWNLOAD_LIB=1 cargo test
DUCKDB_DOWNLOAD_LIB=1 cargo build --release
```
