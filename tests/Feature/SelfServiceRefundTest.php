<?php

namespace Tests\Feature;

use App\Jobs\FetchRefundApiTradeNoJob;
use App\Jobs\SendTelegramJob;
use App\Models\BalanceLog;
use App\Models\BillingDocument;
use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\PaygLog;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\RefundQr;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Payg\PaygConfig;
use App\Services\Payg\PaygService;
use App\Services\PaymentEnforcement;
use App\Services\Refund\RefundEligibility;
use App\Services\Refund\RefundOperator;
use App\Services\Refund\RefundPresenter;
use App\Services\Refund\RefundQrImage;
use App\Services\Refund\RefundQueue;
use App\Services\Refund\RefundService;
use App\Services\Refund\RefundSettings;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RefundQrImages;
use Tests\TestCase;

/**
 * 自助退款：付款后限时、限流量的全额退款。
 *
 * 申请即停用套餐（账户回到这张订单开通前），拒绝 / 撤销时恢复；冷静期过后申请发到支付商所在的
 * Telegram 群（只带订单号、交易号、金额），那一刻起用户不能再撤销；确认已退款后订单作废、余额部分
 * 退回、佣金收回；官方退款不触发「网关退款自动封号」。
 */
class SelfServiceRefundTest extends TestCase
{
    use RefreshDatabase;
    use RefundQrImages;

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
        // 接口单号要向网关查单：单独测（test_api_trade_no_is_fetched_from_the_gateway），其余用例不发请求
        Bus::fake([SendTelegramJob::class, FetchRefundApiTradeNoJob::class]);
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

    /** 用户上传的收款码：一张 300×300 的 PNG（带透明，入库时会铺白底转成 JPEG） */
    private function qrDataUrl(int $width = 300, int $height = 300): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 20, 20, 80, 80, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    private function qr(): RefundQrImage
    {
        return RefundQrImage::fromInput($this->qrDataUrl());
    }

    /** 让一张退款单的冷静期到点（代码里用的是 time()，没法靠 travel 推进时间） */
    private function coolOff(RefundRequest $refund): RefundRequest
    {
        RefundRequest::where('id', $refund->id)->update(['cancel_until' => time() - 1]);
        return $refund->fresh();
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

    public function test_guest_config_advertises_the_policy_only_while_the_feature_is_on(): void
    {
        $this->getJson('/api/v1/guest/comm/config')->assertStatus(200)
            ->assertJsonPath('data.refund_enable', 1)
            ->assertJsonPath('data.refund_window_hours', 48)
            ->assertJsonPath('data.refund_traffic_limit_bytes', self::GB)
            ->assertJsonPath('data.refund_traffic_percent', 10)
            ->assertJsonPath('data.refund_max_per_user', 1)
            ->assertJsonPath('data.refund_quota_days', 30)
            ->assertJsonPath('data.refund_order_types', [1])
            ->assertJsonPath('data.refund_payg', 1)
            ->assertJsonPath('data.refund_epay_only', 1);

        // 关掉之后只剩开关：前台不再宣传，也拿不到条件数字
        admin_setting(['refund_enable' => 0]);
        $this->getJson('/api/v1/guest/comm/config')->assertStatus(200)
            ->assertJsonPath('data.refund_enable', 0)
            ->assertJsonMissingPath('data.refund_window_hours');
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
            ->assertJsonPath('data.policy.cancel_minutes', 10)
            ->assertJsonPath('data.qr_required', true)
            ->assertJsonPath('data.refund', null);

        // 有钱要原路退回：必须附收款码，图片打不开也不行；被拦下时账户不动
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no])->assertStatus(400)
            ->assertJsonPath('data.reason', 'qr_required');
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => 'data:image/png;base64,' . base64_encode('<svg/>')])
            ->assertStatus(400)->assertJsonPath('data.reason', 'qr_invalid');
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id);
        $this->assertSame(0, RefundRequest::count());

        $refund = $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'reason' => 'too_slow', 'reason_text' => '晚上卡', 'qr_code' => $this->qrScreenshotDataUrl()])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount_total', 2000)
            ->assertJsonPath('data.can_cancel', true)
            ->json('data');
        $this->assertStringStartsWith('RF-', $refund['refund_no']);
        // 冷静期 10 分钟：这之前可以自己撤销
        $this->assertEqualsWithDelta(time() + 600, $refund['cancel_until'], 5);

        // 冻结：套餐停用，订单保持「已完成」直到工作人员确认
        $user->refresh();
        $this->assertNull($user->plan_id);
        $this->assertSame(0, (int) $user->transfer_enable);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $row = RefundRequest::find($refund['id']);
        $this->assertSame(300 * 1048576, (int) $row->traffic_used);
        $this->assertSame('too_slow', $row->reason);
        $this->assertSame($this->plan->id, (int) $row->freeze_snapshot['plan_id']);
        // 收款码重新编码成 JPEG 存下；接口单号交给队列去网关查
        $qr = RefundQr::find($refund['id']);
        $this->assertSame('image/jpeg', $qr->mime);
        $this->assertSame([300, 300], [$qr->width, $qr->height]);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($qr->binary())[2]);
        Bus::assertDispatched(FetchRefundApiTradeNoJob::class, fn ($job) => $job->refundId === $refund['id']);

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

        // 重新申请，这次冷静期过了：页面上不再给撤销，硬去调接口也撤不掉
        $again = ['id' => $this->coolOff((new RefundService())->request($user->fresh(), $order->fresh(), qr: $this->qr()))->id];
        $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)
            ->assertJsonPath('data.refund.status', 'pending')
            ->assertJsonPath('data.refund.can_cancel', false)
            ->assertJsonPath('data.refund.cancel_until', null);
        $this->postJson('/api/v1/user/refund/cancel', ['id' => $again['id']])->assertStatus(400)
            ->assertJsonPath('data.reason', 'cancel_locked');
        $this->assertSame('pending', RefundRequest::find($again['id'])->status);
        $this->assertNull($user->fresh()->plan_id, '撤不掉，套餐保持停用');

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

        (new RefundService())->request($user->fresh(), $renewal, qr: $this->qr());
        $user->refresh();
        $this->assertEquals($before, $user->only(array_keys($before)), '续费退款：回到续费前的到期日，原来的套餐还在');
        $this->assertSame(30 * self::GB, (int) $user->u + (int) $user->d, '旧周期用掉的流量还在');
    }

    /** 先买一个便宜套餐，再补差价换成另一个套餐（折抵掉的旧订单会被标成已折抵） */
    private function upgradedUser(array $upgrade = []): array
    {
        $big = Plan::create([
            'name' => '大套餐', 'group_id' => $this->plan->group_id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 200, 'device_limit' => 3, 'speed_limit' => null, 'reset_traffic_method' => 1,
            'prices' => ['monthly' => 30],
        ]);
        $user = $this->user();
        $old = $this->paidOrder($user, ['total_amount' => 500, 'paid_at' => time() - 3 * 86400]);
        $user->refresh();
        $user->update(['d' => 17 * self::GB]);
        $before = $user->fresh()->only(['plan_id', 'group_id', 'expired_at', 'transfer_enable', 'device_limit']);
        $change = $this->paidOrder($user->fresh(), $upgrade + [
            'plan_id' => $big->id, 'type' => Order::TYPE_UPGRADE, 'total_amount' => 1613, 'handling_amount' => 65,
            'surplus_amount' => 0, 'surplus_order_ids' => [$old->id],
        ]);
        return [$user->fresh(), $old->fresh(), $change, $before, $big];
    }

    public function test_plan_change_refund_puts_the_old_plan_back_and_un_discounts_its_orders(): void
    {
        [$user, $old, $change, $before, $big] = $this->upgradedUser();
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $old->status);
        $this->assertSame($big->id, (int) $user->plan_id);
        $this->assertNotNull(OrderOpenState::find($change->id), '套餐变更单开通时也记快照');

        // 默认关着：套餐变更不能自助退
        $this->assertSame('type_unsupported', RefundEligibility::check($user, $change)['reason']);
        admin_setting(['refund_upgrade' => 1, 'refund_traffic_limit_mb' => 51200]);
        $ok = RefundEligibility::check($user, $change);
        $this->assertTrue($ok['eligible']);
        $this->assertSame(1678, $ok['amount_total'], '退这一单实付的差价和手续费');
        $this->assertSame(20 * self::GB, $ok['traffic_limit'], '流量上限按新套餐的流量算');

        $user->update(['d' => 2 * self::GB]);
        $service = new RefundService();
        $refund = $service->request($user->fresh(), $change, qr: $this->qr());
        $user->refresh();
        $this->assertEquals($before, $user->only(array_keys($before)), '申请后回到换之前的旧套餐和旧到期日');
        $this->assertSame(19 * self::GB, (int) $user->u + (int) $user->d, '换之后用掉的流量记进旧套餐的已用');
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $old->fresh()->status, '还没退完，旧订单先不动');

        $operator = RefundOperator::fromAdmin($this->staff());
        $refund = $service->complete($service->claim($refund, $operator), $operator);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $change->fresh()->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $old->fresh()->status, '旧订单改回已完成，以后换套餐还能折抵');
        $this->assertSame([$old->id], $refund->meta['restored_orders']);
    }

    public function test_plan_change_refund_is_refused_when_it_cannot_be_reversed_cleanly(): void
    {
        admin_setting(['refund_upgrade' => 1]);

        // 拒绝：新套餐恢复，旧订单还是已折抵
        [$user, $old, $change, , $big] = $this->upgradedUser();
        $service = new RefundService();
        $refund = $service->request($user, $change, qr: $this->qr());
        $service->reject($refund, RefundOperator::fromAdmin($this->staff()), 'abuse');
        $this->assertSame($big->id, (int) $user->fresh()->plan_id);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $old->fresh()->status);

        // 折抵掉的旧订单被别处动过（不再是已折抵）：对不上账，不能退
        [$user, $old, $change] = $this->upgradedUser();
        $old->update(['status' => Order::STATUS_COMPLETED]);
        $this->assertSame('superseded', RefundEligibility::check($user, $change)['reason']);

        // 折抵超过新套餐价、多出的已退进余额：不退
        [$user, , $change] = $this->upgradedUser();
        $change->update(['refund_amount' => 300]);
        $this->assertSame('type_unsupported', RefundEligibility::check($user, $change->fresh())['reason']);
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
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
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

        // 退过款的订单不能再申请；30 天一次的上限生效
        $this->assertSame('already_refunded', RefundEligibility::check($user->fresh(), $order)['reason']);
        $second = $this->paidOrder($user->fresh());
        $this->assertSame('quota_reached', RefundEligibility::check($user->fresh(), $second)['reason']);
    }

    /** 走完整流程退成一张：申请 → 认领 → 已退款 */
    private function refundedOnce(User $user): RefundRequest
    {
        $service = new RefundService();
        $refund = $service->request($user->fresh(), $this->paidOrder($user->fresh()), qr: $this->qr());
        $operator = RefundOperator::fromAdmin($this->staff(['telegram_id' => random_int(100000, 999999)]));
        return $service->complete($service->claim($refund, $operator), $operator);
    }

    public function test_refund_quota_rolls_over_thirty_days_from_the_last_refund(): void
    {
        $day = 86400;
        $user = $this->user();
        $first = $this->refundedOnce($user);
        $order = $this->paidOrder($user->fresh());

        // 刚退过：不能再退，告诉用户哪天起可以
        $check = RefundEligibility::check($user->fresh(), $order);
        $this->assertSame('quota_reached', $check['reason']);
        $this->assertSame((int) $first->fresh()->created_at + 30 * $day, $check['quota_until']);

        // 上一次申请在 29 天前：还差一天
        $at = time() - 29 * $day;
        RefundRequest::whereKey($first->id)->update(['created_at' => $at]);
        $check = RefundEligibility::check($user->fresh(), $order);
        $this->assertSame('quota_reached', $check['reason']);
        $this->assertSame($at + 30 * $day, $check['quota_until']);

        Sanctum::actingAs($user->fresh());
        $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)->assertStatus(200)
            ->assertJsonPath('data.policy.max_per_user', 1)
            ->assertJsonPath('data.policy.quota_days', 30)
            ->assertJsonPath('data.eligibility.reason', 'quota_reached')
            ->assertJsonPath('data.eligibility.quota_until', $at + 30 * $day);
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->qrScreenshotDataUrl()])
            ->assertStatus(400)
            ->assertJsonPath('data.reason', 'quota_reached')
            ->assertJsonPath('message', '距上次自助退款不满 30 天，暂时不能再申请');

        // 满 30 天：可以再退
        RefundRequest::whereKey($first->id)->update(['created_at' => time() - 30 * $day - 60]);
        $check = RefundEligibility::check($user->fresh(), $order);
        $this->assertTrue($check['eligible']);
        $this->assertNull($check['quota_until']);

        // 设成 0 天就回到终身累计：多久以前退过的都算，没有「哪天起可以」
        admin_setting(['refund_quota_days' => 0]);
        $check = RefundEligibility::check($user->fresh(), $order);
        $this->assertSame('quota_reached', $check['reason']);
        $this->assertNull($check['quota_until']);

        // 上限 2 次：周期里退过 2 次才拦，空出名额的时间按较早的那一次算
        admin_setting(['refund_quota_days' => 30, 'refund_max_per_user' => 2]);
        $this->assertTrue(RefundEligibility::check($user->fresh(), $order)['eligible'], '30 天前那次已滑出周期');
        RefundRequest::whereKey($first->id)->update(['created_at' => time() - 20 * $day]);
        $this->assertTrue(RefundEligibility::check($user->fresh(), $order)['eligible'], '周期里只有 1 次');
        $second = $this->refundedOnce($user);
        RefundRequest::whereKey($second->id)->update(['created_at' => time() - 5 * $day]);
        $third = $this->paidOrder($user->fresh());
        $check = RefundEligibility::check($user->fresh(), $third);
        $this->assertSame('quota_reached', $check['reason']);
        $this->assertSame((int) $first->fresh()->created_at + 30 * $day, $check['quota_until']);
    }

    public function test_refunds_that_did_not_pay_out_do_not_count_toward_the_quota(): void
    {
        $user = $this->user();
        $service = new RefundService();
        $operator = RefundOperator::fromAdmin($this->staff());

        // 被拒绝的
        $rejected = $service->request($user->fresh(), $this->paidOrder($user->fresh()), qr: $this->qr());
        $service->reject($rejected, $operator, 'not_eligible');
        // 用户自己撤销的
        $cancelled = $service->request($user->fresh(), $this->paidOrder($user->fresh()), qr: $this->qr());
        $service->cancel($user->fresh(), $cancelled);
        $this->assertSame(
            [RefundRequest::STATUS_REJECTED, RefundRequest::STATUS_CANCELLED],
            [$rejected->fresh()->status, $cancelled->fresh()->status],
        );

        $order = $this->paidOrder($user->fresh());
        $this->assertTrue(RefundEligibility::check($user->fresh(), $order)['eligible'], '没退成的不算一次');
    }

    public function test_rejecting_restores_the_plan_and_the_order_cannot_be_requested_again(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $active = $user->fresh()->only(['plan_id', 'expired_at', 'transfer_enable', 'u', 'd']);
        $service = new RefundService();
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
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
        $refund2 = $service->request($other, $this->paidOrder($other), qr: $this->qr());
        $service->claim($refund2, $operator);
        try {
            $service->cancel($other, $refund2);
            $this->fail('处理中的退款单不能撤销');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('state_conflict', $e->reason);
        }
    }

    /**
     * 收款码无效（用户传的是账单截图）：拒绝后套餐恢复，用户能就同一张订单重新申请、重新上传，
     * 但仍要在付款后的时间窗内（不因被拒绝而延长）；别的理由拒绝的照旧不能再申请。
     */
    public function test_qr_invalid_rejection_lets_the_user_apply_again_within_the_original_window(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user, ['paid_at' => time() - 40 * 3600]);
        $deadline = (int) $order->paid_at + 48 * 3600;
        $service = new RefundService();
        $operator = RefundOperator::fromAdmin($this->staff());

        // 收款码无效可以改写预设文案；不写就用预设
        $first = $service->request($user->fresh(), $order, qr: $this->qr());
        $first = $service->reject($first, $operator, RefundRequest::REJECT_QR_INVALID, '您上传的是支付宝账单截图，不是收款码');
        $this->assertSame(RefundRequest::STATUS_REJECTED, $first->status);
        $this->assertSame('您上传的是支付宝账单截图，不是收款码', $first->reject_reason);
        $this->assertTrue($first->allowsResubmit());
        // 邮件：标题改成「请重新上传收款码」，写明截止时间（付款后 48 小时），按钮回到这张订单
        $mail = $this->sent()->last()->getOriginalMessage();
        $this->assertStringStartsWith('请重新上传收款码 ' . $first->refund_no, $mail->getSubject());
        $this->assertStringContainsString(date('Y-m-d H:i', $deadline) . ' 之前回到这张订单页面重新申请退款', $mail->getHtmlBody());
        $this->assertStringContainsString('/orders/' . $order->trade_no, $mail->getHtmlBody());

        // 还在付款后的时间窗内：可以重新申请，截止时间不变
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertTrue($check['eligible'], (string) $check['reason']);
        $this->assertSame($deadline, $check['deadline_at']);
        $this->assertSame($deadline, RefundPresenter::forUser($first)['resubmit_until']);

        // 重新申请：新的一张单，时间线注明是重新提交；旧的那张不能再撤回拒绝
        Sanctum::actingAs($user->fresh());
        $second = $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->qrScreenshotDataUrl()])
            ->assertOk()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertNotSame($first->id, $second);
        $this->assertNull($user->fresh()->plan_id, '重新申请照样停用套餐');
        $this->assertStringContainsString($first->refund_no, (string) collect(RefundRequest::find($second)->timeline)->firstWhere('action', 'requested')['note']);
        $this->getJson('/api/v1/user/refund/check?trade_no=' . $order->trade_no)->assertOk()
            ->assertJsonPath('data.eligibility.reason', 'in_progress')->assertJsonPath('data.refund.id', $second);
        $admin = $this->user(['is_admin' => 1]);
        $service->reject(RefundRequest::find($second), $operator, 'abuse');
        try {
            $service->reopen($first->fresh(), RefundOperator::fromAdmin($admin));
            $this->fail('之后又申请过，旧的那张不能撤回拒绝');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertStringContainsString('新的退款申请', $e->getMessage());
        }
        // 这次用别的理由拒绝：不能再申请
        $this->assertSame('rejected', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);

        // 收款码无效拒绝时付款后的时间窗已经过了（比如支付商确认撤回得晚）：不能再申请，邮件照普通的「未通过」写
        $other = $this->user();
        $otherOrder = $this->paidOrder($other);
        $late = $service->request($other->fresh(), $otherOrder, qr: $this->qr());
        Order::where('id', $otherOrder->id)->update(['paid_at' => time() - 49 * 3600]);
        RefundRequest::where('id', $late->id)->update(['paid_at' => time() - 49 * 3600]);
        $late = $service->reject($late->fresh(), $operator, RefundRequest::REJECT_QR_INVALID);
        $this->assertSame(RefundRequest::REJECT_CODES[RefundRequest::REJECT_QR_INVALID], $late->reject_reason);
        $this->assertStringStartsWith('退款申请未通过 ' . $late->refund_no, $this->sent()->last()->getOriginalMessage()->getSubject());
        $this->assertSame('window_passed', RefundEligibility::check($other->fresh(), $otherOrder->fresh())['reason']);
        $this->assertLessThan(time(), RefundPresenter::forUser($late)['resubmit_until']);
    }

    /**
     * 已经发到群里的单用「收款码无效」拒绝：先是撤回待确认，这时还不能重新申请；
     * 支付商点「没退，确认撤回」之后才变成已拒绝，用户收到「请重新上传收款码」，在付款后的时间窗内可以重新申请。
     */
    public function test_qr_invalid_on_a_refund_in_the_group_allows_resubmit_after_the_provider_confirms(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user, ['paid_at' => time() - 20 * 3600]);
        $service = new RefundService();
        $refund = $this->coolOff($service->request($user->fresh(), $order, qr: $this->qr()));
        $this->assertSame(1, $service->lockDue());

        $withdrawing = $service->reject($refund->fresh(), RefundOperator::fromAdmin($this->staff()), RefundRequest::REJECT_QR_INVALID, '您上传的是支付宝账单截图，不是收款码');
        $this->assertSame(RefundRequest::STATUS_WITHDRAWING, $withdrawing->status);
        $this->assertFalse($withdrawing->allowsResubmit());
        $this->assertNull(RefundPresenter::forUser($withdrawing)['resubmit_until']);
        $this->assertSame('in_progress', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);

        $this->user(['is_staff' => 1, 'telegram_id' => 900002]);
        $rejected = $service->confirmWithdraw($withdrawing, RefundOperator::fromTelegram(900002, '小周'));
        $this->assertSame(RefundRequest::STATUS_REJECTED, $rejected->status);
        $this->assertSame(RefundRequest::REJECT_QR_INVALID, $rejected->reject_code);
        $this->assertStringStartsWith('请重新上传收款码 ' . $rejected->refund_no, $this->sent()->last()->getOriginalMessage()->getSubject());
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertTrue($check['eligible'], (string) $check['reason']);
        $this->assertSame((int) $order->paid_at + 48 * 3600, $check['deadline_at']);
        $this->assertNotNull($user->fresh()->plan_id, '确认撤回后套餐恢复');

        $again = $service->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $this->assertSame(RefundRequest::STATUS_PENDING, $again->status);
        $this->assertNotSame($refund->id, $again->id);
    }

    /**
     * 群里退回：支付商这笔退不了（收款码不能用等），在卡片上点「退回」选或写理由，不用商户再到后台拒绝、
     * 也不用另外确认没退过。立刻驳回、套餐恢复，用户看到理由，在付款后的时间窗内可以重新申请；
     * 重新申请的卡片注明是重新申请的。出于业务原因的拒绝仍然只在后台。
     */
    public function test_group_can_bounce_a_refund_with_a_reason_and_the_user_can_apply_again(): void
    {
        // 冷静期 0：提交即交给群
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_operator_tg_ids' => '777001, 777002', 'refund_cancel_minutes' => 0]);
        $admin = $this->staff();
        $user = $this->user();
        $order = $this->paidOrder($user, ['paid_at' => time() - 20 * 3600]);
        $deadline = (int) $order->paid_at + 48 * 3600;
        $service = new RefundService();
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
        $this->assertNull($user->fresh()->plan_id);
        $bounce = fn (int $id, int $tg, string $name, array $extra) => $this->bot('POST', '/action', ['id' => $id, 'action' => 'bounce', 'tg_id' => $tg, 'tg_name' => $name] + $extra);

        // 理由要在可选范围内（业务理由只在后台用），自己写的不能空着；不在名单里的人点不了
        $bounce($refund->id, 777001, '支付商客服', [])->assertStatus(422)->assertJsonPath('error.reason', 'invalid');
        $bounce($refund->id, 777001, '支付商客服', ['code' => 'abuse'])->assertStatus(422)->assertJsonPath('error.reason', 'invalid');
        $bounce($refund->id, 777001, '支付商客服', ['code' => 'bounced', 'text' => '   '])->assertStatus(422)->assertJsonPath('error.reason', 'invalid');
        $bounce($refund->id, 123456, '路人', ['code' => 'qr_invalid'])->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->assertSame('pending', $refund->fresh()->status);
        $this->assertNull($user->fresh()->plan_id);

        // 认领之后只有认领人自己（或管理员）能退回：认领人可能正在转账
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'claim', 'tg_id' => 777001, 'tg_name' => '支付商客服'])->assertStatus(200);
        $bounce($refund->id, 777002, '另一个', ['code' => 'qr_invalid'])->assertStatus(403)->assertJsonPath('error.reason', 'forbidden')
            ->assertJsonPath('card.status', 'processing');
        $this->assertSame('processing', $refund->fresh()->status);

        // 认领人自己写理由退回：直接驳回，套餐恢复，卡片带着理由和退回的人
        $why = '收款码已经过期，扫出来提示无法收款';
        $card = $bounce($refund->id, 777001, '支付商客服', ['code' => 'bounced', 'text' => "  {$why}  "])->assertStatus(200)
            ->assertJsonPath('data.card.status', 'rejected')
            ->assertJsonPath('data.card.bounce_reason', $why)
            ->assertJsonPath('data.card.handler_name', '支付商客服')
            ->assertJsonMissingPath('data.card.reject_reason')
            ->json('data.card');
        $this->assertSame(['action' => 'bounced', 'actor' => '支付商客服'], collect(end($card['timeline']))->only(['action', 'actor'])->all());
        $bounced = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_REJECTED, $bounced->status);
        $this->assertSame(RefundRequest::REJECT_BOUNCED, $bounced->reject_code);
        $this->assertSame($why, $bounced->reject_reason);
        $this->assertSame(['from' => 'processing', 'by' => '支付商客服', 'tg_id' => 777001], collect($bounced->meta['bounce'])->except('at')->all());
        $this->assertTrue($bounced->bouncedInGroup());
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id, '退回后套餐恢复');
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);

        // 用户：邮件写明理由、请重新上传收款码、截止时间不放宽；订单页拿得到理由和截止时间
        $mail = $this->sent()->last()->getOriginalMessage();
        $this->assertStringStartsWith('请重新上传收款码 ' . $bounced->refund_no, $mail->getSubject());
        $this->assertStringContainsString($why, $mail->getHtmlBody());
        $this->assertStringContainsString(date('Y-m-d H:i', $deadline) . ' 之前回到这张订单页面重新申请退款', $mail->getHtmlBody());
        $this->assertSame($why, RefundPresenter::forUser($bounced)['reject_reason']);
        $this->assertSame($deadline, RefundPresenter::forUser($bounced)['resubmit_until']);
        // 后台：看得到是谁在群里退回的
        $this->assertSame('支付商客服', RefundPresenter::card($bounced)['bounce']['by']);

        // 已经退回的单再点什么都是冲突，带回现在的卡片
        $bounce($refund->id, 777002, '另一个', ['code' => 'qr_invalid'])->assertStatus(409)->assertJsonPath('error.reason', 'state_conflict')
            ->assertJsonPath('error.message', '这笔退款已被 支付商客服 退回')->assertJsonPath('card.bounce_reason', $why);
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'complete', 'tg_id' => 777001, 'tg_name' => '支付商客服'])->assertStatus(409);

        // 用户在时间窗内重新申请：新的一张单，卡片注明是重新申请的，时间线写明上一张是在群里被退回的
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertTrue($check['eligible'], (string) $check['reason']);
        $this->assertSame($deadline, $check['deadline_at']);
        $second = $service->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $this->assertNotSame($refund->id, $second->id);
        $this->assertNull($user->fresh()->plan_id, '重新申请照样停用套餐');
        $secondCard = RefundPresenter::groupCard($second);
        $this->assertTrue($secondCard['resubmitted']);
        $this->assertNull($secondCard['bounce_reason']);
        $this->assertFalse(RefundPresenter::groupCard($bounced)['resubmitted']);
        $this->assertStringContainsString($bounced->refund_no . ' 被支付商在群里退回', (string) collect($second->timeline)->firstWhere('action', 'requested')['note']);
        $this->assertSame($bounced->refund_no, RefundPresenter::card($second)['resubmit_of']);

        // 待处理的单谁都能退回；选预设理由时用预设文案，多带的文字不算数
        $bounce($second->id, 777002, '另一个', ['code' => 'qr_invalid', 'text' => '随便写的'])->assertStatus(200)
            ->assertJsonPath('data.card.status', 'rejected')
            ->assertJsonPath('data.card.bounce_reason', RefundRequest::BOUNCE_CODES['qr_invalid']);
        $this->assertSame(RefundRequest::REJECT_CODES[RefundRequest::REJECT_QR_INVALID], $second->fresh()->reject_reason);
        $this->assertSame('pending', $second->fresh()->meta['bounce']['from']);
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id);

        // 商户已经在后台发起撤回的单：群里不能再退回，没退过就点「没退，确认撤回」；商户的拒绝理由不进群
        $third = $service->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $withdrawing = $service->reject($third, RefundOperator::fromAdmin($admin), 'abuse');
        $this->assertSame(RefundRequest::STATUS_WITHDRAWING, $withdrawing->status);
        $bounce($third->id, 777001, '支付商客服', ['code' => 'qr_unpayable'])->assertStatus(409)->assertJsonPath('error.reason', 'state_conflict')
            ->assertJsonPath('card.status', 'withdrawing')->assertJsonPath('card.bounce_reason', null);
        $this->assertNull($user->fresh()->plan_id, '撤回待确认时套餐仍然停着');
        $this->bot('POST', '/action', ['id' => $third->id, 'action' => 'withdraw', 'tg_id' => 777001, 'tg_name' => '支付商客服'])->assertStatus(200)
            ->assertJsonPath('data.card.status', 'rejected')->assertJsonPath('data.card.bounce_reason', null);
        $this->assertFalse($third->fresh()->bouncedInGroup());
        $this->assertSame('rejected', RefundEligibility::check($user->fresh(), $order->fresh())['reason'], '商户用业务理由拒绝的不能再申请');
    }

    /**
     * 群里退回的边角：管理员可以替认领人退回；管理员撤回这次退回后单子回到待处理、另发新卡片；
     * 退回时付款后的时间窗已经过了的，用户不能再申请，邮件照普通的「未通过」写；没进群的单群里碰不到。
     */
    public function test_bounce_edge_cases_admin_override_reopen_and_expired_window(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_operator_tg_ids' => '777001', 'refund_cancel_minutes' => 0]);
        $admin = $this->staff();
        $service = new RefundService();
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => 1, 'chat_id' => -1001234567890, 'message_id' => 555])->assertStatus(200);

        // 别人认领着，管理员在群里可以替他退回（和释放同一条规矩）
        $service->claim($refund->fresh(), RefundOperator::fromTelegram(777001, '支付商客服'));
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'bounce', 'tg_id' => 900001, 'tg_name' => '老板', 'code' => 'qr_unpayable'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'rejected')->assertJsonPath('data.card.handler_name', '老板')
            ->assertJsonPath('data.card.bounce_reason', RefundRequest::BOUNCE_CODES['qr_unpayable']);
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id);
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $refund->fresh()->card_version])->assertStatus(200);

        // 退错了：管理员在后台撤回拒绝，单子回到待处理、重新冻结，退回的记录清掉，群里另发一张新卡片
        $reopened = $service->reopen($refund->fresh(), RefundOperator::fromAdmin($admin));
        $this->assertSame(RefundRequest::STATUS_PENDING, $reopened->status);
        $this->assertNull($reopened->reject_code);
        $this->assertArrayNotHasKey('bounce', (array) $reopened->meta);
        $this->assertNull($user->fresh()->plan_id);
        $card = RefundPresenter::groupCard($reopened);
        $this->assertTrue($card['reissued']);
        $this->assertNull($card['bounce_reason']);
        $this->assertNull($card['tg_message_id']);

        // 退回时已经过了付款后的时间窗：不能再申请，邮件照普通的「未通过」写
        Order::where('id', $order->id)->update(['paid_at' => time() - 49 * 3600]);
        RefundRequest::where('id', $refund->id)->update(['paid_at' => time() - 49 * 3600]);
        $late = $service->bounce($reopened->fresh(), RefundOperator::fromTelegram(777001, '支付商客服'), RefundRequest::REJECT_BOUNCED, '原路退不回，收款码也转不进去');
        $this->assertSame(RefundRequest::STATUS_REJECTED, $late->status);
        $this->assertStringStartsWith('退款申请未通过 ' . $late->refund_no, $this->sent()->last()->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('原路退不回，收款码也转不进去', $this->sent()->last()->getOriginalMessage()->getHtmlBody());
        $this->assertSame('window_passed', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);

        // 没进群的单（冷静期里的）机器人查不到，服务层也不让退回
        admin_setting(['refund_cancel_minutes' => 30]);
        $other = $this->user();
        $cooling = $service->request($other->fresh(), $this->paidOrder($other), qr: $this->qr());
        $this->bot('POST', '/action', ['id' => $cooling->id, 'action' => 'bounce', 'tg_id' => 777001, 'tg_name' => '支付商客服', 'code' => 'qr_invalid'])
            ->assertStatus(404)->assertJsonPath('error.reason', 'not_found');
        try {
            $service->bounce($cooling, RefundOperator::fromTelegram(777001, '支付商客服'), RefundRequest::REJECT_QR_INVALID);
            $this->fail('没交给群的单不能在群里退回');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('not_found', $e->reason);
        }
        $this->assertSame('pending', $cooling->fresh()->status);
        $this->assertNull($other->fresh()->plan_id);
    }

    /**
     * 单张订单延期（refund:extend）：在时间窗内被支付商退回、等能重新提交时已过时间窗的，管理员给这张订单延期，
     * 用户就能照常在订单页换收款码重新提交，走正式的退款流程；订单页、「请重新上传收款码」邮件、后台卡片的截止时间都跟着变。
     */
    public function test_admin_can_extend_one_orders_refund_deadline_so_a_bounced_user_can_resubmit(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_operator_tg_ids' => '777001', 'refund_cancel_minutes' => 0]);
        $service = new RefundService();
        $user = $this->user();
        $order = $this->paidOrder($user, ['paid_at' => time() - 40 * 3600]);
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'bounce', 'tg_id' => 777001, 'tg_name' => '支付商客服', 'code' => 'bounced', 'text' => '请提供支付宝收款码'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'rejected');

        // 过了付款后的时间窗：不能再申请，订单页的重新申请截止时间是原来那个
        $paidAt = time() - 60 * 3600;
        Order::where('id', $order->id)->update(['paid_at' => $paidAt]);
        RefundRequest::where('id', $refund->id)->update(['paid_at' => $paidAt]);
        $this->assertSame('window_passed', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);
        $this->assertSame($paidAt + 48 * 3600, RefundPresenter::forUser($refund->fresh())['resubmit_until']);

        // 延期 24 小时并发邮件：可以申请了，截止时间到处都是延期后的
        $mailsBefore = $this->sent()->count();
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => 24, '--mail' => true])->assertExitCode(0);
        $until = (int) $order->fresh()->refund_extended_until;
        $this->assertEqualsWithDelta(time() + 24 * 3600, $until, 5);
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertTrue($check['eligible'], (string) $check['reason']);
        $this->assertSame($until, $check['deadline_at']);
        $this->assertSame($until, RefundPresenter::forUser($refund->fresh())['resubmit_until']);
        $this->assertSame($until, RefundPresenter::card($refund->fresh())['apply_deadline']);
        $this->assertSame($mailsBefore + 1, $this->sent()->count());
        $mail = $this->sent()->last()->getOriginalMessage();
        $this->assertStringStartsWith('请重新上传收款码 ' . $refund->refund_no, $mail->getSubject());
        $this->assertStringContainsString(date('Y-m-d H:i', $until) . ' 之前回到这张订单页面重新申请退款', $mail->getHtmlBody());

        // 撤掉延期：回到付款时间 + 时间窗
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--clear' => true])->assertExitCode(0);
        $this->assertNull($order->fresh()->refund_extended_until);
        $this->assertSame('window_passed', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);
        $this->assertSame($paidAt + 48 * 3600, RefundPresenter::forUser($refund->fresh())['resubmit_until']);

        // 再延期一次，用户换收款码重新提交：照常走正式流程，标明是被退回后重新申请的
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => 24])->assertExitCode(0);
        $second = $service->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $this->assertSame(RefundRequest::STATUS_PENDING, $second->status);
        $this->assertTrue(RefundPresenter::groupCard($second)['resubmitted']);
        $this->assertNull($user->fresh()->plan_id);
    }

    /** 延期只会放宽：比时间窗还早的延期不缩短截止时间；参数不对、订单不存在的不改任何东西 */
    public function test_refund_extension_never_shortens_the_window_and_rejects_bad_input(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user, ['paid_at' => time() - 3600]);
        $deadline = (int) $order->paid_at + 48 * 3600;
        Order::where('id', $order->id)->update(['refund_extended_until' => time() + 3600]);
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertTrue($check['eligible'], (string) $check['reason']);
        $this->assertSame($deadline, $check['deadline_at']);
        Order::where('id', $order->id)->update(['refund_extended_until' => null]);

        $this->artisan('refund:extend', ['trade_no' => 'NOPE'])->assertExitCode(1);
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no])->assertExitCode(1);
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => 24, '--clear' => true])->assertExitCode(1);
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => 0])->assertExitCode(1);
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => 721])->assertExitCode(1);
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => '1.5'])->assertExitCode(1);
        $this->assertNull($order->fresh()->refund_extended_until);

        // 没有可重新申请的退款单时 --mail 不发信，但延期照样生效
        $before = $this->sent()->count();
        $this->artisan('refund:extend', ['trade_no' => $order->trade_no, '--hours' => 72, '--mail' => true])->assertExitCode(0);
        $this->assertSame($before, $this->sent()->count());
        $this->assertEqualsWithDelta(time() + 72 * 3600, (int) $order->fresh()->refund_extended_until, 5);
    }

    /**
     * 「用户撤销了，钱却照退」是纯损失，所以撤销和退款互斥：用户还能撤销的时候谁都不能确认已退款，
     * 撤销通道一关（冷静期过了 / 被认领了）用户就撤不了。
     */
    public function test_cancelling_and_refunding_are_mutually_exclusive(): void
    {
        $operator = RefundOperator::fromAdmin($this->staff());
        $service = new RefundService();
        $refused = function (callable $do, string $reason): \App\Services\Refund\RefundException {
            try {
                $do();
            } catch (\App\Services\Refund\RefundException $e) {
                $this->assertSame($reason, $e->reason);
                return $e;
            }
            $this->fail('应该被拒绝：' . $reason);
        };

        // 冷静期内：用户能撤销，所以不能确认已退款
        $user = $this->user();
        $order = $this->paidOrder($user);
        $active = $user->fresh()->only(['plan_id', 'expired_at', 'transfer_enable', 'balance']);
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
        $this->assertTrue($refund->canCancel());
        $refused(fn () => $service->complete($refund, $operator, 'GW-1'), 'claim_first');
        $this->assertSame(RefundRequest::STATUS_PENDING, $refund->fresh()->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);

        // 用户撤销了：之后认领、确认都会被挡住，订单和套餐原样
        $service->cancel($user->fresh(), $refund);
        foreach ([fn () => $service->claim($refund, $operator), fn () => $service->complete($refund, $operator, 'GW-1')] as $late) {
            $this->assertStringContainsString('已撤销', $refused($late, 'state_conflict')->getMessage());
        }
        $this->assertSame(RefundRequest::STATUS_CANCELLED, $refund->fresh()->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertEquals($active, $user->fresh()->only(array_keys($active)));
        $this->assertFalse(RefundRequest::isOfficialFor((int) $order->id));

        // 冷静期过了：用户撤不了，这时确认已退款才被接受（不要求先认领）
        $second = $this->user();
        $secondOrder = $this->paidOrder($second);
        $refund2 = $this->coolOff($service->request($second->fresh(), $secondOrder, qr: $this->qr()));
        $this->assertFalse($refund2->canCancel());
        $refused(fn () => $service->cancel($second->fresh(), $refund2), 'cancel_locked');
        $this->assertNull($second->fresh()->plan_id, '撤不掉，套餐保持停用');
        $this->assertSame(RefundRequest::STATUS_REFUNDED, $service->complete($refund2, $operator, 'GW-2')->status);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $secondOrder->fresh()->status);

        // 冷静期内被认领：撤销立刻关闭；之后释放回待处理也不会重新打开
        $third = $this->user();
        $thirdOrder = $this->paidOrder($third);
        $refund3 = $service->claim($service->request($third->fresh(), $thirdOrder, qr: $this->qr()), $operator);
        $this->assertNotNull($refund3->locked_at);
        $refused(fn () => $service->cancel($third->fresh(), $refund3), 'state_conflict');
        $refund3 = $service->release($refund3, $operator);
        $this->assertSame(RefundRequest::STATUS_PENDING, $refund3->status);
        $refused(fn () => $service->cancel($third->fresh(), $refund3), 'cancel_locked');
        $this->assertSame(RefundRequest::STATUS_REFUNDED, $service->complete($refund3, $operator, 'GW-3')->status);

        // 冷静期设为 0：提交即交给支付商，从头就不能撤销
        admin_setting(['refund_cancel_minutes' => 0]);
        $fourth = $this->user();
        $refund4 = $service->request($fourth->fresh(), $this->paidOrder($fourth), qr: $this->qr());
        $this->assertNotNull($refund4->locked_at);
        $this->assertFalse($refund4->canCancel());
        $refused(fn () => $service->cancel($fourth->fresh(), $refund4), 'cancel_locked');
    }

    public function test_official_refund_is_not_treated_as_a_chargeback(): void
    {
        $user = $this->user();
        $order = $this->paidOrder($user);
        $row = PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => $order->id, 'user_id' => $user->id, 'payment_id' => $this->payment->id,
            'callback_no' => $order->callback_no, 'expected_amount' => 2000, 'verdict' => 'ok', 'gateway_status' => 1,
        ]);
        (new RefundService())->request($user->fresh(), $order, qr: $this->qr());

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

        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
        $this->assertCount($base + 1, $this->sent());
        $requested = $this->sent()->last()->getOriginalMessage();
        $this->assertSame($user->email, $requested->getTo()[0]->getAddress());
        $this->assertStringContainsString($refund->refund_no, $requested->getSubject());
        $this->assertStringContainsString('¥20.00', $requested->getHtmlBody());
        // 邮件里写明撤销的截止时间，过了就交给支付渠道
        $this->assertStringContainsString(date('Y-m-d H:i', (int) $refund->cancel_until) . ' 之前到订单页撤销申请', $requested->getHtmlBody());

        $doc = BillingDocument::where('refund_id', $refund->id)->first();
        $this->assertNotNull($doc);
        $this->assertSame(BillingDocument::KIND_REFUND, $doc->kind);
        $this->assertSame($refund->refund_no, $doc->doc_no);
        $this->assertSame('pending', $doc->statusFor($user));

        $staff = RefundOperator::fromAdmin($this->staff());
        $refund = $service->complete($service->claim($refund, $staff), $staff);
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
        $refund = $service->request($user, $this->paidOrder($user), qr: $this->qr());
        $service->reject($refund, $operator, 'custom', '已用流量接近上限且多设备同时在线');
        $mail = $this->sent()->last()->getOriginalMessage();
        $this->assertStringContainsString('已用流量接近上限且多设备同时在线', $mail->getHtmlBody());
        $this->assertCount(0, $mail->getAttachments());

        $other = $this->user();
        $refund2 = $service->request($other, $this->paidOrder($other), qr: $this->qr());
        $count = $this->sent()->count();
        $service->cancel($other, $refund2);
        $this->assertCount($count, $this->sent(), '用户自己撤销不再发邮件');
        $this->assertSame('void', BillingDocument::where('refund_id', $refund2->id)->first()->statusFor($other));
    }

    // ───────────────────────── 撤回拒绝 ─────────────────────────

    public function test_admin_reopens_a_mistaken_rejection_and_the_flow_continues(): void
    {
        $admin = $this->staff();
        $operator = RefundOperator::fromAdmin($admin);
        $service = new RefundService();
        $user = $this->user();
        $order = $this->paidOrder($user);
        $keys = ['plan_id', 'expired_at', 'transfer_enable'];
        $active = $user->fresh()->only($keys);
        $refund = $service->request($user->fresh(), $order, qr: $this->qr());
        $deadline = (int) $refund->cancel_until;
        $frozen = $user->fresh()->only($keys);
        $this->assertNotEquals($active, $frozen);
        // 冷静期里就被拒绝：这张单从没交给过群
        $refund = $service->reject($refund, $operator, 'abuse');
        $version = (int) $refund->card_version;
        $this->assertFalse(RefundRequest::isOfficialFor((int) $order->id), '被拒绝的退款单不算官方退款');

        // 群里的处理人员没有这个权限，只有管理员能撤回
        admin_setting(['refund_operator_tg_ids' => '555666']);
        try {
            $service->reopen($refund, RefundOperator::fromTelegram(555666, '小周'));
            $this->fail('非管理员不能撤回拒绝');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('forbidden', $e->reason);
        }

        // 拒绝后套餐恢复，用户又用了 5 MB
        User::where('id', $user->id)->increment('d', 5 * 1048576);
        $beforeReopen = $user->fresh()->only([...$keys, 'u', 'd']);

        Sanctum::actingAs($admin, ['admin']);
        $this->postJson($this->adminPath('/refund/reopen'), ['id' => $refund->id])->assertStatus(200)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.handler_name', null)
            ->assertJsonPath('data.traffic_used', 5 * 1048576)
            ->assertJsonPath('data.can_cancel', true)
            ->assertJsonPath('data.in_group', false);
        $reopened = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_PENDING, $reopened->status);
        $this->assertNull($reopened->reject_reason);
        $this->assertNull($reopened->resolved_at);
        $this->assertSame($version + 1, (int) $reopened->card_version);
        $this->assertNull($reopened->reminded_at);
        $this->assertSame(0, (int) $reopened->remind_count);
        $last = collect($reopened->timeline)->last();
        $this->assertSame('reopened', $last['action']);
        $this->assertSame($admin->email, $last['actor']);
        $this->assertStringContainsString(RefundRequest::REJECT_CODES['abuse'], $last['note']);
        $this->assertEquals($frozen, $user->fresh()->only($keys), '账户重新冻结');
        $this->assertSame('in_progress', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);
        $this->assertTrue(RefundRequest::isOfficialFor((int) $order->id), '撤回后又是官方退款，网关上退款不会触发封号');

        // 回到拒绝前所在的那一步：冷静期还没过完，截止时间不变，仍然不在群里
        $this->assertNull($reopened->locked_at);
        $this->assertSame($deadline, (int) $reopened->cancel_until);
        $this->assertFalse($reopened->visibleToGroup());

        // 用户收到的是「重新受理」，不是又一封「已收到申请」
        $mail = $this->sent()->last()->getOriginalMessage();
        $this->assertStringContainsString('已重新受理', $mail->getSubject());
        $this->assertStringContainsString('此前的「未通过」通知作废', $mail->getHtmlBody());
        $this->assertSame('pending', BillingDocument::where('refund_id', $refund->id)->first()->statusFor($user));

        // 已经回到待处理：再撤回一次是冲突
        $this->postJson($this->adminPath('/refund/reopen'), ['id' => $refund->id])->assertStatus(400)
            ->assertJsonPath('data.reason', 'state_conflict');

        // 冷静期内用户照旧可以自己撤销，账户回到撤回前的样子（含那 5 MB）
        $service->cancel($user->fresh(), $reopened);
        $this->assertEquals($beforeReopen, $user->fresh()->only(array_keys($beforeReopen)));
    }

    /**
     * 订单号已经给过支付商的单，撤回拒绝之后用户不能撤销：支付商可能在被拒绝之前就把钱退了，
     * 这时再让用户撤销把套餐拿回去就是纯损失。群里另发一张新卡片，旧的停在「已撤回」。
     */
    public function test_reopening_after_the_handoff_keeps_cancel_closed_and_issues_a_new_group_card(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN]);
        $admin = $this->staff();
        $operator = RefundOperator::fromAdmin($admin);
        $this->user(['is_staff' => 1, 'telegram_id' => 900002]);
        $service = new RefundService();
        $this->bot('POST', '/bind', ['tg_id' => 900001, 'chat_id' => -1001234567890])->assertStatus(200);

        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = $this->coolOff($service->request($user->fresh(), $order, qr: $this->qr()));
        $card = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->json('data.cards.0');
        $this->assertFalse($card['reissued']);
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $card['card_version'], 'chat_id' => -1001234567890, 'message_id' => 555])->assertStatus(200);

        // 商户拒绝：单子已经交给群，先撤回、卡片改成「先别退」；支付商确认没退过才算拒绝，群里那张卡片改成「已撤回」
        $refund = $service->reject($refund->fresh(), $operator, 'abuse');
        $this->assertSame(RefundRequest::STATUS_WITHDRAWING, $refund->status);
        $card = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->json('data.cards.0');
        $this->assertSame('withdrawing', $card['status']);
        $this->assertSame(555, $card['tg_message_id']);
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $card['card_version']])->assertStatus(200);
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'withdraw', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'rejected');
        $card = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->json('data.cards.0');
        $this->assertSame('rejected', $card['status']);
        $this->assertSame(555, $card['tg_message_id']);
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $card['card_version']])->assertStatus(200);
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(409)->assertJsonPath('card.status', 'rejected');

        // 撤回拒绝：仍然锁定，用户撤不了
        $handedAt = (int) $refund->fresh()->locked_at;
        RefundRequest::where('id', $refund->id)->update(['locked_at' => $handedAt - 3600, 'remind_count' => 3, 'reminded_at' => time()]);
        $reopened = $service->reopen($refund->fresh(), $operator);
        $this->assertSame(RefundRequest::STATUS_PENDING, $reopened->status);
        $this->assertGreaterThanOrEqual($handedAt, (int) $reopened->locked_at, '交接时间从现在重新算');
        $this->assertSame(0, (int) $reopened->remind_count);
        $this->assertFalse($reopened->canCancel());
        try {
            $service->cancel($user->fresh(), $reopened);
            $this->fail('订单号已经给过支付商，撤回拒绝之后也不能撤销');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('cancel_locked', $e->reason);
        }
        $this->assertNull($user->fresh()->plan_id, '套餐保持停用');

        // 群里：不去改那条旧消息，下发一张没有消息 ID 的新卡片，带 reissued 标记；记录里不出现拒绝理由和操作的管理员
        $this->assertNull($reopened->tg_message_id);
        $response = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards');
        $card = $response->json('data.cards.0');
        $this->assertSame('pending', $card['status']);
        $this->assertNull($card['tg_message_id']);
        $this->assertTrue($card['reissued']);
        $this->assertSame(['submitted', 'withdraw_requested', 'withdraw_confirmed', 'reopened'], array_column($card['timeline'], 'action'));
        // 只有群里的人自己点的那一步带名字；后台发起撤回、撤回拒绝的管理员不下发
        $this->assertSame(['小周'], array_values(array_filter(array_column($card['timeline'], 'actor'))));
        $raw = json_encode($response->json('data'), JSON_UNESCAPED_UNICODE);
        foreach ([RefundRequest::REJECT_CODES['abuse'], $admin->email, $user->email] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $card['card_version'], 'chat_id' => -1001234567890, 'message_id' => 777])->assertStatus(200);
        $this->assertSame(777, (int) $refund->fresh()->tg_message_id);

        // 支付商在新卡片上照常确认
        $done = $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周', 'gateway_refund_no' => 'R-9'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'refunded')->assertJsonPath('data.card.reissued', true);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $done->json('data.card.card_version')])->assertStatus(200);

        // 拒绝还没同步到群里就撤回了（卡片一直是待处理的样子）：接着用原来那张，不另发
        $second = $this->user();
        $refund2 = $this->coolOff($service->request($second->fresh(), $this->paidOrder($second), qr: $this->qr()));
        $card2 = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->json('data.cards.0');
        $this->bot('POST', '/ack', ['id' => $refund2->id, 'version' => $card2['card_version'], 'chat_id' => -1001234567890, 'message_id' => 888])->assertStatus(200);
        $withdrawn2 = $service->reject($refund2->fresh(), $operator, 'abuse');
        $this->assertSame(RefundRequest::STATUS_WITHDRAWING, $withdrawn2->status);
        $rejected2 = $service->confirmWithdraw($withdrawn2, RefundOperator::fromTelegram(900002, '小周'));
        $reopened2 = $service->reopen($rejected2, $operator);
        $this->assertSame(888, (int) $reopened2->tg_message_id);
        $this->assertFalse($reopened2->canCancel());
        $card2 = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.tg_message_id', 888)
            ->assertJsonPath('data.cards.0.status', 'pending')
            ->assertJsonPath('data.cards.0.reissued', false)
            ->json('data.cards.0');
        $this->bot('POST', '/ack', ['id' => $refund2->id, 'version' => $card2['card_version']])->assertStatus(200);

        // 冷静期里被拒、撤回时冷静期已经过完：下一轮同步才第一次交给群，卡片上没有之前那段记录
        $third = $this->user();
        $refund3 = $service->reject($service->request($third->fresh(), $this->paidOrder($third), qr: $this->qr()), $operator, 'abuse');
        $this->coolOff($refund3);
        $reopened3 = $service->reopen($refund3->fresh(), $operator);
        $this->assertNull($reopened3->locked_at);
        $this->assertFalse($reopened3->canCancel(), '冷静期已过，撤销通道是关着的');
        $cards = collect($this->bot('GET', '/sync')->json('data.cards'))->keyBy('id');
        $this->assertNotNull($refund3->fresh()->locked_at);
        $this->assertSame(['submitted'], array_column($cards[$refund3->id]['timeline'], 'action'));
        $this->assertFalse($cards[$refund3->id]['reissued']);
        $this->assertNull($cards[$refund3->id]['tg_message_id']);
    }

    public function test_reopen_is_refused_once_the_account_has_moved_on(): void
    {
        $operator = RefundOperator::fromAdmin($this->staff());
        $service = new RefundService();

        // 拒绝之后用户又续了一单并已生效：再冻结会冲掉后面那一单
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = $service->reject($service->request($user->fresh(), $order, qr: $this->qr()), $operator, 'abuse');
        $this->paidOrder($user->fresh(), ['type' => Order::TYPE_RENEWAL]);
        $state = $user->fresh()->only(['plan_id', 'expired_at', 'transfer_enable']);
        try {
            $service->reopen($refund, $operator);
            $this->fail('之后有新订单生效时不能撤回');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('invalid', $e->reason);
        }
        $this->assertSame(RefundRequest::STATUS_REJECTED, $refund->fresh()->status);
        $this->assertEquals($state, $user->fresh()->only(array_keys($state)));

        // 账户已被封禁的也不撤回
        $banned = $this->user();
        $refund2 = $service->reject($service->request($banned, $this->paidOrder($banned), qr: $this->qr()), $operator, 'abuse');
        User::where('id', $banned->id)->update(['banned' => 1]);
        try {
            $service->reopen($refund2, $operator);
            $this->fail('封禁账户不能撤回');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('invalid', $e->reason);
        }

        // 没被拒绝过的退款单谈不上撤回；用户自己撤销的也不能由管理员替他改回来
        $third = $this->user();
        $refund3 = $service->request($third, $this->paidOrder($third), qr: $this->qr());
        foreach ([$refund3, $service->cancel($third->fresh(), $refund3)] as $notRejected) {
            try {
                $service->reopen($notRejected, $operator);
                $this->fail('只有被拒绝的退款单可以撤回');
            } catch (\App\Services\Refund\RefundException $e) {
                $this->assertSame('state_conflict', $e->reason);
            }
        }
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

    /**
     * 群是发给支付商的：冷静期内（用户还能撤销）群里看不到这张单；到点后第一条消息就带订单号和交易号，
     * 但不带套餐、用户、用量、原因这些业务信息；从交到群里那一刻起用户不能撤销。
     */
    public function test_bot_hands_the_order_to_the_group_after_the_cooling_off_with_payment_details_only(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN]);
        $admin = $this->staff();
        $staff = $this->user(['is_staff' => 1, 'telegram_id' => 900002]);
        $user = $this->user();
        $order = $this->paidOrder($user, ['handling_amount' => 60]);
        $refund = (new RefundService())->request($user->fresh(), $order, 'not_working', '晚上连不上', qr: $this->qr());

        // 没绑定通知群：不下发卡片
        $this->bot('GET', '/sync')->assertStatus(200)->assertJsonPath('data.cards', [])->assertJsonPath('data.settings.chat_id', null);

        // 只有管理员能绑定
        $this->bot('POST', '/bind', ['tg_id' => 900002, 'chat_id' => -1001234567890])->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->bot('POST', '/bind', ['tg_id' => 900001, 'chat_id' => -1001234567890, 'thread_id' => 7])->assertStatus(200)
            ->assertJsonPath('data.settings.chat_id', -1001234567890)
            ->assertJsonPath('data.settings.thread_id', 7)
            ->assertJsonPath('data.backlog', 0);

        // 冷静期内：不下发，群里的人查不到、也点不了
        $this->bot('GET', '/sync')->assertStatus(200)->assertJsonPath('data.cards', []);
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'q' => $order->trade_no])->assertStatus(200)->assertJsonPath('data.cards', []);
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'id' => $refund->id])->assertStatus(200)->assertJsonPath('data.cards', []);
        $this->bot('GET', '/pending', ['tg_id' => 900002])->assertStatus(200)->assertJsonPath('data.total', 0);
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(404)->assertJsonPath('error.reason', 'not_found');
        $this->bot('GET', '/qr', ['id' => $refund->id])->assertStatus(404);
        $this->assertNull($refund->fresh()->locked_at);
        $this->assertTrue($refund->fresh()->canCancel());

        // 冷静期到点：这一轮同步把它交给群，并在同一刻关掉用户的撤销
        $this->coolOff($refund);
        $response = $this->bot('GET', '/sync')->assertStatus(200)->assertJsonCount(1, 'data.cards');
        $card = $response->json('data.cards.0');
        $this->assertSame($refund->refund_no, $card['refund_no']);
        $this->assertSame($order->trade_no, $card['trade_no']);
        $this->assertSame($order->callback_no, $card['callback_no']);
        $this->assertSame('支付宝', $card['payment_name']);
        $this->assertSame('pending', $card['status']);
        $this->assertSame(2060, $card['amount_cash']);
        $this->assertSame(2060, $card['amount_paid']);
        $this->assertNull($card['api_trade_no']);
        $this->assertTrue($card['has_qr']);
        $this->assertSame(1, $card['card_version']);
        $this->assertNull($card['tg_message_id']);
        $this->assertNotNull($refund->fresh()->locked_at);
        $this->assertSame(['requested', 'submitted'], array_column($refund->fresh()->timeline, 'action'));

        // 业务信息一个字都不下发：套餐、周期、用户、用量、原因
        foreach (['plan_name', 'period', 'period_label', 'order_type_label', 'user', 'reason', 'reason_text', 'traffic_used',
            'traffic_limit', 'window_hours', 'amount_balance', 'amount_total', 'reject_reason', 'commission', 'payment_check', 'warnings'] as $key) {
            $this->assertArrayNotHasKey($key, $card, $key);
        }
        $raw = json_encode($response->json('data'), JSON_UNESCAPED_UNICODE);
        foreach ([$this->plan->name, $user->email, '晚上连不上', 'not_working'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }

        // 收款码：机器人按 ID 取原图（JPEG），随卡片发进群
        $image = $this->bot('GET', '/qr', ['id' => $refund->id])->assertStatus(200)->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(RefundQr::find($refund->id)->binary(), $image->getContent());
        $this->bot('GET', '/qr', ['id' => 'x'])->assertStatus(404);
        $this->bot('GET', '/qr', ['id' => $refund->id], 'wrong-token-0123456789abcdefghijklmnop')->assertStatus(401);

        // 交到群里之后用户撤不了
        try {
            (new RefundService())->cancel($user->fresh(), $refund->fresh());
            $this->fail('交给支付商之后不能撤销');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('cancel_locked', $e->reason);
        }

        // 发出后回报：下一轮不再下发
        $this->bot('POST', '/ack', ['id' => $card['id'], 'version' => 1, 'chat_id' => -1001234567890, 'message_id' => 555])->assertStatus(200);
        $this->bot('GET', '/sync')->assertJsonPath('data.cards', []);

        // 不在名单里的人点按钮
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'claim', 'tg_id' => 123456, 'tg_name' => '路人'])
            ->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->assertSame('pending', $refund->fresh()->status);

        // 认领 → 卡片版本前进，下一轮同步要求改卡片
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'claim', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(200)
            ->assertJsonPath('data.card.status', 'processing')
            ->assertJsonPath('data.card.handler_name', '小周')
            ->assertJsonPath('data.card.card_version', 2)
            ->assertJsonMissingPath('data.card.user');
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.tg_message_id', 555);
        $this->bot('POST', '/ack', ['id' => $card['id'], 'version' => 2])->assertStatus(200);

        // 别人再认领：冲突，带回现在的卡片
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'claim', 'tg_id' => 900001, 'tg_name' => '老板'])
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'state_conflict')
            ->assertJsonPath('card.status', 'processing')
            ->assertJsonMissingPath('card.user');

        // 群里没有「拒绝」这个动作：出于业务原因的拒绝是商户自己的决定，只在后台做（群里只能退回打不出去的单）
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'reject', 'tg_id' => 900001, 'reject_code' => 'abuse'])
            ->assertStatus(422)->assertJsonPath('error.reason', 'invalid');
        $this->assertSame('processing', $refund->fresh()->status);

        // 完成
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周', 'gateway_refund_no' => 'R-1'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'refunded')->assertJsonPath('data.card.gateway_refund_no', 'R-1');
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->bot('POST', '/action', ['id' => $card['id'], 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(409)->assertJsonPath('card.status', 'refunded');

        // 查单（订单号 / 交易号 / 退款单号都行）、待办
        foreach ([$order->trade_no, $order->callback_no, $refund->refund_no] as $term) {
            $this->bot('GET', '/lookup', ['tg_id' => 900002, 'q' => $term])->assertStatus(200)->assertJsonPath('data.cards.0.refund_no', $refund->refund_no);
        }
        $this->bot('GET', '/lookup', ['tg_id' => 123456, 'q' => $order->trade_no])->assertStatus(403);
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'id' => $card['id']])->assertStatus(200)
            ->assertJsonPath('data.cards.0.refund_no', $refund->refund_no)->assertJsonMissingPath('data.cards.0.user');
        $this->bot('GET', '/lookup', ['tg_id' => 900002, 'id' => 999999])->assertStatus(200)->assertJsonPath('data.cards', []);
        $this->bot('GET', '/lookup', ['tg_id' => 123456, 'id' => $card['id']])->assertStatus(403);
        $this->bot('GET', '/pending', ['tg_id' => 900002])->assertStatus(200)->assertJsonPath('data.total', 0);

        // 统计是业务数字：只有面板管理员能看
        $this->bot('GET', '/stats', ['tg_id' => 900002])->assertStatus(403);
        $this->bot('GET', '/stats', ['tg_id' => 900001])->assertStatus(200)
            ->assertJsonPath('data.refunded_30d_count', 1)->assertJsonPath('data.refunded_30d_amount', 2060);
        $this->bot('GET', '/operator', ['tg_id' => 900002])->assertJsonPath('data.authorized', true)->assertJsonPath('data.is_admin', false);
        $this->bot('GET', '/operator', ['tg_id' => 123456])->assertJsonPath('data.authorized', false);
        $this->assertNotNull($admin);
        $this->assertNotNull($staff);
    }

    public function test_group_members_can_only_handle_refunds_and_rules_stay_with_admins(): void
    {
        // 冷静期 0：提交即交给群
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_operator_tg_ids' => '777001, 777002', 'refund_cancel_minutes' => 0]);
        $this->staff();
        $user = $this->user();
        $refund = (new RefundService())->request($user, $this->paidOrder($user), qr: $this->qr());

        // 名单里的支付商客服：能处理退款，看不到也改不了退款规则
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'claim', 'tg_id' => 777001, 'tg_name' => '支付商客服'])->assertStatus(200);
        $this->bot('GET', '/settings', ['tg_id' => 777001])->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->bot('POST', '/settings', ['tg_id' => 777001, 'changes' => ['refund_traffic_limit_mb' => 1]])->assertStatus(403);
        $this->assertSame(1024, RefundSettings::fromSettings()->trafficLimitMb);

        // 认领人以外的非管理员不能释放
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'release', 'tg_id' => 777002, 'tg_name' => '另一个'])
            ->assertStatus(403)->assertJsonPath('error.reason', 'forbidden');
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'release', 'tg_id' => 777001, 'tg_name' => '支付商客服'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'pending');

        // 待处理的单不用先认领，退完直接点「已退款」
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'complete', 'tg_id' => 777002, 'tg_name' => '另一个'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'refunded')->assertJsonPath('data.card.handler_name', '另一个');

        // 管理员私聊机器人改规则
        $this->bot('GET', '/settings', ['tg_id' => 900001])->assertStatus(200)
            ->assertJsonPath('data.can_edit', true)->assertJsonPath('data.settings.refund_traffic_limit_mb', 1024);
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => [
            'refund_traffic_limit_mb' => 500, 'refund_window_hours' => 24, 'refund_enable' => false, 'refund_cancel_minutes' => 30,
        ]])
            ->assertStatus(200)
            ->assertJsonPath('data.settings.refund_traffic_limit_mb', 500)
            ->assertJsonPath('data.settings.refund_window_hours', 24)
            ->assertJsonPath('data.settings.refund_cancel_minutes', 30)
            ->assertJsonPath('data.settings.refund_enable', false);
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => ['refund_window_hours' => 0]])->assertStatus(422);
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => ['refund_cancel_minutes' => 5000]])->assertStatus(422);
        // 密钥、处理人员名单不从机器人改
        $this->bot('POST', '/settings', ['tg_id' => 900001, 'changes' => ['refund_operator_tg_ids' => '1']])->assertStatus(200);
        $this->assertSame([777001, 777002], RefundSettings::fromSettings()->operatorTgIds);
    }

    public function test_group_cards_follow_changes_made_in_the_panel_and_overdue_ones_are_reminded(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555', 'refund_remind_hours' => 6]);
        $operator = RefundOperator::fromAdmin($this->staff());
        $service = new RefundService();
        $user = $this->user();
        $refund = $this->coolOff($service->request($user, $this->paidOrder($user), qr: $this->qr()));
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards');
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => 1, 'chat_id' => -100555, 'message_id' => 42]);
        $this->bot('GET', '/sync')->assertJsonPath('data.cards', [])->assertJsonPath('data.reminders', []);

        // 交到群里满 6 小时没人处理：催办一次，回报后要再等 6 小时
        RefundRequest::where('id', $refund->id)->update(['locked_at' => time() - 7 * 3600]);
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.reminders')->assertJsonPath('data.reminders.0.tg_message_id', 42);
        $this->bot('POST', '/reminded', ['ids' => [$refund->id]])->assertStatus(200);
        $this->bot('GET', '/sync')->assertJsonPath('data.reminders', []);
        $this->assertSame(1, (int) $refund->fresh()->remind_count);

        // 商户在后台驳回：单子已在群里，卡片先改成「先别退」等支付商确认；驳回理由是业务信息，不下发
        $service->reject($refund->fresh(), $operator, 'custom', '已用流量接近上限');
        $response = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.status', 'withdrawing');
        $this->assertStringNotContainsString('已用流量接近上限', json_encode($response->json('data'), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString($operator->name, json_encode($response->json('data'), JSON_UNESCAPED_UNICODE));
        // 申请那一条（操作人是用户邮箱）是交给群之前的事，整条不下发；发起撤回那一条不带操作的管理员
        $this->assertSame(['submitted', 'withdraw_requested'], array_column($response->json('data.cards.0.timeline'), 'action'));
        $this->assertSame([], array_filter(array_column($response->json('data.cards.0.timeline'), 'actor')));
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $response->json('data.cards.0.card_version')]);

        // 撤回期间用户的套餐一直停着：催办从发起撤回时重新算，满 6 小时没人点就提醒
        $this->assertCount(0, RefundQueue::dueReminders(RefundSettings::fromSettings()));
        $this->assertSame(0, (int) $refund->fresh()->remind_count);
        RefundRequest::where('id', $refund->id)->update(['reminded_at' => time() - 7 * 3600]);
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.reminders')->assertJsonPath('data.reminders.0.status', 'withdrawing');

        // 支付商确认没退过：这时才算驳回，卡片改成「不用退了」
        $this->user(['is_staff' => 1, 'telegram_id' => 900003]);
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'withdraw', 'tg_id' => 900003, 'tg_name' => '小周'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'rejected');
        $response = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->assertJsonPath('data.cards.0.status', 'rejected');
        $this->assertStringNotContainsString('已用流量接近上限', json_encode($response->json('data'), JSON_UNESCAPED_UNICODE));
        $this->assertCount(0, RefundQueue::dueReminders(RefundSettings::fromSettings()));
    }

    public function test_rejecting_a_refund_already_in_the_group_waits_for_the_provider_to_confirm_nothing_was_paid(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555']);
        $admin = $this->staff();
        $operator = RefundOperator::fromAdmin($admin);
        $this->user(['is_staff' => 1, 'telegram_id' => 900002]);
        $service = new RefundService();

        // 交给群、支付商认领了：后台点拒绝只是发起撤回
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = $this->coolOff($service->request($user->fresh(), $order, qr: $this->qr()));
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards');
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'claim', 'tg_id' => 900002, 'tg_name' => '小周'])->assertStatus(200);
        $mails = $this->sent()->count();
        $withdrawn = $service->reject($refund->fresh(), $operator, 'abuse');
        $this->assertSame(RefundRequest::STATUS_WITHDRAWING, $withdrawn->status);
        $this->assertSame('小周', $withdrawn->handler_name, '处理人不换成后台账号（卡片会下发给机器人）');
        $this->assertNull($user->fresh()->plan_id, '支付商确认之前套餐不恢复');
        $this->assertCount($mails, $this->sent(), '还没拒绝，不发拒绝邮件');
        $this->assertTrue(RefundRequest::hasOpenFor((int) $user->id));
        $this->assertTrue(RefundRequest::isOfficialFor((int) $order->id), '支付商可能在撤回前就退了：网关上的退款不算绕过');
        // 用户那边看到的仍是撤回前那一步，也撤销不了
        Sanctum::actingAs($user);
        $mine = $this->getJson('/api/v1/user/refund/fetch')->assertStatus(200)->json('data.0');
        $this->assertSame('processing', $mine['status']);
        $this->assertFalse($mine['can_cancel']);
        $this->assertNull($mine['reject_reason']);
        // 后台看到发起人和撤回前的状态
        Sanctum::actingAs($admin, ['admin']);
        $card = $this->postJson($this->adminPath('/refund/fetch'), ['status' => 'open'])->assertStatus(200)->json('data.0');
        $this->assertSame('withdrawing', $card['status']);
        $this->assertSame('撤回待确认', $card['status_label']);
        $this->assertSame(['from' => 'processing', 'by' => $admin->email], array_intersect_key($card['withdraw'], ['from' => 1, 'by' => 1]));

        // 撤回期间不能再拒绝、认领、释放
        try {
            $service->reject($withdrawn->fresh(), $operator, 'abuse');
            $this->fail('已经在等支付商确认');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('state_conflict', $e->reason);
        }
        foreach (['claim', 'release'] as $action) {
            $this->bot('POST', '/action', ['id' => $refund->id, 'action' => $action, 'tg_id' => 900002, 'tg_name' => '小周'])
                ->assertStatus(409)->assertJsonPath('card.status', 'withdrawing');
        }
        // 只有群里的处理人员能确认撤回
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'withdraw', 'tg_id' => 123456, 'tg_name' => '路人'])->assertStatus(403);

        // 支付商确认没退过：这时才算拒绝，套餐恢复，发拒绝邮件
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'withdraw', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'rejected');
        $rejected = $refund->fresh();
        $this->assertSame(RefundRequest::STATUS_REJECTED, $rejected->status);
        $this->assertSame(RefundRequest::REJECT_CODES['abuse'], $rejected->reject_reason);
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id, '套餐恢复');
        $this->assertCount($mails + 1, $this->sent());
        $this->assertStringContainsString(RefundRequest::REJECT_CODES['abuse'], $this->sent()->last()->getOriginalMessage()->getHtmlBody());
        $card = $this->postJson($this->adminPath('/refund/fetch'), ['keyword' => (string) $refund->refund_no])->assertStatus(200)->json('data.0');
        $this->assertSame('rejected', $card['withdraw']['outcome']);
        $this->assertSame('小周', $card['withdraw']['confirmed_by']);
        // 再点一次（比如两个人同时点）：已经了结
        $this->bot('POST', '/action', ['id' => $refund->id, 'action' => 'withdraw', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(409)->assertJsonPath('card.status', 'rejected');

        // 另一笔：支付商其实已经退了，在「先别退」的卡片上点「已退款」——按退款了结，拒绝理由作废
        $second = $this->user();
        $order2 = $this->paidOrder($second);
        $refund2 = $this->coolOff($service->request($second->fresh(), $order2, qr: $this->qr()));
        $this->bot('GET', '/sync');
        $this->assertSame(RefundRequest::STATUS_WITHDRAWING, $service->reject($refund2->fresh(), $operator, 'custom', '多设备同时在线')->status);
        $this->bot('POST', '/action', ['id' => $refund2->id, 'action' => 'complete', 'tg_id' => 900002, 'tg_name' => '小周'])
            ->assertStatus(200)->assertJsonPath('data.card.status', 'refunded');
        $refunded = $refund2->fresh();
        $this->assertNull($refunded->reject_reason);
        $this->assertSame('refunded', $refunded->meta['withdraw']['outcome']);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order2->fresh()->status);
        $this->assertNull($second->fresh()->plan_id);
        $this->assertStringNotContainsString('多设备同时在线', $this->sent()->last()->getOriginalMessage()->getHtmlBody());

        // 还在冷静期、没交给群的照旧直接拒绝
        $third = $this->user();
        $refund3 = $service->reject($service->request($third->fresh(), $this->paidOrder($third), qr: $this->qr()), $operator, 'abuse');
        $this->assertSame(RefundRequest::STATUS_REJECTED, $refund3->status);
        $this->assertSame($this->plan->id, (int) $third->fresh()->plan_id);
    }

    public function test_group_gets_one_digest_a_day_listing_what_is_still_open(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555']);
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        // 刚上线还没有记录：只记下今天，不立刻发（从明天 0 点开始）
        $this->bot('GET', '/sync')->assertJsonPath('data.digest', null);
        $this->assertSame($today, admin_setting(RefundQueue::DIGEST_SETTING));

        // 昨天发过、今天还没发，但没有要处理的单：不发，直接记成今天
        admin_setting([RefundQueue::DIGEST_SETTING => $yesterday]);
        $this->bot('GET', '/sync')->assertJsonPath('data.digest', null);
        $this->assertSame($today, admin_setting(RefundQueue::DIGEST_SETTING));

        // 两笔交到群里的、一笔还在冷静期（群里看不到，不列）
        $service = new RefundService();
        foreach ([1, 2] as $_) {
            $user = $this->user();
            $this->coolOff($service->request($user, $this->paidOrder($user), qr: $this->qr()));
        }
        $fresh = $this->user();
        $service->request($fresh, $this->paidOrder($fresh), qr: $this->qr());
        admin_setting(['refund_cancel_minutes' => 10, RefundQueue::DIGEST_SETTING => $yesterday]);

        $digest = $this->bot('GET', '/sync')->assertStatus(200)->json('data.digest');
        $this->assertSame($today, $digest['date']);
        $this->assertSame(2, $digest['total']);
        $this->assertCount(2, $digest['cards']);
        $this->assertArrayNotHasKey('plan_name', $digest['cards'][0], '和卡片一样只给付款信息');

        // 机器人发出后回报：今天不再下发；晚到的旧日期回报不会把日期改回去
        $this->bot('POST', '/digested', ['date' => $today])->assertStatus(200);
        $this->bot('GET', '/sync')->assertJsonPath('data.digest', null);
        $this->bot('POST', '/digested', ['date' => $yesterday])->assertStatus(200);
        $this->assertSame($today, admin_setting(RefundQueue::DIGEST_SETTING));
        $this->bot('POST', '/digested', ['date' => 'tomorrow'])->assertStatus(422);
    }

    public function test_pending_list_pages_through_everything_still_open(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555']);
        $this->staff();
        $service = new RefundService();
        $ids = [];
        foreach ([1800, 1560, 1830, 2746, 2080, 4160, 3120] as $amount) {
            $user = $this->user();
            $ids[] = $this->coolOff($service->request($user, $this->paidOrder($user, ['total_amount' => $amount]), qr: $this->qr()))->id;
        }
        // 还在冷静期的不算（群里看不到），合计里也没有它
        $fresh = $this->user();
        $service->request($fresh, $this->paidOrder($fresh, ['total_amount' => 9900]), qr: $this->qr());
        admin_setting(['refund_cancel_minutes' => 10]);
        // 冷静期到点的这一轮同步把它们交给群
        $this->bot('GET', '/sync')->assertStatus(200)->assertJsonCount(7, 'data.cards');

        // 老机器人不带分页参数：和以前一样，一次最多 10 张
        $all = $this->bot('GET', '/pending', ['tg_id' => 900001])->assertStatus(200)
            ->assertJsonPath('data.total', 7)
            ->assertJsonPath('data.amount', 17296)
            ->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.per_page', 10)
            ->json('data.cards');
        $this->assertSame($ids, array_column($all, 'id'), '最早的在前');

        // 一页 3 张：第 2 页是第 4–6 张，第 3 页只剩最后一张；合计始终是全部的
        $this->bot('GET', '/pending', ['tg_id' => 900001, 'page' => 2, 'per_page' => 3])
            ->assertJsonPath('data.page', 2)->assertJsonPath('data.amount', 17296)
            ->assertJsonPath('data.cards.*.id', array_slice($ids, 3, 3));
        $this->bot('GET', '/pending', ['tg_id' => 900001, 'page' => 3, 'per_page' => 3])
            ->assertJsonPath('data.cards.*.id', [$ids[6]]);

        // 翻页期间处理完了几张，页数变少：要的那页不存在就给最后一页；乱填的页码、页大小收回到范围里
        $service->complete(RefundRequest::find($ids[6]), RefundOperator::fromAdmin(User::where('telegram_id', 900001)->firstOrFail()));
        $this->bot('GET', '/pending', ['tg_id' => 900001, 'page' => 3, 'per_page' => 3])
            ->assertJsonPath('data.total', 6)->assertJsonPath('data.amount', 17296 - 3120)
            ->assertJsonPath('data.page', 2)->assertJsonPath('data.cards.*.id', array_slice($ids, 3, 3));
        $this->bot('GET', '/pending', ['tg_id' => 900001, 'page' => 'abc', 'per_page' => 999])
            ->assertJsonPath('data.page', 1)->assertJsonPath('data.per_page', 10)->assertJsonCount(6, 'data.cards');
        $this->bot('GET', '/pending', ['tg_id' => 900001, 'page' => -4, 'per_page' => 0])
            ->assertJsonPath('data.page', 1)->assertJsonPath('data.per_page', 1)->assertJsonPath('data.cards.*.id', [$ids[0]]);

        // 每日汇总也带合计
        admin_setting([RefundQueue::DIGEST_SETTING => date('Y-m-d', strtotime('-1 day'))]);
        $this->bot('GET', '/sync')->assertJsonPath('data.digest.total', 6)->assertJsonPath('data.digest.amount', 17296 - 3120);

        // 一张都没有：第 1 页、合计 0
        $operator = RefundOperator::fromAdmin(User::where('telegram_id', 900001)->firstOrFail());
        foreach (array_slice($ids, 0, 6) as $id) {
            $service->complete(RefundRequest::find($id), $operator);
        }
        $this->bot('GET', '/pending', ['tg_id' => 900001, 'page' => 5, 'per_page' => 5])
            ->assertJsonPath('data.total', 0)->assertJsonPath('data.amount', 0)->assertJsonPath('data.page', 1)->assertJsonPath('data.cards', []);
    }

    public function test_only_orders_paid_through_epay_or_balance_can_be_refunded(): void
    {
        $usdt = Payment::create([
            'uuid' => Str::random(8), 'payment' => 'BEpusdt', 'name' => 'USDT', 'enable' => true,
            'config' => ['url' => 'https://usdt.test', 'key' => 'k'],
        ]);
        $user = $this->user();
        $order = $this->paidOrder($user, ['payment_id' => $usdt->id]);
        $this->assertSame('payment_unsupported', RefundEligibility::check($user->fresh(), $order)['reason']);

        // 纯余额支付（网关实付 0）：退回余额，不经过支付商，照常可以退
        $balanceUser = $this->user();
        $balanceOrder = $this->paidOrder($balanceUser, ['total_amount' => 0, 'balance_amount' => 2000, 'payment_id' => null]);
        $this->assertTrue(RefundEligibility::check($balanceUser->fresh(), $balanceOrder)['eligible']);

        // 易支付付的照常可以退
        $epayUser = $this->user();
        $this->assertTrue(RefundEligibility::check($epayUser->fresh(), $this->paidOrder($epayUser))['eligible']);

        // 收银台：每个支付方式带上能不能自助退款
        Sanctum::actingAs($epayUser);
        $methods = collect($this->getJson('/api/v1/user/order/getPaymentMethod')->assertStatus(200)->json('data'))
            ->pluck('refundable', 'payment')->all();
        $this->assertSame(['EPay' => true, 'BEpusdt' => false], $methods);
    }

    public function test_requests_withdrawn_or_settled_before_the_handoff_never_reach_the_group(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555']);
        $operator = RefundOperator::fromAdmin($this->staff());
        $service = new RefundService();

        // 冷静期内用户自己撤销：支付商从头到尾没见过这张单
        $changedMind = $this->user();
        $withdrawn = $service->request($changedMind, $this->paidOrder($changedMind), qr: $this->qr());
        $service->cancel($changedMind, $withdrawn);
        // 冷静期内商户在后台驳回：同样不进群
        $denied = $this->user();
        $rejected = $service->request($denied, $this->paidOrder($denied), qr: $this->qr());
        $service->reject($rejected, $operator, 'abuse');
        // 纯余额支付：没有支付商的事，冷静期过了也不进群，留在后台处理
        $balanceUser = $this->user();
        // （也不用上传收款码：没有要支付商退的钱）
        $balanceOnly = $this->coolOff($service->request($balanceUser, $this->paidOrder($balanceUser, ['total_amount' => 0, 'balance_amount' => 2000])));
        $this->assertSame(0, (int) $balanceOnly->amount_cash);
        $this->assertNull(RefundQr::find($balanceOnly->id));

        $this->bot('GET', '/sync')->assertStatus(200)->assertJsonPath('data.cards', []);
        $this->bot('GET', '/pending', ['tg_id' => 900001])->assertJsonPath('data.total', 0);
        $this->bot('GET', '/lookup', ['tg_id' => 900001, 'id' => $balanceOnly->id])->assertJsonPath('data.cards', []);
        $this->assertNull($balanceOnly->fresh()->locked_at);

        // 余额那张：冷静期过了用户撤不了，管理员在后台直接确认，钱回到余额
        $this->assertFalse($balanceOnly->fresh()->canCancel());
        $done = $service->complete($balanceOnly->fresh(), $operator);
        $this->assertSame(RefundRequest::STATUS_REFUNDED, $done->status);
        $this->assertSame(2000, (int) $balanceUser->fresh()->balance);
        $this->bot('GET', '/sync')->assertJsonPath('data.cards', []);

        // 冷静期内被管理员在后台认领的单：撤销已关闭，于是照常进群，卡片上写着谁在处理
        $claimedUser = $this->user();
        $claimed = $service->claim($service->request($claimedUser, $this->paidOrder($claimedUser), qr: $this->qr()), $operator);
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.id', $claimed->id)->assertJsonPath('data.cards.0.status', 'processing');
    }

    // ───────────────────────── 收款码与接口单号 ─────────────────────────

    public function test_qr_image_is_normalised_to_a_white_jpeg_within_bounds(): void
    {
        // 透明 PNG 铺白底（Telegram 会把透明处显示成黑色，黑底上的二维码扫不出来）
        $image = RefundQrImage::fromInput($this->qrDataUrl());
        $decoded = imagecreatefromstring($image->bytes);
        $this->assertSame([255, 255, 255], array_values(array_slice(imagecolorsforindex($decoded, imagecolorat($decoded, 250, 250)), 0, 3)));
        $dark = imagecolorsforindex($decoded, imagecolorat($decoded, 50, 50));
        $this->assertLessThan(40, $dark['red']);

        // 长边压到 1600 以内，比例不变；裸 base64 也认
        $big = RefundQrImage::fromInput(substr($this->qrDataUrl(2000, 1000), strlen('data:image/png;base64,')));
        $this->assertSame([1600, 800], [$big->width, $big->height]);
        $this->assertSame([1600, 800], array_slice(getimagesizefromstring($big->bytes), 0, 2));

        $this->assertNull(RefundQrImage::fromInput(null));
        $this->assertNull(RefundQrImage::fromInput('  '));
        foreach ([
            'data:text/plain;base64,' . base64_encode('hello'),
            'data:image/png;base64,***',
            'data:image/gif;base64,' . base64_encode(base64_decode('R0lGODlhAQABAAAAACw=')),
            $this->qrDataUrl(100, 400),   // 短边太小，扫不出来
        ] as $bad) {
            try {
                RefundQrImage::fromInput($bad);
                $this->fail('应当拒收：' . substr($bad, 0, 40));
            } catch (\App\Services\Refund\RefundException $e) {
                $this->assertSame('qr_invalid', $e->reason);
            }
        }
    }

    public function test_qr_image_must_contain_a_qr_code_when_applying(): void
    {
        // 正常的收款码截图：二维码在中间、在竖长截图的下半截、底色透明，都认得出
        foreach ([
            'square' => $this->qrScreenshotDataUrl(),
            'tall, code low' => $this->qrScreenshotDataUrl(720, 1600),
            'transparent' => $this->qrScreenshotDataUrl(400, 400, transparent: true),
            'wechat' => $this->qrScreenshotDataUrl(600, 900, content: 'wxp://f2f0000000000000000000000000test'),
            // 电脑上截的大图：2026-12-10 就是这种图在识别时内存超限，把 Octane 进程弄成只回 503
            'desktop' => $this->qrScreenshotDataUrl(1920, 1080),
            'large square' => $this->qrScreenshotDataUrl(2000, 2000),
        ] as $label => $dataUrl) {
            $this->assertNotNull(RefundQrImage::fromInput($dataUrl, requireCode: true), $label);
        }

        // 付款记录 / 账单截图：没有二维码就拒收；不要求时（纯余额单、后台）照旧只检查是不是图片
        try {
            RefundQrImage::fromInput($this->billScreenshotDataUrl(), requireCode: true);
            $this->fail('没有二维码的截图应当拒收');
        } catch (\App\Services\Refund\RefundException $e) {
            $this->assertSame('qr_no_code', $e->reason);
        }
        $this->assertNotNull(RefundQrImage::fromInput($this->billScreenshotDataUrl()));

        // 申请接口：图里没有二维码就拒收（reason = qr_no_code），账户不动
        $user = $this->user();
        $order = $this->paidOrder($user);
        Sanctum::actingAs($user);
        $this->assertTrue(RefundSettings::fromSettings()->qrScan);
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->billScreenshotDataUrl()])
            ->assertStatus(400)->assertJsonPath('data.reason', 'qr_no_code');
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id);
        $this->assertSame(0, RefundRequest::count());

        // 应急开关：refund_qr_scan = 0 时申请接口不再识别
        admin_setting(['refund_qr_scan' => 0]);
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->billScreenshotDataUrl()])
            ->assertStatus(200)->assertJsonPath('data.status', 'pending');
    }

    public function test_api_trade_no_is_fetched_from_the_gateway_and_refreshes_the_card(): void
    {
        admin_setting(['refund_bot_token' => self::BOT_TOKEN, 'refund_tg_chat_id' => '-100555', 'refund_cancel_minutes' => 0]);
        $this->staff();
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = (new RefundService())->request($user->fresh(), $order, qr: $this->qr());
        $card = $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')->json('data.cards.0');
        $this->assertNull($card['api_trade_no']);
        $this->bot('POST', '/ack', ['id' => $refund->id, 'version' => $card['card_version'], 'chat_id' => -100555, 'message_id' => 9])->assertStatus(200);

        // 网关的回答按用例切换（Http::fake 叠加时先注册的优先，所以用一个闭包）
        $gateway = fn () => Http::response('', 502);
        Http::fake(['gateway.test/*' => function () use (&$gateway) {
            return $gateway();
        }]);

        // 网关临时出错：不写、不抛（队列稍后重试）
        (new FetchRefundApiTradeNoJob($refund->id))->handle();
        $this->assertNull($refund->fresh()->api_trade_no);

        // 查到了：写进退款单，卡片版本前进，机器人下一轮把接口单号补到群里那条消息上
        $gateway = fn () => Http::response([
            'code' => 1, 'trade_no' => $order->callback_no, 'out_trade_no' => 'S1', 'api_trade_no' => 'P2130020261208123456',
            'type' => 'alipay', 'money' => '20.00', 'status' => 1,
        ]);
        (new FetchRefundApiTradeNoJob($refund->id))->handle();
        $fresh = $refund->fresh();
        $this->assertSame('P2130020261208123456', $fresh->api_trade_no);
        $this->assertSame((int) $card['card_version'] + 1, (int) $fresh->card_version);
        $this->bot('GET', '/sync')->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.api_trade_no', 'P2130020261208123456')
            ->assertJsonPath('data.cards.0.tg_message_id', 9);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'act=order') && $request['trade_no'] === $order->callback_no);

        // 查到之后不再查；群里可以按接口单号查单
        $gateway = fn () => throw new \RuntimeException('不该再查');
        (new FetchRefundApiTradeNoJob($refund->id))->handle();
        $this->bot('GET', '/lookup', ['tg_id' => 900001, 'q' => 'P2130020261208123456'])->assertJsonPath('data.cards.0.id', $refund->id);

        // 网关不回这个字段（老版本易支付）：放弃，不影响退款
        $other = $this->user();
        $second = (new RefundService())->request($other->fresh(), $this->paidOrder($other), qr: $this->qr());
        $gateway = fn () => Http::response(['code' => 1, 'money' => '20.00', 'status' => 1]);
        (new FetchRefundApiTradeNoJob($second->id))->handle();
        $this->assertNull($second->fresh()->api_trade_no);
    }

    // ───────────────────────── 后台 ─────────────────────────

    // ───────────────────────── 流量上限：按所购流量的比例，有封顶 ─────────────────────────

    public function test_traffic_limit_is_a_share_of_what_the_order_bought_and_is_capped(): void
    {
        admin_setting(['refund_traffic_limit_mb' => 51200, 'refund_traffic_percent' => 10]);
        $limitFor = function (int $gb, array $snapshot = []) {
            $plan = Plan::create([
                'name' => "{$gb}G", 'group_id' => $this->plan->group_id, 'show' => true, 'sell' => true, 'renew' => true,
                'transfer_enable' => $gb, 'reset_traffic_method' => 1, 'prices' => ['monthly' => 5],
            ]);
            $user = $this->user();
            $order = $this->paidOrder($user, ['plan_id' => $plan->id, 'total_amount' => 500] + ($snapshot ? ['plan_snapshot' => $snapshot] : []));
            return RefundEligibility::check($user->fresh(), $order->fresh());
        };

        // 50G 套餐只能用 5G，100G 用 10G，420G 用 42G；550G 以上一律 50G
        $this->assertSame(5 * self::GB, $limitFor(50)['traffic_limit']);
        $this->assertSame(10 * self::GB, $limitFor(100)['traffic_limit']);
        $this->assertSame((int) (420 * self::GB / 10), $limitFor(420)['traffic_limit']);
        $this->assertSame(50 * self::GB, $limitFor(550)['traffic_limit']);
        $this->assertSame(50 * self::GB, $limitFor(2000)['traffic_limit']);

        // 用量：正好到上限还能退，多一个字节就不行
        $plan = Plan::create([
            'name' => '体验版', 'group_id' => $this->plan->group_id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 50, 'reset_traffic_method' => 1, 'prices' => ['monthly' => 5],
        ]);
        $user = $this->user();
        $order = $this->paidOrder($user, ['plan_id' => $plan->id, 'total_amount' => 500]);
        $user->update(['d' => (int) $user->fresh()->d + 5 * self::GB]);
        $this->assertTrue(RefundEligibility::check($user->fresh(), $order->fresh())['eligible']);
        $user->update(['d' => (int) $user->fresh()->d + 1]);
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertSame('traffic_exceeded', $check['reason']);
        $this->assertSame(5 * self::GB, $check['traffic_limit']);

        // 比例和封顶都是后台设置，改了立刻生效；比例为 0 时一律用封顶
        admin_setting(['refund_traffic_percent' => 20]);
        $this->assertSame(10 * self::GB, RefundEligibility::check($user->fresh(), $order->fresh())['traffic_limit']);
        admin_setting(['refund_traffic_percent' => 0]);
        $this->assertSame(50 * self::GB, RefundEligibility::check($user->fresh(), $order->fresh())['traffic_limit']);
        admin_setting(['refund_traffic_percent' => 10, 'refund_traffic_limit_mb' => 3072]);
        $this->assertSame(3 * self::GB, RefundEligibility::check($user->fresh(), $order->fresh())['traffic_limit'], '封顶比比例小时用封顶');
        admin_setting(['refund_traffic_limit_mb' => 51200]);

        // 自选流量的套餐按下单时选的规格算，不看套餐默认值
        $custom = $limitFor(100, ['name' => '自选', 'group_id' => $this->plan->group_id, 'reset_traffic_method' => 1,
            'options' => ['transfer_enable' => 300, 'device_limit' => 2, 'speed_limit' => null]]);
        $this->assertSame(30 * self::GB, $custom['traffic_limit']);

        // 申请时把这张订单的上限记进退款单
        $user->update(['d' => (int) $user->fresh()->d - 1]);
        $refund = (new RefundService())->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $this->assertSame(5 * self::GB, (int) $refund->traffic_limit);
    }

    // ───────────────────────── 按量充值 ─────────────────────────

    /** ¥15 / 100 GB 起充，按 GB 加量（与 PaygWalletTest 同一个按量套餐） */
    private function paygPlan(): Plan
    {
        $plan = Plan::create([
            'name' => '上网按量', 'capacity_limit' => null, 'group_id' => $this->plan->group_id,
            'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 3, 'speed_limit' => null,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER,
            'prices' => ['onetime' => 15],
            'customization' => [
                'transfer_enable' => ['mode' => 'range', 'max' => 10000, 'step' => 1, 'price_per_step' => 15],
                'device_limit' => ['mode' => 'fixed'], 'speed_limit' => ['mode' => 'fixed'],
            ],
        ]);
        config(['v2board.payg_plan_ids' => [$plan->id]]);
        return $plan;
    }

    private function topUp(User $user, Plan $plan, int $gb): Order
    {
        $order = OrderService::createFromRequest($user->fresh(), $plan, 'onetime', null,
            ['transfer_enable' => $gb, 'device_limit' => 3, 'speed_limit' => null]);
        $order->status = Order::STATUS_PROCESSING;
        $order->paid_at = time();
        $order->payment_id = $this->payment->id;
        $order->callback_no = 'GW' . Str::random(12);
        $order->save();
        (new OrderService($order))->open();
        return $order->fresh();
    }

    public function test_payg_first_top_up_is_refundable_against_what_it_bought_and_closes_the_wallet(): void
    {
        admin_setting(['refund_traffic_limit_mb' => 51200, 'refund_traffic_percent' => 10]);
        $plan = $this->paygPlan();
        $user = $this->user();
        $order = $this->topUp($user, $plan, 100);
        $this->assertSame(Order::TYPE_NEW_PURCHASE, (int) $order->type);
        $this->assertSame((100 + 10) * self::GB, (int) $user->fresh()->transfer_enable, '100 GB + 首充 10 GB');

        // 上限按这一笔买的 100 GB 算，首充送的 10 GB 不算：10 GB
        $check = RefundEligibility::check($user->fresh(), $order->fresh());
        $this->assertTrue($check['eligible']);
        $this->assertSame(10 * self::GB, $check['traffic_limit']);
        $this->assertSame(1500, $check['amount_cash']);
        User::where('id', $user->id)->update(['d' => 10 * self::GB + 1]);
        $this->assertSame('traffic_exceeded', RefundEligibility::check($user->fresh(), $order->fresh())['reason']);
        User::where('id', $user->id)->update(['d' => 3 * self::GB]);

        // 首充退掉：钱包关掉，回到没买过的样子（和普通新购一样照快照恢复），用掉的记进已用
        $refund = (new RefundService())->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $user->refresh();
        $this->assertNull($user->plan_id);
        $this->assertSame(0, (int) $user->transfer_enable);
        $this->assertSame(3 * self::GB, (int) $user->u + (int) $user->d);
        $this->assertArrayNotHasKey('payg_granted', (array) $refund->meta);
    }

    public function test_payg_repeat_top_up_refund_takes_only_that_top_up_out_of_the_wallet(): void
    {
        admin_setting(['refund_traffic_limit_mb' => 51200, 'refund_traffic_percent' => 10]);
        $plan = $this->paygPlan();
        $user = $this->user(['balance' => 10000, 'payg_auto_topup' => 1]);
        $first = $this->topUp($user, $plan, 100);
        // 首充之后用了 30 GB；首充那一单过了 48 小时，不能再退
        Order::where('id', $first->id)->update(['paid_at' => time() - 49 * 3600]);
        User::where('id', $user->id)->update(['d' => 30 * self::GB]);

        // 续充 200 GB（¥30）：续费单，「订单类型」只开了新购也能退；上限按这一笔 200 GB 算 = 20 GB
        $topUp = $this->topUp($user, $plan, 200);
        $this->assertSame(Order::TYPE_RENEWAL, (int) $topUp->type);
        $this->assertSame([1], RefundSettings::fromSettings()->orderTypes);
        $user->refresh();
        $wallet = (int) $user->transfer_enable;
        $this->assertSame((110 + 200) * self::GB, $wallet);
        $check = RefundEligibility::check($user, $topUp->fresh());
        $this->assertTrue($check['eligible']);
        $this->assertSame(20 * self::GB, $check['traffic_limit']);

        // 买了 1000 GB 的大额续充：上限封顶 50 GB
        $big = $this->user();
        $this->topUp($big, $plan, 100);
        $bigTopUp = $this->topUp($big, $plan, 1000);
        $this->assertSame(50 * self::GB, RefundEligibility::check($big->fresh(), $bigTopUp->fresh())['traffic_limit']);

        // 续充后又用了 5 GB，申请退款：钱包里只减掉这一笔 200 GB，已用量不动 ——
        // 这 5 GB 从原来的余额（110 − 30 = 80 GB）里扣，剩 75 GB，不会被白用
        User::where('id', $user->id)->update(['d' => 35 * self::GB]);
        $service = new RefundService();
        $refund = $service->request($user->fresh(), $topUp->fresh(), qr: $this->qr());
        $user->refresh();
        $this->assertSame(200 * self::GB, (int) $refund->meta['payg_granted']);
        $this->assertSame($plan->id, (int) $user->plan_id, '钱包照常能用');
        $this->assertSame(110 * self::GB, (int) $user->transfer_enable);
        $this->assertSame(35 * self::GB, (int) $user->u + (int) $user->d);
        $this->assertSame(75 * self::GB, (int) $user->transfer_enable - (int) $user->u - (int) $user->d);

        // 处理期间不自动补充（余额低也不替用户花钱）
        User::where('id', $user->id)->update(['d' => 109 * self::GB]);
        $this->assertSame('refund_pending', app(PaygService::class)->attemptAutoTopup($user->fresh())['reason'] ?? null);

        // 拒绝：把这一笔加回去，冻结期间用掉的照常算（不会被快照抹掉）
        $refund = $service->reject($refund, RefundOperator::fromAdmin($this->staff()), 'abuse');
        $user->refresh();
        $this->assertSame($wallet, (int) $user->transfer_enable);
        $this->assertSame(109 * self::GB, (int) $user->u + (int) $user->d);

        // 撤回拒绝：重新减掉；确认已退款后订单作废，钱包停在减掉之后的样子
        $refund = $service->reopen($refund, RefundOperator::fromAdmin($this->staff()));
        $this->assertSame(110 * self::GB, (int) $user->fresh()->transfer_enable);
        $refund = $service->claim($refund, RefundOperator::fromAdmin($this->staff()));
        $refund = $service->complete($refund, RefundOperator::fromAdmin($this->staff()));
        $this->assertSame(RefundRequest::STATUS_REFUNDED, $refund->status);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $topUp->fresh()->status);
        $user->refresh();
        $this->assertSame(110 * self::GB, (int) $user->transfer_enable);
        $this->assertSame(109 * self::GB, (int) $user->u + (int) $user->d);
        $this->assertSame($plan->id, (int) $user->plan_id);
    }

    public function test_payg_top_up_bonuses_go_with_the_refunded_top_up(): void
    {
        admin_setting(['refund_traffic_limit_mb' => 51200, 'refund_traffic_percent' => 10]);
        $plan = $this->paygPlan();
        $user = $this->user();
        $this->topUp($user, $plan, 100);
        // ¥105（700 GB）过了 ¥100 档：送 ¥10 的流量；退款时连赠送一起减掉，上限只按买的 700 GB 算（封顶 50 GB）
        $order = $this->topUp($user, $plan, 700);
        $bonus = PaygConfig::bytesFor(15, 1000);
        $log = PaygLog::where('order_id', $order->id)->sole();
        $this->assertSame($bonus, (int) $log->bonus_bytes);
        $before = (int) $user->fresh()->transfer_enable;
        $refund = (new RefundService())->request($user->fresh(), $order->fresh(), qr: $this->qr());
        $this->assertSame(700 * self::GB + $bonus, (int) $refund->meta['payg_granted']);
        $this->assertSame($before - 700 * self::GB - $bonus, (int) $user->fresh()->transfer_enable);
        $this->assertSame(50 * self::GB, (int) $refund->traffic_limit);

        // 从包月换到按量的那一单是套餐变更，不退
        $switch = $this->user();
        $this->paidOrder($switch);
        $change = $this->topUp($switch, $plan, 100);
        $this->assertSame(Order::TYPE_UPGRADE, (int) $change->type);
        $this->assertSame('type_unsupported', RefundEligibility::check($switch->fresh(), $change->fresh())['reason']);
    }

    public function test_admin_panel_lists_handles_and_configures_refunds(): void
    {
        $admin = $this->staff();
        $user = $this->user();
        $order = $this->paidOrder($user);
        $refund = (new RefundService())->request($user->fresh(), $order, qr: $this->qr());

        Sanctum::actingAs($user);
        $this->postJson($this->adminPath('/refund/fetch'))->assertStatus(403);

        Sanctum::actingAs($admin, ['admin']);
        $list = $this->postJson($this->adminPath('/refund/fetch'), ['status' => 'open'])->assertStatus(200)->json();
        $this->assertSame(1, $list['total']);
        $this->assertSame($refund->refund_no, $list['data'][0]['refund_no']);
        $this->assertSame($user->email, $list['data'][0]['user']['email']);
        // 后台看得到冷静期：用户还能撤销、这张单还没进群
        $this->assertTrue($list['data'][0]['can_cancel']);
        $this->assertTrue($list['data'][0]['goes_to_group']);
        $this->assertFalse($list['data'][0]['in_group']);
        $this->assertEqualsWithDelta(time() + 600, $list['data'][0]['cancel_until'], 5);
        $this->assertSame(1, $this->postJson($this->adminPath('/refund/fetch'), ['keyword' => $user->email])->json('total'));
        $this->assertSame(0, $this->postJson($this->adminPath('/refund/fetch'), ['keyword' => 'nobody@nowhere'])->json('total'));
        $this->assertSame(1, $this->postJson($this->adminPath('/refund/fetch'), ['keyword' => $order->callback_no])->json('total'));
        $this->assertSame(0, $this->postJson($this->adminPath('/refund/fetch'), ['status' => 'refunded'])->json('total'));

        $this->getJson($this->adminPath('/refund/stats'))->assertStatus(200)
            ->assertJsonPath('data.pending_count', 1)->assertJsonPath('data.pending_amount', 2000);
        $this->getJson($this->adminPath('/refund/detail?id=' . $refund->id))->assertStatus(200)
            ->assertJsonPath('data.document.doc_no', $refund->refund_no)
            ->assertJsonPath('data.timeline.0.action', 'requested')
            ->assertJsonPath('data.has_qr', true)
            ->assertJsonPath('data.api_trade_no', null);
        // 收款码按需单独取
        $this->assertStringStartsWith('data:image/jpeg;base64,', $this->getJson($this->adminPath('/refund/qr?id=' . $refund->id))
            ->assertStatus(200)->assertJsonPath('data.width', 300)->json('data.data_url'));
        $this->getJson($this->adminPath('/refund/qr?id=999999'))->assertStatus(400);

        // 设置：保存后立刻生效；密钥只在生成时返回一次
        $this->getJson($this->adminPath('/refund/config'))->assertStatus(200)
            ->assertJsonPath('data.settings.refund_bot_token_set', false);
        $this->postJson($this->adminPath('/refund/config/save'), [
            'refund_traffic_limit_mb' => 300, 'refund_order_types' => [1, 2], 'refund_operator_tg_ids' => "111222\n333444",
            'refund_cancel_minutes' => 30,
        ])->assertStatus(200)
            ->assertJsonPath('data.settings.refund_traffic_limit_mb', 300)
            ->assertJsonPath('data.settings.refund_cancel_minutes', 30)
            ->assertJsonPath('data.settings.refund_order_types', [1, 2])
            ->assertJsonPath('data.settings.refund_operator_tg_ids', '111222,333444');
        $this->postJson($this->adminPath('/refund/config/save'), ['refund_window_hours' => 100000])->assertStatus(422);
        $token = $this->postJson($this->adminPath('/refund/config/token'))->assertStatus(200)->json('data.token');
        $this->assertSame(48, strlen($token));
        $this->assertSame($token, RefundSettings::botToken());
        $this->getJson($this->adminPath('/refund/config'))->assertJsonPath('data.settings.refund_bot_token_set', true)
            ->assertJsonMissingPath('data.token');

        // 冷静期内用户还能撤销，不能直接确认退款；认领（立刻关掉撤销）后完成；重复操作拿到冲突和退款单现状
        $this->postJson($this->adminPath('/refund/complete'), ['id' => $refund->id, 'gateway_refund_no' => 'X1'])->assertStatus(400)
            ->assertJsonPath('data.reason', 'claim_first')->assertJsonPath('data.refund.status', 'pending');
        $this->postJson($this->adminPath('/refund/claim'), ['id' => $refund->id])->assertStatus(200)
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.can_cancel', false)->assertJsonPath('data.in_group', true);
        $this->postJson($this->adminPath('/refund/complete'), ['id' => $refund->id, 'gateway_refund_no' => 'X1'])->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded')->assertJsonPath('data.handler_name', $admin->email);
        $this->postJson($this->adminPath('/refund/reject'), ['id' => $refund->id, 'code' => 'abuse'])->assertStatus(400)
            ->assertJsonPath('data.reason', 'state_conflict')->assertJsonPath('data.refund.status', 'refunded');
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
    }
}
