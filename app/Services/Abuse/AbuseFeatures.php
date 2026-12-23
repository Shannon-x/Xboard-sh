<?php

namespace App\Services\Abuse;

use App\Models\User;

/**
 * 把各批次归纳出的数按「用户 × 小时」攒起来，再对照阈值得出命中。
 *
 * 一个小时的访问记录分散在十几个批次、好几个节点上，所以要跨批次累计。但绝大多数用户
 * 离阈值很远，不值得为他们记状态：一个批次里某条判定的数没到阈值的 1/24，就不记。
 * 一小时每个节点约 12 个批次，这样漏掉的部分加起来不到阈值的一半，只会让刚好踩线的人晚一点被发现。
 * 到了这条线的用户才成为「候选」，该用户这一小时的数和几样证据（节点、端口、目标、来源 IP）存进 AbuseState。
 *
 * 键（都在 AbuseState 里，前面还有 abuse:）：
 *   h:{hour}:c                 候选用户（hash，字段是用户 ID）
 *   h:{hour}:n:{uid}           累计的次数（hash：判定名 => 次数）
 *   h:{hour}:s:{metric}:{uid}  不同成员的集合
 *   h:{hour}:t:{metric}:{uid}  按目标的连接数（hash）；名单网站也用它记访问了哪几个
 *   h:{hour}:e:{uid}           证据（hash：node:…、port:…、tg:…、src:… => 次数）
 *   d:{dt}:src:{uid % 1024}    这一天各用户出现过的来源网段（hash：用户 ID => 网段摘要）
 *   d:{dt}:ip:{uid % 1024}     这一天各用户出现过的来源 IP（写法同上，IPv6 取 /64），给「封号后换号」用
 *   p:{dt}:{metric}            当天每个用户在这条判定上的峰值（hash），给试算用
 */
final class AbuseFeatures
{
    /** 小时状态留多久：批次最晚在整点后几分钟到，留两个多小时足够，也让迟到的批次接得上 */
    private const HOUR_TTL = 3 * 3600;
    private const DAY_TTL = 2 * 86400;
    private const PEAK_TTL = 8 * 86400;
    /** 来源 IP 要留得久一点：封号时往回找这个人用过哪些（见 AbuseReturnCheck） */
    private const IP_TTL = 9 * 86400;
    private const SEEN_TTL = 86400;
    /** 一个批次里每种证据带几条 */
    private const EVIDENCE = 5;
    /** 一个批次里每条「按目标计数」的判定最多记几个目标 */
    private const TARGETS = 20;
    /** 一个批次里「轮流连很多台机器」最多记几个目标 */
    private const SPREAD_CAP = 200;
    /** 来源网段按用户 ID 分到多少个 hash 里，每个 hash 里的用户少，Redis 能用紧凑编码 */
    public const SOURCE_BUCKETS = 1024;
    /** 一个用户一天最多记多少个来源网段，远高于任何合理的阈值 */
    private const SOURCE_CAP = 250;

    /** 集合类判定 => 归纳结果里的键 */
    private const SETS = [
        'scan_sensitive' => 'sens',
        'scan_silent' => 'silent',
        'spam_servers' => 'mailHosts',
        'p2p_peers' => 'peers',
        'scan_sites' => 'sites',
    ];
    /** 计数类判定 => 归纳结果里的键 */
    private const COUNTERS = [
        'spam_conns' => 'mail',
        'p2p_trackers' => 'trackers',
        'flood_conns' => 'conns',
        'watch_hits' => 'watch',
        'scan_callbacks' => 'callbacks',
    ];
    /** 按目标计数的判定 => 归纳结果里的键 */
    private const TARGET_COUNTS = [
        'flood_target' => 'targets',
        'flood_common' => 'targets',
        'scan_brute' => 'sensTargets',
    ];
    /** 计数类判定里，证据要列出它自己的目标的（而不是这个用户连得最多的目标）=> 归纳结果里的键 */
    private const COUNTER_TARGETS = [
        'watch_hits' => 'watchTargets',
        'scan_callbacks' => 'callbackTargets',
    ];

    /** @var array<string,array<string,array<int,int>>> dt => 判定 => 用户 => 峰值，run 结束时写回 */
    private array $peaks = [];
    /** @var array<int,?int> 用户 => 套餐，只在有套餐单独设了阈值时才去查 */
    private array $plans = [];

    public function __construct(
        private readonly AbuseState $state,
        private readonly AbuseConfig $config,
    ) {
    }

    /** 这个批次是不是第一次扫（扫到一半进程没了再来，不会把次数加两遍） */
    public function claimFile(int $fileId): bool
    {
        return $this->state->claim("f:{$fileId}", self::SEEN_TTL);
    }

    /**
     * 并入一个批次里一段的归纳结果。
     *
     * @param array<int,array<string,mixed>> $users AbuseBatchScan::group() 的结果
     * @return AbuseHit[] 当场就能判定的命中（一天内的来源网段数）
     */
    public function absorb(int $hour, string $dt, int $dayAt, string $node, array $users): array
    {
        $hits = [];
        $candidates = [];
        $shareThreshold = $this->config->minThreshold('share_daily');
        // 这个节点上不看的规则（后台「按节点豁免」）：它们的判定在这个批次里一概不记
        $skip = [];
        foreach (AbuseRule::NODE_EXEMPTABLE as $rule) {
            if ($this->config->nodeExempts($node, $rule)) {
                $skip[$rule] = true;
            }
        }
        $off = static fn(string $metric) => isset($skip[AbuseRule::ruleOf($metric)]);

        foreach ($users as $uid => $s) {
            $candidate = false;
            $counters = [];
            foreach (self::COUNTERS as $metric => $key) {
                if (!$off($metric) && $s[$key] >= $this->floor($metric)) {
                    $counters[$metric] = $s[$key];
                    if (isset(self::COUNTER_TARGETS[$metric])) {
                        $own = $s[self::COUNTER_TARGETS[$metric]];
                        arsort($own);
                        $this->state->hashIncrement("h:{$hour}:t:{$metric}:{$uid}", array_slice($own, 0, self::TARGETS, true), self::HOUR_TTL);
                    }
                }
            }
            // 名字里带 tracker 的域名先另外记着，一小时下来不同的够多才算进 p2p_trackers（见 evaluateHour）
            if (!$off('p2p_trackers') && $s['trackerTargets'] !== [] && $s['trackers'] + array_sum($s['trackerNames']) >= $this->floor('p2p_trackers')) {
                $this->state->hashIncrement("h:{$hour}:t:p2p_trackers:{$uid}", self::top($s['trackerTargets']), self::HOUR_TTL);
                $this->state->hashIncrement("h:{$hour}:t:p2p_names:{$uid}", self::top($s['trackerNames']), self::HOUR_TTL);
                $candidate = true;
            }
            // 轮流连很多台机器的敏感端口：每台都不多，所以按总数看值不值得记
            if (!$off('scan_spread') && array_sum($s['sensTargets']) >= $this->floor('scan_spread')) {
                $this->state->hashIncrement("h:{$hour}:t:scan_spread:{$uid}", array_slice($s['sensTargets'], 0, self::SPREAD_CAP, true), self::HOUR_TTL);
                $candidate = true;
            }
            // 对同一 IP 逐个试端口：看的是一个批次（约五分钟）里的数，不跨批次累计，记最大的一次
            $ports = 0;
            foreach ($s['ports'] as $tried) {
                $ports = max($ports, count($tried));
            }
            if (!$off('scan_ports') && $ports >= $this->floor('scan_ports', 4)) {
                $current = (int) ($this->state->hashAll("h:{$hour}:n:{$uid}")['scan_ports'] ?? 0);
                if ($ports > $current) {
                    $this->state->hashSet("h:{$hour}:n:{$uid}", ['scan_ports' => $ports], self::HOUR_TTL);
                }
                $candidate = true;
            }
            if ($counters !== []) {
                $this->state->hashIncrement("h:{$hour}:n:{$uid}", $counters, self::HOUR_TTL);
                $candidate = true;
            }
            foreach (self::SETS as $metric => $key) {
                if (!$off($metric) && count($s[$key]) >= $this->floor($metric)) {
                    $this->state->distinctAdd("h:{$hour}:s:{$metric}:{$uid}", array_keys($s[$key]), self::HOUR_TTL);
                    $candidate = true;
                }
            }
            foreach (self::TARGET_COUNTS as $metric => $key) {
                if ($off($metric)) {
                    continue;
                }
                $floor = $this->floor($metric);
                $busy = array_filter($s[$key], static fn(int $n) => $n >= $floor);
                // 同一个目标只归一条：常用大站用 flood_common 的阈值，其余用 flood_target 的
                if ($key === 'targets' && $busy !== []) {
                    $busy = array_filter($busy, fn($target) => $this->isCommon((string) $target) === ($metric === 'flood_common'), ARRAY_FILTER_USE_KEY);
                }
                if ($busy !== []) {
                    arsort($busy);
                    $this->state->hashIncrement(
                        "h:{$hour}:t:{$metric}:{$uid}",
                        array_slice($busy, 0, self::TARGETS, true),
                        self::HOUR_TTL
                    );
                    $candidate = true;
                }
            }
            if ($candidate) {
                $candidates[$uid] = 1;
                $this->state->hashIncrement("h:{$hour}:e:{$uid}", $this->evidence($node, $s), self::HOUR_TTL);
            }
        }
        if ($shareThreshold > 0 && !isset($skip[AbuseRule::SHARE])) {
            array_push($hits, ...$this->absorbSources($dt, $dayAt, $node, $users, $shareThreshold));
        }
        if ($this->config->threshold('banned_source') > 0) {
            $this->recordIps($dt, $users);
        }
        if ($candidates !== []) {
            $this->state->hashSet("h:{$hour}:c", $candidates, self::HOUR_TTL);
        }
        return $hits;
    }

    private function isCommon(string $target): bool
    {
        return $this->config->commonHosts->has(preg_replace('/:\d+$/', '', $target));
    }

    /**
     * @param array<string,int> $counts
     * @return array<string,int>
     */
    private static function top(array $counts): array
    {
        arsort($counts);
        return array_slice($counts, 0, self::TARGETS, true);
    }

    /**
     * 记下每个用户这一天用过的来源 IP（只存 4 字节摘要，还原不出地址）。存法和来源网段一样：先读后写，没有新 IP 的不写。
     *
     * @param array<int,array<string,mixed>> $users
     */
    private function recordIps(string $dt, array $users): void
    {
        $wanted = [];
        foreach ($users as $uid => $s) {
            if ($s['sources'] !== []) {
                $wanted["d:{$dt}:ip:" . ($uid % self::SOURCE_BUCKETS)][] = $uid;
            }
        }
        $stored = $this->state->hashGetMany($wanted);
        $changed = [];
        foreach ($wanted as $key => $uids) {
            foreach ($uids as $uid) {
                $packed = $stored[$key][(string) $uid] ?? '';
                $known = $packed === '' ? [] : array_fill_keys(str_split($packed, 4), true);
                $before = count($known);
                foreach ($users[$uid]['sources'] as $ip => $ignored) {
                    if (count($known) >= self::SOURCE_CAP) {
                        break;
                    }
                    $known[self::ipDigest((string) $ip)] = true;
                }
                if (count($known) > $before) {
                    $changed[$key][$uid] = implode('', array_keys($known));
                }
            }
        }
        $this->state->hashSetMany($changed, self::IP_TTL);
    }

    /** 来源 IP 的 4 字节摘要。IPv6 取 /64：同一台设备的后 64 位会不停地换 */
    public static function ipDigest(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $ip = inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return pack('N', crc32($ip));
    }

    /**
     * 记下每个用户这一天出现过的来源网段，到阈值的给出命中。
     *
     * 这是唯一一项每个用户、每个批次都要记的状态，所以存得很省：按用户 ID 分 1024 个 hash，
     * 一个用户一个字段，值是各网段的 4 字节摘要首尾相接（最多 SOURCE_CAP 个）。先读后写，没有新网段的不写。
     *
     * @param array<int,array<string,mixed>> $users
     * @param int $lowest 全局和各套餐里最低的阈值：到了它才去查这个用户的套餐、按他自己的阈值判
     * @return AbuseHit[]
     */
    private function absorbSources(string $dt, int $dayAt, string $node, array $users, int $lowest): array
    {
        $wanted = [];
        foreach ($users as $uid => $s) {
            if ($s['prefixes'] !== []) {
                $wanted["d:{$dt}:src:" . ($uid % self::SOURCE_BUCKETS)][] = $uid;
            }
        }
        $stored = $this->state->hashGetMany($wanted);
        $changed = [];
        $reached = [];
        foreach ($wanted as $key => $uids) {
            foreach ($uids as $uid) {
                $packed = $stored[$key][(string) $uid] ?? '';
                $known = $packed === '' ? [] : array_fill_keys(str_split($packed, 4), true);
                $before = count($known);
                foreach ($users[$uid]['prefixes'] as $prefix => $ignored) {
                    if (count($known) >= self::SOURCE_CAP) {
                        break;
                    }
                    $known[pack('N', crc32((string) $prefix))] = true;
                }
                $seen = count($known);
                if ($seen > $before) {
                    $changed[$key][$uid] = implode('', array_keys($known));
                }
                $this->notePeak($dt, 'share_daily', $uid, $seen);
                if ($seen >= $lowest) {
                    $reached[$uid] = $seen;
                }
            }
        }
        $this->state->hashSetMany($changed, self::DAY_TTL);

        $hits = [];
        $plans = $this->plans(array_keys($reached));
        foreach ($reached as $uid => $seen) {
            $threshold = $this->config->threshold('share_daily', $plans[$uid] ?? null);
            if ($threshold > 0 && $seen >= $threshold) {
                $sources = $users[$uid]['sources'];
                arsort($sources);
                $hits[] = new AbuseHit($uid, 'share_daily', $seen, $threshold, $dayAt, [
                    'nodes' => [$node],
                    'sources' => array_slice($sources, 0, self::EVIDENCE, true),
                ]);
            }
        }
        return $hits;
    }

    /**
     * 用户的套餐。没有哪个套餐单独设过阈值时不查库，全部当作「没有套餐」，用全局阈值。
     *
     * @param int[] $userIds
     * @return array<int,?int>
     */
    public function plans(array $userIds): array
    {
        if ($this->config->planThresholds === [] || $userIds === []) {
            return [];
        }
        $missing = array_values(array_diff(array_map('intval', $userIds), array_keys($this->plans)));
        foreach (array_chunk($missing, 1000) as $chunk) {
            $found = User::query()->whereIn('id', $chunk)->pluck('plan_id', 'id');
            foreach ($chunk as $uid) {
                $this->plans[$uid] = isset($found[$uid]) ? (int) $found[$uid] : null;
            }
        }
        return array_intersect_key($this->plans, array_flip($userIds));
    }

    /**
     * 对照阈值判定一个小时里的候选用户。
     *
     * @return AbuseHit[]
     */
    public function evaluateHour(int $hour, string $dt): array
    {
        $hits = [];
        $candidates = array_map('intval', array_keys($this->state->hashAll("h:{$hour}:c")));
        $plans = $this->plans($candidates);
        foreach ($candidates as $uid) {
            $values = array_map('intval', $this->state->hashAll("h:{$hour}:n:{$uid}"));
            foreach (array_keys(self::SETS) as $metric) {
                $values[$metric] = $this->state->distinctCount("h:{$hour}:s:{$metric}:{$uid}");
            }
            $busiest = [];
            foreach (array_keys(self::TARGET_COUNTS) as $metric) {
                $targets = array_map('intval', $this->state->hashAll("h:{$hour}:t:{$metric}:{$uid}"));
                arsort($targets);
                $values[$metric] = $targets === [] ? 0 : reset($targets);
                $busiest[$metric] = array_slice($targets, 0, self::EVIDENCE, true);
            }
            foreach (array_keys(self::COUNTER_TARGETS) as $metric) {
                if (($values[$metric] ?? 0) > 0) {
                    $targets = array_map('intval', $this->state->hashAll("h:{$hour}:t:{$metric}:{$uid}"));
                    arsort($targets);
                    $busiest[$metric] = array_slice($targets, 0, self::EVIDENCE, true);
                }
            }

            // BT：连 tracker 端口的都算；只是域名里带 tracker 的，要有好几个不同的才算，免得把网页上的统计脚本当成 BT
            $trackers = array_map('intval', $this->state->hashAll("h:{$hour}:t:p2p_trackers:{$uid}"));
            if ($trackers !== []) {
                $names = array_map('intval', $this->state->hashAll("h:{$hour}:t:p2p_names:{$uid}"));
                if (count($names) >= AbuseRule::TRACKER_NAMES) {
                    $values['p2p_trackers'] = ($values['p2p_trackers'] ?? 0) + array_sum($names);
                }
                $busiest['p2p_trackers'] = array_slice(self::top($trackers), 0, self::EVIDENCE, true);
            }
            $spread = array_map('intval', $this->state->hashAll("h:{$hour}:t:scan_spread:{$uid}"));
            if (count($spread) >= AbuseRule::SPREAD_TARGETS) {
                $values['scan_spread'] = array_sum($spread);
                $busiest['scan_spread'] = array_slice(self::top($spread), 0, self::EVIDENCE, true);
            }

            $evidence = null;
            foreach ($values as $metric => $value) {
                $threshold = $this->config->threshold($metric, $plans[$uid] ?? null);
                if ($threshold <= 0 || $value <= 0) {
                    continue;
                }
                $this->notePeak($dt, $metric, $uid, $value);
                if ($value < $threshold) {
                    continue;
                }
                $evidence ??= $this->readEvidence($hour, $uid);
                $own = $evidence;
                if (isset($busiest[$metric])) {
                    $own['targets'] = $busiest[$metric];
                }
                $hits[] = new AbuseHit($uid, $metric, $value, $threshold, $hour, $own);
            }
        }
        return $hits;
    }

    /** 记下某用户当天在一条判定上的数，只留到了阈值四分之一的，给「阈值调到多少会命中多少人」用 */
    public function notePeak(string $dt, string $metric, int $userId, int $value): void
    {
        $threshold = $this->config->minThreshold($metric);
        if ($threshold <= 0 || $value * 4 < $threshold) {
            return;
        }
        $current = $this->peaks[$dt][$metric][$userId] ?? 0;
        if ($value > $current) {
            $this->peaks[$dt][$metric][$userId] = $value;
        }
    }

    /** 把这一轮记下的峰值写回（只在比已存的大时更新） */
    public function savePeaks(): void
    {
        foreach ($this->peaks as $dt => $metrics) {
            foreach ($metrics as $metric => $users) {
                $key = "p:{$dt}:{$metric}";
                $stored = $this->state->hashAll($key);
                $higher = [];
                foreach ($users as $uid => $value) {
                    if ($value > (int) ($stored[$uid] ?? 0)) {
                        $higher[$uid] = $value;
                    }
                }
                $this->state->hashSet($key, $higher, self::PEAK_TTL);
            }
        }
        $this->peaks = [];
    }

    /**
     * 某天某条判定上各用户的峰值。
     *
     * @return array<int,int>
     */
    public function peaks(string $dt, string $metric): array
    {
        $out = [];
        foreach ($this->state->hashAll("p:{$dt}:{$metric}") as $uid => $value) {
            $out[(int) $uid] = (int) $value;
        }
        return $out;
    }

    /**
     * 一个批次里这条判定至少要到多少才记：默认是阈值的 1/24，阈值为 0（不看）时永远到不了。
     * 有套餐单独设了更低的阈值时按最低的那个算。
     */
    private function floor(string $metric, int $parts = 24): int
    {
        $threshold = $this->config->minThreshold($metric);
        return $threshold <= 0 ? PHP_INT_MAX : max(1, intdiv($threshold + $parts - 1, $parts));
    }

    /** @return array<string,int> */
    private function evidence(string $node, array $s): array
    {
        $fields = ["node:{$node}" => 1];
        foreach (['port' => 'sensPorts', 'tg' => 'targets', 'src' => 'sources'] as $prefix => $key) {
            $counts = $s[$key];
            arsort($counts);
            foreach (array_slice($counts, 0, self::EVIDENCE, true) as $name => $count) {
                $fields["{$prefix}:{$name}"] = $count;
            }
        }
        return $fields;
    }

    /** @return array{nodes:string[],ports:array<string,int>,targets:array<string,int>,sources:array<string,int>} */
    private function readEvidence(int $hour, int $uid): array
    {
        $out = ['nodes' => [], 'ports' => [], 'targets' => [], 'sources' => []];
        $names = ['port' => 'ports', 'tg' => 'targets', 'src' => 'sources'];
        foreach ($this->state->hashAll("h:{$hour}:e:{$uid}") as $field => $count) {
            [$kind, $name] = explode(':', $field, 2) + [1 => ''];
            if ($kind === 'node') {
                $out['nodes'][] = $name;
            } elseif (isset($names[$kind])) {
                $out[$names[$kind]][$name] = (int) $count;
            }
        }
        foreach ($names as $key) {
            arsort($out[$key]);
            $out[$key] = array_slice($out[$key], 0, self::EVIDENCE, true);
        }
        sort($out['nodes']);
        return $out;
    }
}
