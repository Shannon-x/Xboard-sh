//! 两种存储的同一套读写：本机目录，或 S3 兼容的桶（Wasabi、R2、MinIO 等）。
//!
//! 对外的 key 都是相对这个存储的根（本机是目录，S3 是 `prefix/`）的路径。

use std::collections::HashSet;
use std::path::{Path, PathBuf};
use std::sync::Arc;

use anyhow::{Context, Result, anyhow, bail};
use bytes::Bytes;
use futures::{StreamExt, TryStreamExt};
use object_store::aws::AmazonS3Builder;
use object_store::local::LocalFileSystem;
use object_store::path::Path as ObjectPath;
use object_store::{ObjectStore, ObjectStoreExt, PutPayload, WriteMultipart};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::runtime::Runtime;

use crate::config::{S3Config, StoreConfig};

/// 超过这个大小的文件分段上传，每段也是这么大。
const PART_SIZE: usize = 16 * 1024 * 1024;
const PARTS_IN_FLIGHT: usize = 4;

#[derive(Debug, Clone, PartialEq, Eq, PartialOrd, Ord)]
pub struct Entry {
    pub key: String,
    pub size: u64,
}

#[derive(Debug, Clone)]
pub struct Download {
    pub key: String,
    pub size: u64,
    pub dest: PathBuf,
}

enum Kind {
    Local { root: PathBuf },
    S3 { bucket: String, prefix: String },
}

pub struct Store {
    rt: Arc<Runtime>,
    inner: Arc<dyn ObjectStore>,
    kind: Kind,
    label: String,
}

impl Store {
    /// `create` 只对本机目录有用：目录不存在时建出来。
    pub fn open(cfg: &StoreConfig, rt: Arc<Runtime>, create: bool) -> Result<Self> {
        let label = cfg.describe();
        match cfg {
            StoreConfig::Local { root } => {
                if create {
                    std::fs::create_dir_all(root)
                        .with_context(|| format!("建不了目录 {}", root.display()))?;
                }
                if !root.is_dir() {
                    bail!("目录不存在：{}", root.display());
                }
                let root = root
                    .canonicalize()
                    .with_context(|| format!("读不了目录 {}", root.display()))?;
                let fs = LocalFileSystem::new_with_prefix(&root)?.with_automatic_cleanup(true);
                Ok(Self {
                    rt,
                    inner: Arc::new(fs),
                    kind: Kind::Local { root },
                    label,
                })
            }
            StoreConfig::S3(s3) => Ok(Self {
                rt,
                inner: Arc::new(s3_client(s3)?),
                kind: Kind::S3 {
                    bucket: s3.bucket.clone(),
                    prefix: s3.prefix.clone(),
                },
                label,
            }),
        }
    }

    pub fn describe(&self) -> &str {
        &self.label
    }

    pub fn is_local(&self) -> bool {
        matches!(self.kind, Kind::Local { .. })
    }

    /// 本机目录时返回文件的真实路径，DuckDB 可以直接读。
    pub fn local_path(&self, key: &str) -> Option<PathBuf> {
        match &self.kind {
            Kind::Local { root } => Some(root.join(key)),
            Kind::S3 { .. } => None,
        }
    }

    /// 给 DuckDB 用的地址：本机路径或 `s3://桶/前缀/key`。
    pub fn url(&self, key: &str) -> String {
        match &self.kind {
            Kind::Local { root } => root.join(key).display().to_string(),
            Kind::S3 { bucket, prefix } => format!("s3://{bucket}/{prefix}/{key}"),
        }
    }

    fn object_path(&self, key: &str) -> Result<ObjectPath> {
        let full = match &self.kind {
            Kind::Local { .. } => key.to_string(),
            Kind::S3 { prefix, .. } => format!("{prefix}/{key}"),
        };
        ObjectPath::parse(&full).map_err(|e| anyhow!("不是合法的对象路径 {full:?}：{e}"))
    }

    fn key_of(&self, path: &ObjectPath) -> Option<String> {
        let full = path.as_ref();
        match &self.kind {
            Kind::Local { .. } => Some(full.to_string()),
            Kind::S3 { prefix, .. } => full
                .strip_prefix(prefix.as_str())?
                .strip_prefix('/')
                .map(str::to_string),
        }
    }

    /// 列出 `dir/` 下面（含子目录）的全部对象，按 key 排序。
    pub fn list(&self, dir: &str) -> Result<Vec<Entry>> {
        let prefix = self.object_path(dir.trim_matches('/'))?;
        let mut entries: Vec<Entry> = self
            .rt
            .block_on(async {
                self.inner
                    .list(Some(&prefix))
                    .map_ok(|meta| {
                        self.key_of(&meta.location).map(|key| Entry {
                            key,
                            size: meta.size,
                        })
                    })
                    .try_collect::<Vec<_>>()
                    .await
            })
            .with_context(|| format!("列不出 {} 下的 {dir}", self.label))?
            .into_iter()
            .flatten()
            .collect();
        entries.sort();
        Ok(entries)
    }

    /// 读整个对象；不存在时返回 `None`。
    pub fn get(&self, key: &str) -> Result<Option<Bytes>> {
        let path = self.object_path(key)?;
        let result = self
            .rt
            .block_on(async { self.inner.get(&path).await?.bytes().await });
        match result {
            Ok(bytes) => Ok(Some(bytes)),
            Err(object_store::Error::NotFound { .. }) => Ok(None),
            Err(e) => Err(e).with_context(|| format!("读不到 {} 里的 {key}", self.label)),
        }
    }

    pub fn put(&self, key: &str, data: Bytes) -> Result<()> {
        let path = self.object_path(key)?;
        self.rt
            .block_on(self.inner.put(&path, PutPayload::from(data)))
            .with_context(|| format!("写不进 {} 里的 {key}", self.label))?;
        Ok(())
    }

    /// 把本机文件传上去（大文件分段）。本机目录的存储是先写临时文件再改名。
    pub fn upload(&self, src: &Path, key: &str) -> Result<u64> {
        let path = self.object_path(key)?;
        self.rt
            .block_on(async {
                let mut file = tokio::fs::File::open(src).await?;
                let size = file.metadata().await?.len();
                if size <= PART_SIZE as u64 {
                    let mut data = Vec::with_capacity(size as usize);
                    file.read_to_end(&mut data).await?;
                    self.inner.put(&path, PutPayload::from(data)).await?;
                    return Ok::<u64, anyhow::Error>(size);
                }
                let upload = self.inner.put_multipart(&path).await?;
                let mut writer = WriteMultipart::new_with_chunk_size(upload, PART_SIZE);
                let mut buf = vec![0u8; 1024 * 1024];
                loop {
                    let n = match file.read(&mut buf).await {
                        Ok(n) => n,
                        Err(e) => {
                            let _ = writer.abort().await;
                            return Err(e.into());
                        }
                    };
                    if n == 0 {
                        break;
                    }
                    if let Err(e) = writer.wait_for_capacity(PARTS_IN_FLIGHT).await {
                        let _ = writer.abort().await;
                        return Err(e.into());
                    }
                    writer.write(&buf[..n]);
                }
                writer.finish().await?;
                Ok(size)
            })
            .with_context(|| format!("传不上 {} 里的 {key}", self.label))
    }

    /// 并发下载一批对象到本机，下完核对大小。已经在、大小也对的文件不重下。
    pub fn download_all(&self, items: &[Download], transfers: usize) -> Result<u64> {
        let mut dirs = HashSet::new();
        for item in items {
            if let Some(parent) = item.dest.parent()
                && dirs.insert(parent.to_path_buf())
            {
                std::fs::create_dir_all(parent)
                    .with_context(|| format!("建不了目录 {}", parent.display()))?;
            }
        }
        self.rt.block_on(async {
            futures::stream::iter(items.iter().map(|item| self.download_one(item)))
                .buffer_unordered(transfers.max(1))
                .try_fold(0u64, |total, n| async move { Ok(total + n) })
                .await
        })
    }

    async fn download_one(&self, item: &Download) -> Result<u64> {
        if let Ok(meta) = tokio::fs::metadata(&item.dest).await
            && meta.is_file()
            && meta.len() == item.size
        {
            return Ok(0);
        }
        let path = self.object_path(&item.key)?;
        let partial = item.dest.with_extension("part");
        let fetch = async {
            let mut stream = self.inner.get(&path).await?.into_stream();
            let mut file = tokio::fs::File::create(&partial).await?;
            let mut written = 0u64;
            while let Some(chunk) = stream.next().await {
                let chunk = chunk?;
                written += chunk.len() as u64;
                file.write_all(&chunk).await?;
            }
            file.flush().await?;
            Ok::<u64, anyhow::Error>(written)
        };
        let written = fetch
            .await
            .with_context(|| format!("下载不了 {} 里的 {}", self.label, item.key))?;
        if written != item.size {
            let _ = tokio::fs::remove_file(&partial).await;
            bail!(
                "{} 下载到 {written} 字节，列表里是 {} 字节",
                item.key,
                item.size
            );
        }
        tokio::fs::rename(&partial, &item.dest).await?;
        Ok(written)
    }

    /// 删除一批对象，返回删掉的个数。本来就不在的不算错。
    pub fn delete_many(&self, keys: &[String]) -> Result<usize> {
        let paths = keys
            .iter()
            .map(|key| self.object_path(key))
            .collect::<Result<Vec<_>>>()?;
        self.rt.block_on(async {
            let mut deleted = 0usize;
            let mut results = self
                .inner
                .delete_stream(futures::stream::iter(paths.into_iter().map(Ok)).boxed());
            while let Some(result) = results.next().await {
                match result {
                    Ok(_) => deleted += 1,
                    Err(object_store::Error::NotFound { .. }) => {}
                    Err(e) => {
                        return Err(anyhow!(e).context(format!("删不掉 {} 里的对象", self.label)));
                    }
                }
            }
            Ok(deleted)
        })
    }
}

fn s3_client(cfg: &S3Config) -> Result<object_store::aws::AmazonS3> {
    AmazonS3Builder::new()
        .with_endpoint(&cfg.endpoint)
        .with_region(&cfg.region)
        .with_bucket_name(&cfg.bucket)
        .with_access_key_id(&cfg.access_key)
        .with_secret_access_key(&cfg.secret_key)
        .with_virtual_hosted_style_request(!cfg.path_style)
        .with_allow_http(!cfg.use_ssl())
        .build()
        .with_context(|| format!("S3 设置不对：{}", cfg.endpoint))
}
