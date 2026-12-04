<?php

namespace App\Services\Traffic;

/**
 * 流量提醒的判定：给一个用户此刻的用量和最近几天的每日用量，算该发哪一档、是不是单日用量异常。
 *
 * 纯计算，不碰数据库、不读设置，什么时候调用、发不发、怎么去重由 TrafficReminderService 管。
 *
 * 三档（每个周期每档最多一封，档位只升不降，用量回落后由 Service 重新武装）：
 *   1 快用完  —— 能预测（有重置 / 到期日、有最近的用量）：按最近日均预计 forecast_days 天内用完，
 *               而且会早于重置 / 到期日用完；或者已过 warn_percent、剩余不到 warn_gb、按速度撑不到那天。
 *               不能预测（一次性套餐、还没有统计）：用到 warn_percent。按量钱包：剩余不到 warn_gb。
 *   2 仅剩一点 —— 能预测：按速度一天内用完，或剩余不到 low_gb；不能预测：用到 low_percent 或剩余不到 low_gb。
 *   3 已用完  —— 已用 ≥ 总量。
 * 能预测、且按现在的速度撑得到重置 / 到期日的人，前两档都不发：这是原来最常见的误报（用到 80% 但月底才用完）。
 * 按量钱包开了自动补充、余额够补一份的，前两档也不发（会自动补上，提醒了也不用做什么）。
 *
 * 单日用量异常：今天的用量 ≥ anomaly_gb，且 ≥ 之前几天日均 × anomaly_multiple；
 * 之前至少要有 anomaly_min_days 天的记录（新用户没有「平时」可比），距上次异常提醒超过冷却期。
 */
final class TrafficReminderPolicy
{
    public const NONE = 0;
    public const WARN = 1;
    public const LOW = 2;
    public const EXHAUSTED = 3;

    public const KIND_PERIODIC = 'periodic';
    public const KIND_ONETIME = 'onetime';
    public const KIND_WALLET = 'wallet';

    private const DAY = 86400;

    public function __construct(private readonly TrafficReminderSettings $settings)
    {
    }

    /**
     * @param array{
     *   kind: string,
     *   used: int,
     *   total: int,
     *   now: int,
     *   today_start: int,
     *   period_end?: ?int,
     *   history?: array<int, int>,
     *   covered?: bool,
     *   anomaly_last_at?: ?int,
     * } $in history = 窗口内每天的用量（键是当天 0 点的时间戳，含今天，已按倍率）
     *
     * @return array{
     *   stage: int, anomaly: bool, rate: ?float, runout_days: ?float, days_left: ?float,
     *   period_end: ?int, today_bytes: int, baseline: ?float, forecast: bool,
     * }
     */
    public function decide(array $in): array
    {
        $s = $this->settings;
        $kind = (string) $in['kind'];
        $used = max(0, (int) $in['used']);
        $total = max(0, (int) $in['total']);
        $now = (int) $in['now'];
        $todayStart = (int) $in['today_start'];
        $history = $in['history'] ?? [];
        $periodEnd = $kind === self::KIND_PERIODIC ? ($in['period_end'] ?? null) : null;
        if ($periodEnd !== null && $periodEnd <= $now) {
            $periodEnd = null;
        }

        $rate = self::dailyRate($history, $now);
        $today = (int) ($history[$todayStart] ?? 0);
        $anomaly = $this->anomaly($history, $todayStart, $today, $now, $in['anomaly_last_at'] ?? null);

        $remaining = $total - $used;
        $percent = $total > 0 ? $used / $total * 100 : 100.0;
        $daysLeft = $periodEnd !== null ? ($periodEnd - $now) / self::DAY : null;
        // 能预测：有截止日（重置 / 到期）、而且知道最近的用量速度
        $forecast = $daysLeft !== null && $rate !== null;
        $runout = $forecast && $rate > 0 ? max(0, $remaining) / $rate : null;

        $out = [
            'stage' => self::NONE,
            'anomaly' => $anomaly,
            'rate' => $rate,
            'runout_days' => $runout,
            'days_left' => $daysLeft,
            'period_end' => $periodEnd,
            'today_bytes' => $today,
            'baseline' => $this->baseline($history, $todayStart),
            'forecast' => $forecast,
        ];

        if ($total <= 0) {
            return $out;
        }
        if ($used >= $total) {
            $out['stage'] = $s->exhaustedEnable ? self::EXHAUSTED : self::NONE;
            return $out;
        }
        if ($kind === self::KIND_WALLET && !empty($in['covered'])) {
            return $out;
        }

        if ($kind === self::KIND_WALLET) {
            $low = $s->lowEnable && $remaining <= $s->lowBytes;
            $warn = $s->warnBytes > 0 && $remaining <= $s->warnBytes;
        } elseif ($forecast) {
            // 按现在的速度会在截止日之前用完才算有风险；速度为 0 = 最近没在用，撑得到。
            // 不留余量：每次上报流量都会重新算，速度上来了下一次就会判到；邮件里写的「早于重置日」也必须是真的
            $atRisk = $runout !== null && $runout < $daysLeft;
            $low = $s->lowEnable && $atRisk
                && ($runout <= TrafficReminderSettings::LOW_RUNOUT_DAYS || $remaining <= $s->lowBytes);
            $warn = $atRisk && (
                $runout <= $s->forecastDays
                || ($s->warnBytes > 0 && $remaining <= $s->warnBytes && $percent >= $s->warnPercent)
            );
        } else {
            $low = $s->lowEnable && ($percent >= $s->lowPercent || $remaining <= $s->lowBytes);
            $warn = $percent >= $s->warnPercent;
        }

        $out['stage'] = $low ? self::LOW : ($warn ? self::WARN : self::NONE);
        return $out;
    }

    /**
     * 最近的日均用量（字节 / 天）：窗口里从第一天有用量算到现在。
     * 一条记录都没有（统计没跟上、或者真没用）返回 null，表示「不知道」，不当成 0。
     *
     * @param array<int, int> $history
     */
    public static function dailyRate(array $history, int $now): ?float
    {
        $first = null;
        $sum = 0;
        foreach ($history as $day => $bytes) {
            $bytes = (int) $bytes;
            if ($bytes <= 0) {
                continue;
            }
            $sum += $bytes;
            $first = $first === null ? (int) $day : min($first, (int) $day);
        }
        if ($first === null) {
            return null;
        }
        // 至少按一天算：今天上午刚开始用的人不会被放大成一天几十倍
        $days = max(1.0, ($now - $first) / self::DAY);
        return $sum / $days;
    }

    /**
     * 今天以前的日均（字节 / 天），从窗口里第一天有记录算到昨天；之前的记录不够 anomaly_min_days 天返回 null。
     *
     * @param array<int, int> $history
     */
    private function baseline(array $history, int $todayStart): ?float
    {
        $first = null;
        $sum = 0;
        foreach ($history as $day => $bytes) {
            $day = (int) $day;
            if ($day >= $todayStart || (int) $bytes <= 0) {
                continue;
            }
            $sum += (int) $bytes;
            $first = $first === null ? $day : min($first, $day);
        }
        if ($first === null) {
            return null;
        }
        $span = (int) round(($todayStart - $first) / self::DAY);
        if ($span < $this->settings->anomalyMinDays) {
            return null;
        }
        return $sum / $span;
    }

    /** @param array<int, int> $history */
    private function anomaly(array $history, int $todayStart, int $today, int $now, ?int $lastAt): bool
    {
        $s = $this->settings;
        if (!$s->anomalyEnable || $today < $s->anomalyBytes) {
            return false;
        }
        if ($lastAt !== null && $now - $lastAt < $s->anomalyCooldownDays * self::DAY) {
            return false;
        }
        $baseline = $this->baseline($history, $todayStart);
        return $baseline !== null && $today >= $baseline * $s->anomalyMultiple;
    }
}
