//! 配置文件（TOML）。说明见 `config.example.toml` 和 `docs/access-lake.md`。

use std::fmt;
use std::path::{Path, PathBuf};

use anyhow::{Context, Result, bail};
use chrono_tz::Tz;
use serde::Deserialize;

pub const DEFAULT_PATH: &str = "/etc/access-lake/config.toml";
pub const ENV_PATH: &str = "ACCESS_LAKE_CONFIG";

/// 按存储服务商的规则，对象删得早也要按这么多天计费。
const WASABI_MIN_STORAGE_DAYS: u32 = 90;

#[derive(Clone, PartialEq, Eq)]
pub struct S3Config {
    pub endpoint: String,
    pub region: String,
    pub bucket: String,
    /// 不带首尾斜杠，不为空。
    pub prefix: String,
    pub access_key: String,
    pub secret_key: String,
    pub path_style: bool,
}

impl fmt::Debug for S3Config {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("S3Config")
            .field("endpoint", &self.endpoint)
            .field("region", &self.region)
            .field("bucket", &self.bucket)
            .field("prefix", &self.prefix)
            .field("path_style", &self.path_style)
            .finish_non_exhaustive()
    }
}

impl S3Config {
    /// `host[:port]`，DuckDB 的 S3 设置要这种写法。
    pub fn endpoint_host(&self) -> &str {
        let rest = self
            .endpoint
            .strip_prefix("https://")
            .or_else(|| self.endpoint.strip_prefix("http://"))
            .unwrap_or(&self.endpoint);
        rest.trim_end_matches('/')
    }

    pub fn use_ssl(&self) -> bool {
        self.endpoint.starts_with("https://")
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StoreConfig {
    Local { root: PathBuf },
    S3(S3Config),
}

impl StoreConfig {
    pub fn describe(&self) -> String {
        match self {
            Self::Local { root } => root.display().to_string(),
            Self::S3(s3) => format!("s3://{}/{}（{}）", s3.bucket, s3.prefix, s3.endpoint),
        }
    }
}

#[derive(Debug, Clone)]
pub struct Config {
    /// 面板存原始批次的地方（只读）。
    pub source: StoreConfig,
    /// 放 Parquet、清单和汇总的地方。
    pub archive: StoreConfig,
    /// 必须和面板的时区一致：批次按面板时区分日。
    pub timezone: Tz,
    pub work_dir: PathBuf,
    pub lookback_days: u32,
    pub retention_days: u32,
    pub rollup_retention_days: u32,
    pub memory_limit: String,
    pub threads: u32,
    pub transfers: usize,
    pub services_file: Option<PathBuf>,
    pub audit_log: PathBuf,
    pub httpfs_extension: Option<PathBuf>,
}

impl Config {
    /// 归档所在的存储对早删对象的最短计费天数，没有这种规则时是 0。
    pub fn min_storage_days(&self) -> u32 {
        match &self.archive {
            StoreConfig::S3(s3) if s3.endpoint_host().contains("wasabi") => WASABI_MIN_STORAGE_DAYS,
            _ => 0,
        }
    }

    pub fn tmp_dir(&self) -> PathBuf {
        self.work_dir.join("tmp")
    }

    pub fn stage_dir(&self) -> PathBuf {
        self.work_dir.join("stage")
    }

    pub fn cache_dir(&self) -> PathBuf {
        self.work_dir.join("cache")
    }

    pub fn extension_dir(&self) -> PathBuf {
        self.work_dir.join("extensions")
    }
}

#[derive(Debug, Default, Deserialize)]
#[serde(deny_unknown_fields)]
struct RawStore {
    path: Option<String>,
    endpoint: Option<String>,
    region: Option<String>,
    bucket: Option<String>,
    prefix: Option<String>,
    access_key: Option<String>,
    secret_key: Option<String>,
    path_style: Option<bool>,
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
struct RawConfig {
    timezone: Option<String>,
    work_dir: Option<String>,
    lookback_days: Option<u32>,
    retention_days: Option<u32>,
    rollup_retention_days: Option<u32>,
    memory_limit: Option<String>,
    threads: Option<u32>,
    transfers: Option<usize>,
    services_file: Option<String>,
    audit_log: Option<String>,
    httpfs_extension: Option<String>,
    archive: RawStore,
    #[serde(default)]
    source: RawStore,
}

/// 按 `--config`、环境变量、默认路径的顺序找配置文件。
pub fn locate(explicit: Option<&Path>) -> PathBuf {
    if let Some(path) = explicit {
        return path.to_path_buf();
    }
    match std::env::var_os(ENV_PATH) {
        Some(path) if !path.is_empty() => PathBuf::from(path),
        _ => PathBuf::from(DEFAULT_PATH),
    }
}

pub fn load(path: &Path) -> Result<Config> {
    let text = std::fs::read_to_string(path)
        .with_context(|| format!("读不到配置文件 {}", path.display()))?;
    warn_if_readable_by_others(path);
    parse(&text).with_context(|| format!("配置文件 {} 有问题", path.display()))
}

pub fn parse(text: &str) -> Result<Config> {
    let raw: RawConfig = toml::from_str(text)?;

    let archive = store("archive", &raw.archive, None)?;
    let source = store("source", &raw.source, Some(&raw.archive))?;
    if let (StoreConfig::S3(a), StoreConfig::S3(s)) = (&archive, &source)
        && a.endpoint == s.endpoint
        && a.bucket == s.bucket
        && nested(&a.prefix, &s.prefix)
    {
        bail!("[archive] 和 [source] 在同一个桶里时，prefix 不能相同，也不能一个套着另一个");
    }
    if let (StoreConfig::Local { root: a }, StoreConfig::Local { root: s }) = (&archive, &source)
        && (a.starts_with(s) || s.starts_with(a))
    {
        bail!("[archive] 和 [source] 的 path 不能相同，也不能一个套着另一个");
    }

    let timezone = raw.timezone.as_deref().unwrap_or("Asia/Shanghai");
    let timezone: Tz = timezone
        .parse()
        .map_err(|_| anyhow::anyhow!("timezone 不是有效的时区名：{timezone}"))?;

    let work_dir = absolute(
        "work_dir",
        raw.work_dir.as_deref().unwrap_or("/var/lib/access-lake"),
    )?;
    let lookback_days = in_range("lookback_days", raw.lookback_days.unwrap_or(9), 1, 60)?;
    let retention_days = in_range("retention_days", raw.retention_days.unwrap_or(90), 1, 3650)?;
    let rollup_retention_days = in_range(
        "rollup_retention_days",
        raw.rollup_retention_days.unwrap_or(retention_days.max(400)),
        1,
        3650,
    )?;
    if rollup_retention_days < retention_days {
        bail!("rollup_retention_days 不能比 retention_days 短");
    }
    let memory_limit = raw.memory_limit.unwrap_or_else(|| "4GB".to_string());
    if !valid_memory_limit(&memory_limit) {
        bail!("memory_limit 要写成 4GB、512MB 这样");
    }
    let threads = in_range("threads", raw.threads.unwrap_or(4), 1, 256)?;
    let transfers = in_range("transfers", raw.transfers.unwrap_or(16) as u32, 1, 256)? as usize;

    let services_file = raw
        .services_file
        .as_deref()
        .map(|p| absolute("services_file", p))
        .transpose()?;
    let audit_log = match raw.audit_log.as_deref() {
        Some(path) => absolute("audit_log", path)?,
        None => work_dir.join("audit.log"),
    };
    let httpfs_extension = raw
        .httpfs_extension
        .as_deref()
        .map(|p| absolute("httpfs_extension", p))
        .transpose()?;

    Ok(Config {
        source,
        archive,
        timezone,
        work_dir,
        lookback_days,
        retention_days,
        rollup_retention_days,
        memory_limit,
        threads,
        transfers,
        services_file,
        audit_log,
        httpfs_extension,
    })
}

fn store(section: &str, raw: &RawStore, fallback: Option<&RawStore>) -> Result<StoreConfig> {
    if let Some(path) = raw.path.as_deref().map(str::trim).filter(|p| !p.is_empty()) {
        if raw.bucket.is_some() || raw.endpoint.is_some() {
            bail!("[{section}] 里 path 和 S3 的设置只能写一种");
        }
        return Ok(StoreConfig::Local {
            root: absolute(&format!("[{section}] path"), path)?,
        });
    }

    let pick = |own: &Option<String>, inherited: fn(&RawStore) -> &Option<String>| -> String {
        own.as_deref()
            .or_else(|| fallback.and_then(|f| inherited(f).as_deref()))
            .unwrap_or("")
            .trim()
            .to_string()
    };
    let endpoint = pick(&raw.endpoint, |f| &f.endpoint)
        .trim_end_matches('/')
        .to_string();
    let region = pick(&raw.region, |f| &f.region);
    let bucket = pick(&raw.bucket, |f| &f.bucket);
    let access_key = pick(&raw.access_key, |f| &f.access_key);
    let secret_key = pick(&raw.secret_key, |f| &f.secret_key);
    let path_style = raw
        .path_style
        .or_else(|| fallback.and_then(|f| f.path_style))
        .unwrap_or(true);
    // prefix 不继承：两边必须各写各的。
    let prefix = raw
        .prefix
        .as_deref()
        .unwrap_or("")
        .trim()
        .trim_matches('/')
        .to_string();

    for (name, value) in [
        ("endpoint", &endpoint),
        ("bucket", &bucket),
        ("access_key", &access_key),
        ("secret_key", &secret_key),
    ] {
        if value.is_empty() {
            bail!("[{section}] 缺 {name}（或者改成写 path 用本机目录）");
        }
    }
    if !endpoint.starts_with("https://") && !endpoint.starts_with("http://") {
        bail!("[{section}] endpoint 要以 https:// 或 http:// 开头");
    }
    if prefix.is_empty() {
        bail!("[{section}] 缺 prefix");
    }
    if prefix
        .split('/')
        .any(|part| part.is_empty() || part == "." || part == "..")
    {
        bail!("[{section}] prefix 不能有空的段、. 或 ..");
    }
    Ok(StoreConfig::S3(S3Config {
        endpoint,
        region: if region.is_empty() {
            "us-east-1".to_string()
        } else {
            region
        },
        bucket,
        prefix,
        access_key,
        secret_key,
        path_style,
    }))
}

fn nested(a: &str, b: &str) -> bool {
    a == b || a.starts_with(&format!("{b}/")) || b.starts_with(&format!("{a}/"))
}

fn absolute(name: &str, value: &str) -> Result<PathBuf> {
    let path = PathBuf::from(value.trim());
    if !path.is_absolute() {
        bail!("{name} 要写绝对路径");
    }
    Ok(path)
}

fn in_range(name: &str, value: u32, min: u32, max: u32) -> Result<u32> {
    if value < min || value > max {
        bail!("{name} 要在 {min} 到 {max} 之间");
    }
    Ok(value)
}

fn valid_memory_limit(value: &str) -> bool {
    let value = value.trim();
    let digits = value
        .trim_end_matches(|c: char| c.is_ascii_alphabetic())
        .trim_end();
    let unit = value[digits.len()..].trim();
    !digits.is_empty()
        && digits.parse::<f64>().is_ok_and(|n| n > 0.0)
        && matches!(
            unit.to_ascii_uppercase().as_str(),
            "MB" | "GB" | "MIB" | "GIB"
        )
}

#[cfg(unix)]
fn warn_if_readable_by_others(path: &Path) {
    use std::os::unix::fs::PermissionsExt;
    if let Ok(meta) = std::fs::metadata(path)
        && meta.permissions().mode() & 0o077 != 0
    {
        eprintln!(
            "提醒：{} 里有密钥，建议 chmod 600，只让运行本工具的账号读。",
            path.display()
        );
    }
}

#[cfg(not(unix))]
fn warn_if_readable_by_others(_path: &Path) {}

#[cfg(test)]
mod tests {
    use super::*;

    const S3: &str = r#"
[archive]
endpoint = "https://s3.ap-northeast-1.wasabisys.com/"
region = "ap-northeast-1"
bucket = "bucket"
prefix = "/access-lake/"
access_key = "AK"
secret_key = "SK"

[source]
prefix = "access-logs"
"#;

    #[test]
    fn source_inherits_everything_but_the_prefix() {
        let cfg = parse(S3).unwrap();
        let (StoreConfig::S3(archive), StoreConfig::S3(source)) = (&cfg.archive, &cfg.source)
        else {
            panic!("expected two S3 stores");
        };
        assert_eq!(archive.prefix, "access-lake");
        assert_eq!(archive.endpoint, "https://s3.ap-northeast-1.wasabisys.com");
        assert_eq!(archive.endpoint_host(), "s3.ap-northeast-1.wasabisys.com");
        assert!(archive.use_ssl());
        assert_eq!(source.prefix, "access-logs");
        assert_eq!(source.bucket, "bucket");
        assert_eq!(source.secret_key, "SK");
        assert_eq!(cfg.min_storage_days(), 90);
        assert_eq!(cfg.retention_days, 90);
        assert_eq!(cfg.rollup_retention_days, 400);
        assert_eq!(
            cfg.audit_log,
            PathBuf::from("/var/lib/access-lake/audit.log")
        );
        assert!(!format!("{cfg:?}").contains("SK"));
    }

    #[test]
    fn rejects_overlapping_prefixes_and_unknown_keys() {
        let same = S3.replace("prefix = \"access-logs\"", "prefix = \"access-lake/raw\"");
        assert!(parse(&same).unwrap_err().to_string().contains("prefix"));
        let typo = format!("retention = 30\n{S3}");
        assert!(parse(&typo).is_err());
        let no_prefix = S3.replace("prefix = \"access-logs\"", "");
        assert!(
            parse(&no_prefix)
                .unwrap_err()
                .to_string()
                .contains("[source] 缺 prefix")
        );
    }

    #[test]
    fn local_stores_and_limits() {
        let cfg = parse(
            "timezone = \"Asia/Tokyo\"\nmemory_limit = \"512MB\"\nretention_days = 30\n\
             [archive]\npath = \"/data/lake\"\n[source]\npath = \"/www/storage/app/access-logs\"\n",
        )
        .unwrap();
        assert_eq!(
            cfg.archive,
            StoreConfig::Local {
                root: PathBuf::from("/data/lake")
            }
        );
        assert_eq!(cfg.min_storage_days(), 0);
        assert_eq!(cfg.timezone, chrono_tz::Asia::Tokyo);
        assert_eq!(cfg.rollup_retention_days, 400);

        assert!(parse("[archive]\npath = \"relative\"\n[source]\npath = \"/x\"\n").is_err());
        assert!(parse("[archive]\npath = \"/a\"\n[source]\npath = \"/a/b\"\n").is_err());
        assert!(
            parse("memory_limit = \"lots\"\n[archive]\npath = \"/a\"\n[source]\npath = \"/b\"\n")
                .is_err()
        );
        assert!(
            parse("lookback_days = 0\n[archive]\npath = \"/a\"\n[source]\npath = \"/b\"\n")
                .is_err()
        );
        assert!(
            parse("retention_days = 500\nrollup_retention_days = 400\n[archive]\npath = \"/a\"\n[source]\npath = \"/b\"\n")
                .is_err()
        );
    }
}
