//! 命令行。

use std::fs::File;
use std::io::Write;
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::sync::Arc;

use anyhow::{Context, Result, bail};
use bytes::Bytes;
use chrono::{Days, NaiveDate};
use clap::{Args, Parser, Subcommand};
use serde_json::json;

use crate::archive;
use crate::audit;
use crate::compact::{self, Ctx, DayReport};
use crate::config::{self, Config};
use crate::db;
use crate::layout;
use crate::output::{self, Cell, Format, Table, human_bytes, thousands};
use crate::report::{Lake, ReportKind, ReportOptions, UserView};
use crate::rollup;
use crate::services::Services;
use crate::store::Store;

#[derive(Parser)]
#[command(
    name = "access-lake",
    version,
    about = "把面板收到的访问记录批次每天合成 Parquet 存进 S3，用 DuckDB 按需分析",
    disable_help_subcommand = true
)]
struct Cli {
    /// 配置文件，默认 /etc/access-lake/config.toml（也可以用环境变量 ACCESS_LAKE_CONFIG）
    #[arg(long, global = true, value_name = "文件")]
    config: Option<PathBuf>,
    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// 夜间任务：合并回看窗口里的每一天，补算汇总，清理过期数据
    Nightly,
    /// 合并指定的日期；不指定时是回看窗口里的每一天
    Compact {
        #[command(flatten)]
        range: Range,
        /// 连今天也合并（今天之后再到的批次会另成一份）
        #[arg(long)]
        include_today: bool,
    },
    /// 重算指定日期的汇总（改了 services.csv 以后用）
    Rollup {
        #[command(flatten)]
        range: Range,
    },
    /// 清理过了保留期的数据
    Prune {
        /// 只列出会删什么，不真的删
        #[arg(long)]
        dry_run: bool,
    },
    /// 看归档里每天合并的情况
    Status {
        /// 看最近多少天
        #[arg(long, default_value_t = 14)]
        days: u32,
        #[arg(long, value_enum, default_value = "table")]
        format: Format,
    },
    /// 报表：days、sites、services、outbounds、nodes、hours、users、sources、ports
    Report {
        #[arg(value_enum)]
        kind: ReportKind,
        #[command(flatten)]
        range: Range,
        /// 按什么排序，各报表能用的值不同，写错时会提示
        #[arg(long)]
        by: Option<String>,
        /// 只看一个节点，写成 类型-编号，比如 vless-12
        #[arg(long)]
        node: Option<String>,
        #[arg(long, default_value_t = 50)]
        limit: u32,
        #[arg(long, value_enum, default_value = "table")]
        format: Format,
    },
    /// 查一个用户的访问记录（会留审计记录）
    User {
        user_id: u64,
        #[arg(long, value_enum, default_value = "detail")]
        view: UserView,
        #[command(flatten)]
        range: Range,
        /// 只看目标含这段文字的记录，* 是通配符
        #[arg(long)]
        host: Option<String>,
        #[arg(long, default_value_t = 1000)]
        limit: u32,
        #[arg(long, value_enum, default_value = "table")]
        format: Format,
        /// 结果写到文件而不是屏幕
        #[arg(long, value_name = "文件")]
        out: Option<PathBuf>,
        /// 为什么查，记进审计记录
        #[arg(long)]
        note: Option<String>,
    },
    /// 对归档跑一条 SQL（会留审计记录）
    Sql {
        sql: String,
        #[arg(long, value_enum, default_value = "table")]
        format: Format,
        #[arg(long, value_name = "文件")]
        out: Option<PathBuf>,
        #[arg(long)]
        note: Option<String>,
    },
    /// 检查配置、两边存储的读写和 DuckDB
    Check,
}

#[derive(Args, Clone, Default)]
struct Range {
    /// 只看这一天
    #[arg(long, value_name = "YYYY-MM-DD", conflicts_with_all = ["from", "to", "days"])]
    date: Option<NaiveDate>,
    /// 从这一天起
    #[arg(long, value_name = "YYYY-MM-DD")]
    from: Option<NaiveDate>,
    /// 到这一天止
    #[arg(long, value_name = "YYYY-MM-DD")]
    to: Option<NaiveDate>,
    /// 最近多少天（不含今天）
    #[arg(long, conflicts_with_all = ["from", "to"])]
    days: Option<u32>,
}

impl Range {
    fn is_set(&self) -> bool {
        self.date.is_some() || self.from.is_some() || self.to.is_some() || self.days.is_some()
    }

    /// 没指定时是最近 `default_days` 天，不含今天。
    fn resolve(&self, cfg: &Config, default_days: u32) -> Result<(NaiveDate, NaiveDate)> {
        let yesterday = compact::today(cfg).pred_opt().context("日期算不出来")?;
        let back = |end: NaiveDate, days: u32| {
            end.checked_sub_days(Days::new(u64::from(days.max(1)) - 1))
                .context("日期算不出来")
        };
        let (from, to) = match (self.date, self.from, self.to, self.days) {
            (Some(date), ..) => (date, date),
            (None, Some(from), to, _) => (from, to.unwrap_or(yesterday.max(from))),
            (None, None, Some(to), _) => (back(to, default_days)?, to),
            (None, None, None, Some(days)) => (back(yesterday, days)?, yesterday),
            (None, None, None, None) => (back(yesterday, default_days)?, yesterday),
        };
        if from > to {
            bail!("--from 不能比 --to 晚");
        }
        Ok((from, to))
    }
}

pub fn main() -> ExitCode {
    let cli = Cli::parse();
    match run(cli) {
        Ok(code) => code,
        Err(error) => {
            eprintln!("出错了：{error:#}");
            ExitCode::FAILURE
        }
    }
}

struct App {
    cfg: Config,
    rt: Arc<tokio::runtime::Runtime>,
}

impl App {
    fn source(&self) -> Result<Store> {
        Store::open(&self.cfg.source, self.rt.clone(), false).context("打不开 [source]")
    }

    fn archive(&self, create: bool) -> Result<Store> {
        Store::open(&self.cfg.archive, self.rt.clone(), create).context("打不开 [archive]")
    }

    fn services(&self) -> Result<Services> {
        Services::load(self.cfg.services_file.as_deref())
    }

    /// 同一时间只让一个会改归档的命令跑。
    fn lock(&self) -> Result<File> {
        std::fs::create_dir_all(&self.cfg.work_dir)
            .with_context(|| format!("建不了工作目录 {}", self.cfg.work_dir.display()))?;
        let path = self.cfg.work_dir.join("lock");
        let file =
            File::create(&path).with_context(|| format!("建不了锁文件 {}", path.display()))?;
        if file.try_lock().is_err() {
            bail!("另一个 access-lake 正在跑（锁文件 {}）", path.display());
        }
        Ok(file)
    }
}

fn run(cli: Cli) -> Result<ExitCode> {
    let path = config::locate(cli.config.as_deref());
    let cfg = config::load(&path)?;
    let rt = Arc::new(
        tokio::runtime::Builder::new_multi_thread()
            .worker_threads(2)
            .enable_all()
            .build()
            .context("起不了异步运行时")?,
    );
    let app = App { cfg, rt };

    match cli.command {
        Command::Nightly => nightly(&app),
        Command::Compact {
            range,
            include_today,
        } => compact_cmd(&app, &range, include_today),
        Command::Rollup { range } => rollup_cmd(&app, &range),
        Command::Prune { dry_run } => prune_cmd(&app, dry_run),
        Command::Status { days, format } => status_cmd(&app, days, format),
        Command::Report {
            kind,
            range,
            by,
            node,
            limit,
            format,
        } => {
            let (from, to) = range.resolve(&app.cfg, 7)?;
            let archive = app.archive(false)?;
            let lake = Lake::open(&app.cfg, &archive)?;
            let opts = ReportOptions {
                from,
                to,
                by,
                node,
                limit,
            };
            let mut out = std::io::stdout().lock();
            if format == Format::Table {
                writeln!(out, "{from} 到 {to}")?;
            }
            let rows = lake.report(kind, &opts, format, &mut out)?;
            if kind.personal() {
                audit::record(
                    &app.cfg.audit_log,
                    "report users",
                    json!({"from": from.to_string(), "to": to.to_string(), "by": opts.by, "limit": limit}),
                    rows,
                )?;
            }
            Ok(ExitCode::SUCCESS)
        }
        Command::User {
            user_id,
            view,
            range,
            host,
            limit,
            format,
            out,
            note,
        } => {
            let (from, to) = range.resolve(&app.cfg, 7)?;
            let archive = app.archive(false)?;
            let lake = Lake::open(&app.cfg, &archive)?;
            let mut sink = open_out(out.as_deref())?;
            if format == Format::Table && out.is_none() {
                writeln!(sink, "用户 {user_id}，{from} 到 {to}（按上报日）")?;
            }
            let rows = lake.user(
                user_id,
                view,
                from,
                to,
                host.as_deref(),
                limit,
                format,
                &mut sink,
            )?;
            sink.flush()?;
            audit::record(
                &app.cfg.audit_log,
                "user",
                json!({
                    "user_id": user_id,
                    "view": format!("{view:?}").to_lowercase(),
                    "from": from.to_string(),
                    "to": to.to_string(),
                    "host": host,
                    "limit": limit,
                    "out": out.as_ref().map(|p| p.display().to_string()),
                    "note": note,
                }),
                rows,
            )?;
            if rows >= u64::from(limit) {
                eprintln!("只取了前 {limit} 行，要更多用 --limit。");
            }
            if let Some(path) = out {
                eprintln!("{rows} 行，已写到 {}", path.display());
            }
            Ok(ExitCode::SUCCESS)
        }
        Command::Sql {
            sql,
            format,
            out,
            note,
        } => {
            let archive = app.archive(false)?;
            let lake = Lake::open(&app.cfg, &archive)?;
            let mut sink = open_out(out.as_deref())?;
            let result = lake.sql(&sql, format, &mut sink);
            sink.flush()?;
            audit::record(
                &app.cfg.audit_log,
                "sql",
                json!({"sql": sql, "note": note, "ok": result.is_ok()}),
                *result.as_ref().unwrap_or(&0),
            )?;
            let rows = result?;
            if let Some(path) = out {
                eprintln!("{rows} 行，已写到 {}", path.display());
            }
            Ok(ExitCode::SUCCESS)
        }
        Command::Check => check_cmd(&app),
    }
}

fn open_out(path: Option<&Path>) -> Result<Box<dyn Write>> {
    match path {
        None => Ok(Box::new(std::io::stdout().lock())),
        Some(path) => {
            let mut options = std::fs::OpenOptions::new();
            options.create(true).write(true).truncate(true);
            #[cfg(unix)]
            {
                use std::os::unix::fs::OpenOptionsExt;
                options.mode(0o600);
            }
            let file = options
                .open(path)
                .with_context(|| format!("写不了 {}", path.display()))?;
            Ok(Box::new(std::io::BufWriter::new(file)))
        }
    }
}

fn describe(report: &DayReport) -> String {
    let dt = report.dt;
    let Some(part) = report.part else {
        return match report.rollups_rebuilt {
            true => format!("{dt}  没有新批次，汇总已补算"),
            false => format!("{dt}  没有新批次"),
        };
    };
    let mut line = format!(
        "{dt}  新批次 {} 个，明细 {} 行，Parquet {}（part-{part:04}），用时 {} 秒",
        thousands(report.new_files.into()),
        thousands(report.rows.into()),
        human_bytes(report.parquet_bytes as f64),
        report.seconds,
    );
    if report.rejected > 0 {
        line.push_str(&format!(
            "；有 {} 行读不出来，已跳过",
            thousands(report.rejected.into())
        ));
    }
    if report.bad_files > 0 {
        line.push_str(&format!(
            "；有 {} 个批次整个读不了，已跳过，名字记在清单里",
            report.bad_files
        ));
    }
    line
}

/// 逐天合并。某一天失败不影响其它天，最后汇报失败了哪几天。
fn compact_days(app: &App, days: &[NaiveDate], force_rollup: bool) -> Result<Vec<String>> {
    let source = app.source()?;
    let archive = app.archive(true)?;
    let services = app.services()?;
    let ctx = Ctx {
        cfg: &app.cfg,
        source: &source,
        archive: &archive,
        services: &services,
    };
    let mut failed = Vec::new();
    for &dt in days {
        match compact::compact_day(&ctx, dt, force_rollup) {
            Ok(report) => println!("{}", describe(&report)),
            Err(error) => {
                eprintln!("{dt}  失败：{error:#}");
                failed.push(dt.to_string());
            }
        }
    }
    Ok(failed)
}

fn nightly(app: &App) -> Result<ExitCode> {
    let _lock = app.lock()?;
    let failed = compact_days(app, &compact::default_days(&app.cfg), false)?;

    let source = app.source()?;
    let archive = app.archive(true)?;
    let services = app.services()?;
    let ctx = Ctx {
        cfg: &app.cfg,
        source: &source,
        archive: &archive,
        services: &services,
    };
    let pruned = compact::prune(&ctx, false)?;
    if pruned.deleted > 0 {
        println!("清理了 {} 个过期对象", pruned.deleted);
    }
    compact::clean_work_dir(&app.cfg);

    if failed.is_empty() {
        Ok(ExitCode::SUCCESS)
    } else {
        bail!("这几天没合并成功，下次运行会重试：{}", failed.join("、"));
    }
}

fn compact_cmd(app: &App, range: &Range, include_today: bool) -> Result<ExitCode> {
    let _lock = app.lock()?;
    let today = compact::today(&app.cfg);
    let mut days = if range.is_set() {
        let (from, to) = range.resolve(&app.cfg, app.cfg.lookback_days)?;
        from.iter_days()
            .take_while(|d| *d <= to)
            .collect::<Vec<_>>()
    } else {
        compact::default_days(&app.cfg)
    };
    if include_today && !days.contains(&today) && !range.is_set() {
        days.push(today);
    }
    let before = days.len();
    days.retain(|d| *d < today || (include_today && *d == today));
    if days.len() < before {
        eprintln!("今天和以后的日期不合并（今天还没过完）；确实要合并今天就加 --include-today。");
    }
    let failed = compact_days(app, &days, false)?;
    compact::clean_work_dir(&app.cfg);
    if failed.is_empty() {
        Ok(ExitCode::SUCCESS)
    } else {
        bail!("没合并成功的日期：{}", failed.join("、"))
    }
}

fn rollup_cmd(app: &App, range: &Range) -> Result<ExitCode> {
    if !range.is_set() {
        bail!("要用 --date 或 --from/--to 指明重算哪几天");
    }
    let _lock = app.lock()?;
    let (from, to) = range.resolve(&app.cfg, 1)?;
    let source = app.source()?;
    let archive = app.archive(true)?;
    let services = app.services()?;
    let ctx = Ctx {
        cfg: &app.cfg,
        source: &source,
        archive: &archive,
        services: &services,
    };
    let mut failed = Vec::new();
    for dt in from.iter_days().take_while(|d| *d <= to) {
        match compact::rollup_day(&ctx, dt) {
            Ok(true) => println!("{dt}  汇总已重算"),
            Ok(false) => println!("{dt}  归档里没有这一天的明细，跳过"),
            Err(error) => {
                eprintln!("{dt}  失败：{error:#}");
                failed.push(dt.to_string());
            }
        }
    }
    compact::clean_work_dir(&app.cfg);
    if failed.is_empty() {
        Ok(ExitCode::SUCCESS)
    } else {
        bail!("没算成功的日期：{}", failed.join("、"))
    }
}

fn prune_cmd(app: &App, dry_run: bool) -> Result<ExitCode> {
    let _lock = app.lock()?;
    let source = app.source()?;
    let archive = app.archive(true)?;
    let services = app.services()?;
    let ctx = Ctx {
        cfg: &app.cfg,
        source: &source,
        archive: &archive,
        services: &services,
    };
    let report = compact::prune(&ctx, dry_run)?;
    let total = report.detail.len() + report.rollup.len();
    if dry_run {
        for key in report.detail.iter().chain(&report.rollup) {
            println!("{key}");
        }
        println!("过期的对象有 {total} 个（没有删）");
    } else {
        println!("清理了 {} 个过期对象", report.deleted);
    }
    warn_min_storage(&app.cfg);
    Ok(ExitCode::SUCCESS)
}

fn warn_min_storage(cfg: &Config) {
    let min = cfg.min_storage_days();
    if min > cfg.retention_days {
        eprintln!(
            "提醒：这家存储对不满 {min} 天就删的对象照样收满 {min} 天的钱，retention_days = {} 省不下存储费。",
            cfg.retention_days
        );
    }
}

fn status_cmd(app: &App, days: u32, format: Format) -> Result<ExitCode> {
    let archive = app.archive(false)?;
    let committed = archive::committed_days(&archive)?;
    let since = compact::today(&app.cfg)
        .checked_sub_days(Days::new(u64::from(days)))
        .context("日期算不出来")?;
    let mut table = Table::new(&[
        "dt",
        "parts",
        "files",
        "rows",
        "conns",
        "raw_bytes",
        "parquet_bytes",
        "rejected",
        "bad_files",
        "rollup",
    ]);
    for (&dt, &parts) in committed.range(since..) {
        let manifests = archive::load_manifests(&archive, dt)?;
        let sum = |f: fn(&archive::Manifest) -> u64| {
            Cell::Int(manifests.iter().map(f).sum::<u64>().into())
        };
        let rollup_ok = archive::load_rollup_state(&archive, dt)?
            .is_some_and(|state| state.version == rollup::VERSION && state.parts == parts);
        table.rows.push(vec![
            Cell::Text(dt.to_string()),
            Cell::Int(parts.into()),
            sum(|m| m.source_files),
            sum(|m| m.rows),
            sum(|m| m.conns),
            sum(|m| m.source_bytes),
            sum(|m| m.parquet_bytes),
            sum(|m| m.rejected),
            sum(|m| m.bad_files.len() as u64),
            Cell::Text(if rollup_ok { "已算" } else { "待补算" }.to_string()),
        ]);
    }
    let mut out = std::io::stdout().lock();
    if format == Format::Table {
        writeln!(out, "归档：{}", archive.describe())?;
    }
    output::print(&table, format, &mut out)?;
    Ok(ExitCode::SUCCESS)
}

fn check_cmd(app: &App) -> Result<ExitCode> {
    let cfg = &app.cfg;
    println!("时区      {}（要和面板的时区一致）", cfg.timezone.name());
    println!("工作目录  {}", cfg.work_dir.display());
    println!(
        "回看 {} 天，明细留 {} 天，汇总留 {} 天",
        cfg.lookback_days, cfg.retention_days, cfg.rollup_retention_days
    );
    let mut ok = true;
    let mut step = |name: &str, result: Result<String>| match result {
        Ok(detail) => println!("[好]   {name}：{detail}"),
        Err(error) => {
            ok = false;
            println!("[不行] {name}：{error:#}");
        }
    };

    step(
        "来源",
        app.source().and_then(|source| {
            let yesterday = compact::today(cfg).pred_opt().context("日期算不出来")?;
            let batches = source
                .list(&layout::source_day_dir(yesterday))?
                .into_iter()
                .filter(|e| layout::is_batch_key(&e.key, yesterday))
                .count();
            Ok(format!(
                "{}，昨天（{yesterday}）有 {batches} 个批次",
                source.describe()
            ))
        }),
    );
    step(
        "归档",
        app.archive(true).and_then(|archive| {
            let key = format!("_check/{}.txt", std::process::id());
            archive.put(&key, Bytes::from_static(b"access-lake check\n"))?;
            let back = archive.get(&key)?;
            archive.delete_many(std::slice::from_ref(&key))?;
            if back.as_deref() != Some(b"access-lake check\n".as_slice()) {
                bail!("写进去的东西读回来不一样");
            }
            Ok(format!("{}，能写、能读、能删", archive.describe()))
        }),
    );
    step(
        "DuckDB",
        db::open(cfg, None).and_then(|conn| {
            let version: String = conn.query_row("SELECT version()", [], |row| row.get(0))?;
            db::attach_archive(&conn, cfg)?;
            let s3 = matches!(cfg.archive, config::StoreConfig::S3(_));
            Ok(format!(
                "{version}{}",
                if s3 { "，httpfs 扩展可用" } else { "" }
            ))
        }),
    );
    step(
        "对照表",
        app.services()
            .map(|services| format!("{} 条", services.len())),
    );
    warn_min_storage(cfg);
    Ok(if ok {
        ExitCode::SUCCESS
    } else {
        ExitCode::FAILURE
    })
}
