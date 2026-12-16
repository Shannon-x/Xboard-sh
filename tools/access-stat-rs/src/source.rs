//! 批次从哪来：清单在面板库的 `v2_access_log_file`（只读账号），内容在面板存访问记录的那个桶里。
//! 本机测试时清单可以是一个 JSON Lines 文件、内容是一个目录。

use std::ops::Range;
use std::path::PathBuf;
use std::sync::Arc;
use std::time::Duration;

use anyhow::{Context, Result};
use bytes::Bytes;
use mysql_async::prelude::Queryable;
use object_store::aws::AmazonS3Builder;
use object_store::local::LocalFileSystem;
use object_store::path::Path as ObjectPath;
use object_store::{ClientOptions, ObjectStore, ObjectStoreExt, RetryConfig};
use serde::Deserialize;

use crate::config::{CatalogConfig, ObjectsConfig};

/// v2_access_log_file 的一行（只取汇总要用的列）。
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct Batch {
    pub id: u64,
    pub node_type: String,
    pub node_id: u64,
    pub hour: i64,
    pub object_key: String,
    pub bytes: u64,
    /// 各段（gzip）的起点
    pub offsets: Vec<u64>,
    pub created_at: i64,
}

impl Batch {
    pub fn node(&self) -> String {
        format!("{}-{}", self.node_type, self.node_id)
    }

    /// 第 `group` 段在对象里的范围（`AccessLogFile::range()`）。
    pub fn range(&self, group: usize) -> Range<u64> {
        let start = self.offsets.get(group).copied().unwrap_or(0);
        let end = self.offsets.get(group + 1).copied().unwrap_or(self.bytes);
        start..end.max(start)
    }
}

/// 某一天的批次个数和最大编号。
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DaySummary {
    pub dt: String,
    pub files: u64,
    pub max_id: u64,
}

pub enum Catalog {
    Mysql(mysql_async::Pool),
    /// 一行一个批次的 JSON（字段同 `Batch`，另有 dt），本机测试用
    File(PathBuf),
}

impl Catalog {
    pub fn open(cfg: &CatalogConfig) -> Result<Self> {
        match cfg {
            CatalogConfig::Mysql { url } => {
                let opts = mysql_async::Opts::from_url(url).context("数据库地址写得不对")?;
                let opts = mysql_async::OptsBuilder::from_opts(opts).pool_opts(
                    mysql_async::PoolOpts::default()
                        .with_constraints(mysql_async::PoolConstraints::new(0, 2).expect("0 ≤ 2")),
                );
                Ok(Self::Mysql(mysql_async::Pool::new(opts)))
            }
            CatalogConfig::File { path } => Ok(Self::File(path.clone())),
        }
    }

    /// `since` 以来每天的批次个数和最大编号。
    pub async fn days(&self, since: &str) -> Result<Vec<DaySummary>> {
        match self {
            Self::Mysql(pool) => {
                let mut conn = pool.get_conn().await.context("连不上面板数据库")?;
                let rows: Vec<(String, u64, u64)> = conn
                    .exec(
                        "SELECT DATE_FORMAT(dt, '%Y-%m-%d'), COUNT(*), MAX(id) FROM v2_access_log_file \
                         WHERE dt >= ? GROUP BY dt ORDER BY dt",
                        (since,),
                    )
                    .await
                    .context("查批次清单失败")?;
                Ok(rows
                    .into_iter()
                    .map(|(dt, files, max_id)| DaySummary { dt, files, max_id })
                    .collect())
            }
            Self::File(path) => {
                let mut out: Vec<DaySummary> = Vec::new();
                for (dt, b) in read_jsonl(path)? {
                    if dt.as_str() < since {
                        continue;
                    }
                    match out.iter_mut().find(|d| d.dt == dt) {
                        Some(d) => {
                            d.files += 1;
                            d.max_id = d.max_id.max(b.id);
                        }
                        None => out.push(DaySummary {
                            dt,
                            files: 1,
                            max_id: b.id,
                        }),
                    }
                }
                out.sort_by(|a, b| a.dt.cmp(&b.dt));
                Ok(out)
            }
        }
    }

    /// 这一天编号大于 `low` 的批次，按节点类型、节点、编号排好（和面板喂的顺序一样）。
    /// 先查出当前最大编号、只取到它为止：算的过程中新到的批次留给下一轮。
    pub async fn batches(&self, dt: &str, low: u64) -> Result<Vec<Batch>> {
        match self {
            Self::Mysql(pool) => {
                let mut conn = pool.get_conn().await.context("连不上面板数据库")?;
                let last: Option<Option<u64>> = conn
                    .exec_first("SELECT MAX(id) FROM v2_access_log_file WHERE dt = ?", (dt,))
                    .await?;
                let last = last.flatten().unwrap_or(0);
                type Row = (u64, String, u64, i64, String, u64, String, i64);
                let rows: Vec<Row> = conn
                    .exec(
                        "SELECT id, node_type, node_id, hour, object_key, bytes, offsets, created_at \
                         FROM v2_access_log_file WHERE dt = ? AND id > ? AND id <= ? \
                         ORDER BY node_type, node_id, id",
                        (dt, low, last),
                    )
                    .await
                    .context("查批次清单失败")?;
                Ok(rows
                    .into_iter()
                    .map(
                        |(id, node_type, node_id, hour, object_key, bytes, offsets, created_at)| {
                            Batch {
                                id,
                                node_type,
                                node_id,
                                hour,
                                object_key,
                                bytes,
                                // 和 PHP 的 (array) json_decode 一样：写坏了就当没有分段
                                offsets: serde_json::from_str(&offsets).unwrap_or_default(),
                                created_at,
                            }
                        },
                    )
                    .collect())
            }
            Self::File(path) => {
                let mut out: Vec<Batch> = read_jsonl(path)?
                    .into_iter()
                    .filter(|(d, b)| d == dt && b.id > low)
                    .map(|(_, b)| b)
                    .collect();
                out.sort_by(|a, b| {
                    (&a.node_type, a.node_id, a.id).cmp(&(&b.node_type, b.node_id, b.id))
                });
                Ok(out)
            }
        }
    }

    pub async fn close(self) {
        if let Self::Mysql(pool) = self {
            let _ = pool.disconnect().await;
        }
    }
}

#[derive(Deserialize)]
struct JsonlBatch {
    dt: String,
    #[serde(flatten)]
    batch: Batch,
}

fn read_jsonl(path: &PathBuf) -> Result<Vec<(String, Batch)>> {
    let text = std::fs::read_to_string(path)
        .with_context(|| format!("读不到批次清单 {}", path.display()))?;
    text.lines()
        .filter(|l| !l.trim().is_empty())
        .map(|l| {
            let row: JsonlBatch =
                serde_json::from_str(l).with_context(|| format!("批次清单这一行不对：{l}"))?;
            Ok((row.dt, row.batch))
        })
        .collect()
}

/// 批次对象所在的存储。
#[derive(Clone)]
pub struct Objects {
    inner: Arc<dyn ObjectStore>,
}

impl Objects {
    pub fn open(cfg: &ObjectsConfig) -> Result<Self> {
        let inner: Arc<dyn ObjectStore> = match cfg {
            ObjectsConfig::Local { root } => Arc::new(
                LocalFileSystem::new_with_prefix(root)
                    .with_context(|| format!("打不开目录 {}", root.display()))?,
            ),
            ObjectsConfig::S3 {
                endpoint,
                region,
                bucket,
                access_key,
                secret_key,
                path_style,
            } => Arc::new(
                AmazonS3Builder::new()
                    .with_endpoint(endpoint)
                    .with_region(region)
                    .with_bucket_name(bucket)
                    .with_access_key_id(access_key)
                    .with_secret_access_key(secret_key)
                    .with_virtual_hosted_style_request(!path_style)
                    .with_allow_http(endpoint.starts_with("http://"))
                    .with_client_options(
                        ClientOptions::new()
                            .with_timeout(Duration::from_secs(60))
                            .with_connect_timeout(Duration::from_secs(10))
                            .with_pool_max_idle_per_host(128),
                    )
                    .with_retry(RetryConfig {
                        max_retries: 2,
                        retry_timeout: Duration::from_secs(60),
                        ..RetryConfig::default()
                    })
                    .build()
                    .with_context(|| format!("S3 设置不对：{endpoint}"))?,
            ),
        };
        Ok(Self { inner })
    }

    /// 整个批次对象（0..bytes）。
    pub async fn get(&self, key: &str, bytes: u64) -> Result<Bytes> {
        let path = ObjectPath::parse(key).with_context(|| format!("对象名不对：{key}"))?;
        let body = self.inner.get_range(&path, 0..bytes).await?;
        anyhow::ensure!(
            body.len() as u64 == bytes,
            "{key} 只读到 {} 字节",
            body.len()
        );
        Ok(body)
    }
}
