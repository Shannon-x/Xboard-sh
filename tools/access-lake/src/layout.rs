//! 两边存储里对象怎么命名。
//!
//! 来源（面板写的，这里只读）：
//! `v1/dt=YYYY-MM-DD/node=<type>-<id>/hour=HH/<ledger>-<seq>.tsv.gz`
//!
//! 归档（这个工具写的）：
//! - `access/dt=YYYY-MM-DD/part-NNNN.parquet` 明细
//! - `manifest/dt=YYYY-MM-DD/part-NNNN.keys.parquet` 这一份合进了哪些批次
//! - `manifest/dt=YYYY-MM-DD/part-NNNN.json` 提交标记，最后写
//! - `rollup/<name>/dt=YYYY-MM-DD/data.parquet` 汇总
//! - `rollup/_state/dt=YYYY-MM-DD/state.json` 这一天的汇总是按几份明细、哪一版规则算的

use chrono::NaiveDate;

pub const BATCH_SUFFIX: &str = ".tsv.gz";

pub fn source_day_dir(dt: NaiveDate) -> String {
    format!("v1/dt={dt}")
}

pub fn data_key(dt: NaiveDate, part: u32) -> String {
    format!("access/dt={dt}/part-{part:04}.parquet")
}

pub fn keys_key(dt: NaiveDate, part: u32) -> String {
    format!("manifest/dt={dt}/part-{part:04}.keys.parquet")
}

pub fn manifest_key(dt: NaiveDate, part: u32) -> String {
    format!("manifest/dt={dt}/part-{part:04}.json")
}

pub fn manifest_day_dir(dt: NaiveDate) -> String {
    format!("manifest/dt={dt}")
}

pub fn rollup_key(name: &str, dt: NaiveDate) -> String {
    format!("rollup/{name}/dt={dt}/data.parquet")
}

pub fn rollup_state_key(dt: NaiveDate) -> String {
    format!("rollup/_state/dt={dt}/state.json")
}

pub const ROLLUP_FILE: &str = "data.parquet";

/// `rollup/<name>/dt=…/data.parquet` 里的 name。
pub fn rollup_name_of(key: &str) -> Option<&str> {
    let mut parts = key.split('/');
    match (
        parts.next(),
        parts.next(),
        parts.next(),
        parts.next(),
        parts.next(),
    ) {
        (Some("rollup"), Some(name), Some(day), Some(ROLLUP_FILE), None)
            if !name.starts_with('_') && day.starts_with("dt=") =>
        {
            Some(name)
        }
        _ => None,
    }
}

/// 路径里的 `dt=YYYY-MM-DD`。
pub fn dt_of(key: &str) -> Option<NaiveDate> {
    key.split('/')
        .find_map(|part| part.strip_prefix("dt="))
        .and_then(|v| v.parse().ok())
}

/// `.../part-NNNN.<后缀>` 里的 NNNN。
pub fn part_of(key: &str, suffix: &str) -> Option<u32> {
    key.rsplit('/')
        .next()?
        .strip_prefix("part-")?
        .strip_suffix(suffix)?
        .parse()
        .ok()
}

/// 是不是面板写的批次：`v1/dt=…/node=<type>-<id>/hour=HH/<名字>.tsv.gz`。
/// 其它东西（临时文件、别的目录）一律不碰。
pub fn is_batch_key(key: &str, dt: NaiveDate) -> bool {
    let mut parts = key.split('/');
    let (Some("v1"), Some(day), Some(node), Some(hour), Some(name), None) = (
        parts.next(),
        parts.next(),
        parts.next(),
        parts.next(),
        parts.next(),
        parts.next(),
    ) else {
        return false;
    };
    let node_ok = node
        .strip_prefix("node=")
        .and_then(|n| n.rsplit_once('-'))
        .is_some_and(|(kind, id)| {
            !kind.is_empty() && !id.is_empty() && id.bytes().all(|b| b.is_ascii_digit())
        });
    let hour_ok = hour
        .strip_prefix("hour=")
        .is_some_and(|h| h.len() == 2 && h.parse::<u8>().is_ok_and(|h| h < 24));
    day == format!("dt={dt}")
        && node_ok
        && hour_ok
        && name.len() > BATCH_SUFFIX.len()
        && name.ends_with(BATCH_SUFFIX)
        && !name.starts_with('.')
}

#[cfg(test)]
mod tests {
    use super::*;

    fn day() -> NaiveDate {
        NaiveDate::from_ymd_opt(2026, 12, 8).unwrap()
    }

    #[test]
    fn keys_round_trip() {
        assert_eq!(data_key(day(), 3), "access/dt=2026-12-08/part-0003.parquet");
        assert_eq!(dt_of(&data_key(day(), 3)), Some(day()));
        assert_eq!(part_of(&manifest_key(day(), 12), ".json"), Some(12));
        assert_eq!(part_of(&keys_key(day(), 12), ".json"), None);
        assert_eq!(part_of(&keys_key(day(), 12), ".keys.parquet"), Some(12));
        assert_eq!(dt_of("rollup/site_day/dt=bad/data.parquet"), None);
        assert_eq!(
            rollup_name_of(&rollup_key("site_day", day())),
            Some("site_day")
        );
        assert_eq!(rollup_name_of(&rollup_state_key(day())), None);
        assert_eq!(
            rollup_name_of("rollup/site_day/dt=2026-12-08/other.parquet"),
            None
        );
    }

    #[test]
    fn only_panel_batches_count() {
        let ok = "v1/dt=2026-12-08/node=vless-12/hour=03/a1b2-00000007.tsv.gz";
        assert!(is_batch_key(ok, day()));
        assert!(is_batch_key(
            "v1/dt=2026-12-08/node=shadow-socks-7/hour=23/x.tsv.gz",
            day()
        ));
        for bad in [
            "v1/dt=2026-12-07/node=vless-12/hour=03/a.tsv.gz",
            "v1/dt=2026-12-08/node=vless-12/hour=24/a.tsv.gz",
            "v1/dt=2026-12-08/node=vless-12/hour=3/a.tsv.gz",
            "v1/dt=2026-12-08/node=vless/hour=03/a.tsv.gz",
            "v1/dt=2026-12-08/node=vless-12/hour=03/a.tsv.gz.part",
            "v1/dt=2026-12-08/node=vless-12/hour=03/.tsv.gz",
            "v1/dt=2026-12-08/node=vless-12/hour=03/deep/a.tsv.gz",
            "exports/1-abc.csv",
        ] {
            assert!(!is_batch_key(bad, day()), "{bad}");
        }
    }
}
