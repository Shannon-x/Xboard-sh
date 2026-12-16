<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficResetService;
use App\Support\Setting;
use Carbon\Carbon;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 过期后才续费 = 新开周期，必须重置流量。
 *
 * 定时重置只处理未过期用户，到期那一刻排定的重置会被跳过。续费若照「叠加」处理，
 * 上个周期用掉的流量就整月带进新周期（工单 #6581：到期 23 分钟后续月付，已用 283G/300G，
 * 没到重开阈值 95%；工单 #6616：到期 3 天后续月付，已用 550G/550G，被「重置日早于到期日」挡住）。
 *
 * 不碰数据库：TrafficResetService 换成只记调用、在内存里清零的桩件。
 */
class RenewalAfterExpiryTest extends TestCase
{
    private const GB = 1073741824;
    private const DAY = 86400;

    /** @var array<int, array{user:int, source:string, preserve:bool}> */
    private array $resets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resets = [];

        $this->app->instance(Setting::class, new class extends Setting {
            public function __construct()
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return null;
            }
        });

        $resets = &$this->resets;
        $this->app->instance(TrafficResetService::class, new class($resets) extends TrafficResetService {
            private array $log;

            public function __construct(array &$log)
            {
                $this->log = &$log;
            }

            public function performReset(
                User $user,
                string $triggerSource = TrafficResetLog::SOURCE_MANUAL,
                bool $preserveSchedule = false
            ): bool {
                $this->log[] = ['user' => (int) $user->id, 'source' => $triggerSource, 'preserve' => $preserveSchedule];
                $user->u = 0;
                $user->d = 0;
                return true;
            }
        });
    }

    private function renew(
        int $oldExpiredAt,
        ?int $nextResetAt,
        int $usedTraffic,
        int $quotaGb,
        int $topupGb = 0,
        string $period = Plan::PERIOD_MONTHLY
    ): User {
        $plan = new Plan();
        $plan->id = 19;
        $plan->group_id = 1;
        $plan->transfer_enable = $quotaGb;
        $plan->reset_traffic_method = Plan::RESET_TRAFFIC_MONTHLY;

        $user = new User();
        $user->id = 29216;
        $user->plan_id = $plan->id;
        $user->group_id = $plan->group_id;
        $user->expired_at = $oldExpiredAt;
        $user->next_reset_at = $nextResetAt;
        $user->transfer_enable = ($quotaGb + $topupGb) * self::GB;
        $user->transfer_topup = $topupGb * self::GB;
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

    private function monthFromNow(): int
    {
        return Carbon::createFromTimestamp(time(), date_default_timezone_get())->addMonth()->timestamp;
    }

    /** 工单 #6581：到期 23 分钟后续费，用量 94%（没到 95% 重开阈值），加购 50G 仍挂着 */
    public function test_ticket_6581_renewal_shortly_after_expiry_resets_traffic(): void
    {
        $expiredAt = time() - 23 * 60;

        $user = $this->renew($expiredAt, $expiredAt, 283 * self::GB, 250, 50);

        $this->assertCount(1, $this->resets, '过期续费必须重置一次流量');
        $this->assertSame(TrafficResetLog::SOURCE_ORDER, $this->resets[0]['source']);
        $this->assertFalse($this->resets[0]['preserve'], '开新周期要按新到期日重排重置日');
        $this->assertSame(0, (int) $user->u + (int) $user->d);
        $this->assertSame(250 * self::GB, (int) $user->transfer_enable, '旧周期的加购不带进新周期');
        $this->assertSame(0, (int) $user->transfer_topup);
        $this->assertEqualsWithDelta($this->monthFromNow(), (int) $user->expired_at, 5);
    }

    /** 工单 #6616：到期 3 天后续费，排定的重置日比到期日早几十秒（条件③会挡住重开） */
    public function test_ticket_6616_renewal_days_after_expiry_resets_traffic(): void
    {
        $expiredAt = time() - 3 * self::DAY;

        $user = $this->renew($expiredAt, $expiredAt - 36, 550 * self::GB, 550);

        $this->assertCount(1, $this->resets);
        $this->assertSame(0, (int) $user->u + (int) $user->d);
        $this->assertSame(550 * self::GB, (int) $user->transfer_enable);
        $this->assertEqualsWithDelta($this->monthFromNow(), (int) $user->expired_at, 5);
    }

    /** 恰好在到期那一刻付款也算过期（定时任务同样只认 expired_at > now） */
    public function test_renewal_exactly_at_expiry_counts_as_expired(): void
    {
        $user = $this->renew(time(), time(), 10 * self::GB, 100);

        $this->assertCount(1, $this->resets);
        $this->assertSame(0, (int) $user->u + (int) $user->d);
    }

    /** 没过期、流量还多：照旧叠加时长，不重置，加购原样保留 */
    public function test_renewal_before_expiry_with_traffic_left_still_stacks(): void
    {
        $expiredAt = time() + 10 * self::DAY;

        $user = $this->renew($expiredAt, $expiredAt, 20 * self::GB, 250, 50);

        $this->assertCount(0, $this->resets, '没过期的续费不应触发重置');
        $this->assertSame(20 * self::GB, (int) $user->u + (int) $user->d);
        $this->assertSame(300 * self::GB, (int) $user->transfer_enable);
        $this->assertSame(
            Carbon::createFromTimestamp($expiredAt, date_default_timezone_get())->addMonth()->timestamp,
            (int) $user->expired_at
        );
    }

    /** 新购不走这条分支（新购在前面已经重置过，不应再重置第二次） */
    public function test_new_purchase_is_not_double_reset(): void
    {
        $plan = new Plan();
        $plan->id = 19;
        $plan->group_id = 1;
        $plan->transfer_enable = 250;
        $plan->reset_traffic_method = Plan::RESET_TRAFFIC_MONTHLY;

        $user = new User();
        $user->id = 1;
        $user->expired_at = time() - self::DAY;
        $user->next_reset_at = null;
        $user->transfer_enable = 250 * self::GB;
        $user->transfer_topup = 0;
        $user->u = 0;
        $user->d = 5 * self::GB;
        $user->setRelation('plan', $plan);

        $order = new Order();
        $order->type = Order::TYPE_NEW_PURCHASE;
        $order->period = Plan::PERIOD_MONTHLY;
        $service = new OrderService($order);
        $service->user = $user;

        $method = new ReflectionMethod(OrderService::class, 'buyByPeriod');
        $method->setAccessible(true);
        $method->invoke($service, $order, $plan);

        $this->assertCount(1, $this->resets);
    }
}
