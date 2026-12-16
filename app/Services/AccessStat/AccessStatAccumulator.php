<?php

namespace App\Services\AccessStat;

use App\Services\Abuse\AbuseBatchScan;

/**
 * 把一天的访问记录明细在内存里汇总成访问分析的几张表。一次只管一天：喂完当天到目前为止的批次再 rows()。
 *
 * 两种用法：
 * - 整天重算（AccessStatRollup）：一个节点一个节点地喂，喂完一个节点它的状态就丢掉，内存里只有一个节点。
 * - 增量（AccessStatIncremental）：算到一半的状态存盘（exportState() / fromState()，节点的状态由
 *   openNode() / closeNode() 一个一个地交进交出），下一轮只喂新来的批次。全站的累计都是求和、集合和按用户的字节表，
 *   接着加和一次喂完结果一样；每个节点的行在 closeNode() 时按它到目前为止的累计重新算。
 *
 * 明细行（见 AccessLogBatch）：user  start  seconds  tcp|udp  host  port  outbound  source  up  down  finished
 *
 * 口径（和 tools/access-lake 一致）：
 * - 连接数只数结束时的那一行（finished = 1）；流量把长连接中途上报的增量也加进来。
 * - silent：连上以后没收到任何数据就结束的 TCP 连接，只算时长不到 10 分钟的（更长的连接中途报过流量，
 *   最后一行的下行为 0 不说明问题）。
 * - 时段按批次所在的小时（面板时区），和用户日汇总的小时位图一致。
 * - 连接时长分布：每个倍频程分 4 格，第 b 格的上沿是 0.1 × 2^(b/4) 秒，跨节点、跨天能直接相加。
 */
final class AccessStatAccumulator
{
    /** exportState() 的格式版本：改了里面的结构就加一，存盘的旧状态会被当成没有、整天重算一次 */
    public const STATE_FORMAT = 1;

    public const ALL = '';
    public const OTHER = '(other)';
    public const UNSORTED = '(未归类)';
    public const SILENT_SECONDS = 600;

    /** 站点长尾并成一行的门槛：不到两个用户、流量也不到这么多 */
    public const TAIL_BYTES = 16 * 1024 * 1024;
    /** 全站一天最多留多少个站点 */
    public const MAX_SITES = 3000;
    /** 每个节点留流量最大的这么多个站点 */
    public const SITES_PER_NODE = 200;
    public const MAX_PORTS = 300;
    /** 流量最大的这么多个站点，各记流量最大的前几名用户 */
    public const SITE_USER_SITES = 500;
    public const SITE_USER_TOP = 20;
    /** 来源网段 / 来源 IP 上至少几个账号才记 */
    public const SHARED_SOURCE_USERS = 2;
    public const MAX_SHARED_NETS = 2000;
    public const MAX_SHARED_IPS = 5000;
    /** 来源网段 / IP 上记下的账号最多几个 */
    public const SOURCE_USER_IDS = 50;
    /** 每个用户每种集合最多记多少个成员（扫描的人会连几万个端口） */
    private const SET_CAP = 2000;

    private const COLUMNS = 11;
    private const EMPTY_HOUR = ['conns' => 0, 'up' => 0, 'down' => 0, 'users' => []];
    private const EMPTY_OUTBOUND = ['conns' => 0, 'udp' => 0, 'up' => 0, 'down' => 0, 'users' => []];
    /** 站点 × 用户的组合到了这么多，就把只有一个用户、流量很小的站点先并进「(other)」，免得被扫描的人撑爆内存 */
    private const PAIR_CAP = 1500000;
    /** 域名 → 站点、来源 IP → 网段的缓存各留多少条 */
    private const CACHE_CAP = 200000;

    // —— 全站的累计 ——
    /** @var array<string,mixed> */
    private array $all;
    /** @var array<int,array<string,mixed>> 小时 => 合计 */
    private array $hoursAll = [];
    /** @var array<string,array<string,mixed>> 出站 => 合计 */
    private array $outAll = [];
    /** @var array<string,int> 站点 => 序号。序号 0 留给「(other)」 */
    private array $siteIdx = [];
    /** @var array<int,?string> 序号 => 站点；已经并进 (other) 的是 null */
    private array $siteNames = [null];
    /** @var int[] 以站点序号为下标 */
    private array $siteUp = [0];
    /** @var int[] */
    private array $siteDown = [0];
    /** @var int[] */
    private array $siteSilent = [0];
    /**
     * @var array<int,array<int,int>> 用户 => 站点序号 => 上下行合计。
     * 外层按用户（几千个）而不是按站点（长尾有几十万个）：每个小数组有固定开销，这样省一半以上的内存
     */
    private array $userBytes = [];
    /** @var array<int,array<int,int>> 用户 => 站点序号 => 连接数 */
    private array $userConns = [];
    /** 站点 × 用户的组合数 */
    private int $pairs = 0;
    /** 提前并进 (other) 的站点个数 */
    private int $folded = 0;
    private int $pairCap;
    /** @var array<int,array{0:int,1:int,2:int,3:int,4:int}> 端口 => [连接, UDP, silent, 上行, 下行] */
    private array $ports = [];
    /** @var array<string,array<int,int>> 来源网段 => 用户 => 上下行 */
    private array $netBytes = [];
    /** @var array<string,array{0:int,1:int,2:int}> 来源网段 => [连接数, 上行, 下行] */
    private array $netTotals = [];
    /** @var array<string,array<int,int>> 来源 IP => 用户 => 上下行（只用来排账号的先后） */
    private array $ipUsers = [];
    /** @var array<int,array<string,mixed>> 用户 => 合计 */
    private array $users = [];

    // —— 当前节点的累计：只有正在喂的这一个节点在内存里，换节点时结成行、交出状态（closeNode） ——
    private ?string $node = null;
    /** @var array<string,mixed> */
    private array $nDay;
    /** @var array<int,array<string,mixed>> */
    private array $nHours = [];
    /** @var array<string,array<string,mixed>> */
    private array $nOut = [];
    /** @var array<int,array{0:int,1:int,2:int,3:int}> 站点序号 => [连接, silent, 上行, 下行] */
    private array $nSites = [];
    /** @var array<int,array<int,true>> 用户 => 站点序号 */
    private array $nSiteUsers = [];
    /**
     * 各节点结好的行（最近一次 closeNode() 时的累计）。这里有的节点状态已经交出去了：再喂它要先 openNode() 把状态放回来。
     *
     * @var array<string,array{day:array<string,mixed>,hour:list<array<string,mixed>>,rank:list<array<string,mixed>>}>
     */
    private array $nodeRows = [];

    /** @var array<string,int> 域名 => 站点序号 */
    private array $siteOf = [];
    /** @var array<string,string> */
    private array $netOf = [];

    private int $records = 0;

    public function __construct(private readonly SiteClassifier $classifier, ?int $pairCap = null)
    {
        $this->pairCap = $pairCap ?? self::PAIR_CAP;
        $this->all = self::emptyDay();
        $this->nDay = self::emptyDay();
    }

    private static function emptyDay(): array
    {
        return [
            'records' => 0, 'conns' => 0, 'udp' => 0, 'silent' => 0, 'up' => 0, 'down' => 0,
            'seconds' => 0, 'users' => [], 'nets' => [], 'dur' => [],
        ];
    }

    public function records(): int
    {
        return $this->records;
    }

    /**
     * 并入一段解压后的明细。换了节点就先把上一个节点结成行（closeNode），它的状态随之丢掉：
     * 每个节点自己的排行只在喂它的时候占内存。所以一个节点结过行以后再喂它，要先用 openNode() 把它的状态放回来，
     * 否则会抛错（不然这个节点前面的数就悄悄丢了）。
     *
     * @param string $node "{type}-{id}"
     * @param int $hour 批次所在的小时（面板时区，0–23）
     */
    public function feed(string $text, string $node, int $hour): void
    {
        if ($node !== $this->node) {
            if (isset($this->nodeRows[$node])) {
                throw new \LogicException("访问分析：节点 {$node} 已经结过行，要接着喂先用 openNode() 把它的状态放回来");
            }
            $this->openNode($node);
        }
        $hour = max(0, min(23, $hour));
        foreach (explode("\n", $text) as $line) {
            if ($line === '') {
                continue;
            }
            $cols = explode("\t", $line);
            if (count($cols) !== self::COLUMNS) {
                continue;
            }
            $uid = (int) $cols[0];
            if ($uid <= 0) {
                continue;
            }
            $this->records++;
            $seconds = max(0.0, (float) $cols[2]);
            $udp = $cols[3] === 'udp';
            $host = $cols[4];
            $port = (int) $cols[5];
            $outbound = $cols[6] === '' ? '-' : $cols[6];
            $source = $cols[7];
            $up = max(0, (int) $cols[8]);
            $down = max(0, (int) $cols[9]);
            $bytes = $up + $down;
            $finished = $cols[10] === '1';
            $silent = $finished && !$udp && $down === 0 && $seconds < self::SILENT_SECONDS;
            $conn = $finished ? 1 : 0;
            $udpConn = $finished && $udp ? 1 : 0;
            $silentConn = $silent ? 1 : 0;
            $bucket = $finished ? self::bucket($seconds) : 0;

            $idx = $this->siteOf[$host] ?? $this->siteIndex($host);
            $net = $this->netOf[$source] ?? $this->netOf($source);

            // 全站和当前节点各记一份：当天合计、各小时、各出站
            if (!isset($this->hoursAll[$hour])) {
                $this->hoursAll[$hour] = self::EMPTY_HOUR;
            }
            if (!isset($this->nHours[$hour])) {
                $this->nHours[$hour] = self::EMPTY_HOUR;
            }
            if (!isset($this->outAll[$outbound])) {
                $this->outAll[$outbound] = self::EMPTY_OUTBOUND;
            }
            if (!isset($this->nOut[$outbound])) {
                $this->nOut[$outbound] = self::EMPTY_OUTBOUND;
            }
            $d = &$this->all;
            $h = &$this->hoursAll[$hour];
            $o = &$this->outAll[$outbound];
            for ($pass = 0; $pass < 2; $pass++) {
                $d['records']++;
                $d['up'] += $up;
                $d['down'] += $down;
                $d['users'][$uid] = true;
                $d['nets'][$net] = true;
                if ($finished) {
                    $d['conns']++;
                    $d['seconds'] += $seconds;
                    $d['dur'][$bucket] = ($d['dur'][$bucket] ?? 0) + 1;
                    $d['udp'] += $udpConn;
                    $d['silent'] += $silentConn;
                }
                $h['conns'] += $conn;
                $h['up'] += $up;
                $h['down'] += $down;
                $h['users'][$uid] = true;
                $o['conns'] += $conn;
                $o['udp'] += $udpConn;
                $o['up'] += $up;
                $o['down'] += $down;
                $o['users'][$uid] = true;
                unset($d, $h, $o);
                if ($pass === 0) {
                    $d = &$this->nDay;
                    $h = &$this->nHours[$hour];
                    $o = &$this->nOut[$outbound];
                }
            }

            if (isset($this->userBytes[$uid][$idx])) {
                $this->userBytes[$uid][$idx] += $bytes;
                $this->userConns[$uid][$idx] += $conn;
            } else {
                $this->userBytes[$uid][$idx] = $bytes;
                $this->userConns[$uid][$idx] = $conn;
                $this->pairs++;
            }
            $this->siteUp[$idx] += $up;
            $this->siteDown[$idx] += $down;
            $this->siteSilent[$idx] += $silentConn;

            if (!isset($this->nSites[$idx])) {
                $this->nSites[$idx] = [0, 0, 0, 0];
            }
            $s = &$this->nSites[$idx];
            $s[0] += $conn;
            $s[1] += $silentConn;
            $s[2] += $up;
            $s[3] += $down;
            unset($s);
            $this->nSiteUsers[$uid][$idx] = true;

            if (!isset($this->ports[$port])) {
                $this->ports[$port] = [0, 0, 0, 0, 0];
            }
            $p = &$this->ports[$port];
            $p[0] += $conn;
            $p[1] += $udpConn;
            $p[2] += $silentConn;
            $p[3] += $up;
            $p[4] += $down;
            unset($p);

            $this->netBytes[$net][$uid] = ($this->netBytes[$net][$uid] ?? 0) + $bytes;
            if (!isset($this->netTotals[$net])) {
                $this->netTotals[$net] = [0, 0, 0];
            }
            $n = &$this->netTotals[$net];
            $n[0] += $conn;
            $n[1] += $up;
            $n[2] += $down;
            unset($n);
            $this->ipUsers[$source][$uid] = ($this->ipUsers[$source][$uid] ?? 0) + $bytes;

            if (!isset($this->users[$uid])) {
                $this->users[$uid] = [
                    'conns' => 0, 'udp' => 0, 'silent' => 0, 'up' => 0, 'down' => 0, 'seconds' => 0,
                    'ports' => [], 'high' => 0, 'ips' => [], 'nets' => [], 'nodes' => [], 'hours' => array_fill(0, 24, 0),
                ];
            }
            $u = &$this->users[$uid];
            $u['up'] += $up;
            $u['down'] += $down;
            $u['hours'][$hour] += $bytes;
            $u['nodes'][$node] = true;
            if (count($u['ips']) < self::SET_CAP) {
                $u['ips'][$source] = true;
            }
            if (count($u['nets']) < self::SET_CAP) {
                $u['nets'][$net] = true;
            }
            // 用过的端口：1024 以下的全记，高位端口每人最多记 SET_CAP 个（BT、扫描的人一天能连几万个）
            if (!isset($u['ports'][$port]) && ($port < 1024 || $u['high'] < self::SET_CAP)) {
                $u['ports'][$port] = true;
                $u['high'] += $port < 1024 ? 0 : 1;
            }
            if ($finished) {
                $u['conns']++;
                $u['seconds'] += $seconds;
                $u['udp'] += $udpConn;
                $u['silent'] += $silentConn;
            }
            unset($u);
        }
        if ($this->pairs > $this->pairCap) {
            $this->foldTail();
        }
    }

    /** 域名对应的站点序号（没见过的站点现给一个） */
    private function siteIndex(string $host): int
    {
        $site = $this->classifier->site($host);
        $idx = $this->siteIdx[$site] ?? null;
        if ($idx === null) {
            $idx = count($this->siteNames);
            $this->siteIdx[$site] = $idx;
            $this->siteNames[] = $site;
            $this->siteUp[] = 0;
            $this->siteDown[] = 0;
            $this->siteSilent[] = 0;
        }
        if (count($this->siteOf) >= self::CACHE_CAP) {
            $this->siteOf = [];
        }
        return $this->siteOf[$host] = $idx;
    }

    private function netOf(string $source): string
    {
        if (count($this->netOf) >= self::CACHE_CAP) {
            $this->netOf = [];
        }
        return $this->netOf[$source] = AbuseBatchScan::prefix($source);
    }

    /** @return int[] 以站点序号为下标：每个站点有几个用户 */
    private function siteUserCounts(): array
    {
        $counts = array_fill(0, count($this->siteNames), 0);
        foreach ($this->userBytes as $sites) {
            foreach ($sites as $idx => $ignored) {
                $counts[$idx]++;
            }
        }
        return $counts;
    }

    /**
     * 组合太多时的保险：把只有一个用户、流量也很小的站点提前并进「(other)」（序号 0）。
     * 这些站点本来就会在出结果时并进去；提前并只影响它们之后又变大的少数情况（前半段留在 other 里）。
     */
    private function foldTail(): void
    {
        $counts = $this->siteUserCounts();
        $fold = [];
        foreach ($counts as $idx => $users) {
            if ($idx > 0 && $users < self::SHARED_SOURCE_USERS && $this->siteNames[$idx] !== null
                && $this->siteUp[$idx] + $this->siteDown[$idx] < self::TAIL_BYTES) {
                $fold[$idx] = true;
            }
        }
        foreach ($this->userBytes as $uid => $sites) {
            $bytes = 0;
            $conns = 0;
            $moved = 0;
            foreach ($sites as $idx => $b) {
                if (isset($fold[$idx])) {
                    $bytes += $b;
                    $conns += $this->userConns[$uid][$idx];
                    $moved++;
                    unset($this->userBytes[$uid][$idx], $this->userConns[$uid][$idx]);
                }
            }
            if ($moved > 0) {
                $this->pairs -= $moved - (isset($this->userBytes[$uid][0]) ? 0 : 1);
                $this->userBytes[$uid][0] = ($this->userBytes[$uid][0] ?? 0) + $bytes;
                $this->userConns[$uid][0] = ($this->userConns[$uid][0] ?? 0) + $conns;
            }
        }
        foreach ($fold as $idx => $ignored) {
            unset($this->siteIdx[(string) $this->siteNames[$idx]]);
            $this->siteNames[$idx] = null;
            $this->siteUp[0] += $this->siteUp[$idx];
            $this->siteDown[0] += $this->siteDown[$idx];
            $this->siteSilent[0] += $this->siteSilent[$idx];
            $this->siteUp[$idx] = $this->siteDown[$idx] = $this->siteSilent[$idx] = 0;
        }
        $this->folded += count($fold);
        $this->siteOf = [];
        // 并完还是很多（都是真有人看的站点）：放宽上限，免得每个批次都白扫一遍
        if ($this->pairs > $this->pairCap * 0.8) {
            $this->pairCap *= 2;
        }
    }

    /**
     * 开始（或接着）喂一个节点。$state 是这个节点上一次 closeNode() 交出的状态；不给就从零开始。
     * 正在喂的是别的节点时，先把它结成行（它的状态丢掉：要留着就先自己调 closeNode() 拿走）。
     *
     * @param array<string,mixed>|null $state
     */
    public function openNode(string $node, ?array $state = null): void
    {
        if ($this->node === $node) {
            if ($state !== null) {
                throw new \LogicException("访问分析：节点 {$node} 正在喂，不能再放一份状态进来");
            }
            return;
        }
        $this->closeNode();
        if ($state !== null && ($state['format'] ?? null) !== self::STATE_FORMAT) {
            throw new \UnexpectedValueException("访问分析：节点 {$node} 的状态格式不对");
        }
        $this->node = $node;
        $this->nDay = $state['day'] ?? self::emptyDay();
        $this->nHours = $state['hours'] ?? [];
        $this->nOut = $state['out'] ?? [];
        $this->nSites = $state['sites'] ?? [];
        $this->nSiteUsers = $state['site_users'] ?? [];
    }

    /**
     * 当前节点喂完了（这一轮）：按它到目前为止的累计结成行（替换它上一次结的行），交出它的状态、清掉占的内存。
     * 没有正在喂的节点时返回 null。
     *
     * @return array<string,mixed>|null 交给 openNode() 就能接着喂
     */
    public function closeNode(): ?array
    {
        if ($this->node === null) {
            return null;
        }
        $node = $this->node;
        [$type, $id] = self::splitNode($node);
        $hourRows = [];
        $rankRows = [];
        $dayRow = $this->dayRow($type, $id, $this->nDay, count($this->nSites));
        ksort($this->nHours);
        foreach ($this->nHours as $hour => $h) {
            $hourRows[] = self::hourRow((int) $hour, $type, $id, $h);
        }
        foreach ($this->nOut as $name => $o) {
            $rankRows[] = $this->outboundRow($type, $id, (string) $name, $o);
        }

        // 站点：流量最大的 SITES_PER_NODE 个各一行，其余（和已经并进 other 的）并成一行
        $bytes = [];
        foreach ($this->nSites as $idx => $s) {
            $bytes[$idx] = $s[2] + $s[3];
        }
        arsort($bytes);
        $top = [];
        foreach ($bytes as $idx => $ignored) {
            if (count($top) >= self::SITES_PER_NODE) {
                break;
            }
            if ($idx > 0 && $this->siteNames[$idx] !== null) {
                $top[$idx] = 0;
            }
        }
        $otherUsers = 0;
        foreach ($this->nSiteUsers as $sites) {
            $inOther = 0;
            foreach ($sites as $idx => $ignored) {
                if (isset($top[$idx])) {
                    $top[$idx]++;
                } else {
                    $inOther = 1;
                }
            }
            $otherUsers += $inOther;
        }
        $other = [0, 0, 0, 0];
        $otherSites = 0;
        foreach ($this->nSites as $idx => $s) {
            if (isset($top[$idx])) {
                continue;
            }
            $otherSites++;
            foreach ($s as $k => $v) {
                $other[$k] += $v;
            }
        }
        foreach ($top as $idx => $users) {
            $s = $this->nSites[$idx];
            $site = (string) $this->siteNames[$idx];
            $rankRows[] = $this->rankRow('site', $type, $id, $site, $this->service($site)[0] ?? null, [
                'users' => $users, 'conns' => $s[0], 'silent' => $s[1], 'up' => $s[2], 'down' => $s[3],
            ]);
        }
        if ($otherSites > 0) {
            $rankRows[] = $this->rankRow('site', $type, $id, self::OTHER, null, [
                'users' => $otherUsers, 'conns' => $other[0], 'silent' => $other[1], 'up' => $other[2], 'down' => $other[3],
            ], ['sites' => $otherSites]);
        }
        $this->nodeRows[$node] = ['day' => $dayRow, 'hour' => $hourRows, 'rank' => $rankRows];

        $state = [
            'format' => self::STATE_FORMAT,
            'day' => $this->nDay,
            'hours' => $this->nHours,
            'out' => $this->nOut,
            'sites' => $this->nSites,
            'site_users' => $this->nSiteUsers,
        ];
        $this->node = null;
        $this->nDay = self::emptyDay();
        $this->nHours = [];
        $this->nOut = [];
        $this->nSites = [];
        $this->nSiteUsers = [];
        return $state;
    }

    /** 当前正在喂的节点 */
    public function currentNode(): ?string
    {
        return $this->node;
    }

    /** 这个节点结过行（它的状态在外面，接着喂要先 openNode() 放回来） */
    public function hasNode(string $node): bool
    {
        return isset($this->nodeRows[$node]);
    }

    /**
     * 全站的累计（不含节点自己的状态，那些由 closeNode() 交出），存盘后用 fromState() 接着喂。
     * 要先 closeNode()：正在喂的节点的状态不在这里面。
     *
     * @return array<string,mixed>
     */
    public function exportState(): array
    {
        if ($this->node !== null) {
            throw new \LogicException("访问分析：节点 {$this->node} 还没结行，先 closeNode() 拿走它的状态再导出");
        }
        return [
            'format' => self::STATE_FORMAT,
            'records' => $this->records,
            'all' => $this->all,
            'hours_all' => $this->hoursAll,
            'out_all' => $this->outAll,
            'site_idx' => $this->siteIdx,
            'site_names' => $this->siteNames,
            'site_up' => $this->siteUp,
            'site_down' => $this->siteDown,
            'site_silent' => $this->siteSilent,
            'user_bytes' => $this->userBytes,
            'user_conns' => $this->userConns,
            'pairs' => $this->pairs,
            'folded' => $this->folded,
            'pair_cap' => $this->pairCap,
            'ports' => $this->ports,
            'net_bytes' => $this->netBytes,
            'net_totals' => $this->netTotals,
            'ip_users' => $this->ipUsers,
            'users' => $this->users,
            'node_rows' => $this->nodeRows,
        ];
    }

    /**
     * 从 exportState() 存下的状态接着算。格式版本对不上时抛 UnexpectedValueException，调用方应当整天重算。
     *
     * @param array<string,mixed> $state
     */
    public static function fromState(SiteClassifier $classifier, array $state): self
    {
        if (($state['format'] ?? null) !== self::STATE_FORMAT) {
            throw new \UnexpectedValueException('访问分析：存盘的汇总状态格式不对');
        }
        $acc = new self($classifier, (int) $state['pair_cap']);
        $acc->records = (int) $state['records'];
        $acc->all = $state['all'];
        $acc->hoursAll = $state['hours_all'];
        $acc->outAll = $state['out_all'];
        $acc->siteIdx = $state['site_idx'];
        $acc->siteNames = $state['site_names'];
        $acc->siteUp = $state['site_up'];
        $acc->siteDown = $state['site_down'];
        $acc->siteSilent = $state['site_silent'];
        $acc->userBytes = $state['user_bytes'];
        $acc->userConns = $state['user_conns'];
        $acc->pairs = (int) $state['pairs'];
        $acc->folded = (int) $state['folded'];
        $acc->ports = $state['ports'];
        $acc->netBytes = $state['net_bytes'];
        $acc->netTotals = $state['net_totals'];
        $acc->ipUsers = $state['ip_users'];
        $acc->users = $state['users'];
        $acc->nodeRows = $state['node_rows'];
        return $acc;
    }

    /** 连接时长落在哪一格：上沿是 0.1 × 2^(格/4) 秒 */
    public static function bucket(float $seconds): int
    {
        return (int) ceil(4 * log(max($seconds, 0.1) * 10, 2));
    }

    /** 格的上沿（秒） */
    public static function bucketEdge(int $bucket): float
    {
        return 0.1 * (2 ** ($bucket / 4));
    }

    /**
     * 从合并后的时长分布估分位数（返回所在格的上沿，单位秒）。
     *
     * @param array<int|string,int> $histogram
     */
    public static function quantile(array $histogram, float $q): ?float
    {
        $total = array_sum($histogram);
        if ($total <= 0) {
            return null;
        }
        ksort($histogram, SORT_NUMERIC);
        $target = $q * $total;
        $seen = 0;
        foreach ($histogram as $bucket => $count) {
            $seen += $count;
            if ($seen >= $target) {
                return round(self::bucketEdge((int) $bucket), 1);
            }
        }
        return round(self::bucketEdge((int) array_key_last($histogram)), 1);
    }

    /**
     * 汇总结果，键是表名（不含前缀），值是要插入的行（不含 dt）。喂完（这一轮的）批次后调。
     * 会先把正在喂的节点结成行（它的状态随之丢掉：增量用的话先自己 closeNode() 拿走）。
     *
     * @return array<string,array<int,array<string,mixed>>>
     */
    public function rows(): array
    {
        $this->closeNode();
        $siteUsers = $this->siteUserCounts();
        [$sites, $services, $userSites, $siteTop] = $this->siteRows($siteUsers);

        $hours = [];
        ksort($this->hoursAll);
        foreach ($this->hoursAll as $hour => $h) {
            $hours[] = self::hourRow((int) $hour, '', 0, $h);
        }
        $outbounds = [];
        foreach ($this->outAll as $name => $o) {
            $outbounds[] = $this->outboundRow('', 0, (string) $name, $o);
        }
        $distinctSites = count($this->siteIdx) + $this->folded;
        $nodeDays = [];
        $nodeHours = [];
        $nodeRanks = [];
        foreach ($this->nodeRows as $rows) {
            $nodeDays[] = $rows['day'];
            $nodeHours[] = $rows['hour'];
            $nodeRanks[] = $rows['rank'];
        }
        return [
            'day' => $this->records > 0 ? [$this->dayRow('', 0, $this->all, $distinctSites), ...$nodeDays] : [],
            'rank' => array_merge($sites, $services, $this->portRows(), $outbounds, $this->sourceRows(), ...$nodeRanks),
            'hour' => array_merge($hours, ...$nodeHours),
            'user' => $this->userRows($userSites),
            'site_user' => $siteTop,
        ];
    }

    /** @return array{0:string,1:int} */
    private static function splitNode(string $node): array
    {
        $at = strrpos($node, '-');
        return $at === false ? [$node, 0] : [substr($node, 0, $at), (int) substr($node, $at + 1)];
    }

    private function dayRow(string $type, int $id, array $d, int $sites): array
    {
        ksort($d['dur'], SORT_NUMERIC);
        return [
            'node_type' => $type,
            'node_id' => $id,
            'records' => $d['records'],
            'conns' => $d['conns'],
            'udp_conns' => $d['udp'],
            'silent' => $d['silent'],
            'users' => count($d['users']),
            'up' => $d['up'],
            'down' => $d['down'],
            'seconds' => (int) round($d['seconds']),
            'sites' => $sites,
            'source_nets' => count($d['nets']),
            'durations' => json_encode((object) $d['dur']),
        ];
    }

    private static function hourRow(int $hour, string $type, int $id, array $h): array
    {
        return [
            'hour' => $hour, 'node_type' => $type, 'node_id' => $id,
            'users' => count($h['users']), 'conns' => $h['conns'], 'up' => $h['up'], 'down' => $h['down'],
        ];
    }

    private function outboundRow(string $type, int $id, string $name, array $o): array
    {
        return $this->rankRow('outbound', $type, $id, $name, null, [
            'users' => count($o['users']), 'conns' => $o['conns'], 'udp_conns' => $o['udp'], 'up' => $o['up'], 'down' => $o['down'],
        ]);
    }

    /**
     * 全站的站点、服务排行，顺带数出每个用户访问了多少个站点、头部站点上流量最大的用户（都要扫一遍组合，合在一起扫）。
     *
     * @param int[] $siteUsers 以站点序号为下标的用户数
     * @return array{0:array,1:array,2:array<int,int>,3:array}
     */
    private function siteRows(array $siteUsers): array
    {
        // 两个以上用户或流量够大的站点各一行（最多 MAX_SITES 个），其余并成「(other)」
        $keep = [];
        $tailSites = $this->folded;
        foreach ($this->siteNames as $idx => $name) {
            if ($name === null) {
                continue;
            }
            $bytes = $this->siteUp[$idx] + $this->siteDown[$idx];
            if ($siteUsers[$idx] >= self::SHARED_SOURCE_USERS || $bytes >= self::TAIL_BYTES) {
                $keep[$idx] = $bytes;
            } else {
                $tailSites++;
            }
        }
        arsort($keep);
        $tailSites += max(0, count($keep) - self::MAX_SITES);
        $keep = array_slice($keep, 0, self::MAX_SITES, true);
        $topSites = array_slice($keep, 0, self::SITE_USER_SITES, true);

        // 站点 → 服务；序号 0 和并掉的站点算未归类
        $serviceOf = [];
        $services = [];
        foreach ($this->siteNames as $idx => $name) {
            [$service, $category] = ($name === null ? null : $this->service($name)) ?? [self::UNSORTED, ''];
            $serviceOf[$idx] = $service;
            $bytes = $this->siteUp[$idx] + $this->siteDown[$idx];
            if ($name === null && $bytes === 0 && $siteUsers[$idx] === 0) {
                continue;
            }
            if (!isset($services[$service])) {
                $services[$service] = ['category' => $category, 'sites' => 0, 'users' => [], 'conns' => 0, 'silent' => 0, 'up' => 0, 'down' => 0];
            }
            $services[$service]['sites'] += $name === null ? 0 : 1;
            $services[$service]['silent'] += $this->siteSilent[$idx];
            $services[$service]['up'] += $this->siteUp[$idx];
            $services[$service]['down'] += $this->siteDown[$idx];
        }
        if (isset($services[self::UNSORTED])) {
            $services[self::UNSORTED]['sites'] += $this->folded;
        }

        $siteConns = [];
        $tail = ['users' => [], 'conns' => 0, 'silent' => 0, 'up' => 0, 'down' => 0];
        $userSites = [];
        $topUsers = [];
        foreach ($this->userBytes as $uid => $sites) {
            $own = 0;
            foreach ($sites as $idx => $bytes) {
                $conns = $this->userConns[$uid][$idx];
                $own += $this->siteNames[$idx] !== null ? 1 : 0;
                $services[$serviceOf[$idx]]['users'][$uid] = true;
                $services[$serviceOf[$idx]]['conns'] += $conns;
                if (isset($keep[$idx])) {
                    $siteConns[$idx] = ($siteConns[$idx] ?? 0) + $conns;
                    if (isset($topSites[$idx])) {
                        $topUsers[$idx][$uid] = $bytes;
                    }
                } else {
                    $tail['users'][$uid] = true;
                    $tail['conns'] += $conns;
                }
            }
            $userSites[$uid] = $own;
        }

        $rows = [];
        foreach ($keep as $idx => $ignored) {
            $site = (string) $this->siteNames[$idx];
            $rows[] = $this->rankRow('site', '', 0, $site, $serviceOf[$idx] === self::UNSORTED ? null : $serviceOf[$idx], [
                'users' => $siteUsers[$idx],
                'conns' => $siteConns[$idx] ?? 0,
                'silent' => $this->siteSilent[$idx],
                'up' => $this->siteUp[$idx],
                'down' => $this->siteDown[$idx],
            ]);
        }
        if ($tailSites > 0) {
            foreach ($this->siteNames as $idx => $name) {
                if (!isset($keep[$idx])) {
                    $tail['silent'] += $this->siteSilent[$idx];
                    $tail['up'] += $this->siteUp[$idx];
                    $tail['down'] += $this->siteDown[$idx];
                }
            }
            $rows[] = $this->rankRow('site', '', 0, self::OTHER, null, [
                'users' => count($tail['users']), 'conns' => $tail['conns'], 'silent' => $tail['silent'], 'up' => $tail['up'], 'down' => $tail['down'],
            ], ['sites' => $tailSites]);
        }

        $serviceRows = [];
        foreach ($services as $name => $v) {
            $serviceRows[] = $this->rankRow('service', '', 0, (string) $name, $v['category'] !== '' ? $v['category'] : null, [
                'users' => count($v['users']), 'conns' => $v['conns'], 'silent' => $v['silent'], 'up' => $v['up'], 'down' => $v['down'],
            ], ['sites' => $v['sites']]);
        }

        $siteTop = [];
        foreach ($topSites as $idx => $ignored) {
            $users = $topUsers[$idx] ?? [];
            arsort($users);
            foreach (array_slice($users, 0, self::SITE_USER_TOP, true) as $uid => $bytes) {
                $siteTop[] = [
                    'site' => (string) $this->siteNames[$idx],
                    'user_id' => (int) $uid,
                    'conns' => $this->userConns[$uid][$idx] ?? 0,
                    'bytes' => $bytes,
                ];
            }
        }
        return [$rows, $serviceRows, $userSites, $siteTop];
    }

    private function portRows(): array
    {
        // 每个端口有几个用户：从各用户用过的端口里数（高位端口每人只记前 SET_CAP 个）
        $portUsers = [];
        foreach ($this->users as $u) {
            foreach ($u['ports'] as $port => $ignored) {
                $portUsers[$port] = ($portUsers[$port] ?? 0) + 1;
            }
        }
        $bytes = [];
        foreach ($this->ports as $port => $p) {
            $bytes[$port] = $p[3] + $p[4];
        }
        arsort($bytes);
        $kept = array_slice($bytes, 0, self::MAX_PORTS, true);
        $rows = [];
        foreach ($kept as $port => $ignored) {
            $p = $this->ports[$port];
            $rows[] = $this->rankRow('port', '', 0, (string) $port, null, [
                'users' => $portUsers[$port] ?? 0, 'conns' => $p[0], 'udp_conns' => $p[1], 'silent' => $p[2], 'up' => $p[3], 'down' => $p[4],
            ]);
        }
        if (count($bytes) > count($kept)) {
            $other = [0, 0, 0, 0, 0];
            foreach ($this->ports as $port => $p) {
                if (!isset($kept[$port])) {
                    foreach ($p as $k => $v) {
                        $other[$k] += $v;
                    }
                }
            }
            $users = 0;
            foreach ($this->users as $u) {
                foreach ($u['ports'] as $port => $ignored) {
                    if (!isset($kept[$port])) {
                        $users++;
                        break;
                    }
                }
            }
            $rows[] = $this->rankRow('port', '', 0, self::OTHER, null, [
                'users' => $users, 'conns' => $other[0], 'udp_conns' => $other[1], 'silent' => $other[2], 'up' => $other[3], 'down' => $other[4],
            ], ['ports' => count($bytes) - count($kept)]);
        }
        return $rows;
    }

    /** 有两个以上账号的来源网段和来源 IP：看「同一个地方登了好几个账号」 */
    private function sourceRows(): array
    {
        $rows = [];
        $nets = array_filter($this->netBytes, static fn(array $users) => count($users) >= self::SHARED_SOURCE_USERS);
        uasort($nets, static fn(array $a, array $b) => count($b) <=> count($a) ?: array_sum($b) <=> array_sum($a));
        foreach (array_slice($nets, 0, self::MAX_SHARED_NETS, true) as $net => $users) {
            arsort($users);
            [$conns, $up, $down] = $this->netTotals[$net] ?? [0, 0, 0];
            $rows[] = $this->rankRow('net', '', 0, (string) $net, null, [
                'users' => count($users), 'conns' => $conns, 'up' => $up, 'down' => $down,
            ], ['user_ids' => array_slice(array_keys($users), 0, self::SOURCE_USER_IDS)]);
        }
        $ips = array_filter($this->ipUsers, static fn(array $users) => count($users) >= self::SHARED_SOURCE_USERS);
        uasort($ips, static fn(array $a, array $b) => count($b) <=> count($a) ?: array_sum($b) <=> array_sum($a));
        foreach (array_slice($ips, 0, self::MAX_SHARED_IPS, true) as $ip => $users) {
            arsort($users);
            $rows[] = $this->rankRow('ip', '', 0, (string) $ip, null, [
                'users' => count($users),
            ], ['user_ids' => array_slice(array_keys($users), 0, self::SOURCE_USER_IDS)]);
        }
        return $rows;
    }

    /** @param array<int,int> $userSites 用户 => 访问过的站点数 */
    private function userRows(array $userSites): array
    {
        $rows = [];
        foreach ($this->users as $uid => $u) {
            $rows[] = [
                'user_id' => (int) $uid,
                'conns' => $u['conns'],
                'udp_conns' => $u['udp'],
                'silent' => $u['silent'],
                'up' => $u['up'],
                'down' => $u['down'],
                'seconds' => (int) round($u['seconds']),
                'sites' => $userSites[$uid] ?? 0,
                'ports' => count($u['ports']),
                'source_ips' => count($u['ips']),
                'source_nets' => count($u['nets']),
                'nodes' => min(65535, count($u['nodes'])),
                'hour_bytes' => json_encode($u['hours']),
            ];
        }
        return $rows;
    }

    /** @return array{0:string,1:string}|null */
    private function service(string $site): ?array
    {
        return $this->classifier->service($site);
    }

    private function rankRow(string $kind, string $type, int $id, string $name, ?string $label, array $values, ?array $extra = null): array
    {
        return [
            'kind' => $kind,
            'node_type' => $type,
            'node_id' => $id,
            'name' => mb_substr($name, 0, 191),
            'label' => $label === null ? null : mb_substr($label, 0, 64),
            'users' => (int) ($values['users'] ?? 0),
            'conns' => (int) ($values['conns'] ?? 0),
            'udp_conns' => (int) ($values['udp_conns'] ?? 0),
            'silent' => (int) ($values['silent'] ?? 0),
            'up' => (int) ($values['up'] ?? 0),
            'down' => (int) ($values['down'] ?? 0),
            'extra' => $extra === null ? null : json_encode($extra),
        ];
    }
}
