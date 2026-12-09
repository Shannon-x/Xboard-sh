//! 归档里的清单：每天有几份明细、各自合进了哪些批次、汇总算到哪了。

use std::collections::BTreeMap;
use std::path::PathBuf;

use anyhow::{Context, Result, bail};
use bytes::Bytes;
use chrono::NaiveDate;
use serde::{Deserialize, Serialize};

use crate::config::Config;
use crate::layout;
use crate::store::{Download, Store};

pub const MANIFEST_VERSION: u32 = 1;

/// 一份明细的提交标记。写了它，这份明细和它的批次清单才算数。
#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct Manifest {
    pub version: u32,
    pub dt: String,
    pub part: u32,
    pub created_at: String,
    pub tool: String,
    /// 合进来的批次个数和压缩后的总字节数。
    pub source_files: u64,
    pub source_bytes: u64,
    /// 明细行数；其中连接结束时的那一行有 `conns` 条。
    pub rows: u64,
    pub conns: u64,
    pub users: u64,
    pub up: u64,
    pub down: u64,
    /// 读不出来、被跳过的行数。
    pub rejected: u64,
    pub parquet_bytes: u64,
    /// 整个文件都读不了、被跳过的批次。
    #[serde(default)]
    pub bad_files: Vec<String>,
}

/// 某一天的汇总是按几份明细、哪一版规则算出来的。
#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct RollupState {
    pub version: u32,
    pub parts: u32,
    pub built_at: String,
}

pub fn load_manifests(archive: &Store, dt: NaiveDate) -> Result<Vec<Manifest>> {
    let mut manifests = Vec::new();
    for entry in archive.list(&layout::manifest_day_dir(dt))? {
        let Some(part) = layout::part_of(&entry.key, ".json") else {
            continue;
        };
        let Some(bytes) = archive.get(&entry.key)? else {
            continue;
        };
        let manifest: Manifest =
            serde_json::from_slice(&bytes).with_context(|| format!("清单 {} 读不懂", entry.key))?;
        if manifest.version != MANIFEST_VERSION {
            bail!(
                "清单 {} 是第 {} 版的，这个工具只认第 {MANIFEST_VERSION} 版",
                entry.key,
                manifest.version
            );
        }
        if manifest.part != part || manifest.dt != dt.to_string() {
            bail!("清单 {} 的内容和它的文件名对不上", entry.key);
        }
        manifests.push(manifest);
    }
    manifests.sort_by_key(|m| m.part);
    Ok(manifests)
}

pub fn store_manifest(archive: &Store, dt: NaiveDate, manifest: &Manifest) -> Result<()> {
    let body = serde_json::to_vec_pretty(manifest)?;
    archive.put(&layout::manifest_key(dt, manifest.part), Bytes::from(body))
}

pub fn load_rollup_state(archive: &Store, dt: NaiveDate) -> Result<Option<RollupState>> {
    match archive.get(&layout::rollup_state_key(dt))? {
        Some(bytes) => Ok(serde_json::from_slice(&bytes).ok()),
        None => Ok(None),
    }
}

pub fn store_rollup_state(archive: &Store, dt: NaiveDate, state: &RollupState) -> Result<()> {
    archive.put(
        &layout::rollup_state_key(dt),
        Bytes::from(serde_json::to_vec_pretty(state)?),
    )
}

/// 归档里已经提交的日期，以及每天的清单数。
pub fn committed_days(archive: &Store) -> Result<BTreeMap<NaiveDate, u32>> {
    let mut days = BTreeMap::new();
    for entry in archive.list("manifest")? {
        if layout::part_of(&entry.key, ".json").is_some()
            && let Some(dt) = layout::dt_of(&entry.key)
        {
            *days.entry(dt).or_insert(0) += 1;
        }
    }
    Ok(days)
}

/// 归档在 S3 时，本机留一份最近几天的明细，补算汇总时不用再下载。
pub fn cache_path(cfg: &Config, dt: NaiveDate, part: u32) -> PathBuf {
    cfg.cache_dir().join(layout::data_key(dt, part))
}

/// 这一天已提交的各份明细在本机的路径；归档在 S3 而本机没有时下载下来。
pub fn local_parts(
    cfg: &Config,
    archive: &Store,
    dt: NaiveDate,
    manifests: &[Manifest],
) -> Result<Vec<PathBuf>> {
    let mut paths = Vec::with_capacity(manifests.len());
    let mut missing = Vec::new();
    for manifest in manifests {
        let key = layout::data_key(dt, manifest.part);
        match archive.local_path(&key) {
            Some(path) => {
                if !path.is_file() {
                    bail!("归档里少了 {key}，但它的清单还在");
                }
                paths.push(path);
            }
            None => {
                let dest = cache_path(cfg, dt, manifest.part);
                missing.push(Download {
                    key,
                    size: manifest.parquet_bytes,
                    dest: dest.clone(),
                });
                paths.push(dest);
            }
        }
    }
    archive.download_all(&missing, cfg.transfers)?;
    Ok(paths)
}

/// 这一天已提交的各份批次清单在本机的路径（S3 时下载到临时目录）。
pub fn local_key_lists(
    cfg: &Config,
    archive: &Store,
    dt: NaiveDate,
    manifests: &[Manifest],
) -> Result<Vec<PathBuf>> {
    let mut paths = Vec::with_capacity(manifests.len());
    for manifest in manifests {
        let key = layout::keys_key(dt, manifest.part);
        match archive.local_path(&key) {
            Some(path) => paths.push(path),
            None => {
                let dest = cfg.tmp_dir().join(&key);
                let Some(bytes) = archive.get(&key)? else {
                    bail!("归档里少了 {key}，但它的清单还在");
                };
                if let Some(parent) = dest.parent() {
                    std::fs::create_dir_all(parent)?;
                }
                std::fs::write(&dest, &bytes)?;
                paths.push(dest);
            }
        }
    }
    Ok(paths)
}
