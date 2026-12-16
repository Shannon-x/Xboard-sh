//! 一天的访问明细汇总成访问分析的 5 张表。逐条移植面板的 `AccessStatAccumulator`（PHP），口径、上限、
//! 截断和并列时的先后都照它来：同样的输入按同样的顺序喂，两边结果逐行相同。
//!
//! 和 PHP 版不一样的只是存法：域名、来源 IP、网段、出站、节点在第一次见到时编号（编号的先后就是 PHP 数组里
//! 键的先后），按编号存，集合用 roaring 位图。
//!
//! 明细行：user  start  seconds  tcp|udp  host  port  outbound  source  up  down  finished

use std::collections::BTreeMap;

use anyhow::{Result, bail};
use indexmap::IndexMap;
use roaring::RoaringBitmap;
use rustc_hash::{FxBuildHasher, FxHashMap, FxHashSet};
use serde::{Deserialize, Serialize};

use crate::classify::{self, Classifier};
use crate::php;

/// 状态的格式版本：改了下面存盘的结构就加一，旧状态会被当成没有、整天重算一次。
pub const STATE_FORMAT: u32 = 1;

pub const OTHER: &str = "(other)";
pub const UNSORTED: &str = "(未归类)";
const SILENT_SECONDS: f64 = 600.0;
const TAIL_BYTES: u64 = 16 * 1024 * 1024;
const MAX_SITES: usize = 3000;
const SITES_PER_NODE: usize = 200;
const MAX_PORTS: usize = 300;
const SITE_USER_SITES: usize = 500;
const SITE_USER_TOP: usize = 20;
const SHARED_SOURCE_USERS: usize = 2;
const MAX_SHARED_NETS: usize = 2000;
const MAX_SHARED_IPS: usize = 5000;
const SOURCE_USER_IDS: usize = 50;
const SET_CAP: usize = 2000;
const COLUMNS: usize = 11;
pub const PAIR_CAP: u64 = 1_500_000;
/// 域名 → 站点的缓存最多留这么多条（只是缓存，清掉不影响结果）。
const CACHE_CAP: usize = 200_000;

type IndexFx<K, V> = IndexMap<K, V, FxBuildHasher>;

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Day {
    records: u64,
    conns: u64,
    udp: u64,
    silent: u64,
    up: u64,
    down: u64,
    seconds: f64,
    users: RoaringBitmap,
    /// 网段编号
    nets: RoaringBitmap,
    dur: BTreeMap<i64, u64>,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Hour {
    conns: u64,
    up: u64,
    down: u64,
    users: RoaringBitmap,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Out {
    conns: u64,
    udp: u64,
    up: u64,
    down: u64,
    users: RoaringBitmap,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
struct User {
    conns: u64,
    udp: u64,
    silent: u64,
    up: u64,
    down: u64,
    seconds: f64,
    ports: FxHashSet<i64>,
    high: u32,
    /// 来源 IP 编号
    ips: FxHashSet<u32>,
    nets: FxHashSet<u32>,
    nodes: FxHashSet<u32>,
    hours: [u64; 24],
    /// 站点序号 => (上下行, 连接数)。PHP 版的 userBytes / userConns
    sites: FxHashMap<u32, (u64, u64)>,
}

/// 字符串第一次见到时编号。
#[derive(Debug, Clone, Default, Serialize, Deserialize)]
struct Interner {
    names: Vec<String>,
    #[serde(skip)]
    ids: FxHashMap<Box<[u8]>, u32>,
}

impl Interner {
    fn rebuild(&mut self) {
        self.ids = self
            .names
            .iter()
            .enumerate()
            .map(|(i, n)| (n.as_bytes().into(), i as u32))
            .collect();
    }

    /// (编号, 是不是新的)
    fn intern(&mut self, key: &[u8]) -> (u32, bool) {
        if let Some(&id) = self.ids.get(key) {
            return (id, false);
        }
        let id = self.names.len() as u32;
        self.names.push(php::text(key));
        self.ids.insert(key.into(), id);
        (id, true)
    }

    fn name(&self, id: u32) -> &str {
        &self.names[id as usize]
    }
}

/// 一个节点自己的累计。增量时每个节点一份，存在节点自己的状态文件里。
#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct NodeState {
    format: u32,
    day: Day,
    hours: BTreeMap<u8, Hour>,
    /// 出站编号 => 合计（按第一次出现的先后）
    out: IndexFx<u32, Out>,
    /// 站点序号 => [连接, silent, 上行, 下行]（按第一次出现的先后）
    sites: IndexFx<u32, [u64; 4]>,
    /// 用户 => 站点序号
    site_users: FxHashMap<u32, RoaringBitmap>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct DayRow {
    pub node_type: String,
    pub node_id: i64,
    pub records: u64,
    pub conns: u64,
    pub udp_conns: u64,
    pub silent: u64,
    pub users: u64,
    pub up: u64,
    pub down: u64,
    pub seconds: i64,
    pub sites: u64,
    pub source_nets: u64,
    pub durations: String,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct HourRow {
    pub hour: u8,
    pub node_type: String,
    pub node_id: i64,
    pub users: u64,
    pub conns: u64,
    pub up: u64,
    pub down: u64,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct RankRow {
    pub kind: String,
    pub node_type: String,
    pub node_id: i64,
    pub name: String,
    pub label: Option<String>,
    pub users: u64,
    pub conns: u64,
    pub udp_conns: u64,
    pub silent: u64,
    pub up: u64,
    pub down: u64,
    pub extra: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct UserRow {
    pub user_id: u32,
    pub conns: u64,
    pub udp_conns: u64,
    pub silent: u64,
    pub up: u64,
    pub down: u64,
    pub seconds: i64,
    pub sites: u64,
    pub ports: u64,
    pub source_ips: u64,
    pub source_nets: u64,
    pub nodes: u64,
    pub hour_bytes: String,
}

#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct SiteUserRow {
    pub site: String,
    pub user_id: u32,
    pub conns: u64,
    pub bytes: u64,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct NodeRows {
    pub day: Option<DayRow>,
    pub hour: Vec<HourRow>,
    pub rank: Vec<RankRow>,
}

/// 5 张表的行（不含 dt），键名和面板的表一样。
#[derive(Debug, Clone, Default, PartialEq, Serialize, Deserialize)]
pub struct Tables {
    pub day: Vec<DayRow>,
    pub rank: Vec<RankRow>,
    pub hour: Vec<HourRow>,
    pub user: Vec<UserRow>,
    pub site_user: Vec<SiteUserRow>,
}

/// 全站的累计（节点自己的累计不在这里，由 `close_node()` 交出）。
#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Global {
    format: u32,
    records: u64,
    all: Day,
    hours_all: BTreeMap<u8, Hour>,
    /// 下标是出站编号：编号的先后就是第一次出现的先后
    out_all: Vec<Out>,
    outbounds: Interner,
    /// 站点 => 序号。序号 0 留给「(other)」
    site_idx: FxHashMap<String, u32>,
    /// 序号 => 站点；已经并进 (other) 的是 None
    site_names: Vec<Option<String>>,
    site_up: Vec<u64>,
    site_down: Vec<u64>,
    site_silent: Vec<u64>,
    pairs: u64,
    folded: u64,
    pair_cap: u64,
    /// 端口 => [连接, UDP, silent, 上行, 下行]
    ports: IndexFx<i64, [u64; 5]>,
    sources: Interner,
    /// 来源 IP 编号 => 网段编号
    source_net: Vec<u32>,
    nets: Interner,
    /// 网段编号 => 用户 => 上下行（编号的先后就是第一次出现的先后）
    net_bytes: Vec<IndexFx<u32, u64>>,
    /// 网段编号 => [连接数, 上行, 下行]
    net_totals: Vec<[u64; 3]>,
    /// 来源 IP 编号 => 用户 => 上下行
    ip_users: Vec<IndexFx<u32, u64>>,
    users: IndexFx<u32, User>,
    node_names: Interner,
    node_rows: IndexFx<String, NodeRows>,
}

pub struct Accumulator<'a> {
    classifier: &'a Classifier,
    g: Global,
    node: Option<(String, u32)>,
    n: NodeState,
    /// 域名 => 站点序号
    site_of: FxHashMap<Box<[u8]>, u32>,
}

impl<'a> Accumulator<'a> {
    pub fn new(classifier: &'a Classifier, pair_cap: Option<u64>) -> Self {
        let g = Global {
            format: STATE_FORMAT,
            site_names: vec![None],
            site_up: vec![0],
            site_down: vec![0],
            site_silent: vec![0],
            pair_cap: pair_cap.unwrap_or(PAIR_CAP),
            ..Global::default()
        };
        Self::with_global(classifier, g)
    }

    fn with_global(classifier: &'a Classifier, g: Global) -> Self {
        Self {
            classifier,
            g,
            node: None,
            n: NodeState::default(),
            site_of: FxHashMap::default(),
        }
    }

    /// 从 `export_state()` 存下的状态接着算。
    pub fn from_state(classifier: &'a Classifier, mut g: Global) -> Result<Self> {
        if g.format != STATE_FORMAT {
            bail!("访问分析：存盘的汇总状态格式不对");
        }
        g.outbounds.rebuild();
        g.sources.rebuild();
        g.nets.rebuild();
        g.node_names.rebuild();
        Ok(Self::with_global(classifier, g))
    }

    pub fn records(&self) -> u64 {
        self.g.records
    }

    pub fn current_node(&self) -> Option<&str> {
        self.node.as_ref().map(|(n, _)| n.as_str())
    }

    /// 这个节点结过行（它的状态在外面，接着喂要先 `open_node()` 放回来）。
    pub fn has_node(&self, node: &str) -> bool {
        self.g.node_rows.contains_key(node)
    }

    /// 并入一段解压后的明细。换了节点就先把上一个节点结成行，它的状态随之丢掉。
    pub fn feed(&mut self, text: &[u8], node: &str, hour: i64) -> Result<()> {
        if self.current_node() != Some(node) {
            if self.g.node_rows.contains_key(node) {
                bail!(
                    "访问分析：节点 {node} 已经结过行，要接着喂先用 open_node() 把它的状态放回来"
                );
            }
            self.open_node(node, None)?;
        }
        let node_id = self.node.as_ref().map(|(_, id)| *id).unwrap_or(0);
        let hour = hour.clamp(0, 23) as u8;
        for line in text.split(|&b| b == b'\n') {
            if !line.is_empty() {
                self.line(line, node_id, hour);
            }
        }
        if self.g.pairs > self.g.pair_cap {
            self.fold_tail();
        }
        Ok(())
    }

    fn line(&mut self, line: &[u8], node_id: u32, hour: u8) {
        let mut cols: [&[u8]; COLUMNS] = [&[]; COLUMNS];
        let mut count = 0;
        for part in line.split(|&b| b == b'\t') {
            if count < COLUMNS {
                cols[count] = part;
            }
            count += 1;
        }
        if count != COLUMNS {
            return;
        }
        let uid = php::int(cols[0]);
        // 用户 ID 是 v2_user 的 int 列，放得进 u32
        if uid <= 0 || uid > i64::from(u32::MAX) {
            return;
        }
        let uid = uid as u32;
        self.g.records += 1;
        let seconds = php::float(cols[2]).max(0.0);
        let udp = cols[3] == b"udp";
        let port = php::int(cols[5]);
        let outbound: &[u8] = if cols[6].is_empty() { b"-" } else { cols[6] };
        let up = php::int(cols[8]).max(0) as u64;
        let down = php::int(cols[9]).max(0) as u64;
        let bytes = up + down;
        let finished = cols[10] == b"1";
        let silent = finished && !udp && down == 0 && seconds < SILENT_SECONDS;
        let conn = u64::from(finished);
        let udp_conn = u64::from(finished && udp);
        let silent_conn = u64::from(silent);
        let bucket = if finished { bucket(seconds) } else { 0 };

        let idx = match self.site_of.get(cols[4]) {
            Some(&idx) => idx,
            None => self.site_index(cols[4]),
        };
        let (src, new_src) = self.g.sources.intern(cols[7]);
        let net = if new_src {
            let name = classify::prefix(self.g.sources.name(src));
            let (net, new_net) = self.g.nets.intern(name.as_bytes());
            if new_net {
                self.g.net_bytes.push(IndexFx::default());
                self.g.net_totals.push([0; 3]);
            }
            self.g.source_net.push(net);
            self.g.ip_users.push(IndexFx::default());
            net
        } else {
            self.g.source_net[src as usize]
        };
        let (out, new_out) = self.g.outbounds.intern(outbound);
        if new_out {
            self.g.out_all.push(Out::default());
        }

        // 全站和当前节点各记一份：当天合计、各小时、各出站
        let g = &mut self.g;
        let n = &mut self.n;
        for d in [&mut g.all, &mut n.day] {
            d.records += 1;
            d.up += up;
            d.down += down;
            d.users.insert(uid);
            d.nets.insert(net);
            if finished {
                d.conns += 1;
                d.seconds += seconds;
                *d.dur.entry(bucket).or_insert(0) += 1;
                d.udp += udp_conn;
                d.silent += silent_conn;
            }
        }
        for h in [
            g.hours_all.entry(hour).or_default(),
            n.hours.entry(hour).or_default(),
        ] {
            h.conns += conn;
            h.up += up;
            h.down += down;
            h.users.insert(uid);
        }
        for o in [&mut g.out_all[out as usize], n.out.entry(out).or_default()] {
            o.conns += conn;
            o.udp += udp_conn;
            o.up += up;
            o.down += down;
            o.users.insert(uid);
        }

        let u = g.users.entry(uid).or_insert_with(|| User {
            hours: [0; 24],
            ..User::default()
        });
        match u.sites.get_mut(&idx) {
            Some(pair) => {
                pair.0 += bytes;
                pair.1 += conn;
            }
            None => {
                u.sites.insert(idx, (bytes, conn));
                g.pairs += 1;
            }
        }
        let i = idx as usize;
        g.site_up[i] += up;
        g.site_down[i] += down;
        g.site_silent[i] += silent_conn;

        let s = n.sites.entry(idx).or_insert([0; 4]);
        s[0] += conn;
        s[1] += silent_conn;
        s[2] += up;
        s[3] += down;
        n.site_users.entry(uid).or_default().insert(idx);

        let p = g.ports.entry(port).or_insert([0; 5]);
        p[0] += conn;
        p[1] += udp_conn;
        p[2] += silent_conn;
        p[3] += up;
        p[4] += down;

        *g.net_bytes[net as usize].entry(uid).or_insert(0) += bytes;
        let t = &mut g.net_totals[net as usize];
        t[0] += conn;
        t[1] += up;
        t[2] += down;
        *g.ip_users[src as usize].entry(uid).or_insert(0) += bytes;

        u.up += up;
        u.down += down;
        u.hours[hour as usize] += bytes;
        u.nodes.insert(node_id);
        if u.ips.len() < SET_CAP {
            u.ips.insert(src);
        }
        if u.nets.len() < SET_CAP {
            u.nets.insert(net);
        }
        // 用过的端口：1024 以下的全记，高位端口每人最多记 SET_CAP 个
        if !u.ports.contains(&port) && (port < 1024 || (u.high as usize) < SET_CAP) {
            u.ports.insert(port);
            u.high += u32::from(port >= 1024);
        }
        if finished {
            u.conns += 1;
            u.seconds += seconds;
            u.udp += udp_conn;
            u.silent += silent_conn;
        }
    }

    /// 域名对应的站点序号（没见过的站点现给一个）。
    fn site_index(&mut self, host: &[u8]) -> u32 {
        let site = self.classifier.site(&php::text(host));
        let idx = match self.g.site_idx.get(&site) {
            Some(&idx) => idx,
            None => {
                let idx = self.g.site_names.len() as u32;
                self.g.site_idx.insert(site.clone(), idx);
                self.g.site_names.push(Some(site));
                self.g.site_up.push(0);
                self.g.site_down.push(0);
                self.g.site_silent.push(0);
                idx
            }
        };
        if self.site_of.len() >= CACHE_CAP {
            self.site_of.clear();
        }
        self.site_of.insert(host.into(), idx);
        idx
    }

    /// 每个站点有几个用户（下标是站点序号）。
    fn site_user_counts(&self) -> Vec<u64> {
        let mut counts = vec![0u64; self.g.site_names.len()];
        for u in self.g.users.values() {
            for &idx in u.sites.keys() {
                counts[idx as usize] += 1;
            }
        }
        counts
    }

    /// 组合太多时的保险：把只有一个用户、流量也很小的站点提前并进「(other)」（序号 0）。
    fn fold_tail(&mut self) {
        let counts = self.site_user_counts();
        let g = &mut self.g;
        let mut fold = FxHashSet::default();
        for (idx, &users) in counts.iter().enumerate() {
            if idx > 0
                && (users as usize) < SHARED_SOURCE_USERS
                && g.site_names[idx].is_some()
                && g.site_up[idx] + g.site_down[idx] < TAIL_BYTES
            {
                fold.insert(idx as u32);
            }
        }
        for u in g.users.values_mut() {
            let mut bytes = 0;
            let mut conns = 0;
            let mut moved = 0u64;
            u.sites.retain(|idx, (b, c)| {
                if fold.contains(idx) {
                    bytes += *b;
                    conns += *c;
                    moved += 1;
                    false
                } else {
                    true
                }
            });
            if moved > 0 {
                let had_other = u.sites.contains_key(&0);
                g.pairs -= moved - u64::from(!had_other);
                let other = u.sites.entry(0).or_insert((0, 0));
                other.0 += bytes;
                other.1 += conns;
            }
        }
        for &idx in &fold {
            let i = idx as usize;
            if let Some(name) = g.site_names[i].take() {
                g.site_idx.remove(&name);
            }
            g.site_up[0] += g.site_up[i];
            g.site_down[0] += g.site_down[i];
            g.site_silent[0] += g.site_silent[i];
            g.site_up[i] = 0;
            g.site_down[i] = 0;
            g.site_silent[i] = 0;
        }
        g.folded += fold.len() as u64;
        self.site_of.clear();
        // 并完还是很多（都是真有人看的站点）：放宽上限，免得每个批次都白扫一遍
        if (g.pairs as f64) > (g.pair_cap as f64) * 0.8 {
            g.pair_cap *= 2;
        }
    }

    /// 开始（或接着）喂一个节点。`state` 是这个节点上一次 `close_node()` 交出的状态；不给就从零开始。
    pub fn open_node(&mut self, node: &str, state: Option<NodeState>) -> Result<()> {
        if self.current_node() == Some(node) {
            if state.is_some() {
                bail!("访问分析：节点 {node} 正在喂，不能再放一份状态进来");
            }
            return Ok(());
        }
        self.close_node();
        let state = match state {
            Some(s) if s.format != STATE_FORMAT => bail!("访问分析：节点 {node} 的状态格式不对"),
            Some(s) => s,
            None => NodeState {
                format: STATE_FORMAT,
                ..NodeState::default()
            },
        };
        let (id, _) = self.g.node_names.intern(node.as_bytes());
        self.node = Some((node.to_string(), id));
        self.n = state;
        Ok(())
    }

    /// 当前节点喂完了（这一轮）：按它到目前为止的累计结成行（替换它上一次结的行），交出它的状态。
    pub fn close_node(&mut self) -> Option<NodeState> {
        let (node, _) = self.node.take()?;
        let n = std::mem::take(&mut self.n);
        let (node_type, node_id) = split_node(&node);
        let day = day_row(&node_type, node_id, &n.day, n.sites.len() as u64);
        let hour = n
            .hours
            .iter()
            .map(|(&h, v)| hour_row(h, &node_type, node_id, v))
            .collect();
        let mut rank: Vec<RankRow> = n
            .out
            .iter()
            .map(|(&o, v)| outbound_row(&node_type, node_id, self.g.outbounds.name(o), v))
            .collect();

        // 站点：流量最大的 SITES_PER_NODE 个各一行，其余（和已经并进 other 的）并成一行
        let mut bytes: Vec<(u32, u64)> = n.sites.iter().map(|(&i, s)| (i, s[2] + s[3])).collect();
        bytes.sort_by_key(|x| std::cmp::Reverse(x.1));
        let mut top: IndexFx<u32, u64> = IndexFx::default();
        for (idx, _) in bytes {
            if top.len() >= SITES_PER_NODE {
                break;
            }
            if idx > 0 && self.g.site_names[idx as usize].is_some() {
                top.insert(idx, 0);
            }
        }
        let mut other_users = 0;
        for sites in n.site_users.values() {
            let mut in_other = false;
            for idx in sites {
                match top.get_mut(&idx) {
                    Some(c) => *c += 1,
                    None => in_other = true,
                }
            }
            other_users += u64::from(in_other);
        }
        let mut other = [0u64; 4];
        let mut other_sites = 0u64;
        for (idx, s) in &n.sites {
            if top.contains_key(idx) {
                continue;
            }
            other_sites += 1;
            for k in 0..4 {
                other[k] += s[k];
            }
        }
        for (&idx, &users) in &top {
            let s = n.sites[&idx];
            let site = self.g.site_names[idx as usize]
                .as_deref()
                .unwrap_or_default();
            let label = self
                .classifier
                .service(site)
                .map(|(service, _)| service.as_str());
            rank.push(rank_row(
                "site",
                &node_type,
                node_id,
                site,
                label,
                Values {
                    users,
                    conns: s[0],
                    silent: s[1],
                    up: s[2],
                    down: s[3],
                    ..Values::default()
                },
                None,
            ));
        }
        if other_sites > 0 {
            rank.push(rank_row(
                "site",
                &node_type,
                node_id,
                OTHER,
                None,
                Values {
                    users: other_users,
                    conns: other[0],
                    silent: other[1],
                    up: other[2],
                    down: other[3],
                    ..Values::default()
                },
                Some(format!("{{\"sites\":{other_sites}}}")),
            ));
        }
        self.g.node_rows.insert(
            node,
            NodeRows {
                day: Some(day),
                hour,
                rank,
            },
        );
        Some(n)
    }

    /// 全站的累计，存盘后用 `from_state()` 接着喂。要先 `close_node()`。
    pub fn export_state(&self) -> Result<&Global> {
        if let Some((node, _)) = &self.node {
            bail!("访问分析：节点 {node} 还没结行，先 close_node() 拿走它的状态再导出");
        }
        Ok(&self.g)
    }

    /// 汇总结果。会先把正在喂的节点结成行（它的状态随之丢掉：增量用的话先自己 `close_node()` 拿走）。
    pub fn rows(&mut self) -> Tables {
        self.close_node();
        let site_users = self.site_user_counts();
        let (sites, services, user_sites, site_top) = self.site_rows(&site_users);
        let g = &self.g;

        let hours: Vec<HourRow> = g
            .hours_all
            .iter()
            .map(|(&h, v)| hour_row(h, "", 0, v))
            .collect();
        let outbounds: Vec<RankRow> = g
            .out_all
            .iter()
            .enumerate()
            .map(|(o, v)| outbound_row("", 0, g.outbounds.name(o as u32), v))
            .collect();
        let distinct_sites = g.site_idx.len() as u64 + g.folded;

        let mut tables = Tables::default();
        if g.records > 0 {
            tables.day.push(day_row("", 0, &g.all, distinct_sites));
            tables
                .day
                .extend(g.node_rows.values().filter_map(|r| r.day.clone()));
        }
        tables.rank = sites;
        tables.rank.extend(services);
        tables.rank.extend(self.port_rows());
        tables.rank.extend(outbounds);
        tables.rank.extend(self.source_rows());
        for r in g.node_rows.values() {
            tables.rank.extend(r.rank.iter().cloned());
        }
        tables.hour = hours;
        for r in g.node_rows.values() {
            tables.hour.extend(r.hour.iter().cloned());
        }
        tables.user = self.user_rows(&user_sites);
        tables.site_user = site_top;
        tables
    }

    /// 全站的站点、服务排行，顺带数出每个用户访问了多少个站点、头部站点上流量最大的用户。
    fn site_rows(
        &self,
        site_users: &[u64],
    ) -> (
        Vec<RankRow>,
        Vec<RankRow>,
        FxHashMap<u32, u64>,
        Vec<SiteUserRow>,
    ) {
        let g = &self.g;
        // 两个以上用户或流量够大的站点各一行（最多 MAX_SITES 个），其余并成「(other)」
        let mut keep: Vec<(u32, u64)> = Vec::new();
        let mut tail_sites = g.folded;
        for (idx, name) in g.site_names.iter().enumerate() {
            if name.is_none() {
                continue;
            }
            let bytes = g.site_up[idx] + g.site_down[idx];
            if site_users[idx] as usize >= SHARED_SOURCE_USERS || bytes >= TAIL_BYTES {
                keep.push((idx as u32, bytes));
            } else {
                tail_sites += 1;
            }
        }
        keep.sort_by_key(|x| std::cmp::Reverse(x.1));
        tail_sites += keep.len().saturating_sub(MAX_SITES) as u64;
        keep.truncate(MAX_SITES);
        let kept: FxHashSet<u32> = keep.iter().map(|&(i, _)| i).collect();
        let top_sites: FxHashSet<u32> =
            keep.iter().take(SITE_USER_SITES).map(|&(i, _)| i).collect();

        // 站点 → 服务；序号 0 和并掉的站点算未归类
        struct Service<'s> {
            category: &'s str,
            sites: u64,
            users: RoaringBitmap,
            conns: u64,
            silent: u64,
            up: u64,
            down: u64,
        }
        let mut service_of: Vec<&str> = Vec::with_capacity(g.site_names.len());
        let mut services: IndexFx<&str, Service> = IndexFx::default();
        for (idx, name) in g.site_names.iter().enumerate() {
            let (service, category) = name
                .as_deref()
                .and_then(|n| self.classifier.service(n))
                .map(|(s, c)| (s.as_str(), c.as_str()))
                .unwrap_or((UNSORTED, ""));
            service_of.push(service);
            let bytes = g.site_up[idx] + g.site_down[idx];
            if name.is_none() && bytes == 0 && site_users[idx] == 0 {
                continue;
            }
            let s = services.entry(service).or_insert_with(|| Service {
                category,
                sites: 0,
                users: RoaringBitmap::new(),
                conns: 0,
                silent: 0,
                up: 0,
                down: 0,
            });
            s.sites += u64::from(name.is_some());
            s.silent += g.site_silent[idx];
            s.up += g.site_up[idx];
            s.down += g.site_down[idx];
        }
        if let Some(s) = services.get_mut(UNSORTED) {
            s.sites += g.folded;
        }

        let mut site_conns: FxHashMap<u32, u64> = FxHashMap::default();
        let mut tail_users = RoaringBitmap::new();
        let mut tail_conns = 0u64;
        let mut user_sites: FxHashMap<u32, u64> = FxHashMap::default();
        let mut top_users: FxHashMap<u32, Vec<(u32, u64)>> = FxHashMap::default();
        for (&uid, u) in &g.users {
            let mut own = 0;
            for (&idx, &(bytes, conns)) in &u.sites {
                own += u64::from(g.site_names[idx as usize].is_some());
                if let Some(s) = services.get_mut(service_of[idx as usize]) {
                    s.users.insert(uid);
                    s.conns += conns;
                }
                if kept.contains(&idx) {
                    *site_conns.entry(idx).or_insert(0) += conns;
                    if top_sites.contains(&idx) {
                        top_users.entry(idx).or_default().push((uid, bytes));
                    }
                } else {
                    tail_users.insert(uid);
                    tail_conns += conns;
                }
            }
            user_sites.insert(uid, own);
        }

        let mut rows = Vec::with_capacity(keep.len() + 1);
        for &(idx, _) in &keep {
            let i = idx as usize;
            let site = g.site_names[i].as_deref().unwrap_or_default();
            let service = service_of[i];
            rows.push(rank_row(
                "site",
                "",
                0,
                site,
                (service != UNSORTED).then_some(service),
                Values {
                    users: site_users[i],
                    conns: site_conns.get(&idx).copied().unwrap_or(0),
                    silent: g.site_silent[i],
                    up: g.site_up[i],
                    down: g.site_down[i],
                    ..Values::default()
                },
                None,
            ));
        }
        if tail_sites > 0 {
            let (mut silent, mut up, mut down) = (0, 0, 0);
            for idx in 0..g.site_names.len() {
                if !kept.contains(&(idx as u32)) {
                    silent += g.site_silent[idx];
                    up += g.site_up[idx];
                    down += g.site_down[idx];
                }
            }
            rows.push(rank_row(
                "site",
                "",
                0,
                OTHER,
                None,
                Values {
                    users: tail_users.len(),
                    conns: tail_conns,
                    silent,
                    up,
                    down,
                    ..Values::default()
                },
                Some(format!("{{\"sites\":{tail_sites}}}")),
            ));
        }

        let service_rows = services
            .iter()
            .map(|(name, v)| {
                rank_row(
                    "service",
                    "",
                    0,
                    name,
                    (!v.category.is_empty()).then_some(v.category),
                    Values {
                        users: v.users.len(),
                        conns: v.conns,
                        silent: v.silent,
                        up: v.up,
                        down: v.down,
                        ..Values::default()
                    },
                    Some(format!("{{\"sites\":{}}}", v.sites)),
                )
            })
            .collect();

        let mut site_top = Vec::new();
        for &(idx, _) in keep.iter().take(SITE_USER_SITES) {
            let Some(users) = top_users.get_mut(&idx) else {
                continue;
            };
            users.sort_by_key(|x| std::cmp::Reverse(x.1));
            let site = g.site_names[idx as usize].as_deref().unwrap_or_default();
            for &(uid, bytes) in users.iter().take(SITE_USER_TOP) {
                let conns = g.users[&uid].sites.get(&idx).map(|p| p.1).unwrap_or(0);
                site_top.push(SiteUserRow {
                    site: site.to_string(),
                    user_id: uid,
                    conns,
                    bytes,
                });
            }
        }
        (rows, service_rows, user_sites, site_top)
    }

    fn port_rows(&self) -> Vec<RankRow> {
        let g = &self.g;
        // 每个端口有几个用户：从各用户用过的端口里数（高位端口每人只记前 SET_CAP 个）
        let mut port_users: FxHashMap<i64, u64> = FxHashMap::default();
        for u in g.users.values() {
            for &port in &u.ports {
                *port_users.entry(port).or_insert(0) += 1;
            }
        }
        let mut bytes: Vec<(i64, u64)> = g.ports.iter().map(|(&p, v)| (p, v[3] + v[4])).collect();
        bytes.sort_by_key(|x| std::cmp::Reverse(x.1));
        let total = bytes.len();
        bytes.truncate(MAX_PORTS);
        let kept: FxHashSet<i64> = bytes.iter().map(|&(p, _)| p).collect();
        let mut rows = Vec::with_capacity(bytes.len() + 1);
        for &(port, _) in &bytes {
            let p = g.ports[&port];
            rows.push(rank_row(
                "port",
                "",
                0,
                &port.to_string(),
                None,
                Values {
                    users: port_users.get(&port).copied().unwrap_or(0),
                    conns: p[0],
                    udp_conns: p[1],
                    silent: p[2],
                    up: p[3],
                    down: p[4],
                },
                None,
            ));
        }
        if total > bytes.len() {
            let mut other = [0u64; 5];
            for (port, p) in &g.ports {
                if !kept.contains(port) {
                    for k in 0..5 {
                        other[k] += p[k];
                    }
                }
            }
            let users = g
                .users
                .values()
                .filter(|u| u.ports.iter().any(|p| !kept.contains(p)))
                .count() as u64;
            rows.push(rank_row(
                "port",
                "",
                0,
                OTHER,
                None,
                Values {
                    users,
                    conns: other[0],
                    udp_conns: other[1],
                    silent: other[2],
                    up: other[3],
                    down: other[4],
                },
                Some(format!("{{\"ports\":{}}}", total - bytes.len())),
            ));
        }
        rows
    }

    /// 有两个以上账号的来源网段和来源 IP。
    fn source_rows(&self) -> Vec<RankRow> {
        let g = &self.g;
        let mut rows = Vec::new();
        let top_ids = |users: &IndexFx<u32, u64>| -> String {
            let mut sorted: Vec<(u32, u64)> = users.iter().map(|(&u, &b)| (u, b)).collect();
            sorted.sort_by_key(|x| std::cmp::Reverse(x.1));
            let ids: Vec<u32> = sorted
                .iter()
                .take(SOURCE_USER_IDS)
                .map(|&(u, _)| u)
                .collect();
            serde_json::json!({ "user_ids": ids }).to_string()
        };
        for (net, users) in shared_rows(&g.net_bytes, MAX_SHARED_NETS) {
            let [conns, up, down] = g.net_totals[net];
            rows.push(rank_row(
                "net",
                "",
                0,
                g.nets.name(net as u32),
                None,
                Values {
                    users: users.len() as u64,
                    conns,
                    up,
                    down,
                    ..Values::default()
                },
                Some(top_ids(users)),
            ));
        }
        for (ip, users) in shared_rows(&g.ip_users, MAX_SHARED_IPS) {
            rows.push(rank_row(
                "ip",
                "",
                0,
                g.sources.name(ip as u32),
                None,
                Values {
                    users: users.len() as u64,
                    ..Values::default()
                },
                Some(top_ids(users)),
            ));
        }
        rows
    }

    fn user_rows(&self, user_sites: &FxHashMap<u32, u64>) -> Vec<UserRow> {
        self.g
            .users
            .iter()
            .map(|(&uid, u)| UserRow {
                user_id: uid,
                conns: u.conns,
                udp_conns: u.udp,
                silent: u.silent,
                up: u.up,
                down: u.down,
                seconds: php::round_int(u.seconds),
                sites: user_sites.get(&uid).copied().unwrap_or(0),
                ports: u.ports.len() as u64,
                source_ips: u.ips.len() as u64,
                source_nets: u.nets.len() as u64,
                nodes: (u.nodes.len() as u64).min(65535),
                hour_bytes: serde_json::to_string(&u.hours).unwrap_or_default(),
            })
            .collect()
    }
}

/// 至少两个账号的来源，按账号数、再按流量从多到少，取前 `max` 个（并列时先出现的在前）。
fn shared_rows(list: &[IndexFx<u32, u64>], max: usize) -> Vec<(usize, &IndexFx<u32, u64>)> {
    let mut out: Vec<(usize, &IndexFx<u32, u64>, u64)> = list
        .iter()
        .enumerate()
        .filter(|(_, users)| users.len() >= SHARED_SOURCE_USERS)
        .map(|(i, users)| (i, users, users.values().sum()))
        .collect();
    out.sort_by(|a, b| b.1.len().cmp(&a.1.len()).then(b.2.cmp(&a.2)));
    out.truncate(max);
    out.into_iter().map(|(i, users, _)| (i, users)).collect()
}

/// 连接时长落在哪一格：上沿是 0.1 × 2^(格/4) 秒。和 PHP 的 `ceil(4 * log(max(s, 0.1) * 10, 2))` 一样
/// （PHP 底数是 2 时调的就是 C 的 log2）。
pub fn bucket(seconds: f64) -> i64 {
    (4.0 * (seconds.max(0.1) * 10.0).log2()).ceil() as i64
}

fn split_node(node: &str) -> (String, i64) {
    match node.rfind('-') {
        Some(at) => (node[..at].to_string(), php::int(&node.as_bytes()[at + 1..])),
        None => (node.to_string(), 0),
    }
}

fn day_row(node_type: &str, node_id: i64, d: &Day, sites: u64) -> DayRow {
    DayRow {
        node_type: node_type.to_string(),
        node_id,
        records: d.records,
        conns: d.conns,
        udp_conns: d.udp,
        silent: d.silent,
        users: d.users.len(),
        up: d.up,
        down: d.down,
        seconds: php::round_int(d.seconds),
        sites,
        source_nets: d.nets.len(),
        durations: serde_json::to_string(&d.dur).unwrap_or_else(|_| "{}".into()),
    }
}

fn hour_row(hour: u8, node_type: &str, node_id: i64, h: &Hour) -> HourRow {
    HourRow {
        hour,
        node_type: node_type.to_string(),
        node_id,
        users: h.users.len(),
        conns: h.conns,
        up: h.up,
        down: h.down,
    }
}

fn outbound_row(node_type: &str, node_id: i64, name: &str, o: &Out) -> RankRow {
    rank_row(
        "outbound",
        node_type,
        node_id,
        name,
        None,
        Values {
            users: o.users.len(),
            conns: o.conns,
            udp_conns: o.udp,
            up: o.up,
            down: o.down,
            ..Values::default()
        },
        None,
    )
}

#[derive(Debug, Default, Clone, Copy)]
struct Values {
    users: u64,
    conns: u64,
    udp_conns: u64,
    silent: u64,
    up: u64,
    down: u64,
}

fn rank_row(
    kind: &str,
    node_type: &str,
    node_id: i64,
    name: &str,
    label: Option<&str>,
    v: Values,
    extra: Option<String>,
) -> RankRow {
    RankRow {
        kind: kind.to_string(),
        node_type: node_type.to_string(),
        node_id,
        name: php::truncate_chars(name, 191),
        label: label.map(|l| php::truncate_chars(l, 64)),
        users: v.users,
        conns: v.conns,
        udp_conns: v.udp_conns,
        silent: v.silent,
        up: v.up,
        down: v.down,
        extra,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn buckets_match_php() {
        // 期望值是 PHP 8.3 上 ceil(4 * log(max($s, 0.1) * 10, 2)) 的结果
        let cases = [
            (0.1, 0),
            (0.15, 3),
            (0.2, 4),
            (1.0, 14),
            (std::f64::consts::SQRT_2, 16),
            (2.0, 18),
            (3.3, 21),
            (600.0, 51),
            (12345.678, 68),
            (1e-9, 0),
        ];
        for (s, b) in cases {
            assert_eq!(bucket(s), b, "{s}");
        }
    }

    #[test]
    fn node_names() {
        assert_eq!(split_node("vless-12"), ("vless".into(), 12));
        assert_eq!(split_node("a-b-3"), ("a-b".into(), 3));
        assert_eq!(split_node("plain"), ("plain".into(), 0));
    }

    #[test]
    fn refeeding_a_closed_node_needs_its_state() {
        let c = Classifier::default();
        let mut acc = Accumulator::new(&c, None);
        let line = b"1\t0\t1.5\ttcp\texample.com\t443\tdirect\t1.2.3.4\t10\t20\t1\n";
        acc.feed(line, "vless-1", 3).unwrap();
        acc.feed(line, "vless-2", 3).unwrap();
        assert!(acc.feed(line, "vless-1", 3).is_err());
        assert!(acc.has_node("vless-1"));
    }
}
