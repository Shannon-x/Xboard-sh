<?php

namespace App\Services\Abuse;

/**
 * 预警规则和它们的判定。一条规则（rule）下有一到五条判定（metric），任何一条到阈值就算命中这条规则。
 *
 * 判定的数值都是「越大越可疑」的整数，阈值在后台设置里（键是 abuse_ 加判定名，0 = 不看这一条）。
 */
final class AbuseRule
{
    public const SHARE = 'share';
    public const TRAFFIC = 'traffic';
    public const SCAN = 'scan';
    public const SPAM = 'spam';
    public const P2P = 'p2p';
    public const FLOOD = 'flood';
    public const WATCH = 'watch';
    public const MULTI = 'multi';
    public const BOT = 'bot';

    public const LABELS = [
        self::SHARE => '账号共享',
        self::TRAFFIC => '流量异常',
        self::SCAN => '扫描、爆破',
        self::SPAM => '垃圾邮件',
        self::P2P => 'BT、P2P',
        self::FLOOD => '高频连接、CC 攻击',
        self::WATCH => '访问名单网站',
        self::MULTI => '多账号同源',
        self::BOT => '挂机、当服务器用',
    ];

    /**
     * 可以按节点豁免的规则：判定数据带节点的（访问记录、在线上报）。
     * 流量异常（按天流量统计没有节点）、多账号同源和挂机（按天汇总，不分节点）不支持。
     */
    public const NODE_EXEMPTABLE = [self::SHARE, self::SCAN, self::SPAM, self::P2P, self::FLOOD, self::WATCH];

    /**
     * metric => [规则, 时间窗, 数值说明, 单位, 默认阈值]
     *
     * 时间窗：hour = 访问记录里的一个整点小时；day = 面板时区的一天；now = 此刻。
     * 来自访问记录的判定（hour，以及 share_daily）只覆盖 Rust 节点。
     * 访问记录只有连上的连接，所以扫描的几条数的是连通了的目标，阈值也是按这个定的。
     */
    public const METRICS = [
        'share_online' => [self::SHARE, 'now', '同时在线的来源网段', '个', 6],
        'share_daily' => [self::SHARE, 'day', '一天内出现过的来源网段', '个', 15],
        'traffic_daily' => [self::TRAFFIC, 'day', '单日流量', 'GB', 100],
        'traffic_spike' => [self::TRAFFIC, 'day', '单日流量远超本人平时', 'GB', 30],
        'scan_sensitive' => [self::SCAN, 'hour', '一小时内在敏感端口上连通的不同 IP', '个', 50],
        'scan_silent' => [self::SCAN, 'hour', '一小时内连上却没有任何返回的不同 IP:端口', '个', 300],
        'scan_ports' => [self::SCAN, 'hour', '五分钟内在同一 IP 上连通的不同端口', '个', 100],
        'scan_brute' => [self::SCAN, 'hour', '一小时内对同一 IP 敏感端口的连接', '次', 300],
        'spam_conns' => [self::SPAM, 'hour', '一小时内发信端口的连接', '次', 30],
        'spam_servers' => [self::SPAM, 'hour', '一小时内连接的不同邮件服务器', '个', 10],
        'p2p_peers' => [self::P2P, 'hour', '一小时内直连高位端口的不同 IP', '个', 300],
        'p2p_trackers' => [self::P2P, 'hour', '一小时内连接 tracker 的次数', '次', 20],
        'flood_conns' => [self::FLOOD, 'hour', '一小时内的连接数', '条', 30000],
        'flood_target' => [self::FLOOD, 'hour', '一小时内对同一目标的连接', '条', 5000],
        'share_devices' => [self::SHARE, 'now', '同时在线的来源网段超出设备上限', '个', 2],
        'traffic_new' => [self::TRAFFIC, 'day', '注册不久的账号单日流量', 'GB', 20],
        'watch_hits' => [self::WATCH, 'hour', '一小时内访问名单里的网站', '次', 1],
        'multi_accounts' => [self::MULTI, 'day', '同一个来源 IP 上互相关联的账号（有邀请关系，或注册相差不到一天）', '个', 4],
        'bot_hours' => [self::BOT, 'day', '连续几天、每天流量超过门槛的小时数', '小时', 20],
    ];

    /** 这些判定靠访问记录（只覆盖 Rust 节点）：按小时的，加上一天内的来源网段、多账号同源和挂机 */
    public static function needsAccessLog(string $metric): bool
    {
        return (self::METRICS[$metric][1] ?? null) === 'hour'
            || in_array($metric, ['share_daily', 'multi_accounts', 'bot_hours'], true);
    }

    public static function ruleOf(string $metric): string
    {
        return self::METRICS[$metric][0];
    }

    public static function label(string $rule): string
    {
        return self::LABELS[$rule] ?? $rule;
    }

    public static function metricLabel(string $metric): string
    {
        return self::METRICS[$metric][2] ?? $metric;
    }

    /** 给人看的数值：流量按 GB，其余带单位 */
    public static function format(string $metric, int $value): string
    {
        $unit = self::METRICS[$metric][3] ?? '';
        if ($unit === 'GB') {
            return round($value / 1073741824, 1) . ' GB';
        }
        return number_format($value) . ($unit === '' ? '' : " {$unit}");
    }

    /** @return string[] */
    public static function metricsOf(string $rule): array
    {
        return array_keys(array_filter(self::METRICS, static fn(array $m) => $m[0] === $rule));
    }
}
