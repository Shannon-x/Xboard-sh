//! 配置文件（TOML），说明见 `config.example.toml`。三样凭据也可以用环境变量给（优先于文件）：
//! `ACCESS_STAT_RS_MYSQL_URL`、`ACCESS_STAT_RS_S3_ACCESS_KEY`、`ACCESS_STAT_RS_S3_SECRET_KEY`。

use std::fmt;
use std::path::{Path, PathBuf};

use anyhow::{Context, Result, anyhow, bail};
use chrono_tz::Tz;
use serde::Deserialize;

pub const DEFAULT_PATH: &str = "/etc/access-stat-rs/config.toml";
pub const ENV_PATH: &str = "ACCESS_STAT_RS_CONFIG";

#[derive(Clone)]
pub enum CatalogConfig {
    /// 面板库（只读账号，只要 v2_access_log_file 的 SELECT 权限）
    Mysql { url: String },
    /// 本机测试：一行一个批次的 JSON
    File { path: PathBuf },
}

impl fmt::Debug for CatalogConfig {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Mysql { .. } => f.write_str("Mysql { .. }"),
            Self::File { path } => f.debug_struct("File").field("path", path).finish(),
        }
    }
}

#[derive(Clone)]
pub enum ObjectsConfig {
    Local {
        root: PathBuf,
    },
    S3 {
        endpoint: String,
        region: String,
        bucket: String,
        access_key: String,
        secret_key: String,
        path_style: bool,
    },
}

impl fmt::Debug for ObjectsConfig {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Local { root } => f.debug_struct("Local").field("root", root).finish(),
            Self::S3 {
                endpoint, bucket, ..
            } => f
                .debug_struct("S3")
                .field("endpoint", endpoint)
                .field("bucket", bucket)
                .finish_non_exhaustive(),
        }
    }
}

#[derive(Debug, Clone)]
pub struct Config {
    /// 面板的时区：批次按面板时区分日
    pub timezone: Tz,
    pub state_dir: PathBuf,
    pub lookback_days: u32,
    /// 同时下载几个批次
    pub concurrency: usize,
    pub services_file: Option<PathBuf>,
    pub catalog: CatalogConfig,
    pub objects: ObjectsConfig,
}

#[derive(Debug, Default, Deserialize)]
#[serde(deny_unknown_fields)]
struct RawCatalog {
    mysql_url: Option<String>,
    file: Option<String>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(deny_unknown_fields)]
struct RawObjects {
    path: Option<String>,
    endpoint: Option<String>,
    region: Option<String>,
    bucket: Option<String>,
    access_key: Option<String>,
    secret_key: Option<String>,
    path_style: Option<bool>,
}

#[derive(Debug, Deserialize)]
#[serde(deny_unknown_fields)]
struct RawConfig {
    timezone: Option<String>,
    state_dir: Option<String>,
    lookback_days: Option<u32>,
    concurrency: Option<usize>,
    services_file: Option<String>,
    #[serde(default)]
    catalog: RawCatalog,
    #[serde(default)]
    objects: RawObjects,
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
    parse(&text, |name| {
        std::env::var(name).ok().filter(|v| !v.is_empty())
    })
    .with_context(|| format!("配置文件 {} 有问题", path.display()))
}

pub fn parse(text: &str, env: impl Fn(&str) -> Option<String>) -> Result<Config> {
    let raw: RawConfig = toml::from_str(text)?;
    let timezone = raw.timezone.as_deref().unwrap_or("Asia/Shanghai");
    let timezone: Tz = timezone
        .parse()
        .map_err(|_| anyhow!("timezone 不是有效的时区名：{timezone}"))?;
    let state_dir = PathBuf::from(
        raw.state_dir
            .as_deref()
            .unwrap_or("/storage/access-stat-rs"),
    );
    if !state_dir.is_absolute() {
        bail!("state_dir 要写绝对路径");
    }
    let lookback_days = raw.lookback_days.unwrap_or(9);
    if !(1..=60).contains(&lookback_days) {
        bail!("lookback_days 要在 1 到 60 之间");
    }
    let concurrency = raw.concurrency.unwrap_or(64);
    if !(1..=512).contains(&concurrency) {
        bail!("concurrency 要在 1 到 512 之间");
    }

    let catalog = match (
        env("ACCESS_STAT_RS_MYSQL_URL").or(raw.catalog.mysql_url),
        raw.catalog.file,
    ) {
        (Some(url), None) => CatalogConfig::Mysql { url },
        (None, Some(file)) => CatalogConfig::File {
            path: PathBuf::from(file),
        },
        (Some(_), Some(_)) => bail!("[catalog] 里 mysql_url 和 file 只能写一个"),
        (None, None) => bail!("[catalog] 要写 mysql_url（面板库的只读账号）"),
    };

    let o = raw.objects;
    let objects = match o.path {
        Some(path) => {
            if o.endpoint.is_some() || o.bucket.is_some() {
                bail!("[objects] 里 path 和 S3 的设置只能写一种");
            }
            ObjectsConfig::Local {
                root: PathBuf::from(path),
            }
        }
        None => {
            let need = |v: Option<String>, name: &str| {
                v.filter(|s| !s.is_empty())
                    .ok_or_else(|| anyhow!("[objects] 缺 {name}"))
            };
            ObjectsConfig::S3 {
                endpoint: need(o.endpoint, "endpoint")?
                    .trim_end_matches('/')
                    .to_string(),
                region: o.region.unwrap_or_else(|| "us-east-1".into()),
                bucket: need(o.bucket, "bucket")?,
                access_key: need(
                    env("ACCESS_STAT_RS_S3_ACCESS_KEY").or(o.access_key),
                    "access_key",
                )?,
                secret_key: need(
                    env("ACCESS_STAT_RS_S3_SECRET_KEY").or(o.secret_key),
                    "secret_key",
                )?,
                path_style: o.path_style.unwrap_or(false),
            }
        }
    };

    Ok(Config {
        timezone,
        state_dir,
        lookback_days,
        concurrency,
        services_file: raw.services_file.map(PathBuf::from),
        catalog,
        objects,
    })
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
state_dir = "/storage/access-stat-rs"
[catalog]
mysql_url = "mysql://ro:pw@db:3306/xboard"
[objects]
endpoint = "https://s3.ap-northeast-1.wasabisys.com/"
region = "ap-northeast-1"
bucket = "logs"
access_key = "AK"
secret_key = "SK"
"#;

    #[test]
    fn s3_config_and_env_overrides() {
        let cfg = parse(S3, |_| None).unwrap();
        assert_eq!(cfg.concurrency, 64);
        assert_eq!(cfg.lookback_days, 9);
        match &cfg.objects {
            ObjectsConfig::S3 {
                endpoint,
                access_key,
                ..
            } => {
                assert_eq!(endpoint, "https://s3.ap-northeast-1.wasabisys.com");
                assert_eq!(access_key, "AK");
            }
            other => panic!("{other:?}"),
        }
        let cfg = parse(S3, |name| {
            (name == "ACCESS_STAT_RS_S3_ACCESS_KEY").then(|| "FROM_ENV".into())
        })
        .unwrap();
        match &cfg.objects {
            ObjectsConfig::S3 { access_key, .. } => assert_eq!(access_key, "FROM_ENV"),
            other => panic!("{other:?}"),
        }
        assert!(!format!("{cfg:?}").contains("SK"), "Debug 不打印密钥");
    }

    #[test]
    fn rejects_mistakes() {
        assert!(
            parse(
                "[catalog]\nfile = \"/x\"\n[objects]\npath = \"/y\"\n",
                |_| None
            )
            .is_ok()
        );
        assert!(
            parse(
                "state_dir = \"rel\"\n[catalog]\nfile = \"/x\"\n[objects]\npath = \"/y\"\n",
                |_| None
            )
            .is_err()
        );
        assert!(parse("[catalog]\n[objects]\npath = \"/y\"\n", |_| None).is_err());
        assert!(
            parse(
                "[catalog]\nfile = \"/x\"\n[objects]\nbucket = \"b\"\n",
                |_| None
            )
            .is_err()
        );
        assert!(
            parse(
                "typo = 1\n[catalog]\nfile = \"/x\"\n[objects]\npath = \"/y\"\n",
                |_| None
            )
            .is_err()
        );
    }
}
