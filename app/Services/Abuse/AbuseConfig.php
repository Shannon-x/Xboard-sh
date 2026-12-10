<?php

namespace App\Services\Abuse;

/**
 * 滥用预警的配置快照。所有键存放在 v2_settings（admin_setting），默认值集中在这里。
 *
 * 阈值的键是 abuse_ 加判定名（见 AbuseRule::METRICS），填 0 表示不看这一条；
 * 每条规则另有 abuse_{rule}_enable 开关。流量的几个阈值单位是 GB，其余是个数。
 *
 * 两样细化：
 * - abuse_plan_overrides：某个套餐在某条判定上用自己的阈值（0 = 这个套餐不看这一条）。
 *   没单独设的套餐用全局阈值。规则总开关关着时，套餐阈值也不生效。
 * - abuse_node_exempt：某个节点上的连接不参与某几条规则（比如允许 BT 的节点不看 P2P）。
 *   只对数据带节点的规则有用，见 AbuseRule::NODE_EXEMPTABLE。
 */
final class AbuseConfig
{
    public const GB = 1073741824;
    public const MB = 1048576;

    public const DEFAULTS = [
        'abuse_enable' => 0,
        'abuse_notify_telegram' => 1,
        'abuse_notify_email' => 1,
        'abuse_alert_emails' => '',
        'abuse_share_online_minutes' => 30,
        'abuse_traffic_spike_multiple' => 5,
        // 注册不到这么多天的账号算「新号」
        'abuse_traffic_new_days' => 3,
        // 挂机：连续这么多天、每天有 abuse_bot_hours 个小时流量超过 abuse_bot_hour_mb
        'abuse_bot_days' => 3,
        'abuse_bot_hour_mb' => 50,
        // 远程登录、文件共享、数据库、远程桌面和常被批量扫的管理端口
        'abuse_sensitive_ports' => '21,22,23,135,139,445,1433,1521,2323,2375,3306,3389,5432,5555,5900,5985,6379,7547,9200,11211,27017',
        'abuse_mail_ports' => '25,465,587,2525',
        'abuse_tracker_ports' => '6881-6889,6969',
        // 名单网站：一行一个。带点的按域名及其子域名匹配，不带点的按关键字匹配，IP 按原样匹配
        'abuse_watch_domains' => '',
    ];

    /** 存成数组的两项 */
    public const LIST_KEYS = ['abuse_plan_overrides', 'abuse_node_exempt'];

    /** 一次最多能填多少个端口（含区间展开后） */
    private const MAX_PORTS = 4096;
    /** 名单最多多少条，关键字最短几个字符（太短会把大半个互联网都算进去） */
    public const MAX_WATCH = 2000;
    public const MIN_KEYWORD = 3;

    /**
     * @param array<string,bool> $rules     规则 => 是否启用
     * @param array<string,int> $thresholds 判定 => 阈值（流量已换成字节）
     * @param array<int,true> $sensitivePorts
     * @param array<int,true> $mailPorts
     * @param array<int,true> $trackerPorts
     * @param array<int,array<string,int>> $planThresholds 套餐 => 判定 => 阈值（流量已换成字节）
     * @param array<int,array<string,true>> $nodeExempt 节点 ID => 规则 => true
     * @param array{domains:array<string,true>,keywords:string[],ips:array<string,true>} $watch
     */
    public function __construct(
        public readonly bool $enable,
        public readonly bool $notifyTelegram,
        public readonly bool $notifyEmail,
        public readonly string $alertEmails,
        public readonly array $rules,
        public readonly array $thresholds,
        public readonly int $shareOnlineMinutes,
        public readonly int $trafficSpikeMultiple,
        public readonly int $trafficNewDays,
        public readonly int $botDays,
        public readonly int $botHourBytes,
        public readonly array $sensitivePorts,
        public readonly array $mailPorts,
        public readonly array $trackerPorts,
        public readonly array $planThresholds,
        public readonly array $nodeExempt,
        public readonly array $watch,
        private readonly array $raw,
    ) {
    }

    /** 全部设置键和默认值（含每条规则的开关和每条判定的阈值） */
    public static function defaults(): array
    {
        $defaults = self::DEFAULTS;
        foreach (array_keys(AbuseRule::LABELS) as $rule) {
            $defaults["abuse_{$rule}_enable"] = 1;
        }
        foreach (AbuseRule::METRICS as $metric => $meta) {
            $defaults["abuse_{$metric}"] = $meta[4];
        }
        return $defaults;
    }

    public static function fromSettings(array $override = []): self
    {
        $defaults = self::defaults();
        $raw = [];
        foreach ($defaults as $key => $default) {
            $value = array_key_exists($key, $override) && $override[$key] !== null
                ? $override[$key]
                : admin_setting($key, $default);
            $raw[$key] = is_int($default) ? max(0, (int) $value) : trim((string) $value);
        }
        foreach (self::LIST_KEYS as $key) {
            $value = array_key_exists($key, $override) && $override[$key] !== null ? $override[$key] : admin_setting($key, []);
            if (is_string($value)) {
                $value = json_decode($value, true);
            }
            $raw[$key] = is_array($value) ? array_values($value) : [];
        }

        $rules = [];
        foreach (array_keys(AbuseRule::LABELS) as $rule) {
            $rules[$rule] = (bool) $raw["abuse_{$rule}_enable"];
        }
        $thresholds = [];
        foreach (AbuseRule::METRICS as $metric => $meta) {
            $value = $raw["abuse_{$metric}"];
            $thresholds[$metric] = $rules[$meta[0]] ? ($meta[3] === 'GB' ? $value * self::GB : $value) : 0;
        }

        $planThresholds = [];
        $overrides = [];
        foreach ($raw['abuse_plan_overrides'] as $row) {
            $planId = (int) ($row['plan_id'] ?? 0);
            $metric = (string) ($row['metric'] ?? '');
            if ($planId <= 0 || !isset(AbuseRule::METRICS[$metric])) {
                continue;
            }
            $value = max(0, (int) ($row['value'] ?? 0));
            $overrides["{$planId}|{$metric}"] = ['plan_id' => $planId, 'metric' => $metric, 'value' => $value];
            $meta = AbuseRule::METRICS[$metric];
            $planThresholds[$planId][$metric] = $rules[$meta[0]] ? ($meta[3] === 'GB' ? $value * self::GB : $value) : 0;
        }
        $raw['abuse_plan_overrides'] = array_values($overrides);

        $nodeExempt = [];
        $exempt = [];
        foreach ($raw['abuse_node_exempt'] as $row) {
            $nodeId = (int) ($row['node_id'] ?? 0);
            $picked = array_values(array_intersect(AbuseRule::NODE_EXEMPTABLE, array_map('strval', (array) ($row['rules'] ?? []))));
            if ($nodeId <= 0 || $picked === []) {
                continue;
            }
            $exempt[$nodeId] = ['node_id' => $nodeId, 'rules' => $picked];
            $nodeExempt[$nodeId] = array_fill_keys($picked, true);
        }
        $raw['abuse_node_exempt'] = array_values($exempt);

        // 名单是空的：「访问名单网站」没有东西可比，阈值当作 0（不看），之前记下的次数也不再判
        $watch = self::watchList($raw['abuse_watch_domains']);
        if ($watch['domains'] === [] && $watch['keywords'] === [] && $watch['ips'] === []) {
            $thresholds['watch_hits'] = 0;
            foreach ($planThresholds as $planId => $metrics) {
                if (isset($metrics['watch_hits'])) {
                    $planThresholds[$planId]['watch_hits'] = 0;
                }
            }
        }

        return new self(
            enable: (bool) $raw['abuse_enable'],
            notifyTelegram: (bool) $raw['abuse_notify_telegram'],
            notifyEmail: (bool) $raw['abuse_notify_email'],
            alertEmails: $raw['abuse_alert_emails'],
            rules: $rules,
            thresholds: $thresholds,
            shareOnlineMinutes: max(5, min(1440, $raw['abuse_share_online_minutes'])),
            trafficSpikeMultiple: max(2, $raw['abuse_traffic_spike_multiple']),
            trafficNewDays: max(1, min(90, $raw['abuse_traffic_new_days'])),
            botDays: max(1, min(14, $raw['abuse_bot_days'])),
            botHourBytes: max(1, $raw['abuse_bot_hour_mb']) * self::MB,
            sensitivePorts: self::ports($raw['abuse_sensitive_ports']),
            mailPorts: self::ports($raw['abuse_mail_ports']),
            trackerPorts: self::ports($raw['abuse_tracker_ports']),
            planThresholds: $planThresholds,
            nodeExempt: $nodeExempt,
            watch: $watch,
            raw: $raw,
        );
    }

    /**
     * 某条判定的阈值；规则关了或填了 0 时返回 0，表示不看。
     * 给了套餐、而且这个套餐在这条判定上单独设过，就用套餐的。
     */
    public function threshold(string $metric, ?int $planId = null): int
    {
        if ($planId !== null && isset($this->planThresholds[$planId][$metric])) {
            return $this->planThresholds[$planId][$metric];
        }
        return $this->thresholds[$metric] ?? 0;
    }

    /**
     * 这条判定在全局和各套餐里最低的那个阈值（不算 0）；都不看时返回 0。
     * 用来决定「到多少就值得记下来」：要照顾到阈值最低的那个套餐。
     */
    public function minThreshold(string $metric): int
    {
        $values = [$this->thresholds[$metric] ?? 0];
        foreach ($this->planThresholds as $metrics) {
            $values[] = $metrics[$metric] ?? 0;
        }
        $positive = array_filter($values, static fn(int $v) => $v > 0);
        return $positive === [] ? 0 : min($positive);
    }

    public function hasPlanOverrides(string $metric): bool
    {
        foreach ($this->planThresholds as $metrics) {
            if (isset($metrics[$metric])) {
                return true;
            }
        }
        return false;
    }

    /** 这个节点上的连接是不是不参与这条规则。节点可以写成 12、"#12" 或 "vless-12" */
    public function nodeExempts(int|string $node, string $rule): bool
    {
        if ($this->nodeExempt === []) {
            return false;
        }
        if (!is_int($node)) {
            $node = preg_match('/(\d+)$/', $node, $m) ? (int) $m[1] : 0;
        }
        return isset($this->nodeExempt[$node][$rule]);
    }

    public function hasWatchList(): bool
    {
        return $this->watch['domains'] !== [] || $this->watch['keywords'] !== [] || $this->watch['ips'] !== [];
    }

    /** 有没有哪条判定要扫访问记录的批次 */
    public function needsAccessLog(): bool
    {
        foreach (AbuseRule::METRICS as $metric => $meta) {
            // 多账号同源、挂机读的是访问分析的汇总表，不用再扫一遍批次
            if ($this->minThreshold($metric) > 0 && ($meta[1] === 'hour' || $metric === 'share_daily')) {
                return true;
            }
        }
        return false;
    }

    public function toAdminArray(): array
    {
        $out = $this->raw;
        foreach ($out as $key => $value) {
            if (str_ends_with($key, '_enable') || str_starts_with($key, 'abuse_notify_')) {
                $out[$key] = (bool) $value;
            }
        }
        return $out;
    }

    /**
     * "22,23,6881-6889" 解析成 [22 => true, …]。写错的片段直接忽略。
     *
     * @return array<int,true>
     */
    public static function ports(string $list): array
    {
        $ports = [];
        foreach (preg_split('/[\s,，;]+/u', $list) ?: [] as $part) {
            if (!preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $part, $m)) {
                continue;
            }
            $from = (int) $m[1];
            $to = isset($m[2]) ? (int) $m[2] : $from;
            if ($from < 1 || $to > 65535 || $from > $to) {
                continue;
            }
            for ($port = $from; $port <= $to && count($ports) < self::MAX_PORTS; $port++) {
                $ports[$port] = true;
            }
        }
        return $ports;
    }

    /**
     * 名单网站解析：一行（或逗号、空格分开的）一个。
     * 带点的是域名，连同子域名一起算（前面的 *. 和 . 去掉）；IP 按原样；其余是关键字，域名里含它就算。
     * # 开头的行是注释。
     *
     * @return array{domains:array<string,true>,keywords:string[],ips:array<string,true>}
     */
    public static function watchList(string $text): array
    {
        $out = ['domains' => [], 'keywords' => [], 'ips' => []];
        $count = 0;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            foreach (preg_split('/[\s,，;]+/u', $line) ?: [] as $entry) {
                $entry = strtolower(trim($entry));
                // 贴进来的网址也认：去掉协议、路径和端口
                $entry = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $entry);
                if (!AbuseBatchScan::isIp((string) $entry)) {
                    $entry = preg_replace('#[/:?].*$#', '', (string) $entry);
                }
                $entry = ltrim((string) $entry, '*.');
                $entry = rtrim($entry, '.');
                if ($entry === '' || $count >= self::MAX_WATCH) {
                    continue;
                }
                if (AbuseBatchScan::isIp($entry)) {
                    $out['ips'][$entry] = true;
                } elseif (str_contains($entry, '.')) {
                    $out['domains'][$entry] = true;
                } elseif (strlen($entry) >= self::MIN_KEYWORD) {
                    $out['keywords'][$entry] = $entry;
                } else {
                    continue;
                }
                $count++;
            }
        }
        $out['keywords'] = array_values($out['keywords']);
        return $out;
    }
}
