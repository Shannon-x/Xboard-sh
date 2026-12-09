//! 按需查询：报表读每天的汇总，按人查明细读 Parquet。归档在 S3 时由 DuckDB 直接按范围读桶里的文件。

use std::collections::{BTreeMap, BTreeSet};
use std::io::Write;

use anyhow::{Context, Result, bail};
use chrono::NaiveDate;
use duckdb::Connection;

use crate::config::Config;
use crate::db::{self, list_literal, quote};
use crate::layout;
use crate::output::{self, Format};
use crate::store::Store;

pub const ACCESS: &str = "access";

#[derive(Debug, Clone, Copy, PartialEq, Eq, clap::ValueEnum)]
pub enum ReportKind {
    /// 每天的总量：用户、连接、流量
    Days,
    /// 目标站排行（加 --node 看单个节点）
    Sites,
    /// 按服务归类的排行（对照表见 services.csv）
    Services,
    /// 各出站的连接和流量占比（加 --node 看单个节点）
    Outbounds,
    /// 各节点的连接质量：无回应占比、时长、流量
    Nodes,
    /// 一天里各小时的平均用户、连接和流量（加 --node 看单个节点）
    Hours,
    /// 用户排行
    Users,
    /// 来源网段排行：哪些 /24、/48 上有多个账号
    Sources,
    /// 目标端口排行
    Ports,
}

impl ReportKind {
    /// 这张报表列出了具体的用户，要留审计记录。
    pub fn personal(self) -> bool {
        self == Self::Users
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, clap::ValueEnum)]
pub enum UserView {
    /// 逐条连接
    Detail,
    /// 按站点归并
    Sites,
    /// 按来源 IP 归并
    Sources,
    /// 每天的小计
    Days,
}

#[derive(Debug, Clone)]
pub struct ReportOptions {
    pub from: NaiveDate,
    pub to: NaiveDate,
    pub by: Option<String>,
    pub node: Option<String>,
    pub limit: u32,
}

/// 一个接好归档的 DuckDB 连接，外加归档里每张表在每一天有哪些文件。
pub struct Lake<'a> {
    cfg: &'a Config,
    archive: &'a Store,
    conn: Connection,
    files: BTreeMap<String, Vec<(NaiveDate, String)>>,
}

impl<'a> Lake<'a> {
    pub fn open(cfg: &'a Config, archive: &'a Store) -> Result<Self> {
        let conn = db::open(cfg, None)?;
        db::attach_archive(&conn, cfg)?;

        let mut files: BTreeMap<String, Vec<(NaiveDate, String)>> = BTreeMap::new();
        // 明细只认提交过的那几份。
        let committed: BTreeSet<(NaiveDate, u32)> = archive
            .list("manifest")?
            .iter()
            .filter_map(|e| Some((layout::dt_of(&e.key)?, layout::part_of(&e.key, ".json")?)))
            .collect();
        for entry in archive.list(ACCESS)? {
            if let (Some(dt), Some(part)) = (
                layout::dt_of(&entry.key),
                layout::part_of(&entry.key, ".parquet"),
            ) && committed.contains(&(dt, part))
            {
                files
                    .entry(ACCESS.to_string())
                    .or_default()
                    .push((dt, entry.key));
            }
        }
        for entry in archive.list("rollup")? {
            if let (Some(name), Some(dt)) = (
                layout::rollup_name_of(&entry.key),
                layout::dt_of(&entry.key),
            ) {
                files
                    .entry(name.to_string())
                    .or_default()
                    .push((dt, entry.key));
            }
        }
        Ok(Self {
            cfg,
            archive,
            conn,
            files,
        })
    }

    pub fn conn(&self) -> &Connection {
        &self.conn
    }

    pub fn datasets(&self) -> impl Iterator<Item = &str> {
        self.files.keys().map(String::as_str)
    }

    /// 建一个只看 `range` 这几天文件的视图，返回文件个数；一个文件都没有时不建。
    pub fn view(&self, name: &str, range: Option<(NaiveDate, NaiveDate)>) -> Result<usize> {
        let urls: Vec<String> = self
            .files
            .get(name)
            .into_iter()
            .flatten()
            .filter(|(dt, _)| range.is_none_or(|(from, to)| *dt >= from && *dt <= to))
            .map(|(_, key)| self.archive.url(key))
            .collect();
        if urls.is_empty() {
            return Ok(0);
        }
        self.conn
            .execute_batch(&format!(
                "CREATE OR REPLACE TEMP VIEW {name} AS SELECT * FROM read_parquet({}, hive_partitioning = true, \
                 hive_types = {{'dt': DATE}}, union_by_name = true);",
                list_literal(&urls)
            ))
            .with_context(|| format!("读不了归档里的 {name}"))?;
        Ok(urls.len())
    }

    /// 印一张报表，返回行数。
    pub fn report(
        &self,
        kind: ReportKind,
        opts: &ReportOptions,
        format: Format,
        out: &mut dyn Write,
    ) -> Result<u64> {
        let (datasets, sql) = report_sql(kind, opts)?;
        for dataset in datasets {
            if self.view(dataset, Some((opts.from, opts.to)))? == 0 {
                bail!(
                    "{} 到 {} 之间没有汇总数据。先跑 access-lake status 看看合并到哪一天了。",
                    opts.from,
                    opts.to
                );
            }
        }
        output::run_query(&self.conn, &sql, self.cfg.timezone, format, out)
    }

    /// 查一个用户，返回行数。
    #[allow(clippy::too_many_arguments)]
    pub fn user(
        &self,
        user_id: u64,
        view: UserView,
        from: NaiveDate,
        to: NaiveDate,
        host: Option<&str>,
        limit: u32,
        format: Format,
        out: &mut dyn Write,
    ) -> Result<u64> {
        let dataset = if view == UserView::Days {
            "user_day"
        } else {
            ACCESS
        };
        if self.view(dataset, Some((from, to)))? == 0 {
            bail!("{from} 到 {to} 之间没有数据。先跑 access-lake status 看看合并到哪一天了。");
        }
        let host_filter = match host {
            Some(pattern) => format!(" AND host ILIKE {}", quote(&like_pattern(pattern))),
            None => String::new(),
        };
        let sql = match view {
            UserView::Detail => format!(
                "SELECT started_at, seconds::DOUBLE AS seconds, network, host, port, coalesce(outbound, '-') AS outbound,
                        source_ip, up, down, finished, node
                 FROM access WHERE user_id = {user_id}{host_filter}
                 ORDER BY started_at, host, port LIMIT {limit}"
            ),
            UserView::Sites => format!(
                "SELECT * FROM (
                     SELECT site_of(a.host) AS site, count(*) FILTER (a.finished) AS conns, sum(a.up)::BIGINT AS up,
                            sum(a.down)::BIGINT AS down, sum(a.up + a.down)::BIGINT AS traffic,
                            count(DISTINCT a.source_ip) AS source_ips, min(a.started_at) AS first_seen,
                            max(a.started_at) AS last_seen
                     FROM access a WHERE a.user_id = {user_id}{host_filter}
                     GROUP BY 1
                 ) ORDER BY traffic DESC, site LIMIT {limit}"
            ),
            UserView::Sources => format!(
                "SELECT * FROM (
                     SELECT a.source_ip, count(*) FILTER (a.finished) AS conns, sum(a.up + a.down)::BIGINT AS traffic,
                            count(DISTINCT a.node) AS nodes, min(a.started_at) AS first_seen,
                            max(a.started_at) AS last_seen
                     FROM access a WHERE a.user_id = {user_id}{host_filter}
                     GROUP BY 1
                 ) ORDER BY last_seen DESC, source_ip LIMIT {limit}"
            ),
            UserView::Days => format!(
                "SELECT dt, conns, up, down, up + down AS traffic, sites, hosts, source_ips, source_nets, nodes,
                        round(100e0 * silent / nullif(conns - udp_conns, 0), 1) AS silent_pct
                 FROM user_day WHERE user_id = {user_id} ORDER BY dt LIMIT {limit}"
            ),
        };
        output::run_query(&self.conn, &sql, self.cfg.timezone, format, out)
    }

    /// 跑任意一条 SQL。归档里有的表都建成同名视图。
    pub fn sql(&self, sql: &str, format: Format, out: &mut dyn Write) -> Result<u64> {
        let names: Vec<String> = self.files.keys().cloned().collect();
        for name in &names {
            self.view(name, None)?;
        }
        output::run_query(
            &self.conn,
            &self.printable(sql),
            self.cfg.timezone,
            format,
            out,
        )
        .with_context(|| format!("可以用的表：{}", names.join("、")))
    }

    /// 列表、结构体这类列先在 DuckDB 里转成文字，印出来才好认。看不懂的语句原样执行。
    fn printable(&self, sql: &str) -> String {
        let sql = sql.trim().trim_end_matches(';').trim_end();
        let casts: duckdb::Result<Vec<String>> = (|| {
            let mut stmt = self.conn.prepare(&format!("DESCRIBE {sql}"))?;
            let mut rows = stmt.query([])?;
            let mut casts = Vec::new();
            while let Some(row) = rows.next()? {
                let (name, kind): (String, String) = (row.get(0)?, row.get(1)?);
                if !prints_natively(&kind) {
                    let ident = format!("\"{}\"", name.replace('"', "\"\""));
                    casts.push(format!("CAST({ident} AS VARCHAR) AS {ident}"));
                }
            }
            Ok(casts)
        })();
        match casts {
            Ok(casts) if !casts.is_empty() => {
                format!("SELECT * REPLACE ({}) FROM ({sql})", casts.join(", "))
            }
            _ => sql.to_string(),
        }
    }
}

fn prints_natively(kind: &str) -> bool {
    const SCALARS: &[&str] = &[
        "BOOLEAN",
        "TINYINT",
        "SMALLINT",
        "INTEGER",
        "BIGINT",
        "HUGEINT",
        "UTINYINT",
        "USMALLINT",
        "UINTEGER",
        "UBIGINT",
        "UHUGEINT",
        "FLOAT",
        "DOUBLE",
        "VARCHAR",
        "DATE",
        "TIMESTAMP",
        "TIMESTAMP WITH TIME ZONE",
        "TIMESTAMP_S",
        "TIMESTAMP_MS",
        "TIMESTAMP_NS",
    ];
    SCALARS.contains(&kind) || (kind.starts_with("DECIMAL(") && !kind.ends_with(']'))
}

/// `*` 当通配符；没有 `*` 时按「包含」查。
fn like_pattern(pattern: &str) -> String {
    let escaped = pattern
        .replace('\\', "\\\\")
        .replace('%', "\\%")
        .replace('_', "\\_");
    if escaped.contains('*') {
        escaped.replace('*', "%")
    } else {
        format!("%{escaped}%")
    }
}

fn order<'a>(by: Option<&str>, allowed: &[(&'a str, &'a str)]) -> Result<&'a str> {
    match by {
        None => Ok(allowed[0].1),
        Some(by) => allowed
            .iter()
            .find(|(name, _)| *name == by)
            .map(|(_, expr)| *expr)
            .with_context(|| {
                format!(
                    "--by 只能是：{}",
                    allowed
                        .iter()
                        .map(|(name, _)| *name)
                        .collect::<Vec<_>>()
                        .join("、")
                )
            }),
    }
}

fn no_node(kind: ReportKind, opts: &ReportOptions) -> Result<()> {
    if opts.node.is_some() {
        bail!(
            "{} 这张报表不支持 --node",
            clap::ValueEnum::to_possible_value(&kind)
                .map(|v| v.get_name().to_string())
                .unwrap_or_default()
        );
    }
    Ok(())
}

/// 返回要用的表和查询语句。视图只含所选日期的文件，所以语句里不用再筛日期。
/// 聚合放在里层，排序和截取放在外层，免得结果列和原始列撞名。
type Datasets = &'static [&'static str];

fn report_sql(kind: ReportKind, opts: &ReportOptions) -> Result<(Datasets, String)> {
    let by = opts.by.as_deref();
    let node = opts.node.as_deref().map(quote);
    const BY_VOLUME: &[(&str, &str)] = &[
        ("traffic", "traffic"),
        ("conns", "conns"),
        ("users", "users_peak"),
    ];
    let (datasets, inner, order): (Datasets, String, String) = match kind {
        ReportKind::Days => {
            no_node(kind, opts)?;
            order(by, &[("date", "dt")])?;
            (
                &["day_total"],
                "SELECT dt, users, conns, records, up, down, up + down AS traffic, sites, hosts, nodes, source_ips
                 FROM day_total"
                    .to_string(),
                "dt".to_string(),
            )
        }
        ReportKind::Sites => {
            let by = order(by, BY_VOLUME)?;
            match node {
                None => (
                    &["site_day"],
                    "WITH t AS (SELECT sum(up + down) AS total, count(DISTINCT dt) AS days FROM site_day)
                     SELECT s.site,
                            round(sum(s.users) / any_value(t.days), 1) AS users_per_day,
                            max(s.users) AS users_peak,
                            sum(s.conns)::BIGINT AS conns,
                            sum(s.up)::BIGINT AS up,
                            sum(s.down)::BIGINT AS down,
                            sum(s.up + s.down)::BIGINT AS traffic,
                            round(100e0 * sum(s.up + s.down) / nullif(any_value(t.total), 0), 2) AS traffic_pct,
                            round(100e0 * sum(s.silent) / nullif(sum(s.conns), 0), 1) AS silent_pct
                     FROM site_day s, t GROUP BY s.site"
                        .to_string(),
                    format!("{by} DESC, site"),
                ),
                Some(node) => (
                    &["node_site_day"],
                    format!(
                        "WITH t AS (SELECT sum(up + down) AS total, count(DISTINCT dt) AS days
                                    FROM node_site_day WHERE node = {node})
                         SELECT s.site,
                                round(sum(s.users) / any_value(t.days), 1) AS users_per_day,
                                max(s.users) AS users_peak,
                                sum(s.conns)::BIGINT AS conns,
                                sum(s.up)::BIGINT AS up,
                                sum(s.down)::BIGINT AS down,
                                sum(s.up + s.down)::BIGINT AS traffic,
                                round(100e0 * sum(s.up + s.down) / nullif(any_value(t.total), 0), 2) AS traffic_pct
                         FROM node_site_day s, t WHERE s.node = {node} GROUP BY s.site"
                    ),
                    format!("{by} DESC, site"),
                ),
            }
        }
        ReportKind::Services => {
            no_node(kind, opts)?;
            let by = order(by, BY_VOLUME)?;
            (
                &["service_day"],
                "WITH t AS (SELECT sum(up + down) AS total, count(DISTINCT dt) AS days FROM service_day)
                 SELECT s.service,
                        any_value(s.category) AS category,
                        round(sum(s.users) / any_value(t.days), 1) AS users_per_day,
                        max(s.users) AS users_peak,
                        sum(s.conns)::BIGINT AS conns,
                        sum(s.up)::BIGINT AS up,
                        sum(s.down)::BIGINT AS down,
                        sum(s.up + s.down)::BIGINT AS traffic,
                        round(100e0 * sum(s.up + s.down) / nullif(any_value(t.total), 0), 2) AS traffic_pct
                 FROM service_day s, t GROUP BY s.service"
                    .to_string(),
                format!("{by} DESC, service"),
            )
        }
        ReportKind::Outbounds => {
            let by = order(by, &[("traffic", "traffic"), ("conns", "conns")])?;
            let filter = node
                .map(|n| format!("WHERE node = {n}"))
                .unwrap_or_default();
            (
                &["outbound_day"],
                format!(
                    "WITH o AS (SELECT * FROM outbound_day {filter}),
                          t AS (SELECT sum(up + down) AS total FROM o)
                     SELECT o.outbound,
                            count(DISTINCT o.node) AS nodes,
                            sum(o.conns)::BIGINT AS conns,
                            round(100e0 * coalesce(sum(o.conns) FILTER (o.network = 'udp'), 0) / nullif(sum(o.conns), 0), 1)
                                AS udp_pct,
                            sum(o.up)::BIGINT AS up,
                            sum(o.down)::BIGINT AS down,
                            sum(o.up + o.down)::BIGINT AS traffic,
                            round(100e0 * sum(o.up + o.down) / nullif(any_value(t.total), 0), 2) AS traffic_pct
                     FROM o, t GROUP BY o.outbound"
                ),
                format!("{by} DESC, outbound"),
            )
        }
        ReportKind::Nodes => {
            no_node(kind, opts)?;
            let by = order(
                by,
                &[
                    ("traffic", "traffic"),
                    ("conns", "conns"),
                    ("silent", "silent_pct"),
                ],
            )?;
            (
                &["node_hour", "node_duration_day"],
                "WITH t AS (SELECT sum(up + down) AS total FROM node_hour),
                      a AS (
                          SELECT h.node,
                                 max(h.users) AS users_peak_hour,
                                 sum(h.conns)::BIGINT AS conns,
                                 round(100e0 * sum(h.udp_conns) / nullif(sum(h.conns), 0), 1) AS udp_pct,
                                 round(100e0 * sum(h.silent) / nullif(sum(h.conns - h.udp_conns), 0), 1) AS silent_pct,
                                 round(sum(h.seconds) / nullif(sum(h.conns), 0), 1) AS avg_seconds,
                                 sum(h.up)::BIGINT AS up,
                                 sum(h.down)::BIGINT AS down,
                                 sum(h.up + h.down)::BIGINT AS traffic,
                                 round(100e0 * sum(h.up + h.down) / nullif(any_value(t.total), 0), 2) AS traffic_pct
                          FROM node_hour h, t GROUP BY h.node
                      ),
                      hist AS (SELECT node, bucket, sum(conns) AS n FROM node_duration_day GROUP BY node, bucket),
                      cum AS (
                          SELECT node, bucket,
                                 sum(n) OVER (PARTITION BY node ORDER BY bucket) AS running,
                                 sum(n) OVER (PARTITION BY node) AS total
                          FROM hist
                      ),
                      q AS (
                          SELECT node,
                                 min(bucket) FILTER (running >= 0.5 * total) AS b50,
                                 min(bucket) FILTER (running >= 0.9 * total) AS b90
                          FROM cum GROUP BY node
                      )
                 SELECT a.node, a.users_peak_hour, a.conns, a.udp_pct, a.silent_pct,
                        round(0.1 * pow(2, (q.b50 - 0.5) / 4), 1) AS p50_seconds,
                        round(0.1 * pow(2, (q.b90 - 0.5) / 4), 1) AS p90_seconds,
                        a.avg_seconds, a.up, a.down, a.traffic, a.traffic_pct
                 FROM a LEFT JOIN q ON q.node = a.node"
                    .to_string(),
                format!("{by} DESC NULLS LAST, node"),
            )
        }
        ReportKind::Hours => {
            order(by, &[("hour", "hour")])?;
            match node {
                None => (
                    &["hour_day"],
                    "SELECT hour, round(avg(users))::BIGINT AS users_per_day, round(avg(conns))::BIGINT AS conns_per_day,
                            round(avg(up + down))::BIGINT AS traffic_per_day
                     FROM hour_day GROUP BY hour"
                        .to_string(),
                    "hour".to_string(),
                ),
                Some(node) => (
                    &["node_hour"],
                    format!(
                        "SELECT hour, round(avg(users))::BIGINT AS users_per_day, round(avg(conns))::BIGINT AS conns_per_day,
                                round(avg(up + down))::BIGINT AS traffic_per_day,
                                round(100e0 * sum(silent) / nullif(sum(conns - udp_conns), 0), 1) AS silent_pct
                         FROM node_hour WHERE node = {node} GROUP BY hour"
                    ),
                    "hour".to_string(),
                ),
            }
        }
        ReportKind::Users => {
            no_node(kind, opts)?;
            let by = order(
                by,
                &[
                    ("traffic", "traffic"),
                    ("conns", "conns"),
                    ("sites", "sites"),
                    ("sources", "source_nets"),
                    ("silent", "silent"),
                ],
            )?;
            (
                &["user_day"],
                "SELECT u.user_id,
                        count(*) AS active_days,
                        sum(u.conns)::BIGINT AS conns,
                        sum(u.up)::BIGINT AS up,
                        sum(u.down)::BIGINT AS down,
                        sum(u.up + u.down)::BIGINT AS traffic,
                        max(u.sites) AS sites,
                        max(u.source_nets) AS source_nets,
                        max(u.source_ips) AS source_ips,
                        max(u.nodes) AS nodes,
                        sum(u.silent)::BIGINT AS silent,
                        round(100e0 * sum(u.silent) / nullif(sum(u.conns - u.udp_conns), 0), 1) AS silent_pct
                 FROM user_day u GROUP BY u.user_id"
                    .to_string(),
                format!("{by} DESC, user_id"),
            )
        }
        ReportKind::Sources => {
            no_node(kind, opts)?;
            let by = order(
                by,
                &[
                    ("users", "users_peak"),
                    ("traffic", "traffic"),
                    ("conns", "conns"),
                ],
            )?;
            (
                &["source_day"],
                "WITH t AS (SELECT count(DISTINCT dt) AS days FROM source_day)
                 SELECT s.net,
                        round(sum(s.users) / any_value(t.days), 1) AS users_per_day,
                        max(s.users) AS users_peak,
                        sum(s.conns)::BIGINT AS conns,
                        sum(s.up + s.down)::BIGINT AS traffic
                 FROM source_day s, t GROUP BY s.net"
                    .to_string(),
                format!("{by} DESC, net"),
            )
        }
        ReportKind::Ports => {
            no_node(kind, opts)?;
            let by = order(by, BY_VOLUME)?;
            (
                &["port_day"],
                "WITH t AS (SELECT sum(up + down) AS total FROM port_day)
                 SELECT p.network, p.port,
                        max(p.users) AS users_peak,
                        sum(p.conns)::BIGINT AS conns,
                        sum(p.up)::BIGINT AS up,
                        sum(p.down)::BIGINT AS down,
                        sum(p.up + p.down)::BIGINT AS traffic,
                        round(100e0 * sum(p.up + p.down) / nullif(any_value(t.total), 0), 2) AS traffic_pct
                 FROM port_day p, t GROUP BY p.network, p.port"
                    .to_string(),
                format!("{by} DESC, port, network"),
            )
        }
    };
    Ok((
        datasets,
        format!(
            "SELECT * FROM ({inner}) ORDER BY {order} LIMIT {}",
            opts.limit
        ),
    ))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn host_patterns() {
        assert_eq!(like_pattern("google"), "%google%");
        assert_eq!(like_pattern("*.google.com"), "%.google.com");
        assert_eq!(like_pattern("a_b%"), "%a\\_b\\%%");
    }

    #[test]
    fn nested_types_are_cast_before_printing() {
        for kind in [
            "BIGINT",
            "VARCHAR",
            "DECIMAL(9,1)",
            "TIMESTAMP WITH TIME ZONE",
            "DATE",
        ] {
            assert!(prints_natively(kind), "{kind}");
        }
        for kind in [
            "BIGINT[]",
            "DECIMAL(9,1)[]",
            "STRUCT(a INTEGER)",
            "MAP(VARCHAR, BIGINT)",
            "INTERVAL",
            "BLOB",
            "TIME",
        ] {
            assert!(!prints_natively(kind), "{kind}");
        }
    }

    #[test]
    fn order_by_is_validated() {
        let allowed = [("traffic", "traffic"), ("users", "users_peak")];
        assert_eq!(order(None, &allowed).unwrap(), "traffic");
        assert_eq!(order(Some("users"), &allowed).unwrap(), "users_peak");
        assert!(order(Some("users; DROP"), &allowed).is_err());
    }
}
