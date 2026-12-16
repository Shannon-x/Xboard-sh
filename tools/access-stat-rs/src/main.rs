use std::path::PathBuf;
use std::process::ExitCode;
use std::time::{Duration, Instant};

use access_stat_rs::config;
use access_stat_rs::engine::{DayReport, Engine};
use anyhow::Result;
use clap::{Parser, Subcommand};

/// 访问分析汇总的 Rust 试验版：增量读批次，算出和面板一样的 5 张表，只写影子结果（不碰数据库）。
#[derive(Parser)]
#[command(version)]
struct Cli {
    /// 配置文件（默认读环境变量 ACCESS_STAT_RS_CONFIG，再不行是 /etc/access-stat-rs/config.toml）
    #[arg(long, global = true)]
    config: Option<PathBuf>,
    #[command(subcommand)]
    command: Command,
}

#[derive(Subcommand)]
enum Command {
    /// 算有新批次的日期（或 --date 指定的日期），写影子结果
    Run {
        /// 只算这一天（可以写多次）；不写就是回看窗口里有新批次的日期
        #[arg(long = "date")]
        dates: Vec<String>,
        /// 先删掉这几天的状态、从头算（测整天重算的速度、或者状态坏了时用）
        #[arg(long)]
        rebuild: bool,
        /// 最多跑这么多秒，到了就不再开始新的日期
        #[arg(long, default_value_t = 600)]
        budget: u64,
        /// 结果按 JSON 打印（一行一天）
        #[arg(long)]
        json: bool,
    },
    /// 看各日期的状态（不连数据库）
    Status,
}

fn main() -> ExitCode {
    match run() {
        Ok(code) => code,
        Err(e) => {
            eprintln!("出错了：{e:#}");
            ExitCode::FAILURE
        }
    }
}

fn run() -> Result<ExitCode> {
    let cli = Cli::parse();
    let path = config::locate(cli.config.as_deref());
    let cfg = config::load(&path)?;
    match cli.command {
        Command::Run {
            dates,
            rebuild,
            budget,
            json,
        } => {
            let mut engine = Engine::new(cfg)?;
            let dates = if dates.is_empty() {
                if rebuild {
                    anyhow::bail!("--rebuild 要配 --date 指定日期");
                }
                engine.pending(chrono::Utc::now().timestamp())?
            } else {
                dates
            };
            if dates.is_empty() {
                if !json {
                    println!("没有要算的日期");
                }
                engine.shutdown();
                return Ok(ExitCode::SUCCESS);
            }
            let deadline = Instant::now() + Duration::from_secs(budget);
            let reports = engine.run(&dates, rebuild, Some(deadline))?;
            engine.shutdown();
            let Some(reports) = reports else {
                println!("另一轮还在跑（状态目录被锁着），这一轮跳过");
                return Ok(ExitCode::SUCCESS);
            };
            for r in &reports {
                if json {
                    println!("{}", serde_json::to_string(r)?);
                } else {
                    println!("{}", describe(r));
                }
            }
            Ok(ExitCode::SUCCESS)
        }
        Command::Status => {
            let store = access_stat_rs::state::Store::new(cfg.state_dir.clone());
            let dates = store.dates();
            if dates.is_empty() {
                println!("{} 里还没有状态", cfg.state_dir.display());
            }
            for dt in dates {
                match store.current(&dt)? {
                    Some(m) => println!(
                        "{dt}：第 {} 代，{} 个批次（最大编号 {}，低水位 {}，待重试 {}），{} 行，读不到 {} 段，算了 {} 轮，共下载 {:.1} MB，状态 {:.1} MB",
                        m.generation,
                        m.files,
                        m.max_file_id,
                        m.low,
                        m.retry.len(),
                        m.records,
                        m.unreadable,
                        m.rounds,
                        m.downloaded_bytes as f64 / 1048576.0,
                        (m.global.bytes + m.nodes.values().map(|n| n.bytes).sum::<u64>()) as f64
                            / 1048576.0,
                    ),
                    None => println!("{dt}：状态不完整（下一轮会整天重算）"),
                }
            }
            Ok(ExitCode::SUCCESS)
        }
    }
}

fn describe(r: &DayReport) -> String {
    format!(
        "{}{}：新批次 {} 个（共 {} 个），{} 行，读不到 {} 段，待重试 {} 个，下载 {:.1} MB，状态写入 {:.1} MB，\
         用时 {:.1} 秒（等下载 {:.1}、汇总 {:.1}、读写状态 {:.1}、出结果 {:.1}），内存峰值 {} MB（影子：{}）",
        r.dt,
        if r.rebuilt {
            "（状态坏了，整天重算）"
        } else {
            ""
        },
        r.new_files,
        r.files,
        r.records,
        r.unreadable,
        r.retry,
        r.downloaded_bytes as f64 / 1048576.0,
        r.state_bytes as f64 / 1048576.0,
        r.took_ms as f64 / 1000.0,
        r.wait_ms as f64 / 1000.0,
        r.feed_ms as f64 / 1000.0,
        r.state_ms as f64 / 1000.0,
        r.rows_ms as f64 / 1000.0,
        r.peak_mb,
        r.shadow,
    )
}
