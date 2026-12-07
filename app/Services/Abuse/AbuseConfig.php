<?php

namespace App\Services\Abuse;

/**
 * 滥用预警的配置快照。所有键存放在 v2_settings（admin_setting），默认值集中在这里。
 *
 * 阈值的键是 abuse_ 加判定名（见 AbuseRule::METRICS），填 0 表示不看这一条；
 * 每条规则另有 abuse_{rule}_enable 开关。流量的两个阈值单位是 GB，其余是个数。
 */
final class AbuseConfig
{
    public const GB = 1073741824;

    public const DEFAULTS = [
        'abuse_enable' => 0,
        'abuse_notify_telegram' => 1,
        'abuse_notify_email' => 1,
        'abuse_alert_emails' => '',
        'abuse_share_online_minutes' => 30,
        'abuse_traffic_spike_multiple' => 5,
        // 远程登录、文件共享、数据库、远程桌面和常被批量扫的管理端口
        'abuse_sensitive_ports' => '21,22,23,135,139,445,1433,1521,2323,2375,3306,3389,5432,5555,5900,5985,6379,7547,9200,11211,27017',
        'abuse_mail_ports' => '25,465,587,2525',
        'abuse_tracker_ports' => '6881-6889,6969',
    ];

    /** 一次最多能填多少个端口（含区间展开后） */
    private const MAX_PORTS = 4096;

    /**
     * @param array<string,bool> $rules     规则 => 是否启用
     * @param array<string,int> $thresholds 判定 => 阈值（流量已换成字节）
     * @param array<int,true> $sensitivePorts
     * @param array<int,true> $mailPorts
     * @param array<int,true> $trackerPorts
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
        public readonly array $sensitivePorts,
        public readonly array $mailPorts,
        public readonly array $trackerPorts,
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

        $rules = [];
        foreach (array_keys(AbuseRule::LABELS) as $rule) {
            $rules[$rule] = (bool) $raw["abuse_{$rule}_enable"];
        }
        $thresholds = [];
        foreach (AbuseRule::METRICS as $metric => $meta) {
            $value = $raw["abuse_{$metric}"];
            $thresholds[$metric] = $rules[$meta[0]] ? ($meta[3] === 'GB' ? $value * self::GB : $value) : 0;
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
            sensitivePorts: self::ports($raw['abuse_sensitive_ports']),
            mailPorts: self::ports($raw['abuse_mail_ports']),
            trackerPorts: self::ports($raw['abuse_tracker_ports']),
            raw: $raw,
        );
    }

    /** 某条判定的阈值；规则关了或填了 0 时返回 0，表示不看 */
    public function threshold(string $metric): int
    {
        return $this->thresholds[$metric] ?? 0;
    }

    /** 有没有哪条判定要用访问记录 */
    public function needsAccessLog(): bool
    {
        foreach (AbuseRule::METRICS as $metric => $meta) {
            if ($this->threshold($metric) > 0 && ($meta[1] === 'hour' || $metric === 'share_daily')) {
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
}
