<?php

namespace App\Services\Abuse;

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
 *   h:{hour}:t:{metric}:{uid}  按目标的连接数（hash）
 *   h:{hour}:e:{uid}           证据（hash：node:…、port:…、tg:…、src:… => 次数）
 *   d:{dt}:src:{uid % 1024}    这一天各用户出现过的来源网段（hash：用户 ID => 网段摘要）
 *   p:{dt}:{metric}            当天每个用户在这条判定上的峰值（hash），给试算用
 */
final class AbuseFeatures
{
    /** 小时状态留多久：批次最晚在整点后几分钟到，留两个多小时足够，也让迟到的批次接得上 */
    private const HOUR_TTL = 3 * 3600;
    private const DAY_TTL = 2 * 86400;
    private const PEAK_TTL = 8 * 86400;
    private const SEEN_TTL = 86400;
    /** 一个批次里每种证据带几条 */
    private const EVIDENCE = 5;
    /** 一个批次里每条「按目标计数」的判定最多记几个目标 */
    private const TARGETS = 20;
    /** 来源网段按用户 ID 分到多少个 hash 里，每个 hash 里的用户少，Redis 能用紧凑编码 */
    private const SOURCE_BUCKETS = 1024;
    /** 一个用户一天最多记多少个来源网段，远高于任何合理的阈值 */
    private const SOURCE_CAP = 250;

    /** 集合类判定 => 归纳结果里的键 */
    private const SETS = [
        'scan_sensitive' => 'sens',
        'scan_silent' => 'silent',
        'spam_servers' => 'mailHosts',
        'p2p_peers' => 'peers',
    ];
    /** 计数类判定 => 归纳结果里的键 */
    private const COUNTERS = [
        'spam_conns' => 'mail',
        'p2p_trackers' => 'trackers',
        'flood_conns' => 'conns',
    ];
    /** 按目标计数的判定 => 归纳结果里的键 */
    private const TARGET_COUNTS = [
        'flood_target' => 'targets',
        'scan_brute' => 'sensTargets',
    ];

    /** @var array<string,array<string,array<int,int>>> dt => 判定 => 用户 => 峰值，run 结束时写回 */
    private array $peaks = [];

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
        $shareThreshold = $this->config->threshold('share_daily');

        foreach ($users as $uid => $s) {
            $candidate = false;
            $counters = [];
            foreach (self::COUNTERS as $metric => $key) {
                if ($s[$key] >= $this->floor($metric)) {
                    $counters[$metric] = $s[$key];
                }
            }
            // 对同一 IP 逐个试端口：看的是一个批次（约五分钟）里的数，不跨批次累计，记最大的一次
            $ports = 0;
            foreach ($s['ports'] as $tried) {
                $ports = max($ports, count($tried));
            }
            if ($ports >= $this->floor('scan_ports', 4)) {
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
                if (count($s[$key]) >= $this->floor($metric)) {
                    $this->state->distinctAdd("h:{$hour}:s:{$metric}:{$uid}", array_keys($s[$key]), self::HOUR_TTL);
                    $candidate = true;
                }
            }
            foreach (self::TARGET_COUNTS as $metric => $key) {
                $floor = $this->floor($metric);
                $busy = array_filter($s[$key], static fn(int $n) => $n >= $floor);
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
        if ($shareThreshold > 0) {
            array_push($hits, ...$this->absorbSources($dt, $dayAt, $node, $users, $shareThreshold));
        }
        if ($candidates !== []) {
            $this->state->hashSet("h:{$hour}:c", $candidates, self::HOUR_TTL);
        }
        return $hits;
    }

    /**
     * 记下每个用户这一天出现过的来源网段，到阈值的给出命中。
     *
     * 这是唯一一项每个用户、每个批次都要记的状态，所以存得很省：按用户 ID 分 1024 个 hash，
     * 一个用户一个字段，值是各网段的 4 字节摘要首尾相接（最多 SOURCE_CAP 个）。先读后写，没有新网段的不写。
     *
     * @param array<int,array<string,mixed>> $users
     * @return AbuseHit[]
     */
    private function absorbSources(string $dt, int $dayAt, string $node, array $users, int $threshold): array
    {
        $wanted = [];
        foreach ($users as $uid => $s) {
            if ($s['prefixes'] !== []) {
                $wanted["d:{$dt}:src:" . ($uid % self::SOURCE_BUCKETS)][] = $uid;
            }
        }
        $stored = $this->state->hashGetMany($wanted);
        $changed = [];
        $hits = [];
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
                if ($seen >= $threshold) {
                    $sources = $users[$uid]['sources'];
                    arsort($sources);
                    $hits[] = new AbuseHit($uid, 'share_daily', $seen, $threshold, $dayAt, [
                        'nodes' => [$node],
                        'sources' => array_slice($sources, 0, self::EVIDENCE, true),
                    ]);
                }
            }
        }
        $this->state->hashSetMany($changed, self::DAY_TTL);
        return $hits;
    }

    /**
     * 对照阈值判定一个小时里的候选用户。
     *
     * @return AbuseHit[]
     */
    public function evaluateHour(int $hour, string $dt): array
    {
        $hits = [];
        foreach (array_keys($this->state->hashAll("h:{$hour}:c")) as $uid) {
            $uid = (int) $uid;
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

            $evidence = null;
            foreach ($values as $metric => $value) {
                $threshold = $this->config->threshold($metric);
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
        $threshold = $this->config->threshold($metric);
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

    /** 一个批次里这条判定至少要到多少才记：默认是阈值的 1/24，阈值为 0（不看）时永远到不了 */
    private function floor(string $metric, int $parts = 24): int
    {
        $threshold = $this->config->threshold($metric);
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
