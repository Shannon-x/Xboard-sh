//! 夜间合并：把一天里还没合过的批次读出来，排好序写成一份 Parquet，传到归档，再重算当天的汇总。
//!
//! 归档里的对象只增不改：迟到的批次另成一份（`part-0001`、`part-0002`……），
//! 不会回头重写或删除已经传上去的明细。这样在「删得早也按最短天数计费」的存储上不会多花钱。

use std::collections::HashSet;
use std::io::Read;
use std::path::{Path, PathBuf};
use std::time::Instant;

use anyhow::{Context, Result, bail};
use chrono::{Days, NaiveDate, Utc};
use duckdb::Connection;

use crate::archive::{self, Manifest, RollupState};
use crate::config::Config;
use crate::db::{self, quote};
use crate::layout;
use crate::rollup;
use crate::services::Services;
use crate::store::{Download, Entry, Store};

const RAW_COLUMNS: &str = "{'user_id': 'BIGINT', 'started_at': 'BIGINT', 'seconds': 'DECIMAL(9,1)', \
    'network': 'VARCHAR', 'host': 'VARCHAR', 'port': 'INTEGER', 'outbound': 'VARCHAR', 'source_ip': 'VARCHAR', \
    'up': 'BIGINT', 'down': 'BIGINT', 'finished': 'UTINYINT'}";

/// 公元 3000 年。比这还晚的开始时间只可能是坏数据。
const MAX_STARTED_AT: i64 = 32_503_680_000;

pub struct Ctx<'a> {
    pub cfg: &'a Config,
    pub source: &'a Store,
    pub archive: &'a Store,
    pub services: &'a Services,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct DayReport {
    pub dt: NaiveDate,
    /// 这次新写的那一份的编号；没有新批次时是 `None`。
    pub part: Option<u32>,
    pub new_files: u64,
    pub rows: u64,
    pub rejected: u64,
    pub bad_files: u64,
    pub parquet_bytes: u64,
    pub rollups_rebuilt: bool,
    pub seconds: u64,
}

impl DayReport {
    fn empty(dt: NaiveDate) -> Self {
        Self {
            dt,
            part: None,
            new_files: 0,
            rows: 0,
            rejected: 0,
            bad_files: 0,
            parquet_bytes: 0,
            rollups_rebuilt: false,
            seconds: 0,
        }
    }
}

/// 面板时区里的今天。
pub fn today(cfg: &Config) -> NaiveDate {
    Utc::now().with_timezone(&cfg.timezone).date_naive()
}

/// 默认处理的日期：回看窗口里已经过完的每一天，从早到晚。
pub fn default_days(cfg: &Config) -> Vec<NaiveDate> {
    let today = today(cfg);
    (1..=u64::from(cfg.lookback_days))
        .rev()
        .filter_map(|back| today.checked_sub_days(Days::new(back)))
        .collect()
}

struct Scratch {
    path: PathBuf,
}

impl Scratch {
    fn create(cfg: &Config, name: &str) -> Result<Self> {
        let dir = cfg.tmp_dir();
        std::fs::create_dir_all(&dir).with_context(|| format!("建不了目录 {}", dir.display()))?;
        let scratch = Self {
            path: dir.join(format!("{name}.duckdb")),
        };
        scratch.remove();
        Ok(scratch)
    }

    fn remove(&self) {
        let _ = std::fs::remove_file(&self.path);
        let _ = std::fs::remove_file(self.path.with_extension("duckdb.wal"));
    }
}

impl Drop for Scratch {
    fn drop(&mut self) {
        self.remove();
    }
}

/// 合并一天。没有新批次时只检查汇总要不要补算。
pub fn compact_day(ctx: &Ctx<'_>, dt: NaiveDate, force_rollup: bool) -> Result<DayReport> {
    let started = Instant::now();
    let cfg = ctx.cfg;
    let mut report = DayReport::empty(dt);

    let manifests = archive::load_manifests(ctx.archive, dt)?;
    let listing: Vec<Entry> = ctx
        .source
        .list(&layout::source_day_dir(dt))?
        .into_iter()
        .filter(|entry| layout::is_batch_key(&entry.key, dt))
        .collect();

    let scratch = Scratch::create(cfg, &format!("compact-{dt}"))?;
    let conn = db::open(cfg, Some(&scratch.path))?;

    let done = done_keys(ctx, &conn, dt, &manifests)?;
    let todo: Vec<Entry> = listing
        .into_iter()
        .filter(|entry| !done.contains(&entry.key))
        .collect();
    if todo.is_empty() {
        if !manifests.is_empty()
            && (force_rollup || rollups_stale(ctx, dt, manifests.len() as u32)?)
        {
            let parts = archive::local_parts(cfg, ctx.archive, dt, &manifests)?;
            rebuild_rollups(ctx, &conn, dt, &parts)?;
            report.rollups_rebuilt = true;
        }
        report.seconds = started.elapsed().as_secs();
        return Ok(report);
    }

    // 1. 把新批次放到本机：来源是本机目录时直接读，是 S3 时并发下载到暂存目录。
    let stage = cfg.stage_dir().join(layout::source_day_dir(dt));
    let files: Vec<(Entry, PathBuf)> = match ctx.source.is_local() {
        true => todo
            .into_iter()
            .map(|entry| {
                let path = ctx
                    .source
                    .local_path(&entry.key)
                    .expect("local store has paths");
                (entry, path)
            })
            .collect(),
        false => {
            let downloads: Vec<Download> = todo
                .iter()
                .map(|entry| Download {
                    key: entry.key.clone(),
                    size: entry.size,
                    dest: cfg.stage_dir().join(&entry.key),
                })
                .collect();
            ctx.source.download_all(&downloads, cfg.transfers)?;
            todo.into_iter()
                .zip(downloads)
                .map(|(entry, download)| (entry, download.dest))
                .collect()
        }
    };

    // 2. 读进临时库。整个文件读不了的批次挑出来跳过，记在清单里。
    let mut bad: HashSet<usize> = HashSet::new();
    if let Err(first) = load_raw(&conn, &files, &bad) {
        bad = find_bad_files(&files);
        if bad.is_empty() {
            return Err(first).with_context(|| format!("{dt} 的批次读不进来"));
        }
        load_raw(&conn, &files, &bad)
            .with_context(|| format!("{dt} 跳过坏批次以后还是读不进来"))?;
    }
    let invalid = conn.execute(
        &format!(
            "DELETE FROM raw WHERE user_id IS NULL OR user_id < 0 OR started_at IS NULL OR started_at < 0 \
             OR started_at >= {MAX_STARTED_AT} OR seconds IS NULL OR seconds < 0 OR network IS NULL \
             OR network NOT IN ('tcp', 'udp') OR port IS NULL OR port < 0 OR port > 65535 OR up IS NULL OR up < 0 \
             OR down IS NULL OR down < 0 OR finished IS NULL OR finished > 1 OR node IS NULL OR hour IS NULL \
             OR hour > 23"
        ),
        [],
    )? as u64;
    let unparsed: u64 = conn.query_row(
        "SELECT count(*) FROM (SELECT DISTINCT file_id, line FROM rej_errors)",
        [],
        |row| row.get::<_, i64>(0),
    )? as u64;
    let (rows, up, down, users, conns): (i64, i64, i64, i64, i64) = conn.query_row(
        "SELECT count(*), coalesce(sum(up), 0)::BIGINT, coalesce(sum(down), 0)::BIGINT, count(DISTINCT user_id), \
                count(*) FILTER (finished = 1) FROM raw",
        [],
        |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?, row.get(4)?)),
    )?;

    // 3. 排好序写成 Parquet，写完读回来核对行数和流量。
    let part = manifests.last().map_or(0, |m| m.part + 1);
    let out_dir = cfg.tmp_dir().join("out").join(format!("dt={dt}"));
    let _ = std::fs::remove_dir_all(&out_dir);
    std::fs::create_dir_all(&out_dir)?;
    let data_path = out_dir.join(format!("part-{part:04}.parquet"));
    let keys_path = out_dir.join(format!("part-{part:04}.keys.parquet"));
    conn.execute_batch(&format!(
        "COPY (
             SELECT user_id, to_timestamp(started_at) AS started_at, seconds, network, coalesce(host, '') AS host,
                    port, nullif(outbound, '-') AS outbound, coalesce(source_ip, '') AS source_ip, up, down,
                    finished = 1 AS finished, node, hour
             FROM raw
             ORDER BY user_id, started_at, node
         ) TO {} (FORMAT parquet, COMPRESSION zstd);",
        quote(&data_path.display().to_string())
    ))
    .with_context(|| format!("{dt} 的 Parquet 写不出来"))?;
    let written: (i64, i64, i64) = conn.query_row(
        &format!(
            "SELECT count(*), coalesce(sum(up), 0)::BIGINT, coalesce(sum(down), 0)::BIGINT FROM read_parquet({})",
            quote(&data_path.display().to_string())
        ),
        [],
        |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
    )?;
    if written != (rows, up, down) {
        bail!(
            "{dt} 写出来的 Parquet 和读进来的对不上：{written:?} 对 {:?}",
            (rows, up, down)
        );
    }

    conn.execute_batch(&format!(
        "COPY (
             SELECT t.key, t.size, coalesce(f.rows, 0) AS rows, t.bad
             FROM todo t LEFT JOIN (SELECT filename, count(*) AS rows FROM raw GROUP BY filename) f
                  ON f.filename = t.path
             ORDER BY t.key
         ) TO {} (FORMAT parquet, COMPRESSION zstd);",
        quote(&keys_path.display().to_string())
    ))?;
    let listed: i64 = conn.query_row(
        &format!(
            "SELECT coalesce(sum(rows), 0)::BIGINT FROM read_parquet({})",
            quote(&keys_path.display().to_string())
        ),
        [],
        |row| row.get(0),
    )?;
    if listed != rows {
        bail!("{dt} 的批次清单行数（{listed}）和明细行数（{rows}）对不上");
    }
    conn.execute_batch("DROP TABLE raw;")?;

    // 4. 上传：明细、批次清单，最后是提交标记。
    let parquet_bytes = ctx
        .archive
        .upload(&data_path, &layout::data_key(dt, part))?;
    ctx.archive
        .upload(&keys_path, &layout::keys_key(dt, part))?;
    let mut bad_files: Vec<String> = bad.iter().map(|&i| files[i].0.key.clone()).collect();
    bad_files.sort();
    let manifest = Manifest {
        version: archive::MANIFEST_VERSION,
        dt: dt.to_string(),
        part,
        created_at: Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true),
        tool: env!("CARGO_PKG_VERSION").to_string(),
        source_files: files.len() as u64,
        source_bytes: files.iter().map(|(entry, _)| entry.size).sum(),
        rows: rows as u64,
        conns: conns as u64,
        users: users as u64,
        up: up as u64,
        down: down as u64,
        rejected: invalid + unparsed,
        parquet_bytes,
        bad_files,
    };
    archive::store_manifest(ctx.archive, dt, &manifest)?;

    // 5. 汇总按这一天的全部明细重算。
    let mut parts = archive::local_parts(cfg, ctx.archive, dt, &manifests)?;
    parts.push(data_path.clone());
    rebuild_rollups(ctx, &conn, dt, &parts)?;

    // 6. 收尾：归档在 S3 时本机留一份，之后几天有迟到批次要补算汇总时不用再下载。
    if !ctx.archive.is_local() {
        let cached = archive::cache_path(cfg, dt, part);
        if let Some(parent) = cached.parent() {
            std::fs::create_dir_all(parent)?;
        }
        std::fs::rename(&data_path, &cached)?;
    }
    let _ = std::fs::remove_dir_all(&out_dir);
    if !ctx.source.is_local() {
        let _ = std::fs::remove_dir_all(&stage);
    }

    report.part = Some(part);
    report.new_files = manifest.source_files;
    report.rows = manifest.rows;
    report.rejected = manifest.rejected;
    report.bad_files = manifest.bad_files.len() as u64;
    report.parquet_bytes = parquet_bytes;
    report.rollups_rebuilt = true;
    report.seconds = started.elapsed().as_secs();
    Ok(report)
}

/// 只重算某一天的汇总（改了对照表或汇总规则以后用）。明细已经清掉的日期算不了。
pub fn rollup_day(ctx: &Ctx<'_>, dt: NaiveDate) -> Result<bool> {
    let manifests = archive::load_manifests(ctx.archive, dt)?;
    if manifests.is_empty() {
        return Ok(false);
    }
    let scratch = Scratch::create(ctx.cfg, &format!("rollup-{dt}"))?;
    let conn = db::open(ctx.cfg, Some(&scratch.path))?;
    let parts = archive::local_parts(ctx.cfg, ctx.archive, dt, &manifests)?;
    rebuild_rollups(ctx, &conn, dt, &parts)?;
    Ok(true)
}

fn rollups_stale(ctx: &Ctx<'_>, dt: NaiveDate, parts: u32) -> Result<bool> {
    Ok(match archive::load_rollup_state(ctx.archive, dt)? {
        Some(state) => state.version != rollup::VERSION || state.parts != parts,
        None => true,
    })
}

fn rebuild_rollups(
    ctx: &Ctx<'_>,
    conn: &Connection,
    dt: NaiveDate,
    parts: &[PathBuf],
) -> Result<()> {
    let out_dir = ctx.cfg.tmp_dir().join("rollup").join(format!("dt={dt}"));
    let _ = std::fs::remove_dir_all(&out_dir);
    let outputs = rollup::build(conn, parts, ctx.services, &out_dir)
        .with_context(|| format!("{dt} 的汇总算不出来"))?;
    for (name, path) in &outputs {
        ctx.archive.upload(path, &layout::rollup_key(name, dt))?;
    }
    archive::store_rollup_state(
        ctx.archive,
        dt,
        &RollupState {
            version: rollup::VERSION,
            parts: parts.len() as u32,
            built_at: Utc::now().to_rfc3339_opts(chrono::SecondsFormat::Secs, true),
        },
    )?;
    let _ = std::fs::remove_dir_all(&out_dir);
    Ok(())
}

/// 这一天已经合进归档的批次。
fn done_keys(
    ctx: &Ctx<'_>,
    conn: &Connection,
    dt: NaiveDate,
    manifests: &[Manifest],
) -> Result<HashSet<String>> {
    let mut done = HashSet::new();
    if manifests.is_empty() {
        return Ok(done);
    }
    let lists: Vec<String> = archive::local_key_lists(ctx.cfg, ctx.archive, dt, manifests)?
        .iter()
        .map(|path| path.display().to_string())
        .collect();
    let mut stmt = conn.prepare(&format!(
        "SELECT key FROM read_parquet({})",
        db::list_literal(&lists)
    ))?;
    let mut rows = stmt.query([])?;
    while let Some(row) = rows.next()? {
        done.insert(row.get::<_, String>(0)?);
    }
    Ok(done)
}

fn load_raw(conn: &Connection, files: &[(Entry, PathBuf)], bad: &HashSet<usize>) -> Result<()> {
    conn.execute_batch(
        "DROP TABLE IF EXISTS rej_errors;
         DROP TABLE IF EXISTS rej_scans;
         CREATE OR REPLACE TABLE todo(key VARCHAR, size BIGINT, path VARCHAR, bad BOOLEAN);
         CREATE OR REPLACE TABLE raw(
             user_id BIGINT, started_at BIGINT, seconds DECIMAL(9,1), network VARCHAR, host VARCHAR, port INTEGER,
             outbound VARCHAR, source_ip VARCHAR, up BIGINT, down BIGINT, finished UTINYINT,
             node VARCHAR, hour UTINYINT, filename VARCHAR);
         CREATE TEMP TABLE IF NOT EXISTS rej_errors(file_id BIGINT, line BIGINT);",
    )?;
    {
        let mut appender = conn.appender("todo")?;
        for (index, (entry, path)) in files.iter().enumerate() {
            appender.append_row(duckdb::params![
                entry.key,
                entry.size as i64,
                path.to_string_lossy(),
                bad.contains(&index)
            ])?;
        }
        appender.flush()?;
    }
    let readable: i64 = conn.query_row(
        "SELECT count(*) FROM todo WHERE NOT bad AND size > 0",
        [],
        |row| row.get(0),
    )?;
    if readable == 0 {
        return Ok(());
    }
    conn.execute_batch(&format!(
        "DROP TABLE rej_errors;
         SET VARIABLE batch_files = (SELECT list(path ORDER BY path) FROM todo WHERE NOT bad AND size > 0);
         INSERT INTO raw
         SELECT user_id, started_at, seconds, network, host, port, outbound, source_ip, up, down, finished,
                node, hour, filename
         FROM read_csv(getvariable('batch_files'),
                       delim = '\t', header = false, quote = '', escape = '', compression = 'gzip',
                       auto_detect = false, columns = {RAW_COLUMNS},
                       hive_partitioning = true, hive_types = {{'dt': DATE, 'node': VARCHAR, 'hour': UTINYINT}},
                       filename = true, ignore_errors = true, store_rejects = true,
                       rejects_table = 'rej_errors', rejects_scan = 'rej_scans');
         RESET VARIABLE batch_files;"
    ))?;
    Ok(())
}

/// 逐个试着把 gzip 解到头，找出坏掉的批次。只在整批读取失败以后才走这一步。
fn find_bad_files(files: &[(Entry, PathBuf)]) -> HashSet<usize> {
    files
        .iter()
        .enumerate()
        .filter(|(_, (entry, path))| entry.size > 0 && !gzip_ok(path))
        .map(|(index, _)| index)
        .collect()
}

fn gzip_ok(path: &Path) -> bool {
    let Ok(file) = std::fs::File::open(path) else {
        return false;
    };
    let mut decoder = flate2::read::MultiGzDecoder::new(std::io::BufReader::new(file));
    let mut buf = [0u8; 64 * 1024];
    loop {
        match decoder.read(&mut buf) {
            Ok(0) => return true,
            Ok(_) => {}
            Err(_) => return false,
        }
    }
}

#[derive(Debug, Default, Clone, PartialEq, Eq)]
pub struct PruneReport {
    pub detail: Vec<String>,
    pub rollup: Vec<String>,
    pub deleted: usize,
}

/// 清掉过了保留期的对象。明细、清单和带用户 ID 的汇总按 `retention_days`，其余汇总按 `rollup_retention_days`。
pub fn prune(ctx: &Ctx<'_>, dry_run: bool) -> Result<PruneReport> {
    let cfg = ctx.cfg;
    let today = today(cfg);
    let detail_cutoff = today
        .checked_sub_days(Days::new(u64::from(cfg.retention_days)))
        .context("日期算不出来")?;
    let rollup_cutoff = today
        .checked_sub_days(Days::new(u64::from(cfg.rollup_retention_days)))
        .context("日期算不出来")?;

    let mut report = PruneReport::default();
    for dir in ["access", "manifest"] {
        for entry in ctx.archive.list(dir)? {
            if layout::dt_of(&entry.key).is_some_and(|dt| dt < detail_cutoff) {
                report.detail.push(entry.key);
            }
        }
    }
    for entry in ctx.archive.list("rollup")? {
        let Some(dt) = layout::dt_of(&entry.key) else {
            continue;
        };
        let personal = layout::rollup_name_of(&entry.key)
            .and_then(rollup::find)
            .is_some_and(|r| r.personal);
        if personal && dt < detail_cutoff {
            report.detail.push(entry.key);
        } else if dt < rollup_cutoff {
            report.rollup.push(entry.key);
        }
    }
    if !dry_run {
        let mut keys = report.detail.clone();
        keys.extend(report.rollup.iter().cloned());
        report.deleted = ctx.archive.delete_many(&keys)?;
    }
    Ok(report)
}

/// 清掉工作目录里用不上的东西：回看窗口以外的本机副本、没清干净的暂存和临时文件。
pub fn clean_work_dir(cfg: &Config) {
    let keep_from = today(cfg).checked_sub_days(Days::new(u64::from(cfg.lookback_days) + 1));
    let cache = cfg.cache_dir().join("access");
    if let (Some(keep_from), Ok(dirs)) = (keep_from, std::fs::read_dir(&cache)) {
        for dir in dirs.flatten() {
            let name = dir.file_name();
            let dt = name
                .to_str()
                .and_then(|n| n.strip_prefix("dt="))
                .and_then(|v| v.parse::<NaiveDate>().ok());
            if dt.is_none_or(|dt| dt < keep_from) {
                let _ = std::fs::remove_dir_all(dir.path());
            }
        }
    }
    let stage = cfg.stage_dir().join("v1");
    if let (Some(keep_from), Ok(dirs)) = (keep_from, std::fs::read_dir(&stage)) {
        for dir in dirs.flatten() {
            let name = dir.file_name();
            let dt = name
                .to_str()
                .and_then(|n| n.strip_prefix("dt="))
                .and_then(|v| v.parse::<NaiveDate>().ok());
            if dt.is_none_or(|dt| dt < keep_from) {
                let _ = std::fs::remove_dir_all(dir.path());
            }
        }
    }
    let _ = std::fs::remove_dir_all(cfg.tmp_dir());
}
