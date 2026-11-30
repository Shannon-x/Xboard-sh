<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Support\Setting;
use Carbon\Carbon;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 续费「重开周期」判定规则。
 *
 * 规则：同套餐续费时，若 ① 流量已耗尽 且 ② 从今天重开不会缩短到期日
 * 且 ③ 旧到期日之前不会再有流量重置，则到期日从付款时刻重算并立即重置流量；
 * 否则维持原有的「时间叠加、不重置流量」。
 *
 * 三个条件各自挡住一类事故：
 *   ① 挡「手滑提前续费」——还剩大半配额的用户被重开会白丢时间。
 *   ② 挡「长周期买短周期」——年付剩 11 个月的用户流量跑完时也满足①，
 *      若只看① 就会被一张月付单把 11 个月烧成 1 个月。
 *   ③ 挡「按月重置的长周期用户某月跑完流量再续费」——剩下的月份每月还会重置，
 *      不是空壳（user 12983 / 工单 #5810：半年付丢了约 140 天）。
 *
 * 本测试不碰数据库：只驱动纯判定函数和不落库的续费叠加路径，
 * Setting 用桩件顶掉以免 admin_setting() 查库。
 */
class RenewalRestartCycleTest extends TestCase
{
    private const GB = 1073741824;
    private const DAY = 86400;

    protected function setUp(): void
    {
        parent::setUp();

        // admin_setting('advance_cycle_used_ratio') 会走 Setting::get()，这里让它一律回落默认值 0.95
        $this->app->instance(Setting::class, new class extends Setting {
            public function __construct()
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return null;
            }
        });
    }

    private function decide(
        int $type,
        string $period,
        ?int $oldExpiredAt,
        int $usedTraffic,
        int $transferEnable,
        ?int $upcomingResetAt = null
    ): bool {
        // 不给构造函数传属性：Order 的 $guarded 会让 fill() 去查表结构，而这套测试不跑 migration。
        $order = new Order();
        $order->type = $type;
        $order->period = $period;

        $method = new ReflectionMethod(OrderService::class, 'shouldRestartRenewalCycle');
        $method->setAccessible(true);

        return $method->invoke(
            new OrderService($order),
            $order,
            $oldExpiredAt,
            $usedTraffic,
            $transferEnable,
            $upcomingResetAt
        );
    }

    /** 月付用户第 5 天跑完流量续月付 → 重开（今天+1月 = Day35 晚于原到期 Day31） */
    public function test_monthly_exhausted_restarts_cycle(): void
    {
        $this->assertTrue($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (26 * self::DAY),   // 还剩 26 天
            100 * self::GB,              // 用满
            100 * self::GB
        ));
    }

    /** 月付用户第 2 天没跑完就续费 → 不重开，走叠加，保住剩余 28 天 */
    public function test_monthly_with_traffic_left_keeps_stacking(): void
    {
        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (28 * self::DAY),
            10 * self::GB,               // 只用了 10%
            100 * self::GB
        ));
    }

    /** 关键防线：年付剩 11 个月、流量跑完时买月付 → 条件②不成立 → 不重开 */
    public function test_yearly_remainder_is_never_burned_by_a_monthly_renewal(): void
    {
        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (330 * self::DAY),  // 还剩约 11 个月
            500 * self::GB,              // 流量确实跑完了（条件①满足）
            500 * self::GB
        ));
    }

    /** 季付剩 20 天、流量跑完买月付 → 今天+1月 晚于原到期日 → 重开，用户还多赚 10 天 */
    public function test_short_remainder_restarts_and_extends(): void
    {
        $this->assertTrue($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (20 * self::DAY),
            300 * self::GB,
            300 * self::GB
        ));
    }

    /** 恰好卡在 95% 阈值上：达到即算耗尽 */
    public function test_threshold_is_inclusive_at_95_percent(): void
    {
        $enable = 100 * self::GB;

        $this->assertTrue($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (26 * self::DAY),
            (int) ceil($enable * 0.95),
            $enable
        ));

        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (26 * self::DAY),
            (int) ceil($enable * 0.95) - 1,
            $enable
        ));
    }

    /** 新购 / 套餐变更 / 流量重置包都不走这条规则 */
    public function test_only_renewal_type_is_affected(): void
    {
        foreach ([Order::TYPE_NEW_PURCHASE, Order::TYPE_UPGRADE, Order::TYPE_RESET_TRAFFIC] as $type) {
            $this->assertFalse(
                $this->decide($type, Plan::PERIOD_MONTHLY, time() + (26 * self::DAY), 100 * self::GB, 100 * self::GB),
                "type={$type} 不应触发续费重开周期"
            );
        }
    }

    /** 永久订阅（expired_at = null）没有周期可重开 */
    public function test_lifetime_subscription_is_untouched(): void
    {
        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            null,
            500 * self::GB,
            500 * self::GB
        ));
    }

    /** 无流量配额时不做判定，避免除零式的误判 */
    public function test_zero_quota_does_not_restart(): void
    {
        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (26 * self::DAY),
            0,
            0
        ));
    }

    /** 重开后的到期日就是「今天 + 新周期」，不含旧周期残留 */
    public function test_restarted_expiration_is_exactly_one_period_from_now(): void
    {
        $order = new Order();
        $order->type = Order::TYPE_RENEWAL;
        $order->period = Plan::PERIOD_MONTHLY;

        $method = new ReflectionMethod(OrderService::class, 'getTime');
        $method->setAccessible(true);
        $restarted = $method->invoke(new OrderService($order), Plan::PERIOD_MONTHLY, time());

        $this->assertEqualsWithDelta(
            Carbon::now()->addMonth()->timestamp,
            $restarted,
            5
        );
    }

    /** 条件③：半年付、每月重置、本月流量用完、旧到期还剩 4 个多月 → 明天就会重置，剩余不是空壳 → 不重开 */
    public function test_half_yearly_with_monthly_reset_ahead_keeps_stacking(): void
    {
        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_HALF_YEARLY,
            time() + (140 * self::DAY),   // 旧到期还剩约 140 天
            71 * self::GB,                // 66G 套餐已用超
            66 * self::GB,
            time() + (6 * 3600)           // 6 小时后（下月 1 号）就会重置
        ));
    }

    /** 条件③：月付、每月 1 号重置、1 号早于到期日 → 叠加后照常在 1 号拿到新流量 → 不重开 */
    public function test_monthly_with_first_day_reset_before_expiry_keeps_stacking(): void
    {
        $this->assertFalse($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            time() + (20 * self::DAY),
            100 * self::GB,
            100 * self::GB,
            time() + (5 * self::DAY)
        ));
    }

    /** 条件③：下次重置恰好落在到期日（按到期日月重置的月付）→ 到期前没有新流量 → 照常重开 */
    public function test_reset_exactly_at_expiry_still_restarts(): void
    {
        $expiredAt = time() + (26 * self::DAY);
        $this->assertTrue($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            $expiredAt,
            100 * self::GB,
            100 * self::GB,
            $expiredAt
        ));
    }

    /** 条件③：下次重置在到期日之后 → 到期前没有新流量 → 照常重开 */
    public function test_reset_after_expiry_still_restarts(): void
    {
        $expiredAt = time() + (26 * self::DAY);
        $this->assertTrue($this->decide(
            Order::TYPE_RENEWAL,
            Plan::PERIOD_MONTHLY,
            $expiredAt,
            100 * self::GB,
            100 * self::GB,
            $expiredAt + self::DAY
        ));
    }

    /**
     * 构造一个不落库的续费场景，跑 buyByPeriod 的叠加路径（叠加路径不触发 performReset，不需要数据库）。
     */
    private function renewWithoutDatabase(
        string $period,
        int $resetMethod,
        int $oldExpiredAt,
        ?int $nextResetAt,
        int $usedTraffic,
        int $quotaGb
    ): User {
        $plan = new Plan();
        $plan->id = 29;
        $plan->group_id = 1;
        $plan->transfer_enable = $quotaGb;
        $plan->reset_traffic_method = $resetMethod;

        $user = new User();
        $user->id = 12983;
        $user->plan_id = $plan->id;
        $user->group_id = $plan->group_id;
        $user->expired_at = $oldExpiredAt;
        $user->next_reset_at = $nextResetAt;
        $user->transfer_enable = $quotaGb * self::GB;
        $user->transfer_topup = 0;
        $user->u = 0;
        $user->d = $usedTraffic;
        $user->setRelation('plan', $plan);

        $order = new Order();
        $order->type = Order::TYPE_RENEWAL;
        $order->period = $period;

        $service = new OrderService($order);
        $service->user = $user;

        $method = new ReflectionMethod(OrderService::class, 'buyByPeriod');
        $method->setAccessible(true);
        $method->invoke($service, $order, $plan);

        return $user;
    }

    private function addMonthsLocal(int $timestamp, int $months): int
    {
        return Carbon::createFromTimestamp($timestamp, date_default_timezone_get())->addMonths($months)->timestamp;
    }

    /**
     * 工单 #5810 原样复现：半年付、每月 1 号重置、本月 66G 用超后续半年。
     * 库里排定的下次重置（6 小时后）早于旧到期 → 不重开，到期日 = 旧到期 + 6 个月，流量不动。
     */
    public function test_ticket_5810_half_yearly_renewal_stacks_onto_old_expiry(): void
    {
        $oldExpiredAt = time() + (140 * self::DAY);
        $used = 71 * self::GB;

        $user = $this->renewWithoutDatabase(
            Plan::PERIOD_HALF_YEARLY,
            Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
            $oldExpiredAt,
            time() + (6 * 3600),
            $used,
            66
        );

        $this->assertSame($this->addMonthsLocal($oldExpiredAt, 6), (int) $user->expired_at);
        $this->assertSame($used, (int) $user->u + (int) $user->d, '叠加路径不应重置已用流量');
        $this->assertSame(66 * self::GB, (int) $user->transfer_enable);
    }

    /** 库里没有排定 next_reset_at 时，按套餐的重置方式现算（每月 1 号必然早于 4 个多月后的到期日） */
    public function test_missing_schedule_falls_back_to_calculated_reset(): void
    {
        $oldExpiredAt = time() + (140 * self::DAY);

        $user = $this->renewWithoutDatabase(
            Plan::PERIOD_HALF_YEARLY,
            Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
            $oldExpiredAt,
            null,
            71 * self::GB,
            66
        );

        $this->assertSame($this->addMonthsLocal($oldExpiredAt, 6), (int) $user->expired_at);
    }

    /** 不重置的套餐：即便库里残留了 next_reset_at，也视为到期前不会再重置 */
    public function test_never_reset_plan_reports_no_upcoming_reset(): void
    {
        $plan = new Plan();
        $plan->id = 1;
        $plan->reset_traffic_method = Plan::RESET_TRAFFIC_NEVER;

        $user = new User();
        $user->expired_at = time() + (140 * self::DAY);
        $user->next_reset_at = time() + self::DAY;
        $user->setRelation('plan', $plan);

        $order = new Order();
        $order->type = Order::TYPE_RENEWAL;
        $order->period = Plan::PERIOD_HALF_YEARLY;
        $service = new OrderService($order);
        $service->user = $user;

        $method = new ReflectionMethod(OrderService::class, 'resolveUpcomingResetAt');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($service));
    }
}
