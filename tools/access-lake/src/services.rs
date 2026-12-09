//! 站点到服务的对照表（`services.csv`）：`pattern,service,category`。
//!
//! pattern 是站点（按 `site_of` 归并后的域名），或 IPv4 网段（展开成它覆盖的各个 /24）。

use std::collections::BTreeMap;
use std::net::Ipv4Addr;
use std::path::Path;

use anyhow::{Context, Result, bail};
use duckdb::Connection;

/// 随工具带的起步清单，配置里没指 `services_file` 时用它。
const BUILTIN: &str = include_str!("../services.csv");

/// 一条 IPv4 网段最多展开成这么多个 /24（/12）。
const MAX_SLASH24: u32 = 4096;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Services {
    /// site -> (service, category)
    rows: BTreeMap<String, (String, String)>,
}

impl Services {
    pub fn load(path: Option<&Path>) -> Result<Self> {
        match path {
            Some(path) => {
                let text = std::fs::read_to_string(path)
                    .with_context(|| format!("读不到对照表 {}", path.display()))?;
                Self::parse(&text).with_context(|| format!("对照表 {} 有问题", path.display()))
            }
            None => Self::parse(BUILTIN).context("自带的对照表有问题"),
        }
    }

    pub fn parse(text: &str) -> Result<Self> {
        let mut rows = BTreeMap::new();
        for (index, line) in text.lines().enumerate() {
            let line = line.trim();
            if line.is_empty() || line.starts_with('#') {
                continue;
            }
            let fields: Vec<&str> = line.split(',').map(str::trim).collect();
            if index == 0 && fields.first() == Some(&"pattern") {
                continue;
            }
            let (pattern, service, category) = match fields.as_slice() {
                [pattern, service] => (*pattern, *service, ""),
                [pattern, service, category] => (*pattern, *service, *category),
                _ => bail!("第 {} 行要写成 pattern,service,category", index + 1),
            };
            if pattern.is_empty() || service.is_empty() {
                bail!("第 {} 行的 pattern 和 service 不能空", index + 1);
            }
            let sites = expand(pattern).with_context(|| format!("第 {} 行", index + 1))?;
            for site in sites {
                rows.insert(site, (service.to_string(), category.to_string()));
            }
        }
        Ok(Self { rows })
    }

    pub fn len(&self) -> usize {
        self.rows.len()
    }

    pub fn is_empty(&self) -> bool {
        self.rows.is_empty()
    }

    /// 在连接里建临时表 `services(site, service, category)`。
    pub fn register(&self, conn: &Connection) -> Result<()> {
        conn.execute_batch(
            "CREATE OR REPLACE TEMP TABLE services(site VARCHAR, service VARCHAR, category VARCHAR);",
        )?;
        let mut appender = conn.appender("services")?;
        for (site, (service, category)) in &self.rows {
            appender.append_row([site.as_str(), service.as_str(), category.as_str()])?;
        }
        appender.flush()?;
        Ok(())
    }
}

fn expand(pattern: &str) -> Result<Vec<String>> {
    let Some((addr, bits)) = pattern.split_once('/') else {
        return Ok(vec![pattern.trim_end_matches('.').to_ascii_lowercase()]);
    };
    if addr.contains(':') {
        // IPv6 只认已经写成站点形式的 /48，比如 2001:db8:1::/48。
        if bits != "48" {
            bail!("IPv6 网段只支持 /48：{pattern}");
        }
        return Ok(vec![pattern.to_ascii_lowercase()]);
    }
    let addr: Ipv4Addr = addr
        .parse()
        .map_err(|_| anyhow::anyhow!("不是 IPv4 网段：{pattern}"))?;
    let bits: u32 = bits
        .parse()
        .map_err(|_| anyhow::anyhow!("不是 IPv4 网段：{pattern}"))?;
    if bits > 32 {
        bail!("不是 IPv4 网段：{pattern}");
    }
    let count = if bits >= 24 { 1 } else { 1u32 << (24 - bits) };
    if count > MAX_SLASH24 {
        bail!("网段太大（最大 /12）：{pattern}");
    }
    let mask = if bits >= 24 {
        0xffff_ff00
    } else {
        u32::MAX << (32 - bits)
    };
    let base = u32::from(addr) & mask;
    Ok((0..count)
        .map(|i| {
            let net = Ipv4Addr::from(base + (i << 8));
            let [a, b, c, _] = net.octets();
            format!("{a}.{b}.{c}.0/24")
        })
        .collect())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn builtin_table_parses() {
        let services = Services::load(None).unwrap();
        assert!(services.len() > 50);
        assert_eq!(services.rows["youtube.com"].0, "YouTube");
        assert_eq!(services.rows["149.154.167.0/24"].0, "Telegram");
    }

    #[test]
    fn cidr_expands_to_slash24() {
        assert_eq!(expand("91.108.4.0/22").unwrap().len(), 4);
        assert_eq!(expand("91.108.5.77/22").unwrap()[0], "91.108.4.0/24");
        assert_eq!(expand("1.2.3.4/32").unwrap(), vec!["1.2.3.0/24"]);
        assert_eq!(expand("Example.COM.").unwrap(), vec!["example.com"]);
        assert_eq!(expand("2001:DB8:1::/48").unwrap(), vec!["2001:db8:1::/48"]);
        assert!(expand("10.0.0.0/8").is_err());
        assert!(expand("2001:db8::/32").is_err());
        assert!(expand("1.2.3/24").is_err());
    }

    #[test]
    fn later_rows_win_and_bad_rows_fail() {
        let services =
            Services::parse("pattern,service,category\n# c\nA.com, One, x\na.com,Two\n").unwrap();
        assert_eq!(services.rows["a.com"], ("Two".to_string(), String::new()));
        assert!(Services::parse("a.com\n").is_err());
        assert!(Services::parse("a.com,,x\n").is_err());
    }
}
