//! 访问目标归成「站点」、站点对到「服务」，来源 IP 归到网段。逐条照抄面板的 `SiteClassifier` 和
//! `AbuseBatchScan::prefix()`（服务对照表也是同一份 `tools/access-lake/services.csv`），两边排行才对得上。

use std::net::{Ipv4Addr, Ipv6Addr};
use std::path::Path;

use anyhow::{Context, Result};
use rustc_hash::FxHashMap;

pub const EMPTY: &str = "(empty)";
pub const REDACTED: &str = "(redacted)";

/// 国家域名下的这些二级域按最后三段算站点（www.bbc.co.uk → bbc.co.uk）。
const GENERIC_SLD: &[&str] = &[
    "co", "com", "net", "org", "gov", "edu", "ac", "or", "ne", "go", "mil", "gob", "nom", "ltd",
    "plc", "sch", "idv",
];
/// 一条 IPv4 网段最多展开成这么多个 /24（/12）。
const MAX_SLASH24: u32 = 4096;

/// 随程序带的对照表（编译时读进来），配置里没指 `services_file` 时用。
const BUILTIN_SERVICES: &str = include_str!("../../access-lake/services.csv");

#[derive(Debug, Clone, Default)]
pub struct Classifier {
    /// 站点 => (服务, 分类)
    services: FxHashMap<String, (String, String)>,
}

impl Classifier {
    pub fn new(services: FxHashMap<String, (String, String)>) -> Self {
        Self { services }
    }

    pub fn builtin() -> Self {
        Self::new(parse_services(BUILTIN_SERVICES))
    }

    pub fn load(path: Option<&Path>) -> Result<Self> {
        match path {
            None => Ok(Self::builtin()),
            Some(path) => {
                let text = std::fs::read_to_string(path)
                    .with_context(|| format!("读不到服务对照表 {}", path.display()))?;
                Ok(Self::new(parse_services(&text)))
            }
        }
    }

    /// 对照表里有多少条（站点和展开后的 /24）。
    pub fn known_services(&self) -> usize {
        self.services.len()
    }

    pub fn site(&self, host: &str) -> String {
        if host.is_empty() {
            return EMPTY.to_string();
        }
        if host.starts_with('[') {
            return REDACTED.to_string();
        }
        if is_ip(host) {
            return prefix(host);
        }
        let host = host.trim_end_matches('.').to_ascii_lowercase();
        let labels: Vec<&str> = host.split('.').collect();
        let n = labels.len();
        if n <= 2 {
            return host;
        }
        if labels[n - 1].len() == 2 && GENERIC_SLD.contains(&labels[n - 2]) {
            return labels[n - 3..].join(".");
        }
        format!("{}.{}", labels[n - 2], labels[n - 1])
    }

    /// (服务, 分类)
    pub fn service(&self, site: &str) -> Option<&(String, String)> {
        self.services.get(site)
    }
}

/// `AbuseBatchScan::isIp`：带冒号的都当 IPv6；否则最后一个字符是数字、并且是合法的点分 IPv4。
pub fn is_ip(host: &str) -> bool {
    if host.is_empty() {
        return false;
    }
    if host.contains(':') {
        return true;
    }
    host.as_bytes()[host.len() - 1].is_ascii_digit() && host.parse::<Ipv4Addr>().is_ok()
}

/// `AbuseBatchScan::prefix`：IPv4 取 /24，IPv6 取 /48，不是 IP 的原样返回。
pub fn prefix(ip: &str) -> String {
    if !ip.contains(':') {
        return match ip.parse::<Ipv4Addr>() {
            Ok(v4) => {
                let o = v4.octets();
                format!("{}.{}.{}.0/24", o[0], o[1], o[2])
            }
            Err(_) => ip.to_string(),
        };
    }
    match ip.parse::<Ipv6Addr>() {
        Ok(v6) => {
            let mut o = v6.octets();
            o[6..].fill(0);
            format!("{}/48", Ipv6Addr::from(o))
        }
        Err(_) => ip.to_string(),
    }
}

/// PHP `trim()` 去掉的字符。
fn php_trim(s: &str) -> &str {
    s.trim_matches(|c| matches!(c, ' ' | '\t' | '\n' | '\r' | '\0' | '\u{b}'))
}

/// `SiteClassifier::parseServices`：写错的行跳过。
pub fn parse_services(text: &str) -> FxHashMap<String, (String, String)> {
    let mut rows = FxHashMap::default();
    for (index, line) in text.split('\n').enumerate() {
        let line = php_trim(line.strip_suffix('\r').unwrap_or(line));
        if line.is_empty() || line.starts_with('#') {
            continue;
        }
        let fields: Vec<&str> = line.split(',').map(php_trim).collect();
        if index == 0 && fields[0] == "pattern" {
            continue;
        }
        if fields.len() < 2 || fields.len() > 3 || fields[0].is_empty() || fields[1].is_empty() {
            continue;
        }
        let category = fields.get(2).copied().unwrap_or("");
        for site in expand(&fields[0].to_ascii_lowercase()) {
            rows.insert(site, (fields[1].to_string(), category.to_string()));
        }
    }
    rows
}

/// IPv4 网段展开成它覆盖的各个 /24；不是网段的原样一条。
fn expand(pattern: &str) -> Vec<String> {
    let Some((addr, bits)) = cidr(pattern) else {
        return vec![pattern.to_string()];
    };
    let Ok(base) = addr.parse::<Ipv4Addr>() else {
        return Vec::new();
    };
    if !(12..=32).contains(&bits) {
        return Vec::new();
    }
    let count: u32 = if bits >= 24 { 1 } else { 1 << (24 - bits) };
    if count > MAX_SLASH24 {
        return Vec::new();
    }
    let start = (u32::from(base) >> 8) & !(count - 1);
    (0..count)
        .map(|i| format!("{}/24", Ipv4Addr::from((start + i) << 8)))
        .collect()
}

/// `^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$`
fn cidr(pattern: &str) -> Option<(&str, u32)> {
    let (addr, bits) = pattern.split_once('/')?;
    let parts: Vec<&str> = addr.split('.').collect();
    let digits = |s: &str, max: usize| {
        !s.is_empty() && s.len() <= max && s.bytes().all(|b| b.is_ascii_digit())
    };
    if parts.len() != 4 || !parts.iter().all(|p| digits(p, 3)) || !digits(bits, 2) {
        return None;
    }
    Some((addr, bits.parse().ok()?))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn sites() {
        let c = Classifier::default();
        assert_eq!(c.site(""), "(empty)");
        assert_eq!(c.site("[redacted]"), "(redacted)");
        assert_eq!(c.site("WWW.Example.COM."), "example.com");
        assert_eq!(c.site("www.bbc.co.uk"), "bbc.co.uk");
        assert_eq!(c.site("a.b.example.uk"), "example.uk");
        assert_eq!(c.site("localhost"), "localhost");
        assert_eq!(c.site("."), "");
        assert_eq!(c.site("1.2.3.4"), "1.2.3.0/24");
        assert_eq!(c.site("1.2.3.04"), "3.04");
        assert_eq!(c.site("example.com:443"), "example.com:443");
    }

    /// 期望值是在 PHP 8.3 上用 inet_pton / inet_ntop 算的。
    #[test]
    fn prefixes_match_php() {
        let cases = [
            ("2001:db8:1234:5678::1", "2001:db8:1234::/48"),
            ("::1", "::/48"),
            ("0:0:1::", "0:0:1::/48"),
            ("2001:0:0:1::", "2001::/48"),
            ("::ffff:1.2.3.4", "::/48"),
            ("1:0:0:0:0:0:0:0", "1::/48"),
            ("fe80::1%eth0", "fe80::1%eth0"),
            ("1.2.3.4", "1.2.3.0/24"),
            ("01.2.3.4", "01.2.3.4"),
            ("1.2.3", "1.2.3"),
            ("example.com:443", "example.com:443"),
            ("1:2:3:4:5:6:7::", "1:2:3::/48"),
            ("::1.2.3.4", "::/48"),
            ("0:0:0:1::", "::/48"),
            ("", ""),
        ];
        for (ip, want) in cases {
            assert_eq!(prefix(ip), want, "{ip}");
        }
    }

    #[test]
    fn services_file() {
        let map = parse_services(
            "pattern,service,category\n# x\nYouTube.com, YouTube ,视频\nbad\n1.2.3.0/23,Net\n10.0.0.0/8,Too,big\n01.2.3.0/24,Bad\nx,y,z,w\n",
        );
        assert_eq!(map["youtube.com"], ("YouTube".into(), "视频".into()));
        assert_eq!(map["1.2.2.0/24"], ("Net".into(), String::new()));
        assert_eq!(map["1.2.3.0/24"], ("Net".into(), String::new()));
        assert_eq!(map.len(), 3);
        assert!(Classifier::builtin().known_services() > 100);
    }
}
