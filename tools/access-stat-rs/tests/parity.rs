//! 和面板的汇总器逐行对比：样本和期望结果由面板的测试（tests/Feature/AccessStatRustParityTest.php）生成，
//! 那边核对面板现在还能算出这份结果，这里核对 Rust 版也算出一模一样的行（连先后都一样）。

use std::io::Read;
use std::path::{Path, PathBuf};

use access_stat_rs::acc::{Accumulator, Global, NodeState, Tables};
use access_stat_rs::classify::Classifier;
use rustc_hash::FxHashMap;
use serde::Deserialize;

#[derive(Debug, Clone, Deserialize)]
struct Batch {
    id: u64,
    node_type: String,
    node_id: u64,
    hour: i64,
    round: u32,
    object_key: String,
    bytes: u64,
    offsets: Vec<u64>,
}

#[derive(Debug, Deserialize)]
struct Expected {
    records: u64,
    unreadable: u64,
    tables: Tables,
}

fn dir() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/fixtures/parity")
}

fn batches() -> Vec<Batch> {
    let text = std::fs::read_to_string(dir().join("batches.jsonl")).unwrap();
    text.lines()
        .filter(|l| !l.is_empty())
        .map(|l| serde_json::from_str(l).unwrap())
        .collect()
}

fn expected(name: &str) -> Expected {
    let raw = std::fs::read(dir().join(format!("expected/{name}.json.gz"))).unwrap();
    let mut json = String::new();
    flate2::read::GzDecoder::new(&raw[..])
        .read_to_string(&mut json)
        .unwrap();
    serde_json::from_str(&json).unwrap()
}

/// 按面板的做法喂：整天重算一次喂完；增量分三轮，轮与轮之间状态存盘再读回来（走一遍真的编码）。
fn feed(batches: &[Batch], incremental: bool, pair_cap: Option<u64>) -> (u64, u64, Tables) {
    let classifier = Classifier::builtin();
    let rounds: Vec<Option<u32>> = if incremental {
        (1..=3).map(Some).collect()
    } else {
        vec![None]
    };
    let mut global: Option<Vec<u8>> = None;
    let mut nodes: FxHashMap<String, Vec<u8>> = FxHashMap::default();
    let mut unreadable = 0;
    let mut out = (0, 0, Tables::default());
    for round in rounds {
        let mut todo: Vec<&Batch> = batches
            .iter()
            .filter(|b| round.is_none_or(|r| b.round == r))
            .collect();
        todo.sort_by(|a, b| (&a.node_type, a.node_id, a.id).cmp(&(&b.node_type, b.node_id, b.id)));
        let mut acc = match &global {
            None => Accumulator::new(&classifier, pair_cap),
            Some(bytes) => {
                let g: Global = postcard::from_bytes(bytes).unwrap();
                Accumulator::from_state(&classifier, g).unwrap()
            }
        };
        let mut current: Option<String> = None;
        for b in todo {
            if b.bytes == 0 {
                continue;
            }
            let node = format!("{}-{}", b.node_type, b.node_id);
            if incremental && current.as_deref() != Some(&node) {
                if let Some(cur) = current.take() {
                    let state = acc.close_node().unwrap();
                    nodes.insert(cur, postcard::to_stdvec(&state).unwrap());
                }
                let state: Option<NodeState> =
                    nodes.get(&node).map(|s| postcard::from_bytes(s).unwrap());
                acc.open_node(&node, state).unwrap();
                current = Some(node.clone());
            }
            let body = std::fs::read(dir().join("objects").join(&b.object_key)).unwrap();
            for (g, &start) in b.offsets.iter().enumerate() {
                let end = b.offsets.get(g + 1).copied().unwrap_or(b.bytes);
                if end <= start {
                    continue;
                }
                let mut text = Vec::new();
                let slice = &body[start as usize..end as usize];
                match flate2::read::GzDecoder::new(slice).read_to_end(&mut text) {
                    Ok(_) => acc.feed(&text, &node, b.hour).unwrap(),
                    Err(_) => unreadable += 1,
                }
            }
        }
        if incremental {
            if let Some(cur) = current.take() {
                let state = acc.close_node().unwrap();
                nodes.insert(cur, postcard::to_stdvec(&state).unwrap());
            }
            global = Some(postcard::to_stdvec(acc.export_state().unwrap()).unwrap());
        }
        let records = acc.records();
        out = (records, unreadable, acc.rows());
    }
    out
}

fn assert_tables(name: &str, got: &Tables, want: &Tables) {
    macro_rules! table {
        ($t:ident) => {
            assert_eq!(
                got.$t.len(),
                want.$t.len(),
                "{name}: {} 的行数不一样",
                stringify!($t)
            );
            for (i, (g, w)) in got.$t.iter().zip(&want.$t).enumerate() {
                assert_eq!(g, w, "{name}: {} 第 {i} 行不一样", stringify!($t));
            }
        };
    }
    table!(day);
    table!(hour);
    table!(user);
    table!(rank);
    table!(site_user);
}

#[test]
fn matches_panel_accumulator() {
    let batches = batches();
    for (name, incremental, cap) in [
        ("full", false, None),
        ("full-fold", false, Some(1200)),
        ("incremental", true, None),
        ("incremental-fold", true, Some(1200)),
    ] {
        let want = expected(name);
        let (records, unreadable, got) = feed(&batches, incremental, cap);
        assert_eq!(records, want.records, "{name}: records");
        assert_eq!(unreadable, want.unreadable, "{name}: unreadable");
        assert_tables(name, &got, &want.tables);
    }
}
