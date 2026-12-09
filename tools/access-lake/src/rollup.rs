//! 每天的汇总：从当天的明细算出十一张小表，报表只读这些小表。
//!
//! 口径：
//! - 一天指批次所属的那一天（面板时区），也就是流量上报的那天，和面板的流量统计一致。
//! - `conns` 只数连接结束时的那一行；流量把中途上报的增量也加进来。
//! - `silent` 是连上以后没有收到任何数据就结束的 TCP 连接（时长不到 10 分钟的才算，
//!   更长的连接中途报过流量，最后一行的下行为 0 不说明问题）。

use std::path::{Path, PathBuf};

use anyhow::{Context, Result};
use duckdb::Connection;

use crate::db::{list_literal, quote};
use crate::services::Services;

/// 汇总规则的版本。改了下面任何一条 SQL 的口径就加一，夜间任务会把回看窗口里的日期重算。
pub const VERSION: u32 = 1;

/// 站点、来源网段的长尾并成一行的门槛：不到两个用户、流量也不到这么多。
const TAIL_BYTES: u64 = 16 * 1024 * 1024;
const OTHER: &str = "(other)";
const UNSORTED: &str = "(未归类)";
/// 每个节点留流量最大的这么多个站点。
const SITES_PER_NODE: u32 = 200;

pub struct Rollup {
    pub name: &'static str,
    /// 带用户 ID 的汇总和明细留一样久，其它的可以留得更久。
    pub personal: bool,
    sql: &'static str,
    /// 写文件时的排序。包在外层排，免得列名和聚合前的原始列撞名。
    order: &'static str,
}

pub const ROLLUPS: &[Rollup] = &[
    Rollup {
        name: "day_total",
        personal: false,
        sql: "SELECT count(*) AS records,
                     count(*) FILTER (finished) AS conns,
                     count(DISTINCT user_id) AS users,
                     coalesce(sum(up), 0)::BIGINT AS up,
                     coalesce(sum(down), 0)::BIGINT AS down,
                     count(DISTINCT host) AS hosts,
                     (SELECT count(DISTINCT site) FROM r_host_site) AS sites,
                     count(DISTINCT node) AS nodes,
                     count(DISTINCT source_ip) AS source_ips
              FROM day",
        order: "records",
    },
    Rollup {
        name: "site_day",
        personal: false,
        sql: "WITH tot AS (
                  SELECT site, count(*) AS users, sum(up + down) AS bytes FROM r_site_user GROUP BY site
              ), keep AS (
                  SELECT site FROM tot WHERE users >= 2 OR bytes >= {tail_bytes}
              )
              SELECT coalesce(k.site, {other}) AS site,
                     count(DISTINCT u.site) AS sites,
                     count(DISTINCT u.user_id) AS users,
                     sum(u.conns)::BIGINT AS conns,
                     sum(u.up)::BIGINT AS up,
                     sum(u.down)::BIGINT AS down,
                     sum(u.silent)::BIGINT AS silent,
                     sum(u.seconds)::DOUBLE AS seconds
              FROM r_site_user u LEFT JOIN keep k ON k.site = u.site
              GROUP BY 1",
        order: "up + down DESC, site",
    },
    Rollup {
        name: "service_day",
        personal: false,
        sql: "SELECT coalesce(v.service, {unsorted}) AS service,
                     coalesce(v.category, '') AS category,
                     count(DISTINCT u.site) AS sites,
                     count(DISTINCT u.user_id) AS users,
                     sum(u.conns)::BIGINT AS conns,
                     sum(u.up)::BIGINT AS up,
                     sum(u.down)::BIGINT AS down
              FROM r_site_user u LEFT JOIN services v ON v.site = u.site
              GROUP BY 1, 2",
        order: "up + down DESC, service",
    },
    Rollup {
        name: "node_site_day",
        personal: false,
        sql: "WITH per AS (
                  SELECT d.node, s.site,
                         count(DISTINCT d.user_id) AS users,
                         count(*) FILTER (d.finished) AS conns,
                         sum(d.up)::BIGINT AS up,
                         sum(d.down)::BIGINT AS down
                  FROM day d JOIN r_host_site s ON s.host = d.host
                  GROUP BY d.node, s.site
              ), ranked AS (
                  SELECT *, row_number() OVER (PARTITION BY node ORDER BY up + down DESC, site) AS rk FROM per
              )
              SELECT node, site, users, conns, up, down FROM ranked WHERE rk <= {sites_per_node}",
        order: "node, up + down DESC, site",
    },
    Rollup {
        name: "outbound_day",
        personal: false,
        sql: "SELECT node, coalesce(outbound, '-') AS outbound, network,
                     count(DISTINCT user_id) AS users,
                     count(*) FILTER (finished) AS conns,
                     sum(up)::BIGINT AS up,
                     sum(down)::BIGINT AS down
              FROM day
              GROUP BY ALL",
        order: "node, outbound, network",
    },
    Rollup {
        name: "node_hour",
        personal: false,
        sql: "SELECT node, hour,
                     count(DISTINCT user_id) AS users,
                     count(*) FILTER (finished) AS conns,
                     count(*) FILTER (finished AND network = 'udp') AS udp_conns,
                     count(*) FILTER (finished AND network = 'tcp' AND down = 0 AND seconds < 600) AS silent,
                     sum(up)::BIGINT AS up,
                     sum(down)::BIGINT AS down,
                     coalesce(sum(seconds) FILTER (finished), 0)::DOUBLE AS seconds
              FROM day
              GROUP BY ALL",
        order: "node, hour",
    },
    // 连接时长的分布：每个倍频程分 4 格（相邻两格差 19%），第 bucket 格的上沿是 0.1 × 2^(bucket/4) 秒。
    // 分位数在报表里从合并后的分布算，跨小时、跨天都能直接相加。
    // 不用 approx_quantile：6,000 万行时它在分组聚合里会写出几十 GB 的临时文件。
    Rollup {
        name: "node_duration_day",
        personal: false,
        sql: "SELECT node,
                     CAST(ceil(4 * log2(greatest(seconds::DOUBLE, 0.1) * 10)) AS INTEGER) AS bucket,
                     count(*) AS conns
              FROM day
              WHERE finished
              GROUP BY ALL",
        order: "node, bucket",
    },
    Rollup {
        name: "hour_day",
        personal: false,
        sql: "SELECT hour,
                     count(DISTINCT user_id) AS users,
                     count(*) FILTER (finished) AS conns,
                     sum(up)::BIGINT AS up,
                     sum(down)::BIGINT AS down
              FROM day
              GROUP BY ALL",
        order: "hour",
    },
    Rollup {
        name: "user_day",
        personal: true,
        sql: "WITH a AS (
                  SELECT d.user_id,
                         count(*) FILTER (d.finished) AS conns,
                         count(*) FILTER (d.finished AND d.network = 'udp') AS udp_conns,
                         count(*) FILTER (d.finished AND d.network = 'tcp' AND d.down = 0 AND d.seconds < 600) AS silent,
                         sum(d.up)::BIGINT AS up,
                         sum(d.down)::BIGINT AS down,
                         coalesce(sum(d.seconds) FILTER (d.finished), 0)::DOUBLE AS seconds,
                         count(DISTINCT d.host) AS hosts,
                         count(DISTINCT d.port) AS ports,
                         count(DISTINCT d.source_ip) AS source_ips,
                         count(DISTINCT n.net) AS source_nets,
                         count(DISTINCT d.node) AS nodes
                  FROM day d JOIN r_src_net n ON n.source_ip = d.source_ip
                  GROUP BY d.user_id
              ), s AS (
                  SELECT user_id, count(*) AS sites FROM r_site_user GROUP BY user_id
              )
              SELECT a.user_id, a.conns, a.udp_conns, a.silent, a.up, a.down, a.seconds,
                     s.sites, a.hosts, a.ports, a.source_ips, a.source_nets, a.nodes
              FROM a JOIN s ON s.user_id = a.user_id",
        order: "user_id",
    },
    Rollup {
        name: "source_day",
        personal: false,
        sql: "WITH per AS (
                  SELECT n.net, d.user_id,
                         count(*) FILTER (d.finished) AS conns,
                         sum(d.up)::BIGINT AS up,
                         sum(d.down)::BIGINT AS down
                  FROM day d JOIN r_src_net n ON n.source_ip = d.source_ip
                  GROUP BY n.net, d.user_id
              ), tot AS (
                  SELECT net, count(*) AS users, sum(up + down) AS bytes FROM per GROUP BY net
              )
              SELECT CASE WHEN t.users >= 2 OR t.bytes >= {tail_bytes} THEN p.net ELSE {other} END AS net,
                     count(DISTINCT p.net) AS nets,
                     count(DISTINCT p.user_id) AS users,
                     sum(p.conns)::BIGINT AS conns,
                     sum(p.up)::BIGINT AS up,
                     sum(p.down)::BIGINT AS down
              FROM per p JOIN tot t ON t.net = p.net
              GROUP BY 1",
        order: "users DESC, net",
    },
    Rollup {
        name: "port_day",
        personal: false,
        sql: "WITH per AS (
                  SELECT network, port,
                         count(DISTINCT user_id) AS users,
                         count(*) FILTER (finished) AS conns,
                         sum(up)::BIGINT AS up,
                         sum(down)::BIGINT AS down
                  FROM day
                  GROUP BY ALL
              )
              SELECT * FROM per WHERE users >= 2 OR conns >= 20 OR up + down >= {tail_bytes}",
        order: "up + down DESC, network, port",
    },
];

pub fn find(name: &str) -> Option<&'static Rollup> {
    ROLLUPS.iter().find(|r| r.name == name)
}

/// 用这一天的全部明细算出各张汇总，写成本机的 Parquet 文件。
pub fn build(
    conn: &Connection,
    part_files: &[PathBuf],
    services: &Services,
    out_dir: &Path,
) -> Result<Vec<(&'static str, PathBuf)>> {
    std::fs::create_dir_all(out_dir)?;
    let files: Vec<String> = part_files.iter().map(|p| p.display().to_string()).collect();
    services.register(conn)?;
    conn.execute_batch(&format!(
        "CREATE OR REPLACE TEMP VIEW day AS SELECT * FROM read_parquet({files}, union_by_name = true);
         CREATE OR REPLACE TABLE r_host_site AS
             SELECT host, site_of(host) AS site FROM (SELECT DISTINCT host FROM day);
         CREATE OR REPLACE TABLE r_src_net AS
             SELECT source_ip, net_of(source_ip) AS net FROM (SELECT DISTINCT source_ip FROM day);
         CREATE OR REPLACE TABLE r_site_user AS
             SELECT s.site, d.user_id,
                    count(*) FILTER (d.finished) AS conns,
                    sum(d.up)::BIGINT AS up,
                    sum(d.down)::BIGINT AS down,
                    count(*) FILTER (d.finished AND d.network = 'tcp' AND d.down = 0 AND d.seconds < 600) AS silent,
                    coalesce(sum(d.seconds) FILTER (d.finished), 0)::DOUBLE AS seconds
             FROM day d JOIN r_host_site s ON s.host = d.host
             GROUP BY s.site, d.user_id;",
        files = list_literal(&files),
    ))
    .context("汇总的准备步骤失败")?;

    let mut outputs = Vec::with_capacity(ROLLUPS.len());
    for rollup in ROLLUPS {
        let path = out_dir.join(format!("{}.parquet", rollup.name));
        let sql = rollup
            .sql
            .replace("{tail_bytes}", &TAIL_BYTES.to_string())
            .replace("{other}", &quote(OTHER))
            .replace("{unsorted}", &quote(UNSORTED))
            .replace("{sites_per_node}", &SITES_PER_NODE.to_string());
        conn.execute_batch(&format!(
            "COPY (SELECT * FROM ({sql}) ORDER BY {}) TO {} (FORMAT parquet, COMPRESSION zstd);",
            rollup.order,
            quote(&path.display().to_string())
        ))
        .with_context(|| format!("汇总 {} 算不出来", rollup.name))?;
        outputs.push((rollup.name, path));
    }
    conn.execute_batch(
        "DROP VIEW IF EXISTS day; DROP TABLE IF EXISTS r_host_site; DROP TABLE IF EXISTS r_src_net; \
         DROP TABLE IF EXISTS r_site_user;",
    )?;
    Ok(outputs)
}
