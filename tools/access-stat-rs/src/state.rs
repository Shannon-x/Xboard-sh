//! 增量汇总的状态目录（自己的目录，不和面板的 `ACCESS_STAT_STATE_DIR` 共用文件）。布局照面板的
//! `AccessStatStateStore`：
//!
//! ```text
//! <state_dir>/.lock                     同一时间只有一个进程能改状态
//! <state_dir>/<日期>/current            当前一代的编号
//! <state_dir>/<日期>/gen-<N>/manifest.json
//! <state_dir>/<日期>/gen-<N>/global.bin 全站的累计（postcard + zstd）
//! <state_dir>/<日期>/gen-<N>/nodes/<节点>.bin
//! <state_dir>/shadow/<日期>.json.gz     影子结果（格式和面板 shadow 模式写的一样，用 access-log:compare 对比）
//! ```
//!
//! 每一轮写到新的一代，写完、校验和记进 manifest，最后原子地改 `current`，再删上一代；中途崩溃时
//! `current` 还指着旧的那一份。这一轮没动过的节点从上一代硬链接过来。

use std::collections::BTreeMap;
use std::fs::{self, File};
use std::io::{self, BufWriter, Read, Write};
use std::path::{Path, PathBuf};

use anyhow::{Context, Result, anyhow, bail};
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use xxhash_rust::xxh3::Xxh3;

pub const FORMAT: u32 = 1;
pub const CODEC: &str = "postcard+zstd";
const MANIFEST: &str = "manifest.json";
const GLOBAL_FILE: &str = "global.bin";
const POINTER: &str = "current";
const SHADOW_DIR: &str = "shadow";
const LOCK_FILE: &str = ".lock";
const ZSTD_LEVEL: i32 = 1;

/// 状态文件读不了（缺了、校验和对不上、解不出来）：这一天整天重算一次。
#[derive(Debug)]
pub struct Corrupt(pub String);

impl std::fmt::Display for Corrupt {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "访问分析：{}", self.0)
    }
}

impl std::error::Error for Corrupt {}

#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct FileMeta {
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub file: Option<String>,
    pub hash: String,
    pub bytes: u64,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Manifest {
    pub format: u32,
    pub dt: String,
    pub generation: u64,
    pub codec: String,
    /// 汇总口径版本（和面板的 AccessStatRollup::VERSION 一致）
    pub version: u32,
    pub state_format: u32,
    /// 低水位：所有 ≤ low 的批次都处理过
    pub low: u64,
    /// > low 并且处理过的批次
    pub done: Vec<u64>,
    /// 下载失败、下一轮再试的批次 => 已经失败了几轮
    pub retry: BTreeMap<u64, u32>,
    pub files: u64,
    pub max_file_id: u64,
    pub unreadable: u64,
    pub records: u64,
    pub rounds: u64,
    pub downloaded_bytes: u64,
    pub written_at: i64,
    pub global: FileMeta,
    pub nodes: BTreeMap<String, FileMeta>,
}

pub struct Store {
    base: PathBuf,
    lock: Option<File>,
    written: u64,
}

impl Store {
    pub fn new(base: impl Into<PathBuf>) -> Self {
        Self {
            base: base.into(),
            lock: None,
            written: 0,
        }
    }

    pub fn base(&self) -> &Path {
        &self.base
    }

    /// 这个进程写进状态目录的字节数（含影子结果）。
    pub fn bytes_written(&self) -> u64 {
        self.written
    }

    /// 拿锁。另一个进程拿着时返回 false。
    pub fn lock(&mut self) -> Result<bool> {
        if self.lock.is_some() {
            return Ok(true);
        }
        fs::create_dir_all(&self.base)
            .with_context(|| format!("建不了状态目录 {}", self.base.display()))?;
        let file = fs::OpenOptions::new()
            .create(true)
            .truncate(false)
            .write(true)
            .open(self.base.join(LOCK_FILE))
            .with_context(|| format!("打不开锁文件 {}/{LOCK_FILE}", self.base.display()))?;
        match file.try_lock() {
            Ok(()) => {
                self.lock = Some(file);
                Ok(true)
            }
            Err(fs::TryLockError::WouldBlock) => Ok(false),
            Err(fs::TryLockError::Error(e)) => Err(e).context("拿不到状态目录的锁"),
        }
    }

    pub fn unlock(&mut self) {
        if let Some(file) = self.lock.take() {
            let _ = file.unlock();
        }
    }

    /// 当前一代的 manifest；没有、或者对不上（格式、日期、编码）时是 None。
    pub fn current(&self, dt: &str) -> Result<Option<Manifest>> {
        let Some(generation) = self.current_generation(dt)? else {
            return Ok(None);
        };
        let path = self.gen_dir(dt, generation)?.join(MANIFEST);
        let Ok(raw) = fs::read(&path) else {
            return Ok(None);
        };
        let Ok(manifest) = serde_json::from_slice::<Manifest>(&raw) else {
            return Ok(None);
        };
        if manifest.format != FORMAT
            || manifest.generation != generation
            || manifest.dt != dt
            || manifest.codec != CODEC
        {
            return Ok(None);
        }
        Ok(Some(manifest))
    }

    pub fn read_global<T: DeserializeOwned>(&self, dt: &str, manifest: &Manifest) -> Result<T> {
        let path = self.gen_dir(dt, manifest.generation)?.join(GLOBAL_FILE);
        read_file(&path, &manifest.global)
    }

    pub fn read_node<T: DeserializeOwned>(
        &self,
        dt: &str,
        manifest: &Manifest,
        node: &str,
    ) -> Result<Option<T>> {
        let Some(meta) = manifest.nodes.get(node) else {
            return Ok(None);
        };
        let file = meta
            .file
            .as_deref()
            .ok_or_else(|| Corrupt(format!("节点 {node} 没有文件名")))?;
        let path = self
            .gen_dir(dt, manifest.generation)?
            .join("nodes")
            .join(file);
        read_file(&path, meta).map(Some)
    }

    /// 开始新的一代：删掉上次没提交的残留，建出 gen-<N+1>/nodes。
    pub fn begin(&self, dt: &str) -> Result<u64> {
        let day = self.day_dir(dt)?;
        let current = self.current_generation(dt)?;
        if let Ok(entries) = fs::read_dir(&day) {
            for entry in entries.flatten() {
                let name = entry.file_name();
                let name = name.to_string_lossy();
                if let Some(n) = name.strip_prefix("gen-")
                    && n.parse::<u64>().ok() != current
                {
                    remove_tree(&entry.path());
                }
            }
        }
        let generation = current.unwrap_or(0) + 1;
        let dir = self.gen_dir(dt, generation)?.join("nodes");
        fs::create_dir_all(&dir).with_context(|| format!("建不了状态目录 {}", dir.display()))?;
        Ok(generation)
    }

    pub fn write_node<T: Serialize>(
        &mut self,
        dt: &str,
        generation: u64,
        node: &str,
        state: &T,
    ) -> Result<FileMeta> {
        let file = node_file(node);
        let path = self.gen_dir(dt, generation)?.join("nodes").join(&file);
        let mut meta = self.write_file(&path, state)?;
        meta.file = Some(file);
        Ok(meta)
    }

    /// 这一轮没动过的节点：从上一代硬链接过来（不行就复制）。
    pub fn carry_node(&mut self, dt: &str, from: u64, to: u64, meta: &FileMeta) -> Result<()> {
        let file = meta
            .file
            .as_deref()
            .ok_or_else(|| Corrupt("节点状态没有文件名".into()))?;
        let src = self.gen_dir(dt, from)?.join("nodes").join(file);
        let dst = self.gen_dir(dt, to)?.join("nodes").join(file);
        if fs::hard_link(&src, &dst).is_err() {
            fs::copy(&src, &dst)
                .map_err(|_| Corrupt(format!("带不过去上一代的节点状态 {file}")))?;
            self.written += meta.bytes;
        }
        Ok(())
    }

    pub fn write_global<T: Serialize>(
        &mut self,
        dt: &str,
        generation: u64,
        state: &T,
    ) -> Result<FileMeta> {
        let path = self.gen_dir(dt, generation)?.join(GLOBAL_FILE);
        self.write_file(&path, state)
    }

    /// 写 manifest、把 current 指到这一代，再删上一代。
    pub fn commit(&mut self, mut manifest: Manifest) -> Result<()> {
        let dt = manifest.dt.clone();
        let generation = manifest.generation;
        manifest.format = FORMAT;
        manifest.codec = CODEC.to_string();
        let json = serde_json::to_vec(&manifest)?;
        write_atomic(&self.gen_dir(&dt, generation)?.join(MANIFEST), &json)?;
        let previous = self.current_generation(&dt)?;
        write_atomic(
            &self.day_dir(&dt)?.join(POINTER),
            generation.to_string().as_bytes(),
        )?;
        self.written += json.len() as u64;
        if let Some(prev) = previous
            && prev != generation
        {
            remove_tree(&self.gen_dir(&dt, prev)?);
        }
        Ok(())
    }

    /// 这一代不要了（出错，或者这一轮没有新东西）。
    pub fn abort(&self, dt: &str, generation: u64) -> Result<()> {
        if Some(generation) != self.current_generation(dt)? {
            remove_tree(&self.gen_dir(dt, generation)?);
        }
        Ok(())
    }

    pub fn drop_day(&self, dt: &str) -> Result<()> {
        remove_tree(&self.day_dir(dt)?);
        Ok(())
    }

    /// 有状态的日期，旧的在前。
    pub fn dates(&self) -> Vec<String> {
        let mut out: Vec<String> = fs::read_dir(&self.base)
            .map(|entries| {
                entries
                    .flatten()
                    .filter(|e| e.path().is_dir())
                    .map(|e| e.file_name().to_string_lossy().into_owned())
                    .filter(|n| is_date(n))
                    .collect()
            })
            .unwrap_or_default();
        out.sort();
        out
    }

    /// 删掉早于 `cutoff` 的状态和影子结果。
    pub fn prune_before(&self, cutoff: &str) -> Result<usize> {
        let mut n = 0;
        for dt in self.dates() {
            if dt.as_str() < cutoff {
                self.drop_day(&dt)?;
                n += 1;
            }
        }
        if let Ok(entries) = fs::read_dir(self.base.join(SHADOW_DIR)) {
            for entry in entries.flatten() {
                let name = entry.file_name().to_string_lossy().into_owned();
                if let Some(dt) = name.strip_suffix(".json.gz")
                    && dt < cutoff
                {
                    let _ = fs::remove_file(entry.path());
                }
            }
        }
        Ok(n)
    }

    pub fn shadow_path(&self, dt: &str) -> PathBuf {
        self.base.join(SHADOW_DIR).join(format!("{dt}.json.gz"))
    }

    /// 影子结果：JSON（键名和面板 shadow 模式写的一样）用 gzip 1 级压缩。
    pub fn write_shadow<T: Serialize>(&mut self, dt: &str, payload: &T) -> Result<PathBuf> {
        let path = self.shadow_path(dt);
        if let Some(dir) = path.parent() {
            fs::create_dir_all(dir)
                .with_context(|| format!("建不了影子结果目录 {}", dir.display()))?;
        }
        let mut gz = flate2::write::GzEncoder::new(Vec::new(), flate2::Compression::new(1));
        serde_json::to_writer(&mut gz, payload)?;
        let data = gz.finish()?;
        write_atomic(&path, &data)?;
        self.written += data.len() as u64;
        Ok(path)
    }

    // —— 内部 ——

    fn day_dir(&self, dt: &str) -> Result<PathBuf> {
        if !is_date(dt) {
            bail!("日期格式不对：{dt}");
        }
        Ok(self.base.join(dt))
    }

    fn gen_dir(&self, dt: &str, generation: u64) -> Result<PathBuf> {
        Ok(self.day_dir(dt)?.join(format!("gen-{generation}")))
    }

    fn current_generation(&self, dt: &str) -> Result<Option<u64>> {
        let Ok(raw) = fs::read_to_string(self.day_dir(dt)?.join(POINTER)) else {
            return Ok(None);
        };
        let Ok(generation) = raw.trim().parse::<u64>() else {
            return Ok(None);
        };
        Ok((generation > 0 && self.gen_dir(dt, generation)?.is_dir()).then_some(generation))
    }

    fn write_file<T: Serialize>(&mut self, path: &Path, state: &T) -> Result<FileMeta> {
        let tmp = tmp_path(path);
        let file = File::create(&tmp).with_context(|| format!("写不进 {}", tmp.display()))?;
        let hashing = HashingWriter {
            inner: BufWriter::with_capacity(1 << 20, file),
            hasher: Xxh3::new(),
            bytes: 0,
        };
        let mut encoder = zstd::stream::Encoder::new(hashing, ZSTD_LEVEL)?;
        postcard::to_io(state, &mut encoder).map_err(|e| anyhow!("状态编码失败：{e}"))?;
        let mut hashing = encoder.finish()?;
        hashing.inner.flush()?;
        let file = hashing
            .inner
            .into_inner()
            .map_err(|e| anyhow!("写 {} 没写完：{e}", tmp.display()))?;
        file.sync_all()?;
        drop(file);
        fs::rename(&tmp, path).with_context(|| format!("换不上 {}", path.display()))?;
        self.written += hashing.bytes;
        Ok(FileMeta {
            file: None,
            hash: format!("{:032x}", hashing.hasher.digest128()),
            bytes: hashing.bytes,
        })
    }
}

impl Drop for Store {
    fn drop(&mut self) {
        self.unlock();
    }
}

struct HashingWriter<W: Write> {
    inner: W,
    hasher: Xxh3,
    bytes: u64,
}

impl<W: Write> Write for HashingWriter<W> {
    fn write(&mut self, buf: &[u8]) -> io::Result<usize> {
        let n = self.inner.write(buf)?;
        self.hasher.update(&buf[..n]);
        self.bytes += n as u64;
        Ok(n)
    }

    fn flush(&mut self) -> io::Result<()> {
        self.inner.flush()
    }
}

fn read_file<T: DeserializeOwned>(path: &Path, meta: &FileMeta) -> Result<T> {
    let name = path
        .file_name()
        .map(|n| n.to_string_lossy().into_owned())
        .unwrap_or_default();
    let mut data = Vec::new();
    File::open(path)
        .and_then(|mut f| f.read_to_end(&mut data))
        .map_err(|_| Corrupt(format!("状态文件缺失：{name}")))?;
    let mut hasher = Xxh3::new();
    hasher.update(&data);
    if data.len() as u64 != meta.bytes || format!("{:032x}", hasher.digest128()) != meta.hash {
        return Err(Corrupt(format!("状态文件校验和对不上：{name}")).into());
    }
    let raw = zstd::stream::decode_all(&data[..])
        .map_err(|_| Corrupt(format!("状态文件解压失败：{name}")))?;
    drop(data);
    postcard::from_bytes(&raw).map_err(|_| Corrupt(format!("状态文件读不出来：{name}")).into())
}

fn tmp_path(path: &Path) -> PathBuf {
    let mut name = path.file_name().unwrap_or_default().to_os_string();
    name.push(format!(".tmp-{}", std::process::id()));
    path.with_file_name(name)
}

fn write_atomic(path: &Path, data: &[u8]) -> Result<()> {
    let tmp = tmp_path(path);
    {
        let mut file = File::create(&tmp).with_context(|| format!("写不进 {}", tmp.display()))?;
        file.write_all(data)
            .with_context(|| format!("写 {} 没写完（盘满了？）", tmp.display()))?;
        file.sync_all()?;
    }
    if let Err(e) = fs::rename(&tmp, path) {
        let _ = fs::remove_file(&tmp);
        return Err(e).with_context(|| format!("换不上 {}", path.display()));
    }
    Ok(())
}

fn remove_tree(path: &Path) {
    match fs::symlink_metadata(path) {
        Ok(m) if m.is_dir() => {
            let _ = fs::remove_dir_all(path);
        }
        Ok(_) => {
            let _ = fs::remove_file(path);
        }
        Err(_) => {}
    }
}

fn is_date(s: &str) -> bool {
    let b = s.as_bytes();
    b.len() == 10
        && b.iter().enumerate().all(|(i, c)| match i {
            4 | 7 => *c == b'-',
            _ => c.is_ascii_digit(),
        })
}

/// 节点名做文件名：只留安全的字符，改过的加一段哈希免得撞名。
fn node_file(node: &str) -> String {
    let safe: String = node
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || matches!(c, '_' | '.' | '-') {
                c
            } else {
                '_'
            }
        })
        .collect();
    if safe == node {
        format!("{node}.bin")
    } else {
        format!(
            "{safe}-{:08x}.bin",
            xxhash_rust::xxh3::xxh3_64(node.as_bytes()) as u32
        )
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn manifest(dt: &str, generation: u64) -> Manifest {
        Manifest {
            dt: dt.into(),
            generation,
            ..Manifest::default()
        }
    }

    #[test]
    fn generations_commit_and_abort() {
        let dir = tempfile::tempdir().unwrap();
        let mut store = Store::new(dir.path());
        assert!(store.lock().unwrap());
        assert!(
            !Store::new(dir.path()).lock().unwrap(),
            "第二个进程拿不到锁"
        );

        let dt = "2026-12-15";
        assert!(store.current(dt).unwrap().is_none());
        let g1 = store.begin(dt).unwrap();
        let global = store.write_global(dt, g1, &vec![1u32, 2, 3]).unwrap();
        let node = store
            .write_node(dt, g1, "vless-1", &"状态".to_string())
            .unwrap();
        let mut m = manifest(dt, g1);
        m.global = global;
        m.nodes.insert("vless-1".into(), node.clone());
        store.commit(m).unwrap();

        let cur = store.current(dt).unwrap().unwrap();
        assert_eq!(cur.generation, 1);
        assert_eq!(
            store.read_global::<Vec<u32>>(dt, &cur).unwrap(),
            vec![1, 2, 3]
        );
        assert_eq!(
            store
                .read_node::<String>(dt, &cur, "vless-1")
                .unwrap()
                .unwrap(),
            "状态"
        );
        assert!(
            store
                .read_node::<String>(dt, &cur, "vless-2")
                .unwrap()
                .is_none()
        );

        // 第二代：节点带过去、全站重写；中途放弃时 current 不动
        let g2 = store.begin(dt).unwrap();
        store.carry_node(dt, g1, g2, &node).unwrap();
        store.abort(dt, g2).unwrap();
        assert_eq!(store.current(dt).unwrap().unwrap().generation, 1);

        let g2 = store.begin(dt).unwrap();
        store.carry_node(dt, g1, g2, &node).unwrap();
        let mut m = manifest(dt, g2);
        m.global = store.write_global(dt, g2, &vec![4u32]).unwrap();
        m.nodes.insert("vless-1".into(), node);
        store.commit(m).unwrap();
        let cur = store.current(dt).unwrap().unwrap();
        assert_eq!(cur.generation, 2);
        assert!(!dir.path().join(dt).join("gen-1").exists(), "上一代删掉了");
        assert_eq!(
            store
                .read_node::<String>(dt, &cur, "vless-1")
                .unwrap()
                .unwrap(),
            "状态"
        );

        // 文件坏了要报 Corrupt
        let path = dir.path().join(dt).join("gen-2").join(GLOBAL_FILE);
        fs::write(&path, b"broken").unwrap();
        let err = store.read_global::<Vec<u32>>(dt, &cur).unwrap_err();
        assert!(err.downcast_ref::<Corrupt>().is_some());

        store.drop_day(dt).unwrap();
        assert!(store.dates().is_empty());
    }

    #[test]
    fn node_files_are_safe() {
        assert_eq!(node_file("vless-1"), "vless-1.bin");
        assert!(node_file("a/b").starts_with("a_b-"));
    }
}
