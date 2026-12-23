<?php

namespace Tests\Feature;

use App\Jobs\SendBillingMailJob;
use App\Jobs\SendEmailJob;
use App\Models\Order;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\Billing\BillingDocumentService;
use App\Services\Mcp\McpAccountSettings;
use App\Services\RenewService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 续费助手：快捷续费规格（上次配置 + 现价）与自动续费（余额足够时后台代下单）。
 */
class AutoRenewTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private ServerGroup $base;
    private ServerGroup $premium;

    protected function setUp(): void
    {
        parent::setUp();
        // 这个套件按封数数邮件；付款开通顺带发的邮箱验证邮件（EmailVerificationTest 单独测）在这里关掉
        config(['v2board.email_verify_nudge_enable' => 0]);
        // 站点设置走 Cache::store('redis')：桩成内存驱动并丢掉启动时建好的 Setting 实例，
        // 本机开着 Redis、缓存里留着开发库的站点设置时，通知里的链接也不会变成开发库的 app_url
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Bus::fake([SendEmailJob::class, SendBillingMailJob::class]);   // 只拦邮件；OrderHandleJob::dispatchSync 照常执行
        $this->base = $this->group('基础');
        $this->premium = $this->group('10x 专线');
    }

    private function group(string $name): ServerGroup
    {
        $g = new ServerGroup();
        $g->name = $name;
        $g->save();
        return $g;
    }

    private function plan(array $overrides = []): Plan
    {
        return Plan::create($overrides + [
            'name' => '标准版', 'capacity_limit' => null, 'group_id' => $this->base->id,
            'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100,
            'reset_traffic_method' => 1,
            'prices' => ['monthly' => 10, 'yearly' => 100],
        ]);
    }

    private function addonPlan(): Plan
    {
        return $this->plan(['customization' => [
            'transfer_enable' => ['mode' => 'fixed'], 'device_limit' => ['mode' => 'fixed'], 'speed_limit' => ['mode' => 'fixed'],
            'addon_groups' => [(string) $this->premium->id => ['mode' => 'optional', 'price' => 500, 'label' => '高速通道']],
        ]]);
    }

    private function user(Plan $plan, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(12) . '@example.test', 'password' => 'test',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => $plan->id, 'group_id' => $plan->group_id, 'balance' => 0,
            'transfer_enable' => 100 * self::GB, 'u' => 0, 'd' => 0,
            'device_limit' => 2, 'speed_limit' => 100,
            'expired_at' => time() + 20 * 3600,   // 20 小时后到期：落在 24h 提前窗口内
        ]);
    }

    private function completedOrder(User $user, Plan $plan, string $period, int $type = Order::TYPE_NEW_PURCHASE): Order
    {
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => $period, 'type' => $type,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 1000, 'status' => Order::STATUS_COMPLETED,
        ]);
        // 夹具是上个周期买的单；刚买过同套餐同周期再下单要客户确认（见 RepeatOrderGuardTest）
        Order::where('id', $order->id)->update(['created_at' => time() - 86400]);
        return $order->refresh();
    }

    // ───────────────────────── 续费规格 ─────────────────────────

    public function test_spec_follows_the_last_order_period_and_includes_addons_and_vip_discount(): void
    {
        $plan = $this->addonPlan();
        $user = $this->user($plan, ['discount' => 10, 'plan_options' => [
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100,
            'addon_groups' => [$this->premium->id], 'granted_groups' => [$this->premium->id],
        ]]);
        $this->completedOrder($user, $plan, 'monthly');
        $this->completedOrder($user, $plan, 'yearly', Order::TYPE_RENEWAL);   // 最近一单是年付

        $spec = (new RenewService())->resolveSpec($user);
        $this->assertTrue($spec['available']);
        $this->assertSame('yearly', $spec['period']);
        $this->assertSame(10000 + 5000, $spec['list_amount'], '年付 ¥100 + 增值组 ¥5/月 × 10（年付折扣比例）');
        $this->assertSame(13500, $spec['amount'], '扣 10% 专属折扣');
        $this->assertSame([$this->premium->id], $spec['options']['addon_groups']);
        $this->assertSame(['高速通道'], $spec['summary']['addon_names']);
        $this->assertSame(100, $spec['summary']['transfer_enable']);
    }

    public function test_spec_falls_back_to_monthly_and_reports_unrenewable_plans(): void
    {
        $plan = $this->plan();
        $user = $this->user($plan);   // 没有任何订单
        $spec = (new RenewService())->resolveSpec($user);
        $this->assertTrue($spec['available']);
        $this->assertSame('monthly', $spec['period']);
        $this->assertSame(1000, $spec['amount']);

        $plan->update(['renew' => false]);
        $spec = (new RenewService())->resolveSpec($user->fresh());
        $this->assertFalse($spec['available']);
        $this->assertSame('not_purchasable', $spec['reason']);

        $lifetime = $this->user($this->plan(['name' => '永久']), ['expired_at' => null]);
        $this->assertSame('lifetime', (new RenewService())->resolveSpec($lifetime)['reason']);
    }

    public function test_subscribe_payload_and_toggle_via_existing_user_update_endpoint(): void
    {
        $plan = $this->plan();
        $user = $this->user($plan, ['balance' => 600]);
        Sanctum::actingAs($user);

        $renew = $this->getJson('/api/v1/user/getSubscribe')->assertOk()->json('data.renew');
        $this->assertSame(7, $renew['prompt_days']);
        $this->assertTrue($renew['spec']['available']);
        $this->assertSame(1000, $renew['spec']['amount']);
        $this->assertFalse($renew['auto']['enabled']);
        $this->assertFalse($renew['auto']['balance_enough']);
        $this->assertSame(400, $renew['auto']['shortfall']);

        $this->postJson('/api/v1/user/update', ['auto_renew' => 1])->assertOk();
        $this->assertSame(1, (int) $user->fresh()->auto_renew);
        $this->assertSame(1, (int) $this->getJson('/api/v1/user/info')->assertOk()->json('data.auto_renew'));
        // 旧前端只传两个提醒开关：照常工作，不碰 auto_renew
        $this->postJson('/api/v1/user/update', ['remind_expire' => 0])->assertOk();
        $this->assertSame(1, (int) $user->fresh()->auto_renew);
    }

    // ───────────────────────── 快捷续费：增值线路可加可减 ─────────────────────────

    public function test_spec_lists_optional_addons_with_period_price_and_last_selection(): void
    {
        $plan = $this->addonPlan();
        $with = $this->user($plan, ['plan_options' => [
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100,
            'addon_groups' => [$this->premium->id], 'granted_groups' => [$this->premium->id],
        ]]);
        $this->completedOrder($with, $plan, 'yearly');
        $spec = (new RenewService())->resolveSpec($with);
        $this->assertSame([[
            'id' => $this->premium->id, 'name' => '高速通道', 'server_count' => 0,
            'price' => 5000, 'selected' => true,   // ¥5/月 × 10（年付 ¥100 / 月付 ¥10）
        ]], $spec['addons']);
        $this->assertSame(0, $spec['discount']);

        $without = $this->user($plan);   // 上次没买：列出来但未选中，月付原价
        $this->assertSame([['id' => $this->premium->id, 'name' => '高速通道', 'server_count' => 0, 'price' => 500, 'selected' => false]],
            (new RenewService())->resolveSpec($without)['addons']);

        // 管理员手工授予的组用户已经有了，不再列出来卖；included 的组也不可选
        $granted = $this->user($plan, ['admin_group_ids' => [$this->premium->id]]);
        $this->assertSame([], (new RenewService())->resolveSpec($granted)['addons']);
        $includedPlan = $this->plan(['customization' => [
            'transfer_enable' => ['mode' => 'fixed'], 'device_limit' => ['mode' => 'fixed'], 'speed_limit' => ['mode' => 'fixed'],
            'addon_groups' => [(string) $this->premium->id => ['mode' => 'included', 'price' => 0]],
        ]]);
        $this->assertSame([], (new RenewService())->resolveSpec($this->user($includedPlan))['addons']);
        $this->assertSame([], (new RenewService())->resolveSpec($this->user($this->plan()))['addons'], '没配增值组：空');
    }

    public function test_quick_renew_can_drop_or_add_addons_before_ordering(): void
    {
        $plan = $this->addonPlan();
        // 上次带高速通道，这次去掉：报价 ¥10，下单守卫用报价金额
        $drop = $this->user($plan, ['plan_options' => [
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100,
            'addon_groups' => [$this->premium->id], 'granted_groups' => [$this->premium->id],
        ]]);
        $this->completedOrder($drop, $plan, 'monthly');
        Sanctum::actingAs($drop);
        $spec = $this->getJson('/api/v1/user/getSubscribe')->assertOk()->json('data.renew.spec');
        $this->assertSame(1500, $spec['list_amount']);
        $options = ['transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100, 'addon_groups' => []];
        $quote = $this->postJson('/api/v1/user/plan/quote', ['plan_id' => $plan->id, 'period' => 'monthly', 'options' => $options])
            ->assertOk()->json('data');
        $this->assertSame(1000, $quote['amount'], '报价是折前价，下单守卫比的就是它');
        // 增值线路变了就不是"叠时长"而是套餐变更：报价里预演出类型与折抵，前端据此把话讲清楚
        $this->assertSame(Order::TYPE_UPGRADE, $quote['order']['type']);
        $this->assertNull($quote['order']['blocked']);
        $surplus = $quote['order']['surplus_amount'];
        $this->assertGreaterThan(0, $surplus, '还剩 20 小时、流量没用：有剩余价值可折抵');
        $this->assertLessThan(1000, $surplus);
        $this->assertSame(1000 - $surplus, $quote['order']['payable']);
        $tradeNo = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id, 'period' => 'monthly', 'options' => $options, 'expected_amount' => 1000,
        ])->assertOk()->json('data');
        $order = Order::where('trade_no', $tradeNo)->firstOrFail();
        $this->assertSame(Order::TYPE_UPGRADE, (int) $order->type);
        $this->assertSame($surplus, (int) $order->surplus_amount, '真下单的折抵与预演一致');
        $this->assertSame(1000 - $surplus, (int) $order->total_amount);
        $this->assertSame([], $order->plan_snapshot['granted_groups'], '快照里没有高速通道：付款后会被收回');

        // 上次没买，这次加上；VIP 9 折用户：展示折后价，守卫回传折前价；折扣在折抵之后算
        $add = $this->user($plan, ['discount' => 10]);
        $this->completedOrder($add, $plan, 'monthly');
        Sanctum::actingAs($add);
        $spec = $this->getJson('/api/v1/user/getSubscribe')->assertOk()->json('data.renew.spec');
        $this->assertSame(10, $spec['discount']);
        $this->assertSame(900, $spec['amount']);
        $this->assertSame(1000, $spec['list_amount']);
        $this->assertFalse($spec['addons'][0]['selected']);
        $options['addon_groups'] = [$this->premium->id];
        $quote = $this->postJson('/api/v1/user/plan/quote', ['plan_id' => $plan->id, 'period' => 'monthly', 'options' => $options])
            ->assertOk()->json('data');
        $this->assertSame(1500, $quote['amount']);
        $this->assertSame(Order::TYPE_UPGRADE, $quote['order']['type']);
        $payable = $quote['order']['payable'];
        $this->assertSame(1500 - $quote['order']['surplus_amount'], $payable);
        $rejected = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id, 'period' => 'monthly', 'options' => $options, 'expected_amount' => 1350,
        ]);
        $this->assertNotSame(200, $rejected->status(), '折后价当守卫会被拒：前端必须回传折前的报价金额');
        $this->assertSame(0, Order::where('user_id', $add->id)->where('status', Order::STATUS_PENDING)->count());
        $tradeNo = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id, 'period' => 'monthly', 'options' => $options, 'expected_amount' => 1500,
        ])->assertOk()->json('data');
        $order = Order::where('trade_no', $tradeNo)->firstOrFail();
        $this->assertSame($payable - (int) round($payable * 0.1), (int) $order->total_amount, '折抵后再打 9 折');
        $this->assertSame([$this->premium->id], $order->plan_snapshot['granted_groups']);

        // 不改线路：还是普通续费，叠时长、不折抵
        $same = $this->user($plan, ['plan_options' => [
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100,
            'addon_groups' => [$this->premium->id], 'granted_groups' => [$this->premium->id],
        ]]);
        $this->completedOrder($same, $plan, 'monthly');
        Sanctum::actingAs($same);
        $quote = $this->postJson('/api/v1/user/plan/quote', ['plan_id' => $plan->id, 'period' => 'monthly', 'options' => $options])
            ->assertOk()->json('data');
        $this->assertSame(Order::TYPE_RENEWAL, $quote['order']['type']);
        $this->assertSame(0, $quote['order']['surplus_amount']);
        $this->assertSame(1500, $quote['order']['payable']);
    }

    // ───────────────────────── 自动续费 ─────────────────────────

    public function test_renews_from_balance_and_marks_the_order(): void
    {
        $plan = $this->addonPlan();
        $user = $this->user($plan, ['auto_renew' => 1, 'balance' => 2000, 'plan_options' => [
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => 100,
            'addon_groups' => [$this->premium->id], 'granted_groups' => [$this->premium->id],
        ]]);
        $this->completedOrder($user, $plan, 'monthly');
        $oldExpiredAt = (int) $user->expired_at;

        $result = (new RenewService())->attemptAutoRenew($user);
        $this->assertSame('renewed', $result['status'], json_encode($result));
        $this->assertSame(1500, $result['amount'], '¥10 + 增值组 ¥5');

        $order = Order::where('trade_no', $result['trade_no'])->firstOrFail();
        $this->assertSame(1, (int) $order->auto_renew);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->status);
        $this->assertSame(Order::TYPE_RENEWAL, (int) $order->type);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertSame(1500, (int) $order->balance_amount);

        $user->refresh();
        $this->assertSame(500, (int) $user->balance);
        $this->assertGreaterThan($oldExpiredAt + 29 * 86400, (int) $user->expired_at, '叠加了一个月');
        $this->assertSame([$this->premium->id], $user->plan_options['addon_groups'], '增值线路跟着续上');
        // 开通时发带 PDF 的收据（注明自动续费扣款），不再另发一封纯文字的「已自动续费」邮件
        Bus::assertNotDispatched(SendEmailJob::class);
        Bus::assertDispatched(SendBillingMailJob::class, fn (SendBillingMailJob $job) => $job->kind === SendBillingMailJob::KIND_RECEIPT && $job->id === $order->id);
    }

    public function test_insufficient_balance_never_deducts_and_notifies_once_per_expiry(): void
    {
        config(['v2board.app_url' => 'https://www.example.test/']);
        $plan = $this->plan();
        $user = $this->user($plan, ['auto_renew' => 1, 'balance' => 300]);
        $service = new RenewService();

        $this->assertSame('insufficient', $service->attemptAutoRenew($user)['status']);
        $this->assertSame('insufficient', $service->attemptAutoRenew($user)['status']);
        $this->assertSame(300, (int) $user->fresh()->balance, '一分不扣');
        $this->assertSame(0, Order::count(), '不留待付单');
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);
        // 站点没有充值入口：不叫用户「去充值」，给在线续费链接和礼品卡 / 佣金两条路，并说清到期后才续上的代价
        Bus::assertDispatched(SendEmailJob::class, function (SendEmailJob $job) {
            $params = (fn () => $this->params)->call($job);
            $content = $params['template_value']['content'];
            $this->assertSame('自动续费未执行 - ' . admin_setting('app_name', 'XBoard'), $params['subject']);
            $this->assertStringNotContainsString('充值', $content);
            $this->assertStringContainsString('还差 ¥7.00', $content);
            $this->assertStringContainsString('https://www.example.test/plans?mode=renew', $content);
            $this->assertStringContainsString('礼品卡', $content);
            $this->assertStringContainsString('新周期从续上那一刻算起', $content);
            return true;
        });

        // 续上之后到期日变了：下一个周期余额又不够，会再提醒一次
        $user->update(['expired_at' => time() + 40 * 86400]);
        $this->assertSame('insufficient', $service->attemptAutoRenew($user->fresh())['status']);
        Bus::assertDispatchedTimes(SendEmailJob::class, 2);
    }

    public function test_failure_notice_follows_the_billing_language_and_explains_unrenewable_plans(): void
    {
        config(['v2board.billing_locale' => 'en-US', 'v2board.app_url' => 'https://www.example.test']);
        $plan = $this->plan(['renew' => false]);
        $user = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000]);

        $this->assertSame('unavailable', (new RenewService())->attemptAutoRenew($user)['status']);
        Bus::assertDispatched(SendEmailJob::class, function (SendEmailJob $job) {
            $params = (fn () => $this->params)->call($job);
            $this->assertStringStartsWith('Auto-renewal did not run', $params['subject']);
            $this->assertStringContainsString('Auto-renewal did not run: your current setup cannot be renewed right now', $params['template_value']['content']);
            // 原套餐续不了：给套餐列表让用户换一个，而不是进不去的续费页
            $this->assertStringContainsString('pick a plan here: https://www.example.test/plans .', $params['template_value']['content']);
            $this->assertStringNotContainsString('mode=renew', $params['template_value']['content']);
            return true;
        });
        $this->assertSame('zh-CN', app()->getLocale(), '发完恢复原语言，不污染队列里的下一个任务');
    }

    public function test_skips_when_disabled_pending_order_or_site_switch_off(): void
    {
        $plan = $this->plan();
        $service = new RenewService();

        $off = $this->user($plan, ['auto_renew' => 0, 'balance' => 5000]);
        $this->assertSame('skipped', $service->attemptAutoRenew($off)['status']);

        $pending = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000]);
        Order::create(['user_id' => $pending->id, 'plan_id' => $plan->id, 'period' => 'monthly', 'type' => 2,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 1000, 'status' => Order::STATUS_PENDING]);
        $this->assertSame('pending_order', $service->attemptAutoRenew($pending)['reason']);

        $unrenewable = $this->user($this->plan(['name' => '停售', 'renew' => false]), ['auto_renew' => 1, 'balance' => 5000]);
        $this->assertSame('unavailable', $service->attemptAutoRenew($unrenewable)['status']);
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);
        $this->assertSame(1, Order::count(), '只有那笔手工造的待付单');
    }

    /** 上游 v2board #396：周期价格被清空（null）后，余额 0 的用户被免费续了一期。 */
    public function test_a_period_without_a_price_is_never_renewed_for_free(): void
    {
        foreach ([['monthly' => null], ['monthly' => 0], []] as $prices) {
            $plan = $this->plan(['prices' => $prices]);
            $user = $this->user($plan, ['auto_renew' => 1, 'balance' => 0]);
            $this->completedOrder($user, $plan, 'monthly');
            $expiry = (int) $user->expired_at;

            $result = (new RenewService())->attemptAutoRenew($user);
            $this->assertSame(['status' => 'unavailable', 'reason' => 'no_period'], $result, json_encode($prices));
            $this->assertSame($expiry, (int) $user->fresh()->expired_at);
        }
        $this->assertSame(0, Order::where('auto_renew', 1)->count());
    }

    public function test_never_charges_another_period_when_the_last_one_was_withdrawn(): void
    {
        config(['v2board.app_url' => 'https://www.example.test']);
        $plan = $this->plan();
        $user = $this->user($plan, ['auto_renew' => 1, 'balance' => 50000]);
        $this->completedOrder($user, $plan, 'monthly');
        $plan->update(['prices' => ['monthly' => null, 'yearly' => 100]]);   // 月付下架，只剩年付
        $expiry = (int) $user->expired_at;
        $service = new RenewService();

        $this->assertSame(['status' => 'unavailable', 'reason' => 'period_withdrawn'], $service->attemptAutoRenew($user));
        $user->refresh();
        $this->assertSame(50000, (int) $user->balance, '月付用户不能被扣走一整年的钱');
        $this->assertSame($expiry, (int) $user->expired_at);
        $this->assertSame(0, Order::where('auto_renew', 1)->count());
        Bus::assertDispatched(SendEmailJob::class, function (SendEmailJob $job) {
            $content = (fn () => $this->params)->call($job)['template_value']['content'];
            $this->assertStringContainsString('上次购买的付款周期已经下架，这次没有扣款', $content);
            $this->assertStringContainsString('https://www.example.test/plans?mode=renew', $content);
            return true;
        });

        // 快捷续费照旧给出在售周期（由本人确认后下单）；自动续费的状态与账单都不再说「会自动扣款」
        $spec = $service->resolveSpec($user);
        $this->assertTrue($spec['available']);
        $this->assertSame('yearly', $spec['period']);
        $auto = $service->autoState($user, $spec);
        $this->assertSame('period_withdrawn', $auto['blocked_reason']);
        $this->assertNull($auto['amount']);
        $this->assertFalse($auto['balance_enough']);
        $this->assertNull($auto['shortfall']);
        $invoice = app(BillingDocumentService::class)->invoice($user, BillingDocumentService::STAGE_FIRST);
        $this->assertFalse($invoice['auto_covered']);
        $this->assertSame(__('billing.invoice.intro'), $invoice['intro']);
        $mcp = McpAccountSettings::view($user)['auto_renew'];
        $this->assertNull($mcp['renews']);
        $this->assertStringContainsString('付款周期已下架', $mcp['cannot_renew_reason']);

        // 用户自己按新周期续过一次之后，自动续费按新周期继续
        $this->completedOrder($user, $plan, 'yearly', Order::TYPE_RENEWAL);
        $this->assertSame('renewed', $service->attemptAutoRenew($user->fresh())['status']);
        $this->assertSame(40000, (int) $user->fresh()->balance);
    }

    public function test_does_not_charge_twice_when_the_user_was_renewed_after_being_selected(): void
    {
        $plan = $this->plan();
        $selected = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000]);
        // 命令圈完人、还没轮到他时，他自己续了一个月
        User::where('id', $selected->id)->update(['expired_at' => (int) $selected->expired_at + 30 * 86400]);
        $this->assertSame(['status' => 'skipped', 'reason' => 'expiry_changed'], (new RenewService())->attemptAutoRenew($selected));

        // 报价之后、拿到行锁之前另一个进程先续上了
        $raced = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000]);
        $service = new class extends RenewService {
            public function resolveSpec(User $user): array
            {
                $spec = parent::resolveSpec($user);
                User::where('id', $user->id)->update(['expired_at' => (int) $user->expired_at + 30 * 86400]);
                return $spec;
            }
        };
        $this->assertSame(['status' => 'skipped', 'reason' => 'expiry_changed'], $service->attemptAutoRenew($raced));

        $this->assertSame(0, Order::count());
        $this->assertSame(5000, (int) $selected->fresh()->balance);
        $this->assertSame(5000, (int) $raced->fresh()->balance);
    }

    public function test_dry_run_sends_nothing_and_keeps_the_notice_for_the_real_run(): void
    {
        $short = $this->user($this->plan(), ['auto_renew' => 1, 'balance' => 300]);
        $off = $this->user($this->plan(['name' => '停售', 'renew' => false]), ['auto_renew' => 1, 'balance' => 5000]);

        $this->artisan('renew:auto', ['--dry-run' => true])->assertSuccessful();
        Bus::assertNotDispatched(SendEmailJob::class);
        $this->assertNull($short->fresh()->auto_renew_notified_at);
        $this->assertNull($off->fresh()->auto_renew_notified_at);

        $this->artisan('renew:auto')->assertSuccessful();
        Bus::assertDispatchedTimes(SendEmailJob::class, 2);
    }

    public function test_command_only_touches_the_expiry_window_and_dry_run_creates_nothing(): void
    {
        $plan = $this->plan();
        $soon = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000]);                                  // 20h 后到期
        $justExpired = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000, 'expired_at' => time() - 3600]);
        $far = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000, 'expired_at' => time() + 10 * 86400]);
        $long = $this->user($plan, ['auto_renew' => 1, 'balance' => 5000, 'expired_at' => time() - 10 * 86400]);

        $this->artisan('renew:auto', ['--dry-run' => true])->expectsOutputToContain('would_renew 2')->assertSuccessful();
        $this->assertSame(0, Order::count());

        $this->artisan('renew:auto')->expectsOutputToContain('renewed 2')->assertSuccessful();
        $this->assertSame(2, Order::where('auto_renew', 1)->count());
        $this->assertSame(4000, (int) $soon->fresh()->balance);
        $this->assertSame(4000, (int) $justExpired->fresh()->balance);
        $this->assertSame(5000, (int) $far->fresh()->balance, '10 天后到期：不在窗口内');
        $this->assertSame(5000, (int) $long->fresh()->balance, '过期 10 天：超出宽限期');
        $this->assertGreaterThan(time() + 29 * 86400, (int) $justExpired->fresh()->expired_at, '过期后续费从现在起算');
    }
}
