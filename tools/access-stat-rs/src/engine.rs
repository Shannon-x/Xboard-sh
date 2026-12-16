//! 增量汇总：照面板的 `AccessStatIncremental`（shadow 模式）一步一步来。
//!
//! 每个日期一份状态；每一轮只下载、只喂新来的批次。哪些批次算「新」用低水位 + 已处理集合
//! （节点并发上传，编号小的行可能晚一点才提交，只记最大编号会漏）；下载失败的下一轮再试，
//! 连着 MAX_ATTEMPTS 轮都失败才算读不到。喂的顺序和面板一样（节点类型、节点、编号），所以结果逐行相同。
//!
//! 和面板不同的只有下载：一直保持 `concurrency` 个请求在路上，解压在后台线程，汇总在主线程，三件事同时进行。

use std::collections::{BTreeMap, BTreeSet};
use std::io::Read;
use std::time::{Duration, Instant};

use anyhow::{Context, Result};
use chrono::{Days, NaiveDate, TimeZone, Utc};
use futures::StreamExt;
use serde::Serialize;
use tokio::runtime::Runtime;

use crate::acc::{Accumulator, Global, NodeState, Tables};
use crate::classify::Classifier;
use crate::config::Config;
use crate::source::{Batch, Catalog, Objects};
use crate::state::{Corrupt, FileMeta, Manifest, Store};

/// 汇总口径版本，和面板的 `AccessStatRollup::VERSION` 一致：面板改了口径、版本加一时这里也要跟着改。
pub const VERSION: u32 = 2;
/// 入库超过这么多秒的批次，比它编号小的行不会再冒出来。
pub const SETTLE_SECONDS: i64 = 600;
/// 一个批次连着几轮下载失败才算「读不到」。
pub const MAX_ATTEMPTS: u32 = 8;

/// 一个批次下载、解压后的样子。
enum Fetched {
    /// 空批次（0 字节）
    Empty,
    /// 下载失败
    Failed,
    /// 各段解压后的明细；None = 这一段解不开
    Groups {
        bytes: u64,
        groups: Vec<Option<Vec<u8>>>,
    },
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct DayReport {
    pub dt: String,
    pub rebuilt: bool,
    pub new_files: u64,
    pub files: u64,
    pub records: u64,
    pub unreadable: u64,
    pub retry: u64,
    pub downloaded_bytes: u64,
    pub state_bytes: u64,
    pub took_ms: u64,
    /// 其中：等下载的时间、喂明细的时间、读写状态的时间、出结果的时间
    pub wait_ms: u64,
    pub feed_ms: u64,
    pub state_ms: u64,
    pub rows_ms: u64,
    pub peak_mb: u64,
    pub shadow: String,
}

#[derive(Serialize)]
struct ShadowPayload<'a> {
    dt: &'a str,
    version: u32,
    engine: &'static str,
    generated_at: i64,
    files: u64,
    max_file_id: u64,
    records: u64,
    unreadable: u64,
    took_ms: u64,
    tables: &'a Tables,
}

pub struct Engine {
    cfg: Config,
    rt: Runtime,
    classifier: Classifier,
    catalog: Catalog,
    objects: Objects,
    store: Store,
    /// 只给测试用：「用户 × 站点」组合的上限
    pub pair_cap: Option<u64>,
    /// 只给测试用：固定「现在」（Unix 秒）
    pub now: Option<i64>,
}

impl Engine {
    pub fn new(cfg: Config) -> Result<Self> {
        let rt = tokio::runtime::Builder::new_multi_thread()
            .worker_threads(2)
            .max_blocking_threads(
                std::thread::available_parallelism()
                    .map(|n| n.get())
                    .unwrap_or(2)
                    .max(2),
            )
            .enable_all()
            .build()?;
        let classifier = Classifier::load(cfg.services_file.as_deref())?;
        let catalog = Catalog::open(&cfg.catalog)?;
        let objects = Objects::open(&cfg.objects)?;
        let store = Store::new(cfg.state_dir.clone());
        Ok(Self {
            cfg,
            rt,
            classifier,
            catalog,
            objects,
            store,
            pair_cap: None,
            now: None,
        })
    }

    fn now(&self) -> i64 {
        self.now.unwrap_or_else(|| Utc::now().timestamp())
    }

    pub fn store(&self) -> &Store {
        &self.store
    }

    fn today(&self, now: i64) -> NaiveDate {
        Utc.timestamp_opt(now, 0)
            .single()
            .unwrap_or_default()
            .with_timezone(&self.cfg.timezone)
            .date_naive()
    }

    fn since(&self, now: i64) -> String {
        self.today(now)
            .checked_sub_days(Days::new(u64::from(self.cfg.lookback_days.max(1) - 1)))
            .unwrap_or_default()
            .format("%Y-%m-%d")
            .to_string()
    }

    /// 要算的日期，旧的在前：有状态的，来了新批次、还有要重试的、或者影子结果没写出去；
    /// 还没有状态的只从今天开始跟（和面板 shadow 模式一样）。
    pub fn pending(&self, now: i64) -> Result<Vec<String>> {
        let today = self.today(now).format("%Y-%m-%d").to_string();
        let days = self.rt.block_on(self.catalog.days(&self.since(now)))?;
        let mut out = Vec::new();
        for day in days {
            match usable(self.store.current(&day.dt)?) {
                None => {
                    if day.dt == today {
                        out.push(day.dt);
                    }
                }
                Some(m) => {
                    let behind =
                        m.files != day.files || m.max_file_id != day.max_id || !m.retry.is_empty();
                    if behind || !self.store.shadow_path(&day.dt).is_file() {
                        out.push(day.dt);
                    }
                }
            }
        }
        out.sort();
        Ok(out)
    }

    /// 算这些日期。拿不到锁（另一轮还在跑）返回 None。
    pub fn run(
        &mut self,
        dates: &[String],
        rebuild: bool,
        deadline: Option<Instant>,
    ) -> Result<Option<Vec<DayReport>>> {
        if !self.store.lock()? {
            return Ok(None);
        }
        let result = (|| {
            if !rebuild {
                // 过了回看窗口的状态和影子结果删掉；手动重算更早的日期时先不删，留给对比
                self.store.prune_before(&self.since(self.now()))?;
            }
            let mut done = Vec::new();
            for dt in dates {
                if deadline.is_some_and(|d| Instant::now() >= d) {
                    break;
                }
                done.push(self.roll_day(dt, rebuild)?);
            }
            Ok(done)
        })();
        self.store.unlock();
        result.map(Some)
    }

    pub fn roll_day(&mut self, dt: &str, rebuild: bool) -> Result<DayReport> {
        if rebuild {
            self.store.drop_day(dt)?;
        }
        let manifest = usable(self.store.current(dt)?);
        let had_state = manifest.is_some();
        match self.roll(dt, manifest) {
            Err(e) if had_state && e.downcast_ref::<Corrupt>().is_some() => {
                // 状态文件丢了、坏了：这一天从头算一次，之后恢复增量
                eprintln!("{dt}：增量状态读不了（{e}），这一天整天重算");
                let mut report = self.roll(dt, None)?;
                report.rebuilt = true;
                Ok(report)
            }
            other => other,
        }
    }

    fn roll(&mut self, dt: &str, manifest: Option<Manifest>) -> Result<DayReport> {
        let started = Instant::now();
        let now = self.now();
        let written_before = self.store.bytes_written();
        let mut state_t = Duration::ZERO;
        let classifier = &self.classifier;
        let mut acc = match &manifest {
            Some(m) => {
                let t = Instant::now();
                let g: Global = self.store.read_global(dt, m)?;
                state_t += t.elapsed();
                Accumulator::from_state(classifier, g)?
            }
            None => Accumulator::new(classifier, self.pair_cap),
        };
        let low = manifest.as_ref().map_or(0, |m| m.low);
        let done: BTreeSet<u64> = manifest
            .as_ref()
            .map(|m| m.done.iter().copied().collect())
            .unwrap_or_default();
        let mut retry: BTreeMap<u64, u32> = manifest
            .as_ref()
            .map(|m| m.retry.clone())
            .unwrap_or_default();
        let old_retry = retry.clone();
        let mut files = manifest.as_ref().map_or(0, |m| m.files);
        let mut max_id = manifest.as_ref().map_or(0, |m| m.max_file_id);
        let mut unreadable = manifest.as_ref().map_or(0, |m| m.unreadable);
        let node_meta: BTreeMap<String, FileMeta> = manifest
            .as_ref()
            .map(|m| m.nodes.clone())
            .unwrap_or_default();

        // 先定下这一轮算到哪个批次为止（查询时的最大编号），算的过程中新到的批次留给下一轮
        let batches = self.rt.block_on(self.catalog.batches(dt, low))?;
        let created_at: BTreeMap<u64, i64> = batches.iter().map(|b| (b.id, b.created_at)).collect();
        let todo: Vec<Batch> = batches
            .into_iter()
            .filter(|b| !done.contains(&b.id))
            .collect();

        let generation = self.store.begin(dt)?;
        let outcome = (|| -> Result<_> {
            let mut written: BTreeMap<String, FileMeta> = BTreeMap::new();
            let mut processed: BTreeSet<u64> = BTreeSet::new();
            let mut downloaded = 0u64;
            let mut wait_t = Duration::ZERO;
            let mut feed_t = Duration::ZERO;
            let mut current: Option<String> = None;

            let (tx, mut rx) =
                tokio::sync::mpsc::channel::<(usize, Fetched)>(self.cfg.concurrency * 2);
            let objects = self.objects.clone();
            let concurrency = self.cfg.concurrency;
            let list: Vec<(usize, String, u64, Vec<std::ops::Range<u64>>)> = todo
                .iter()
                .enumerate()
                .map(|(i, b)| {
                    (
                        i,
                        b.object_key.clone(),
                        b.bytes,
                        (0..b.offsets.len()).map(|g| b.range(g)).collect(),
                    )
                })
                .collect();
            let producer = self.rt.spawn(async move {
                let mut stream = futures::stream::iter(list)
                    .map(|(i, key, bytes, ranges)| {
                        let objects = objects.clone();
                        async move { (i, fetch(&objects, &key, bytes, ranges).await) }
                    })
                    .buffered(concurrency);
                while let Some(item) = stream.next().await {
                    if tx.send(item).await.is_err() {
                        break;
                    }
                }
            });

            for (i, b) in todo.iter().enumerate() {
                let t = Instant::now();
                let (j, fetched) = rx.blocking_recv().context("下载批次的任务中途退出了")?;
                wait_t += t.elapsed();
                debug_assert_eq!(i, j);
                match fetched {
                    Fetched::Empty => {
                        processed.insert(b.id);
                    }
                    Fetched::Failed => {
                        let attempts = retry.get(&b.id).copied().unwrap_or(0) + 1;
                        if attempts >= MAX_ATTEMPTS {
                            retry.remove(&b.id);
                            unreadable += 1;
                            processed.insert(b.id);
                        } else {
                            retry.insert(b.id, attempts);
                        }
                    }
                    Fetched::Groups { bytes, groups } => {
                        retry.remove(&b.id);
                        downloaded += bytes;
                        let node = b.node();
                        if current.as_deref() != Some(node.as_str()) {
                            let t = Instant::now();
                            if let Some(cur) = current.take()
                                && let Some(state) = acc.close_node()
                            {
                                let meta = self.store.write_node(dt, generation, &cur, &state)?;
                                written.insert(cur, meta);
                            }
                            let state: Option<NodeState> = match &manifest {
                                Some(m) => self.store.read_node(dt, m, &node)?,
                                None => None,
                            };
                            if state.is_none() && acc.has_node(&node) {
                                return Err(Corrupt(format!(
                                    "节点 {node} 结过行，却没有它的状态文件"
                                ))
                                .into());
                            }
                            acc.open_node(&node, state)?;
                            current = Some(node.clone());
                            state_t += t.elapsed();
                        }
                        let t = Instant::now();
                        for text in groups {
                            match text {
                                Some(text) => acc.feed(&text, &node, b.hour)?,
                                None => unreadable += 1,
                            }
                        }
                        feed_t += t.elapsed();
                        processed.insert(b.id);
                    }
                }
            }
            drop(rx);
            let _ = self.rt.block_on(producer);
            if let Some(cur) = current.take()
                && let Some(state) = acc.close_node()
            {
                let t = Instant::now();
                let meta = self.store.write_node(dt, generation, &cur, &state)?;
                written.insert(cur, meta);
                state_t += t.elapsed();
            }
            Ok((written, processed, downloaded, wait_t, feed_t))
        })();
        let (mut written, processed, downloaded, wait_t, feed_t) = match outcome {
            Ok(v) => v,
            Err(e) => {
                let _ = self.store.abort(dt, generation);
                return Err(e);
            }
        };

        // 推进低水位：从小到大，已处理、并且入库超过 SETTLE_SECONDS 的连成一段
        let settled = now - SETTLE_SECONDS;
        let mut new_low = low;
        for (&id, &at) in &created_at {
            if (!done.contains(&id) && !processed.contains(&id)) || at > settled {
                break;
            }
            new_low = id;
        }
        let new_done: Vec<u64> = done
            .iter()
            .chain(processed.iter())
            .copied()
            .filter(|&id| id > new_low)
            .collect::<BTreeSet<_>>()
            .into_iter()
            .collect();
        files += processed.len() as u64;
        if let Some(&last) = processed.last() {
            max_id = max_id.max(last);
        }

        let changed =
            manifest.is_none() || !processed.is_empty() || retry != old_retry || new_low != low;
        let t = Instant::now();
        if changed {
            let commit = (|| -> Result<()> {
                if let Some(m) = &manifest {
                    for (node, meta) in &node_meta {
                        if !written.contains_key(node) {
                            self.store.carry_node(dt, m.generation, generation, meta)?;
                            written.insert(node.clone(), meta.clone());
                        }
                    }
                }
                let global = self
                    .store
                    .write_global(dt, generation, acc.export_state()?)?;
                self.store.commit(Manifest {
                    dt: dt.to_string(),
                    generation,
                    version: VERSION,
                    state_format: crate::acc::STATE_FORMAT,
                    low: new_low,
                    done: new_done,
                    retry: retry.clone(),
                    files,
                    max_file_id: max_id,
                    unreadable,
                    records: acc.records(),
                    rounds: manifest.as_ref().map_or(0, |m| m.rounds) + 1,
                    downloaded_bytes: manifest.as_ref().map_or(0, |m| m.downloaded_bytes)
                        + downloaded,
                    written_at: now,
                    global,
                    nodes: written,
                    ..Manifest::default()
                })
            })();
            if let Err(e) = commit {
                let _ = self.store.abort(dt, generation);
                return Err(e);
            }
        } else {
            // 没有新东西（只是结果还没写出去）：状态不用重写
            self.store.abort(dt, generation)?;
        }
        state_t += t.elapsed();

        let t = Instant::now();
        let tables = acc.rows();
        let records = acc.records();
        drop(acc);
        let took_ms = started.elapsed().as_millis() as u64;
        let shadow = self.store.write_shadow(
            dt,
            &ShadowPayload {
                dt,
                version: VERSION,
                engine: "access-stat-rs",
                generated_at: now,
                files,
                max_file_id: max_id,
                records,
                unreadable,
                took_ms,
                tables: &tables,
            },
        )?;
        let rows_t = t.elapsed();
        let ms = |d: Duration| d.as_millis() as u64;

        Ok(DayReport {
            dt: dt.to_string(),
            rebuilt: false,
            new_files: processed.len() as u64,
            files,
            records,
            unreadable,
            retry: retry.len() as u64,
            downloaded_bytes: downloaded,
            state_bytes: self.store.bytes_written() - written_before,
            took_ms: started.elapsed().as_millis() as u64,
            wait_ms: ms(wait_t),
            feed_ms: ms(feed_t),
            state_ms: ms(state_t),
            rows_ms: ms(rows_t),
            peak_mb: peak_rss_mb(),
            shadow: shadow.display().to_string(),
        })
    }

    pub fn shutdown(self) {
        let Self { rt, catalog, .. } = self;
        rt.block_on(catalog.close());
    }
}

/// 下载一个批次、把各段解压出来（解压放到后台线程，不挡住下载）。
async fn fetch(
    objects: &Objects,
    key: &str,
    bytes: u64,
    ranges: Vec<std::ops::Range<u64>>,
) -> Fetched {
    if bytes == 0 {
        return Fetched::Empty;
    }
    let Ok(body) = objects.get(key, bytes).await else {
        return Fetched::Failed;
    };
    let decoded = tokio::task::spawn_blocking(move || {
        ranges
            .into_iter()
            .filter(|r| r.end > r.start)
            .map(|r| {
                let slice = body.get(r.start as usize..r.end as usize)?;
                let mut text = Vec::with_capacity(slice.len() * 8);
                flate2::read::GzDecoder::new(slice)
                    .read_to_end(&mut text)
                    .ok()?;
                Some(text)
            })
            .collect::<Vec<_>>()
    })
    .await;
    match decoded {
        Ok(groups) => Fetched::Groups { bytes, groups },
        Err(_) => Fetched::Failed,
    }
}

/// 口径版本、状态格式都对得上的 manifest；对不上的当作没有状态（这一天从头算）。
fn usable(manifest: Option<Manifest>) -> Option<Manifest> {
    manifest.filter(|m| m.version == VERSION && m.state_format == crate::acc::STATE_FORMAT)
}

/// 进程到目前为止的内存峰值（VmHWM）。
pub fn peak_rss_mb() -> u64 {
    std::fs::read_to_string("/proc/self/status")
        .ok()
        .and_then(|s| {
            s.lines()
                .find_map(|l| l.strip_prefix("VmHWM:"))
                .and_then(|v| v.trim().trim_end_matches("kB").trim().parse::<u64>().ok())
        })
        .map_or(0, |kb| kb / 1024)
}
