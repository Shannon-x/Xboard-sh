//! 增量引擎走一遍真的流程（批次清单用 JSON Lines、批次对象用本机目录）：分三轮到达的批次算完，
//! 影子结果要和面板算的一模一样；再看重算、状态坏了、下载失败这几条路。

use std::io::Read;
use std::path::{Path, PathBuf};

use access_stat_rs::acc::Tables;
use access_stat_rs::config;
use access_stat_rs::engine::{Engine, MAX_ATTEMPTS};
use serde::Deserialize;
use serde_json::Value;

const DT: &str = "2026-12-15";
/// 测试里的「现在」：面板时区 2026-12-15 22:00，样本里的批次都是当天 10 点多入库的
const NOW: i64 = 1_797_300_000 + 12 * 3600;

fn fixtures() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/fixtures/parity")
}

fn fixture_batches() -> Vec<Value> {
    std::fs::read_to_string(fixtures().join("batches.jsonl"))
        .unwrap()
        .lines()
        .filter(|l| !l.is_empty())
        .map(|l| serde_json::from_str(l).unwrap())
        .collect()
}

#[derive(Deserialize)]
struct Payload {
    records: u64,
    unreadable: u64,
    #[serde(default)]
    files: u64,
    tables: Tables,
}

fn read_gz(path: &Path) -> Payload {
    let raw = std::fs::read(path).unwrap();
    let mut json = String::new();
    flate2::read::GzDecoder::new(&raw[..])
        .read_to_string(&mut json)
        .unwrap();
    serde_json::from_str(&json).unwrap()
}

fn expected(name: &str) -> Payload {
    read_gz(&fixtures().join(format!("expected/{name}.json.gz")))
}

struct Setup {
    dir: tempfile::TempDir,
}

impl Setup {
    fn new() -> Self {
        Self {
            dir: tempfile::tempdir().unwrap(),
        }
    }

    fn catalog(&self) -> PathBuf {
        self.dir.path().join("batches.jsonl")
    }

    /// 把这些批次写成清单（模拟这一轮库里能看到的行）。
    fn publish(&self, batches: &[Value]) {
        let text: String = batches.iter().map(|b| format!("{b}\n")).collect();
        std::fs::write(self.catalog(), text).unwrap();
    }

    fn engine(&self, pair_cap: Option<u64>) -> Engine {
        let toml = format!(
            "state_dir = {:?}\nconcurrency = 8\n[catalog]\nfile = {:?}\n[objects]\npath = {:?}\n",
            self.dir.path().join("state"),
            self.catalog(),
            fixtures().join("objects"),
        );
        let cfg = config::parse(&toml, |_| None).unwrap();
        let mut engine = Engine::new(cfg).unwrap();
        engine.pair_cap = pair_cap;
        engine.now = Some(NOW);
        engine
    }

    fn shadow(&self) -> Payload {
        read_gz(&self.dir.path().join(format!("state/shadow/{DT}.json.gz")))
    }
}

/// 入库时间：`settled` = 早就入库了（低水位能推过去），否则 = 刚入库（低水位推不动，只能靠已处理集合）。
fn with_created_at(batches: Vec<Value>, settled: bool) -> Vec<Value> {
    batches
        .into_iter()
        .map(|mut b| {
            if !settled {
                b["created_at"] = NOW.into();
            }
            b
        })
        .collect()
}

fn round(b: &Value) -> u64 {
    b["round"].as_u64().unwrap()
}

fn assert_same(name: &str, got: &Payload, want: &Payload) {
    assert_eq!(got.records, want.records, "{name}: records");
    assert_eq!(got.unreadable, want.unreadable, "{name}: unreadable");
    assert!(got.tables == want.tables, "{name}: 结果和面板算的不一样");
}

/// 分三轮到达：每轮只喂新批次，第 3 轮里还有一个编号比前两轮都小的晚到批次。
#[test]
fn three_rounds_match_the_panel() {
    for (name, cap) in [("incremental", None), ("incremental-fold", Some(1200))] {
        let setup = Setup::new();
        let all = with_created_at(fixture_batches(), false);
        for r in 1..=3 {
            let visible: Vec<Value> = all.iter().filter(|b| round(b) <= r).cloned().collect();
            setup.publish(&visible);
            let mut engine = setup.engine(cap);
            let reports = engine.run(&[DT.to_string()], false, None).unwrap().unwrap();
            assert_eq!(reports.len(), 1);
            let new = all.iter().filter(|b| round(b) == r).count() as u64;
            assert_eq!(
                reports[0].new_files, new,
                "{name} 第 {r} 轮只处理新到的批次"
            );
            engine.shutdown();
        }
        let got = setup.shadow();
        assert_eq!(got.files, all.len() as u64);
        assert_same(name, &got, &expected(name));

        // 没有新批次时不重写状态，也不再算
        let mut engine = setup.engine(cap);
        assert!(engine.pending(NOW).unwrap().is_empty(), "{name}: 都算过了");
        let before = engine.store().current(DT).unwrap().unwrap();
        let again = engine.run(&[DT.to_string()], false, None).unwrap().unwrap();
        assert_eq!(again[0].new_files, 0);
        assert_eq!(
            engine.store().current(DT).unwrap().unwrap().generation,
            before.generation
        );
        assert_same(name, &setup.shadow(), &expected(name));
        engine.shutdown();
    }
}

/// 早就入库的批次：低水位推到最后，已处理集合清空；--rebuild 从头算等于整天重算。
#[test]
fn watermark_advances_and_rebuild_equals_full() {
    let setup = Setup::new();
    let all = with_created_at(fixture_batches(), true);
    setup.publish(&all);
    let mut engine = setup.engine(None);
    engine.run(&[DT.to_string()], false, None).unwrap().unwrap();
    let m = engine.store().current(DT).unwrap().unwrap();
    let max = all.iter().map(|b| b["id"].as_u64().unwrap()).max().unwrap();
    assert_eq!(m.low, max);
    assert!(m.done.is_empty());
    // 一轮喂完 = 按节点、编号的顺序整天重算
    assert_same("full", &setup.shadow(), &expected("full"));

    let reports = engine.run(&[DT.to_string()], true, None).unwrap().unwrap();
    assert_eq!(reports[0].new_files, all.len() as u64);
    assert_same("rebuild", &setup.shadow(), &expected("full"));
    engine.shutdown();
}

/// 状态文件坏了：这一天自动从头算一次，结果照样对。
#[test]
fn corrupt_state_rebuilds_the_day() {
    let setup = Setup::new();
    let all = with_created_at(fixture_batches(), false);
    setup.publish(&all);
    let mut engine = setup.engine(None);
    engine.run(&[DT.to_string()], false, None).unwrap().unwrap();
    let m = engine.store().current(DT).unwrap().unwrap();
    let global = setup
        .dir
        .path()
        .join(format!("state/{DT}/gen-{}/global.bin", m.generation));
    std::fs::write(&global, b"broken").unwrap();
    let reports = engine.run(&[DT.to_string()], false, None).unwrap().unwrap();
    assert!(reports[0].rebuilt);
    assert_same("full", &setup.shadow(), &expected("full"));
    engine.shutdown();
}

/// 下载失败的批次下一轮再试，连着 MAX_ATTEMPTS 轮都失败才计入「读不到」。
#[test]
fn failed_downloads_are_retried_then_counted() {
    let setup = Setup::new();
    let mut all = with_created_at(fixture_batches(), true);
    let victim = all
        .iter()
        .position(|b| b["bytes"].as_u64().unwrap() > 0)
        .unwrap();
    all[victim]["object_key"] = "missing.bin".into();
    setup.publish(&all);
    let mut engine = setup.engine(None);
    let victim_id = all[victim]["id"].as_u64().unwrap();
    for attempt in 1..MAX_ATTEMPTS {
        let r = &engine.run(&[DT.to_string()], false, None).unwrap().unwrap()[0];
        assert_eq!(r.retry, 1, "第 {attempt} 轮还在重试");
        let m = engine.store().current(DT).unwrap().unwrap();
        assert!(m.low < victim_id, "低水位不能越过还没读到的批次");
        assert_eq!(
            engine.pending(NOW).unwrap(),
            vec![DT.to_string()],
            "有要重试的批次，下一轮还要算"
        );
    }
    let r = &engine.run(&[DT.to_string()], false, None).unwrap().unwrap()[0];
    assert_eq!(r.retry, 0);
    let shadow = setup.shadow();
    assert_eq!(shadow.unreadable, expected("full").unreadable + 1);
    assert_eq!(shadow.files, all.len() as u64);
    engine.shutdown();
}
