<?php

namespace Tests\Unit;

use App\Services\Traffic\TrafficReminderPolicy as P;
use App\Services\Traffic\TrafficReminderSettings as S;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 流量提醒的判定（纯计算，默认设置）：什么时候算「快用完 / 仅剩一点 / 已用完」、什么时候算单日用量异常。
 * 固定在 2026-12-04 15:00（UTC），今天已过去 15 小时。时间戳写成常数：数据提供器在 Laravel 启动前求值，
 * 用 strtotime 的话那时和跑测试时的默认时区不同（UTC / app.timezone），历史的日期键会对不上。
 */
class TrafficReminderPolicyTest extends TestCase
{
    private const GB = S::GB;
    private const DAY = 86400;

    private static function now(): int
    {
        return 1796396400;   // 2026-12-04 15:00:00 UTC
    }

    private static function today(): int
    {
        return self::now() - 15 * 3600;
    }

    /** $prior[0] = 昨天、[1] = 前天……（GB）；$today = 今天（GB） */
    private static function hist(array $prior, ?float $today = null): array
    {
        $h = [];
        foreach ($prior as $i => $gb) {
            $h[self::today() - ($i + 1) * self::DAY] = (int) ($gb * self::GB);
        }
        if ($today !== null) {
            $h[self::today()] = (int) ($today * self::GB);
        }
        return $h;
    }

    private static function decide(array $in, ?S $settings = null): array
    {
        return (new P($settings ?? new S()))->decide($in + ['now' => self::now(), 'today_start' => self::today()]);
    }

    private static function periodic(float $usedGb, float $daysToEnd, array $history, float $totalGb = 100): array
    {
        return [
            'kind' => P::KIND_PERIODIC, 'used' => (int) ($usedGb * self::GB), 'total' => (int) ($totalGb * self::GB),
            'period_end' => self::now() + (int) ($daysToEnd * self::DAY), 'history' => $history,
        ];
    }

    public static function stages(): array
    {
        $tenADay = self::hist(array_fill(0, 6, 10), 6);
        $oneADay = self::hist(array_fill(0, 6, 1), 0.5);
        return [
            '80% 但每天 1 GB、25 天后重置：不发（原来会发）' => [self::periodic(80, 25, self::hist(array_fill(0, 6, 1), 0.6)), P::NONE],
            '每天 10 GB、剩 25 GB、10 天后重置：预计 2.5 天用完 → 快用完' => [self::periodic(75, 10, $tenADay), P::WARN],
            '剩 40 GB、每天 10 GB（4 天）：先不发' => [self::periodic(60, 10, $tenADay), P::NONE],
            '剩 8 GB、每天 10 GB：一天内用完 → 仅剩一点' => [self::periodic(92, 10, $tenADay), P::LOW],
            '剩 0.5 GB 但 5 小时后就重置、每天 1 GB：不发' => [self::periodic(99.5, 0.2, $oneADay), P::NONE],
            '剩 4 GB、每天 1 GB、20 天后重置：兜底（≤5 GB 且 ≥80%）→ 快用完' => [self::periodic(96, 20, $oneADay), P::WARN],
            '剩 0.8 GB、每天 0.1 GB、20 天后重置：≤1 GB 且撑不到 → 仅剩一点' => [self::periodic(99.2, 20, self::hist(array_fill(0, 6, 0.1), 0.05)), P::LOW],
            '用完了 → 已用完' => [self::periodic(100, 20, []), P::EXHAUSTED],
            '还没有统计、85%：按百分比 → 快用完' => [self::periodic(85, 20, []), P::WARN],
            '一次性套餐 85% → 快用完' => [['kind' => P::KIND_ONETIME, 'used' => 85 * self::GB, 'total' => 100 * self::GB, 'history' => self::hist([10, 10], 1)], P::WARN],
            '一次性套餐 96% → 仅剩一点' => [['kind' => P::KIND_ONETIME, 'used' => 96 * self::GB, 'total' => 100 * self::GB], P::LOW],
            '一次性套餐 70%：不预测 → 不发' => [['kind' => P::KIND_ONETIME, 'used' => 70 * self::GB, 'total' => 100 * self::GB, 'history' => self::hist([30, 30], 20)], P::NONE],
            '按量钱包剩 4 GB → 快用完' => [['kind' => P::KIND_WALLET, 'used' => 96 * self::GB, 'total' => 100 * self::GB], P::WARN],
            '按量钱包剩 0.5 GB → 仅剩一点' => [['kind' => P::KIND_WALLET, 'used' => 199 * (self::GB / 2), 'total' => 100 * self::GB], P::LOW],
            '按量钱包剩 0.5 GB、自动补充够补 → 不发' => [['kind' => P::KIND_WALLET, 'used' => 199 * (self::GB / 2), 'total' => 100 * self::GB, 'covered' => true], P::NONE],
            '按量钱包用了 95% 但还剩 50 GB：不看百分比 → 不发' => [['kind' => P::KIND_WALLET, 'used' => 950 * self::GB, 'total' => 1000 * self::GB], P::NONE],
            '没有额度 → 不发' => [['kind' => P::KIND_PERIODIC, 'used' => 0, 'total' => 0], P::NONE],
        ];
    }

    #[DataProvider('stages')]
    public function test_stage(array $in, int $expected): void
    {
        $this->assertSame($expected, self::decide($in)['stage']);
    }

    public function test_forecast_numbers(): void
    {
        $r = self::decide(self::periodic(75, 10, self::hist(array_fill(0, 6, 10), 6)));
        $this->assertTrue($r['forecast']);
        // 66 GB ÷ 6.625 天 ≈ 9.96 GB/天，剩 25 GB ≈ 2.5 天
        $this->assertEqualsWithDelta(2.51, $r['runout_days'], 0.02);
        $this->assertEqualsWithDelta(10.0, $r['days_left'], 0.001);

        // 今天上午才开始用：不按几小时放大成一天几十倍
        $this->assertSame(3.0 * self::GB, P::dailyRate([self::today() => 3 * self::GB], self::today() + 3600));
        $this->assertNull(P::dailyRate([], self::now()), '没有记录 = 不知道，不当成 0');
        $this->assertFalse(self::decide(self::periodic(85, 20, []))['forecast']);
    }

    public function test_exhausted_and_low_can_be_switched_off(): void
    {
        $off = new S(lowEnable: false, exhaustedEnable: false);
        $this->assertSame(P::NONE, self::decide(self::periodic(100, 20, []), $off)['stage']);
        $this->assertSame(P::WARN, self::decide(self::periodic(96, 20, []), $off)['stage']);
    }

    public static function anomalies(): array
    {
        return [
            '平时每天 2 GB、今天 40 GB → 异常' => [self::hist([2, 2, 2, 2], 40), null, true],
            '冷却期内（3 天前刚提醒过）→ 不发' => [self::hist([2, 2, 2, 2], 40), self::now() - 3 * self::DAY, false],
            '过了冷却期 → 再发' => [self::hist([2, 2, 2, 2], 40), self::now() - 8 * self::DAY, true],
            '只有 2 天历史 → 不判' => [self::hist([2, 2], 40), null, false],
            '今天 25 GB（不到 30 GB 起点）→ 不发' => [self::hist([2, 2, 2, 2], 25), null, false],
            '平时就每天 20 GB、今天 60 GB（3 倍）→ 不发' => [self::hist([20, 20, 20, 20], 60), null, false],
            '6 天前才第一次用（3 GB）、今天 40 GB → 异常（平时 0.5 GB/天）' => [self::hist([0, 0, 0, 0, 0, 3], 40), null, true],
        ];
    }

    #[DataProvider('anomalies')]
    public function test_anomaly(array $history, ?int $lastAt, bool $expected): void
    {
        $in = self::periodic(50, 20, $history, 1000) + ['anomaly_last_at' => $lastAt];
        $this->assertSame($expected, self::decide($in)['anomaly']);
    }

    public function test_anomaly_reports_today_and_usual(): void
    {
        $r = self::decide(self::periodic(50, 20, self::hist([2, 2, 2, 2], 40), 1000));
        $this->assertSame(40 * self::GB, $r['today_bytes']);
        $this->assertEqualsWithDelta(2.0 * self::GB, $r['baseline'], 1);
    }

    public function test_settings_are_clamped_and_blank_means_default(): void
    {
        $s = S::fromSettings(fn (string $key, $default) => [
            'remind_traffic_anomaly_gb' => '',
            'remind_traffic_forecast_days' => 99,
            'remind_traffic_anomaly_min_days' => 20,
            'remind_traffic_percent' => null,
            'remind_traffic_low_enable' => '0',
        ][$key] ?? $default);
        $this->assertSame(30 * self::GB, $s->anomalyBytes);
        $this->assertSame(14, $s->forecastDays);
        $this->assertSame(7, $s->anomalyMinDays, '历史天数不能比看的窗口（7 天）还长');
        $this->assertSame(80, $s->warnPercent);
        $this->assertFalse($s->lowEnable);

        $defaults = S::fromSettings(fn (string $key, $default) => $default);
        $this->assertEquals(new S(), $defaults, '默认值表和构造函数默认值一致');
    }
}
