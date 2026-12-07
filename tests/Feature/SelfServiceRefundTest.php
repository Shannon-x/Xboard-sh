<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\BalanceLog;
use App\Models\BillingDocument;
use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentEnforcement;
use App\Services\Refund\RefundEligibility;
use App\Services\Refund\RefundOperator;
use App\Services\Refund\RefundQueue;
use App\Services\Refund\RefundService;
use App\Services\Refund\RefundSettings;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 自助退款：付款后限时、限流量的全额退款。
 *
 * 申请即停用套餐（账户回到这张订单开通前），拒绝 / 撤销时恢复；工作人员在后台或 Telegram 群里确认后
 * 订单作废、余额部分退回、佣金收回；官方退款不触发「网关退款自动封号」。
 */
class SelfServiceRefundTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private const BOT_TOKEN = 'test-refund-bot-token-0123456789abcdefghij';

    private Plan $plan;
    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();
        // 设置缓存固定走 redis 这个 store：CI 没有 Redis，换成内存实现
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Cache::flush();
        Bus::fake([SendTelegramJob::class]);
        config(['v2board.email_verify_nudge_enable' => 0]);
        $group = new ServerGroup();
        $group->name = '基础';
        $group->save();
        $this->plan = Plan::create([
            'name' => '标准套餐', 'group_id' => $group->id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => null, 'reset_traffic_method' => 1,
            'prices' => ['monthly' => 20, 'quarterly' => 57],
        ]);
        $this->payment = Payment::create([
            'uuid' => Str::random(8), 'payment' => 'EPay', 'name' => '支付宝', 'enable' => true,
            'config' => ['url' => 'https://gateway.test', 'pid' => '1', 'key' => 'k'],
        ]);
        admin_setting(['refund_enable' => 1, 'refund_traffic_limit_mb' => 1024, 'refund_window_hours' => 48]);
    }

    // ───────────────────────── 工具 ─────────────────────────

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => null, 'group_id' => null, 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
            'expired_at' => null, 'remind_expire' => 1, 'remind_traffic' => 0,
        ]);
    }

    /** 付过款、走真实开通流程的订单（开通时会留下开通前快照） */
    private function paidOrder(User $user, array $attributes = []): Order
    {
        $order = Order::create($attributes + [
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => time(), 'payment_id' => $this->payment->id, 'callback_no' => 'GW' . Str::random(12),
        ]);
        (new OrderService($order))->open();
        return $order->fresh();
    }

    private function staff(array $attributes = []): User
    {
        return $this->user($attributes + ['is_admin' => 1, 'telegram_id' => 900001]);
    }

    private function sent()
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }

    private function subjects(): array
    {
        return $this->sent()->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    private function bot(string $method, string $path, array $data = [], ?string $token = self::BOT_TOKEN)
    {
        return $this->withHeaders($token === null ? [] : ['Authorization' => 'Bearer ' . $token])
            ->json($method, '/api/v2/refund-bot' . $path, $data);
    }

    // ───────────────────────── 开通快照与资格 ─────────────────────────

    public function test_opening_an_order_records_the_state_before_it(): void
    {
        $user = $this->user(['u' => 5, 'd' => 7]);
        $order = $this->paidOrder($user);

        $state = OrderOpenState::find($order->id);
        $this->assertNotNull($state);
        $this->assertNull($state->before['plan_id']);
        $this->assertSame(0, (int) $state->before['transfer_enable']);
        $user->refresh();
        $this->assertSame($this->plan->id, (int) $user->plan_id);
        $this->assertSame((int) $user->u + (int) $user->d, (int) $state->traffic_baseline, '基线是开通后那一刻的已用量');
    }

    public function test_eligibility_follows_switch_window_traffic_and_order_kind(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $check = fn () => RefundEligibility::check($user->fresh(), $order->fresh());

        $ok = $check();
        $this->assertTrue($ok['eligible']);
        $this->assertSame(2000, $ok['amount_total']);
        $this->assertSame(2000, $ok['amount_cash']);
        $this->assertSame($order->paid_at + 48 * 3600, $ok['deadline_at']);

        admin_setting(['refund_enable' => 0]);
        $this->assertSame('disabled', $check()['reason']);
        admin_setting(['refund_enable' => 1]);

        // 用量：正好等于阈值还能退，超过就不行；阈值是后台设置，改了立刻生效
        $user->update(['d' => self::GB]);
        $this->assertTrue($check()['eligible']);
        $user->update(['d' => self::GB + 1]);
        $this->assertSame('traffic_exceeded', $check()['reason']);
        $this->assertSame(self::GB + 1, $check()['traffic_used']);
        admin_setting(['refund_traffic_limit_mb' => 2048]);
        $this->assertTrue($check()['eligible']);

        // 时间窗
        $order->update(['paid_at' => time() - 48 * 3600 - 5]);
        $this->assertSame('window_passed', $check()['reason']);
        admin_setting(['refund_window_hours' => 72]);
        $this->assertTrue($check()['eligible']);

        // 后面又有订单：没付的先取消，已生效的不能退
        $pending = Order::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_RENEWAL,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_PENDING,
        ]);
        $this->assertSame('pending_order', $check()['reason']);
        $pending->update(['status' => Order::STATUS_COMPLETED]);
        $this->assertSame('superseded', $check()['reason']);
        $pending->update(['status' => Order::STATUS_CANCELLED]);
        $this->assertTrue($check()['eligible']);

        // 网关核验有异常的付款不走自助退款
        $row = PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => $order->id, 'user_id' => $user->id, 'payment_id' => $this->payment->id,
            'callback_no' => $order->callback_no, 'expected_amount' => 2000, 'verdict' => 'ok', 'gateway_status' => 1,
        ]);
        $this->assertTrue($check()['eligible']);
        $row->update(['verdict' => PaymentVerification::ANOMALIES[0]]);
        $this->assertSame('payment_abnormal', $check()['reason']);
    }

    public function test_orders_that_cannot_be_reversed_are_not_eligible(): void
    {
        $user = $this->user();
        // 功能打开之前开通的订单没有开通快照
        $legacy = Order::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_COMPLETED,
            'paid_at' => time(), 'payment_id' => $this->payment->id, 'callback_no' => 'GWLEGACY',
        ]);
        $this->assertSame('no_snapshot', RefundEligibility::check($user, $legacy)['reason']);

        $manual = $this->paidOrder($this->user(), ['callback_no' => 'manual_operation']);
        $this->assertSame('manual_order', RefundEligibility::check($manual->user, $manual)['reason']);

        $free = $this->paidOrder($this->user(), ['total_amount' => 0]);
        $this->assertSame('free_order', RefundEligibility::check($free->user, $free)['reason']);

        // 续费单默认不开放；开放后可以退
        $renewUser = $this->user();
        $this->paidOrder($renewUser, ['paid_at' => time() - 10 * 86400]);
        $renewal = $this->paidOrder($renewUser, ['type' => Order::TYPE_RENEWAL]);
        $this->assertSame('type_unsupported', RefundEligibility::check($renewUser->fresh(), $renewal)['reason']);
        admin_setting(['refund_order_types' => [1, 2]]);
        $this->assertTrue(RefundEligibility::check($renewUser->fresh(), $renewal)['eligible']);
    }

    // ───────────────────────── 用户端：申请 / 撤销 ─────────────────────────

    public function test_user_applies_plan_is_frozen_and_cancelling_restores_it(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $user->refresh();
        $user->update(['d' => 300 * 1048576]);
        $active = $user->fresh()->only(['plan_id', 'expired_at', 'transfer_enable', 'u', 'd', 'next_reset_at']);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)->assertStatus(200)
            ->assertJsonPath('data.eligibility.eligible', true)
            ->assertJsonPath('data.policy.window_hours', 48)
            ->assertJsonPath('data.policy.traffic_limit_bytes', self::GB)
            ->assertJsonPath('data.refund', null);

        $refund = $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'reason' => 'too_slow', 'reason_text' => '晚上卡'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount_total', 2000)
            ->assertJsonPath('data.can_cancel', true)
            ->json('data');
        $this->assertStringStartsWith('RF-', $refund['refund_no']);

        // 冻结：套餐停用，订单保持「已完成」直到工作人员确认
        $user->refresh();
        $this->assertNull($user->plan_id);
        $this->assertSame(0, (int) $user->transfer_enable);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $row = RefundRequest::find($refund['id']);
        $this->assertSame(300 * 1048576, (int) $row->traffic_used);
        $this->assertSame('too_slow', $row->reason);
        $this->assertSame($this->plan->id, (int) $row->freeze_snapshot['plan_id']);

        // 处理期间：不能重复申请，也不能下新单
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no])->assertStatus(400)
            ->assertJsonPath('data.reason', 'in_progress');
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $this->plan->id, 'period' => 'monthly'])
            ->assertStatus(400);
        $this->assertSame(1, Order::where('user_id', $user->id)->count());

        $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)
            ->assertJsonPath('data.refund.status', 'pending')
            ->assertJsonPath('data.eligibility.reason', 'in_progress');
        $this->assertCount(1, $this->getJson('/api/v1/user/refund/fetch')->json('data'));

        // 撤销：账户回到申请前，之后可以重新申请
        $this->postJson('/api/v1/user/refund/cancel', ['id' => $refund['id']])->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals($active, $user->fresh()->only(array_keys($active)));
        $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)
            ->assertJsonPath('data.eligibility.eligible', true);

        // 别人的订单 / 退款单碰不到
        Sanctum::actingAs($this->user());
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no])->assertStatus(400);
        $this->postJson('/api/v1/user/refund/cancel', ['id' => $refund['id']])->assertStatus(400);
    }

    public function test_renewal_refund_puts_the_previous_period_back(): void
    {
        admin_setting(['refund_order_types' => [1, 2]]);
        $user = $this->user();
        $this->paidOrder($user, ['paid_at' => time() - 20 * 86400]);
        $user->refresh();
        $user->update(['d' => 30 * self::GB]);
        $before = $user->fresh()->only(['plan_id', 'expired_at', 'transfer_enable']);

        $renewal = $this->paidOrder($user, ['type' => Order::TYPE_RENEWAL]);
        $this->assertGreaterThan($before['expired_at'], $user->fresh()->expired_at);

        (new RefundService())->request($user->fresh(), $renewal);
        $user->refresh();
        $this->assertEquals($before, $user->only(array_keys($before)), '续费退款：回到续费前的到期日，原来的套餐还在');
        $this->assertSame(30 * self::GB, (int) $user->u + (int) $user->d, '旧周期用掉的流量还在');
    }

    // ───────────────────────── 完成 / 拒绝 ─────────────────────────

    public function test_completing_cancels_the_order_returns_balance_part_and_revokes_commission(): void
    {
        $inviter = $this->user(['commission_balance' => 500]);
        $user = $this->user(['invite_user_id' => $inviter->id, 'balance' => 0]);
        // ¥20 的订单：¥5 余额抵扣 + ¥15 网关实付，另有 ¥0.60 支付手续费
        $order = $this->paidOrder($user, [
            'total_amount' => 1500, 'balance_amount' => 500, 'handling_amount' => 60,
            'invite_user_id' => $inviter->id, 'commission_balance' => 300, 'commission_status' => 0,
        ]);
        PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => $order->id, 'user_id' => $user->id, 'payment_id' => $this->payment->id,
            'callback_no' => $order->callback_no, 'expected_amount' => 1560, 'verdict' => 'ok', 'gateway_status' => 1,
            'recheck_at' => time() + 86400, 'recheck_stage' => 1,
        ]);

        $service = new RefundService();
        $refund = $service->request($user->fresh(), $order);
        $this->assertSame([2060, 1560, 60, 500], [$refund->amount_total, $refund->amount_cash, $refund->amount_handling, $refund->amount_balance]);

        $operator = RefundOperator::fromAdmin($this->staff());
        $refund = $service->claim($refund, $operator);
        $this->assertSame(RefundRequest::STATUS_PROCESSING, $refund->status);
        $refund = $service->complete($refund, $operator, 'ALI-REFUND-001');

        $this->assertSame(RefundRequest::STATUS_REFUNDED, $refund->status);
        $this->assertSame('ALI-REFUND-001', $refund->gateway_refund_no);
        $order->refresh();
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->status);
        $this->assertNotEmpty($order->callback_no, '保留网关交易号：迟到的回调不会把它重新开通');
        $user->refresh();
        $this->assertSame(500, (int) $user->balance, '余额抵扣的部分退回余额');
        $this->assertNull($user->plan_id);
        $this->assertSame(1, BalanceLog::where('user_id', $user->id)->where('type', BalanceLog::TYPE_ORDER_CANCEL)->where('amount', 500)->count());
        $this->assertNotSame(0, (int) $order->commission_status, '还没发的佣金作废');
        $this->assertSame(500, (int) $inviter->fresh()->commission_balance);

        $row = PaymentVerification::where('subject_id', $order->id)->first();
        $this->assertNotNull($row->refunded_at);
        $this->assertNull($row->recheck_at, '退款回查结束');
        $this->assertNull($row->enforce_snapshot);

        // 重复点完成 / 再拒绝都不生效
        foreach ([fn () => $service->complete($refund, $operator), fn () => $service->reject($refund, $operator, 'abuse')] as $again) {
            try {
                $again();
                $this->fail('已完成的退款单不能再处理');
            } catch (\App\Services\Refund\RefundException $e) {
                $this->assertSame('state_conflict', $e->reason);
            }
        }
        $this->assertSame(500, (int) $user->fresh()->balance);

        // 退过款的订单不能再申请；每人一次的上限生效
        $this->assertSame('already_refunded', RefundEligibility::check($user->fresh(), $order)['reason']);
        $second = $this->paidOrder($user->fresh());
        $this->assertSame('quota_reached', RefundEligibility::check($user->fresh(), $second)['reason']);
    }

    public function test_rejecting_restores_the_plan_and_the_order_cannot_be_requested_again(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $active = $user->fresh()->only(['plan_id', 'expired_at', 'transfer_enable', 'u', 'd']);
        $service = new RefundService();
        $refund = $service->request($user->fresh(), $order);
        $operator = RefundOperator::fromAdmin($this->staff());

        try {
            $service->reject($refund, $operator, 'custom', '  ');
            $this->fail('自定义理由不能为空');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('invalid', $e->reason);
        }

        $refund = $service->reject($refund, $operator, 'abuse');
        $this->assertSame(RefundRequest::STATUS_REJECTED, $refund->status);
        $this->assertSame(RefundRequest::REJECT_CODES['abuse'], $refund->reject_reason);
        $this->assertEquals($active, $user->fresh()->only(array_keys($active)));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame('rejected', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);

        // 被认领后用户不能再撤销
        $other = $this->user();
        $refund2 = $service->request($other, $this->paidOrder($other));
        $service->claim($refund2, $operator);
        try {
            $service->cancel($other, $refund2);
            $this->fail('处理中的退款单不能撤销');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('state_conflict', $e->reason);
        }
    }

    public function test_official_refund_is_not_treated_as_a_chargeback(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $row = PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => $order->id, 'user_id' => $user->id, 'payment_id' => $this->payment->id,
            'callback_no' => $order->callback_no, 'expected_amount' => 2000, 'verdict' => 'ok', 'gateway_status' => 1,
        ]);
        (new RefundService())->request($user->fresh(), $order);

        // 工作人员已经在网关退了款、还没来得及点完成，退款回查先发现了：不封号
        $outcome = (new PaymentEnforcement())->enforce($row, '网关退款', fn (PaymentVerification $locked) => $locked->verdict = 'refunded', true);
        $this->assertNull($outcome);
        $this->assertSame(0, (int) $user->fresh()->banned);
        $row->refresh();
        $this->assertNotNull($row->refunded_at);
        $this->assertNull($row->enforce_snapshot);

        // 没有退款单的订单照旧处置
        $other = $this->user();
        $otherOrder = $this->paidOrder($other);
        $otherRow = PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => $otherOrder->id, 'user_id' => $other->id, 'payment_id' => $this->payment->id,
            'callback_no' => $otherOrder->callback_no, 'expected_amount' => 2000, 'verdict' => 'ok', 'gateway_status' => 1,
        ]);
        $this->assertNotNull((new PaymentEnforcement())->enforce($otherRow, '网关退款', fn (PaymentVerification $locked) => $locked->refunded_at = time(), true));
        $this->assertSame(1, (int) $other->fresh()->banned);
    }

    // ───────────────────────── 退款凭证与通知 ─────────────────────────

    public function test_each_stage_mails_the_user_and_keeps_one_refund_document(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $base = $this->sent()->count();   // 开通时的收据
        $service = new RefundService();

        $refund = $service->request($user->fresh(), $order);
        $this->assertCount($base + 1, $this->sent());
        $requested = $this->sent()->last()->getOriginalMessage();
        $this->assertSame($user->email, $requested->getTo()[0]->getAddress());
        $this->assertStringContainsString($refund->refund_no, $requested->getSubject());
        $this->assertStringContainsString('¥20.00', $requested->getHtmlBody());

        $doc = BillingDocument::where('refund_id', $refund->id)->first();
        $this->assertNotNull($doc);
        $this->assertSame(BillingDocument::KIND_REFUND, $doc->kind);
        $this->assertSame($refund->refund_no, $doc->doc_no);
        $this->assertSame('pending', $doc->statusFor($user));

        $refund = $service->complete($refund, RefundOperator::fromAdmin($this->staff()));
        $this->assertCount($base + 2, $this->sent());
        $done = $this->sent()->last()->getOriginalMessage();
        $this->assertStringContainsString($refund->refund_no, $done->getSubject());
        $attachments = $done->getAttachments();
        $this->assertCount(1, $attachments, '退款完成的邮件带退款凭证 PDF');
        $this->assertStringStartsWith('%PDF', $attachments[0]->getBody());

        $this->assertSame(1, BillingDocument::where('refund_id', $refund->id)->count(), '一张退款单只有一份凭证，随进度更新');
        $doc->refresh();
        $this->assertSame('refunded', $doc->statusFor($user));
        $this->assertSame(1, BillingDocument::where('order_id', $order->id)->count(), '原收据还在');

        // 用户端：订单页拿到凭证下载链接，票据列表里多一类 refund
        Sanctum::actingAs($user);
        $path = $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)->assertStatus(200)->json('data.refund.document.download_path');
        $this->assertNotEmpty($path);
        $pdf = $this->get($path)->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $list = collect($this->getJson('/api/v1/user/billing/documents')->json('data'));
        $this->assertSame(['refunded'], $list->where('type', 'refund')->pluck('status')->values()->all());
        $this->assertSame($order->trade_no, $list->firstWhere('type', 'refund')['order_trade_no'], '退款凭证能跳回它的订单');
    }

    public function test_rejection_mail_carries_the_reason_and_cancel_sends_nothing_misleading(): void
    {
        $operator = RefundOperator::fromAdmin($this->staff());
        $service = new RefundService();

        $user = $this->user();
        $refund = $service->request($user, $this->paidOrder($user));
        $service->reject($refund, $operator, 'custom', '已用流量接近上限且多设备同时在线');
        $mail = $this->sent()->last()->getOriginalMessage();
        $this->assertStringContainsString('已用流量接近上限且多设备同时在线', $mail->getHtmlBody());
        $this->assertCount(0, $mail->getAttachments());

        $other = $this->user();
        $refund2 = $service->request($other, $this->paidOrder($other));
        $count = $this->sent()->count();
        $service->cancel($other, $refund2);
        $this->assertCount($count, $this->sent(), '用户自己撤销不再发邮件');
        $this->assertSame('void', BillingDocument::where('refund_id', $refund2->id)->first()->statusFor($other));
    }

    // ───────────────────────── 机器人接口 ─────────────────────────

    public function test_bot_api_is_hidden_without_a_token_and_rejects_a_wrong_one(): void
    {
        $this->bot('GET', '/sync')->assertStatus(404);
        admin_setting(['refund_bot_token' => 'short']);
        $this->bot('GET', '/sync', [], 'short')->assertStatus(404);

        admin_setting(['refund_bot_token' => self::BOT_TOKEN]);
        $this->bot('GET', '/sync', [], null)->assertStatus(401)->assertJsonPath('error.reason', 'unauthorized');
        $this->bot('GET', '/sync', [], 'wrong-token-wrong-token-wrong-token-xx')->assertStatus(401);
        $this->bot('GET', '/sync')->assertStatus(200)->assertJsonPath('data.cards', []);
    }

    public function test_bot_syncs_cards_and_staff_handle_them_from_the_group(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN]);
        $admin = $this->staff();
        $staff = $this->user(['is_staff' => 1, 'telegram_id' => 900002]);
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = (new RefundService())->request($user->fresh(), $order, 'not_working');

        // 没绑定通知群：不下发卡片
        $this->bot('GET', '/sync')->assertStatus(200)->assertJsonPath('data.cards', [])->assertJsonPath('data.settings.chat_id', null);

        // 只有管理员能绑定
        $this->bot('POST', '/bind', ['tg_id' => 900002, 'chat_id' => -1001234567890])->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->bot('POST', '/bind', ['tg_id' => 900001, 'chat_id' => -1001234567890, 'thread_id' => 7])->assertStatus(200)
            ->assertJsonPath('data.settings.chat_id', -1001234567890)
            ->assertJsonPath('data.settings.thread_id', 7)
            ->assertJsonPath('data.backlog', 1);

        $card = $this->bot('GET', '/sync')->assertStatus(200)->assertJsonCount(1, 'data.cards')->json('data.cards.0');
        $this->assertSame($refund->refund_no, $card['refund_no']);
        $this->assertSame($order->trade_no, $card['trade_no']);
        $this->assertSame('pending', $card['status']);
        $this->assertSame(2000, $card['amount_total']);
        $this->assertSame($user->email, $card['user']['email']);
        $this->assertSame('not_working', $card['reason']);
        $this->assertSame(1, $card['card_version']);
        $this->assertNull($card['tg_message_id']);

        // 发出后回报：下一轮不再下发
        $this->bot('POST', '/ack', ['id' => $card['id'], 'version' => 1, 'chat_id' => -1001234567890, 'message_id' => 555])->assertStatus(200);
        $this->bot('GET', '/sync')->assertJsonPath('data.cards', []);

        // 不是工作人员的人点按钮
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'claim', 'tg_id' => 123456, 'tg_name' => '路人'])
            ->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->assertSame('pending', $refund->fresh()->status);

        // 客服认领 → 卡片版本前进，下一轮同步要求改卡片
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'claim', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(200)
            ->assertJsonPath('data.card.status', 'processing')
            ->assertJsonPath('data.card.handler_name', '小周')
            ->assertJsonPath('data.card.card_version', 2);
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.tg_message_id', 555);
        $this->bot('POST', '/ack', ['id' => $card['id'], 'version' => 2])->assertStatus(200);

        // 别人再认领：冲突，带回现在的卡片
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'claim', 'tg_id' => 900001, 'tg_name' => '老板'])
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'state_conflict')
            ->assertJsonPath('card.status', 'processing');

        // 拒绝必须给理由
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'reject', 'tg_id' => 900002, 'reject_code' => 'nope'])
            ->assertStatus(422)->assertJsonPath('error.reason', 'invalid');

        // 完成
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周', 'gateway_refund_no' => 'R-1'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'refunded');
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(409)->assertJsonPath('card.status', 'refunded');

        // 查单 / 待办 / 统计
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'q' => $order->trade_no])->assertStatus(200)->assertJsonPath('data.cards.0.refund_no', $refund->refund_no);
        $this->bot('GET', '/lookup', ['tg_id' => 123456, 'q' => $order->trade_no])->assertStatus(403);
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'id' => $card['id']])->assertStatus(200)->assertJsonPath('data.cards.0.refund_no', $refund->refund_no);
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'id' => 999999])->assertStatus(200)->assertJsonPath('data.cards', []);
        $this->bot('GET', '/lookup', ['tg_id' => 123456, 'id' => $card['id']])->assertStatus(403);
        $this->bot('GET', '/pending', ['tg_id' => 900002])->assertStatus(200)->assertJsonPath('data.total', 0);
        $this->bot('GET', '/stats', ['tg_id' => 900002])->assertStatus(200)
            ->assertJsonPath('data.refunded_30d_count', 1)->assertJsonPath('data.refunded_30d_amount', 2000);
        $this->bot('GET', '/operator', ['tg_id' => 900002])->assertJsonPath('data.authorized', true)->assertJsonPath('data.is_admin', false);
        $this->bot('GET', '/operator', ['tg_id' => 123456])->assertJsonPath('data.authorized', false);
        $this->assertNotNull($admin);
    }

    public function test_extra_operators_and_bot_settings(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_operator_tg_ids' => '777001, 777002']);
        $this->staff();
        $user = $this->user();
        $refund = (new RefundService())->request($user, $this->paidOrder($user));

        // 名单里的外部客服：能处理退款，不能改设置
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'claim', 'tg_id' => 777001, 'tg_name' => '外包'])->assertStatus(200);
        $this->bot('GET', '/settings', ['tg_id' => 777001])->assertStatus(200)
            ->assertJsonPath('data.can_edit', false)->assertJsonPath('data.settings.refund_traffic_limit_mb', 1024);
        $this->bot('POST', '/settings', ['tg_id' => 777001, 'changes' => ['refund_traffic_limit_mb' => 1]])->assertStatus(403);

        // 认领人以外的非管理员不能释放
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'release', 'tg_id' => 777002, 'tg_name' => '另一个'])
            ->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'release', 'tg_id' => 777001, 'tg_name' => '外包'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'pending');

        // 管理员在群里改阈值
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => ['refund_traffic_limit_mb' => 500, 'refund_window_hours' => 24, 'refund_enable' => false]])
            ->assertStatus(200)
            ->assertJsonPath('data.settings.refund_traffic_limit_mb', 500)
            ->assertJsonPath('data.settings.refund_window_hours', 24)
            ->assertJsonPath('data.settings.refund_enable', false);
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => ['refund_window_hours' => 0]])->assertStatus(422);
        // 密钥、处理人员名单不从机器人改
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => ['refund_operator_tg_ids' => '1']])->assertStatus(200);
        $this->assertSame([777001, 777002], RefundSettings::fromSettings()->operatorTgIds);
    }

    public function test_cards_changed_outside_telegram_are_resynced_and_overdue_ones_are_reminded(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555', 'refund_remind_hours' => 6]);
        $user = $this->user();
        $refund = (new RefundService())->request($user, $this->paidOrder($user));
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => 1, 'chat_id' => -100555, 'message_id' => 42]);
        $this->bot('GET', '/sync')->assertJsonPath('data.cards', [])->assertJsonPath('data.reminders', []);

        // 满 6 小时没人处理：催办一次，回报后要再等 6 小时
        RefundRequest::where('id', $refund->id)->update(['created_at' => time() - 7 * 3600]);
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.reminders')->assertJsonPath('data.reminders.0.tg_message_id', 42);
        $this->bot('POST', '/reminded', ['ids' => [$refund->id]])->assertStatus(200);
        $this->bot('GET', '/sync')->assertJsonPath('data.reminders', []);
        $this->assertSame(1, (int) $refund->fresh()->remind_count);

        // 用户在网页上撤销：群里的卡片要跟着改
        (new RefundService())->cancel($user, $refund->fresh());
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.status', 'cancelled');
        $this->assertCount(0, RefundQueue::dueReminders(RefundSettings::fromSettings()));
    }

    // ───────────────────────── 后台 ─────────────────────────

    public function test_admin_panel_lists_handles_and_configures_refunds(): void
    {
        $admin = $this->staff();
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = (new RefundService())->request($user->fresh(), $order);

        Sanctum::actingAs($user);
        $this->postJson($this->adminPath('/refund/fetch'))->assertStatus(403);

        Sanctum::actingAs($admin, ['admin']);
        $list = $this->postJson($this->adminPath('/refund/fetch'), ['status' => 'open'])->assertStatus(200)->json();
        $this->assertSame(1, $list['total']);
        $this->assertSame($refund->refund_no, $list['data'][0]['refund_no']);
        $this->assertSame($user->email, $list['data'][0]['user']['email']);
        $this->assertSame(1, $this->postJson($this->adminPath('/refund/fetch'), ['keyword' => $user->email])->json('total'));
        $this->assertSame(0, $this->postJson($this->adminPath('/refund/fetch'), ['keyword' => 'nobody@nowhere'])->json('total'));
        $this->assertSame(0, $this->postJson($this->adminPath('/refund/fetch'), ['status' => 'refunded'])->json('total'));

        $this->getJson($this->adminPath('/refund/stats'))->assertStatus(200)
            ->assertJsonPath('data.pending_count', 1)->assertJsonPath('data.pending_amount', 2000);
        $this->getJson($this->adminPath('/refund/detail?id=' . $refund->id))->assertStatus(200)
            ->assertJsonPath('data.document.doc_no', $refund->refund_no)
            ->assertJsonPath('data.timeline.0.action', 'requested');

        // 设置：保存后立刻生效；密钥只在生成时返回一次
        $this->getJson($this->adminPath('/refund/config'))->assertStatus(200)
            ->assertJsonPath('data.settings.refund_bot_token_set', false);
        $this->postJson($this->adminPath('/refund/config/save'), [
            'refund_traffic_limit_mb' => 300, 'refund_order_types' => [1, 2], 'refund_operator_tg_ids' => "111222\n333444",
        ])->assertStatus(200)
            ->assertJsonPath('data.settings.refund_traffic_limit_mb', 300)
            ->assertJsonPath('data.settings.refund_order_types', [1, 2])
            ->assertJsonPath('data.settings.refund_operator_tg_ids', '111222,333444');
        $this->postJson($this->adminPath('/refund/config/save'), ['refund_window_hours' => 100000])->assertStatus(422);
        $token = $this->postJson($this->adminPath('/refund/config/token'))->assertStatus(200)->json('data.token');
        $this->assertSame(48, strlen($token));
        $this->assertSame($token, RefundSettings::botToken());
        $this->getJson($this->adminPath('/refund/config'))->assertJsonPath('data.settings.refund_bot_token_set', true)
            ->assertJsonMissingPath('data.token');

        // 后台直接完成；重复操作拿到冲突和退款单现状
        $this->postJson($this->adminPath('/refund/complete'), ['id' => $refund->id, 'gateway_refund_no' => 'X1'])->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded')->assertJsonPath('data.handler_name', $admin->email);
        $this->postJson($this->adminPath('/refund/reject'), ['id' => $refund->id, 'code' => 'abuse'])->assertStatus(400)
            ->assertJsonPath('data.reason', 'state_conflict')->assertJsonPath('data.refund.status', 'refunded');
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
    }
}
