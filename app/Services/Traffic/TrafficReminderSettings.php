<?php

namespace App\Services\Traffic;

/**
 * 流量提醒的全部可调数字（后台设置 → 这里夹到合理范围）。
 *
 * 判定逻辑在 TrafficReminderPolicy 里，它只吃这个对象，不读后台设置，方便单测。
 * 字节数都按 GiB 存在设置里（remind_traffic_*_gb），这里换成字节。
 */
final class TrafficReminderSettings
{
    public const GB = 1073741824;

    /** 后台设置键 => 默认值（ConfigController 按这张表显示；校验规则在 ConfigSave） */
    public const DEFAULTS = [
        // 「快用完」：按最近 window_days 天的日均用量预计 forecast_days 天内用完、而且会早于重置 / 到期日用完时发
        'remind_traffic_forecast_days' => 3,
        'remind_traffic_window_days' => 7,
        // 没法预测时（一次性套餐、刚开始用、没有统计）退回按百分比：用到这条线就发「快用完」（沿用原来的设置）
        'remind_traffic_percent' => 80,
        // 兜底：已过上面这条线、剩余不到 warn_gb、按速度又撑不到重置日，也发「快用完」；按量钱包只看这条；0 = 不要
        'remind_traffic_warn_gb' => 5,
        // 「仅剩一点」：能预测时 = 按速度一天内用完或剩余不到 low_gb；没法预测时 = 用到 low_percent 或剩余不到 low_gb
        // （按量钱包只看 GB）。按速度撑得到重置 / 到期日的人不发
        'remind_traffic_low_enable' => 1,
        'remind_traffic_low_percent' => 95,
        'remind_traffic_low_gb' => 1,
        // 「已用完」
        'remind_traffic_exhausted_enable' => 1,
        // 单日用量异常：今天用量 ≥ anomaly_gb 且 ≥ 平时日均 × anomaly_multiple；
        // 至少要有 anomaly_min_days 天的历史才判断，同一个人 anomaly_cooldown_days 天内最多一封
        'remind_traffic_anomaly_enable' => 1,
        'remind_traffic_anomaly_gb' => 30,
        'remind_traffic_anomaly_multiple' => 5,
        'remind_traffic_anomaly_min_days' => 3,
        'remind_traffic_anomaly_cooldown_days' => 7,
    ];

    /** 能预测时，「仅剩一点」= 按速度一天之内用完（或剩余不到 low_gb） */
    public const LOW_RUNOUT_DAYS = 1.0;

    public function __construct(
        public readonly int $forecastDays = 3,
        public readonly int $windowDays = 7,
        public readonly int $warnPercent = 80,
        public readonly int $warnBytes = 5 * self::GB,
        public readonly bool $lowEnable = true,
        public readonly int $lowPercent = 95,
        public readonly int $lowBytes = self::GB,
        public readonly bool $exhaustedEnable = true,
        public readonly bool $anomalyEnable = true,
        public readonly int $anomalyBytes = 30 * self::GB,
        public readonly int $anomalyMultiple = 5,
        public readonly int $anomalyMinDays = 3,
        public readonly int $anomalyCooldownDays = 7,
    ) {
    }

    /** 从后台设置读（$get 默认是 admin_setting；测试 / 样张可以传自己的取值函数） */
    public static function fromSettings(?callable $get = null): self
    {
        $get ??= static fn (string $key, $default) => admin_setting($key, $default);
        // 后台清空（存成 null / ''）的项按默认值算，不当成 0
        $raw = static function (string $key) use ($get) {
            $value = $get($key, self::DEFAULTS[$key]);
            return $value === null || $value === '' ? self::DEFAULTS[$key] : $value;
        };
        $int = static fn (string $key, int $min, int $max) => max($min, min($max, (int) $raw($key)));
        $bool = static fn (string $key) => (bool) (int) $raw($key);
        $window = $int('remind_traffic_window_days', 2, 30);

        return new self(
            forecastDays: $int('remind_traffic_forecast_days', 1, 14),
            windowDays: $window,
            warnPercent: $int('remind_traffic_percent', 50, 99),
            warnBytes: $int('remind_traffic_warn_gb', 0, 10000) * self::GB,
            lowEnable: $bool('remind_traffic_low_enable'),
            lowPercent: $int('remind_traffic_low_percent', 80, 99),
            lowBytes: $int('remind_traffic_low_gb', 0, 1000) * self::GB,
            exhaustedEnable: $bool('remind_traffic_exhausted_enable'),
            anomalyEnable: $bool('remind_traffic_anomaly_enable'),
            anomalyBytes: $int('remind_traffic_anomaly_gb', 1, 100000) * self::GB,
            anomalyMultiple: $int('remind_traffic_anomaly_multiple', 2, 100),
            // 历史天数不能比看的窗口还长，否则永远凑不够
            anomalyMinDays: min($window, $int('remind_traffic_anomaly_min_days', 1, 30)),
            anomalyCooldownDays: $int('remind_traffic_anomaly_cooldown_days', 1, 90),
        );
    }

    /** 后台「邮件」设置页要显示的当前值（GB 为单位） */
    public static function forAdmin(): array
    {
        // 显示实际生效的值（清空的按默认、超范围的已夹回）
        $s = self::fromSettings();
        return [
            'remind_traffic_forecast_days' => $s->forecastDays,
            'remind_traffic_window_days' => $s->windowDays,
            'remind_traffic_percent' => $s->warnPercent,
            'remind_traffic_warn_gb' => intdiv($s->warnBytes, self::GB),
            'remind_traffic_low_enable' => $s->lowEnable,
            'remind_traffic_low_percent' => $s->lowPercent,
            'remind_traffic_low_gb' => intdiv($s->lowBytes, self::GB),
            'remind_traffic_exhausted_enable' => $s->exhaustedEnable,
            'remind_traffic_anomaly_enable' => $s->anomalyEnable,
            'remind_traffic_anomaly_gb' => intdiv($s->anomalyBytes, self::GB),
            'remind_traffic_anomaly_multiple' => $s->anomalyMultiple,
            'remind_traffic_anomaly_min_days' => $s->anomalyMinDays,
            'remind_traffic_anomaly_cooldown_days' => $s->anomalyCooldownDays,
        ];
    }
}
