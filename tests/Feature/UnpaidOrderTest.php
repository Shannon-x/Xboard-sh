<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\BalanceLog;
use App\Models\BillingDocument;
use App\Models\CommissionLog;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\PaygLog;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RechargeOrder;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PaymentAlertDigest;
use App\Services\Recharge\RechargeService;
use App\Services\Refund\OrderOpenRecorder;
use App\Services\Refund\RefundEligibility;
use App\Services\RefundWatchService;
use App\Services\Unpaid\UnpaidOrderService;
use App\Support\EpaySignature;
use App\Utils\Helper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 没收到钱的单自动退回开通前、钱到了再开通（UnpaidOrderService）。
 *
 * 起因是 2026-12-29 早上的 4 笔：网关发了带签名的成功回调，几分钟后查单是「未支付」，之后一直是。
 * 前几个用例就是那 4 笔的情形（续费、新用户新购、同一用户先一次性后包月），旁边都放着一笔正常付款的单做对照。
 * 订单都走真实的开通流程；网关用 Http::fake 打桩，应答由测试内生成的平台私钥签名。
 */
class UnpaidOrderTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private const DAY = 86400;

    private static ?array $platformKey = null;

    /** @var array<string, array|null> 网关交易号 => 查单应答；null = 网络错误 */
    private array $gateway = [];

    private Payment $payment;
    private Plan $plan;
    private Plan $onetime;
    /** 同一通道上一笔确认收过款的单：退回前拿它验证网关查单是不是正常 */
    private Order $control;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Cache::flush();
        config(['v2board.email_verify_nudge_enable' => 0]);
        Bus::fake([SendTelegramJob::class]);
        self::$platformKey ??= self::keyPair();
        Http::preventStrayRequests();
        Http::fake(['gateway.test/*' => function (HttpRequest $request) {
            $no = (string) ($request->data()['trade_no'] ?? '');
            if (array_key_exists($no, $this->gateway) && $this->gateway[$no] === null) {
                throw new ConnectionException('timeout');
            }
            return Http::response(self::platformSign($this->gateway[$no] ?? ['code' => -1, 'msg' => '订单号不存在']));
        }]);
        $group = new ServerGroup();
        $group->name = '基础';
        $group->save();
        $base = ['group_id' => $group->id, 'show' => true, 'sell' => true, 'renew' => true, 'device_limit' => 2, 'speed_limit' => null, 'reset_traffic_method' => 1];
        $this->plan = Plan::create($base + ['name' => '静态家宽', 'transfer_enable' => 250, 'prices' => ['monthly' => 20, 'quarterly' => 57]]);
        $this->onetime = Plan::create($base + ['name' => '流量包', 'transfer_enable' => 110, 'prices' => ['onetime' => 15]]);
        $merchant = self::keyPair();
        $this->payment = Payment::create(['uuid' => Str::random(8), 'payment' => 'EPay', 'name' => '支付宝', 'enable' => true, 'config' => [
            'url' => 'https://gateway.test', 'pid' => '1001', 'api_version' => 'v2',
            'merchant_private_key' => $merchant['private'], 'platform_public_key' => self::$platformKey['public'],
        ]]);
        $this->user(['email' => 'admin@example.test', 'is_admin' => 1, 'telegram_id' => 10001]);
        $this->control = $this->open($this->user());
        $this->says($this->control, 1);
        $this->run_();
        $this->assertSame('ok', $this->row($this->control)->verdict);
        app('mailer')->getSymfonyTransport()->flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ───────────────────────── 工具 ─────────────────────────

    private static function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        return ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
    }

    private static function platformSign(array $params): array
    {
        $params['timestamp'] = (string) time();
        openssl_sign(EpaySignature::content($params), $sig, self::$platformKey['private'], OPENSSL_ALGO_SHA256);
        return $params + ['sign' => base64_encode($sig), 'sign_type' => 'RSA'];
    }

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => null, 'group_id' => null, 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
            'expired_at' => null, 'remind_expire' => 1, 'remind_traffic' => 0,
        ]);
    }

    /** 收到「支付成功」回调、走真实开通流程的订单，10 分钟前付款 */
    private function open(User $user, array $attributes = []): Order
    {
        $order = Order::create($attributes + [
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'handling_amount' => 80, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => time() - 600, 'payment_id' => $this->payment->id, 'callback_no' => 'GW' . Str::random(12),
        ]);
        (new OrderService($order))->open();
        return $order->fresh();
    }

    private function says(Order|RechargeOrder $order, int $status, array $extra = []): void
    {
        $amount = $order instanceof Order ? $order->total_amount + (int) $order->handling_amount : $order->pay_amount;
        $this->gateway[$order->callback_no] = $extra + [
            'code' => 0, 'msg' => 'success', 'trade_no' => $order->callback_no, 'out_trade_no' => $order->trade_no . '-ab12cd34',
            'type' => 'alipay', 'status' => $status, 'money' => sprintf('%.2f', $amount / 100),
        ] + ($status === 0 ? [] : ['api_trade_no' => '2026' . random_int(10 ** 9, 10 ** 10)]);
    }

    private function run_(): void
    {
        $this->artisan('payment:verify', ['--sleep-ms' => 0])->assertSuccessful();
    }

    /** 过 $minutes 分钟再跑一轮核验 */
    private function later(int $minutes): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
        $this->run_();
    }

    /** 第一次查到未支付、半小时后第二次 */
    private function twoChecks(): void
    {
        $this->run_();
        $this->later(31);
    }

    private function row(Order|RechargeOrder $subject): PaymentVerification
    {
        return PaymentVerification::where('subject_type', $subject instanceof Order ? 'order' : 'recharge')->where('subject_id', $subject->id)->firstOrFail();
    }

    private function state(User $user): array
    {
        return OrderOpenRecorder::stateOf($user->fresh());
    }

    /** @return list<string> 发给这个用户的邮件（主题 + 正文） */
    private function mails(User $user): array
    {
        return app('mailer')->getSymfonyTransport()->messages()
            ->map(fn ($m) => $m->getOriginalMessage())
            ->filter(fn ($m) => $m->getTo()[0]->getAddress() === $user->email && !str_contains((string) $m->getSubject(), '收据'))
            ->map(fn ($m) => $m->getSubject() . "\n" . html_entity_decode(strip_tags((string) $m->getHtmlBody())))
            ->values()->all();
    }

    private function alerts(): array
    {
        $texts = [];
        Bus::assertDispatched(SendTelegramJob::class, function (SendTelegramJob $job) use (&$texts) {
            $texts[] = (fn () => $this->text)->call($job);
            return true;
        });
        return $texts;
    }

    private function alertsLike(string $needle): int
    {
        return count(array_filter($this->alerts(), fn ($t) => str_contains($t, $needle)));
    }

    private function assertHeld(Order|RechargeOrder $subject, string $reason): void
    {
        $row = $this->row($subject);
        $this->assertSame(PaymentVerification::VERDICT_PENDING, $row->verdict);
        $this->assertNull($row->reverted_at);
        $this->assertStringContainsString($reason, (string) $row->last_error);
        $this->assertSame(3, (int) $subject->fresh()->status);
    }

    // ───────────────────────── 12 月 29 日那 4 笔 ─────────────────────────

    public function test_unpaid_renewal_goes_back_to_the_exact_state_before_it(): void
    {
        // 99773：老用户流量用完后续费（季付），有邀请人
        $inviter = $this->user();
        $user = $this->user([
            'plan_id' => $this->plan->id, 'group_id' => $this->plan->group_id, 'expired_at' => time() + self::DAY,
            'transfer_enable' => 350 * self::GB, 'transfer_topup' => 100 * self::GB, 'u' => 35 * self::GB, 'd' => 317 * self::GB,
            'invite_user_id' => $inviter->id,
        ]);
        $before = $this->state($user);
        $attributes = ['type' => Order::TYPE_RENEWAL, 'period' => 'quarterly', 'total_amount' => 5700, 'handling_amount' => 228];
        $order = $this->open($user, $attributes + ['invite_user_id' => $inviter->id, 'commission_status' => 0, 'commission_balance' => 1710]);
        $this->says($order, 0);
        // 对照：同样的续费，钱真的到了
        $payer = $this->user(['plan_id' => $this->plan->id, 'group_id' => $this->plan->group_id, 'expired_at' => time() + self::DAY, 'transfer_enable' => 250 * self::GB]);
        $paid = $this->open($payer, $attributes);
        $this->says($paid, 1);
        $payerState = $this->state($payer);
        $opened = $this->state($user);
        $this->assertNotEquals($before['expired_at'], $opened['expired_at']);
        $this->assertSame(1, BillingDocument::where('order_id', $order->id)->count());
        app('mailer')->getSymfonyTransport()->flush();

        // 第一次查到：只记一次，账户不动、不打扰任何人，但先不能申请退款
        $this->run_();
        $row = $this->row($order);
        $this->assertSame([PaymentVerification::VERDICT_PENDING, 1], [$row->verdict, $row->unpaid_count]);
        $this->assertSame(Carbon::now()->getTimestamp() + 1800, $row->next_check_at);
        $this->assertSame($opened, $this->state($user));
        Bus::assertNotDispatched(SendTelegramJob::class);
        admin_setting(['refund_enable' => 1, 'refund_order_types' => [1, 2]]);
        $this->assertSame('payment_abnormal', RefundEligibility::check($user->fresh(), $order)['reason']);

        $this->later(20);
        $this->assertSame(1, $this->row($order)->unpaid_count, '没到半小时不查');

        $user->fresh()->increment('d', 2 * self::GB);   // 期间又用了 2 GB
        $this->later(11);
        $row->refresh();
        $this->assertSame([PaymentVerification::VERDICT_UNPAID, 2], [$row->verdict, $row->unpaid_count]);
        $this->assertNotNull($row->reverted_at);
        $expected = $before;
        $expected['d'] = $before['d'] + 2 * self::GB;
        $this->assertEquals($expected, $this->state($user), '套餐、到期、额度、重置日都和开通前一样，期间用掉的流量照记');
        $user->refresh();
        $this->assertSame(0, (int) $user->banned);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->assertSame(3, (int) $order->fresh()->commission_status);
        $this->assertSame(0, BillingDocument::where('order_id', $order->id)->count(), '误开的收据作废');

        $mails = $this->mails($user);
        $this->assertCount(1, $mails);
        foreach (['您的订单没有付款成功', '「静态家宽」续费（季付）', '¥59.28', (string) $order->trade_no, '恢复到了下单前的样子', '提交工单'] as $text) {
            $this->assertStringContainsString($text, $mails[0]);
        }
        $this->assertStringNotContainsString('封', $mails[0]);
        $this->assertSame(1, $this->alertsLike('已自动退回开通前'));
        $this->assertSame(1, $this->alertsLike('17.10 还没发放，已作废'));

        // 对照的那笔什么都没变
        $this->assertSame('ok', $this->row($paid)->verdict);
        $this->assertSame($payerState, $this->state($payer));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $paid->fresh()->status);
        $this->assertSame([], $this->mails($payer));

        // 再跑多少轮都不会重复处理、重复通知
        $this->later(5);
        $this->later(120);
        $this->assertCount(1, $this->mails($user));
        $this->assertSame(1, $this->alertsLike('已自动退回开通前'));
        $this->assertEquals($expected, $this->state($user));
    }

    public function test_unpaid_first_purchase_leaves_a_new_user_without_a_plan(): void
    {
        // 99697：新注册用户的第一单
        $user = $this->user();
        $before = $this->state($user);
        $order = $this->open($user, ['period' => 'quarterly']);
        $this->says($order, 0);
        $this->twoChecks();
        $this->assertEquals($before, $this->state($user));
        $this->assertStringContainsString('没有套餐', $this->mails($user)[0]);
        // 之后重新下单付款，照常开通
        $again = $this->open($user->fresh());
        $this->says($again, 1);
        $this->later(5);
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id);
        $this->assertSame('ok', $this->row($again)->verdict);
    }

    public function test_two_unpaid_orders_in_a_row_unwind_newest_first(): void
    {
        // 99776、99777：到期的老套餐 → 一次性流量包 → 换成包月，两笔都没付
        $user = $this->user([
            'plan_id' => $this->plan->id, 'group_id' => $this->plan->group_id, 'expired_at' => time() - 3 * self::DAY,
            'transfer_enable' => 100 * self::GB, 'u' => self::GB, 'd' => 8 * self::GB,
        ]);
        $before = $this->state($user);
        $first = $this->open($user, ['plan_id' => $this->onetime->id, 'period' => 'onetime', 'total_amount' => 1500, 'handling_amount' => 60, 'paid_at' => time() - 1700]);
        $user->fresh()->increment('d', self::GB);
        $second = $this->open($user->fresh(), ['total_amount' => 1000, 'handling_amount' => 40]);
        $user->fresh()->increment('d', 2 * self::GB);
        $this->says($first, 0);
        $this->says($second, 0);

        $this->run_();
        PaymentVerification::where('subject_id', $second->id)->update(['next_check_at' => DB::raw('next_check_at + 900')]);
        $this->later(31);
        // 先轮到前一张：后一张还在核对，等它
        $this->assertSame(PaymentVerification::VERDICT_PENDING, $this->row($first)->verdict);
        $this->assertStringContainsString('之后的订单也还在核对', $this->row($first)->last_error);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $first->fresh()->status);
        Bus::assertNotDispatched(SendTelegramJob::class);

        $this->later(16);
        $this->later(11);
        $this->assertSame(['unpaid', 'unpaid'], [$this->row($first)->verdict, $this->row($second)->verdict]);
        $after = $this->state($user);
        $this->assertSame($before['d'] + 3 * self::GB, (int) $after['d'], '两段用量各算一次，不重复');
        unset($before['d'], $after['d']);
        $this->assertEquals($before, $after);
        $this->assertCount(2, $this->mails($user));
    }

    public function test_orders_already_handled_by_hand_are_never_touched_again(): void
    {
        // 那 4 笔 12 月 30 日已人工处理：核验结论是老代码的 refunded、网关状态 0，订单已取消，到期改到 12-31
        $user = $this->user();
        $order = $this->open($user);
        $this->says($order, 0);
        $order->update(['status' => Order::STATUS_CANCELLED]);
        $user->fresh()->update(['expired_at' => time() + self::DAY]);
        $row = PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => $order->id, 'user_id' => $user->id, 'payment_id' => $this->payment->id,
            'callback_no' => $order->callback_no, 'expected_amount' => 2080, 'verdict' => 'refunded', 'gateway_status' => 0, 'alerted_at' => time(),
        ]);
        $state = $this->state($user);
        app('mailer')->getSymfonyTransport()->flush();

        $this->twoChecks();
        (new RefundWatchService())->run(100, 0);
        $this->says($order, 1);   // 就算以后网关说到账了，也不自动动它
        $this->later(120);
        (new RefundWatchService())->run(100, 0);
        PaymentVerification::whereKey($row->id)->update(['recheck_at' => 0]);
        (new RefundWatchService())->run(100, 0);

        $this->assertSame($state, $this->state($user));
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->assertNull($row->fresh()->reverted_at);
        $this->assertSame([], $this->mails($user));
        Bus::assertNotDispatched(SendTelegramJob::class);
    }

    /**
     * 照线上那 4 笔当时的真实数据重放一遍（套餐规格、开通前的账户状态、金额、之后用掉的流量；时间按付款时刻平移到现在）。
     * 开通前状态取自 v2_order_open_state，网关应答是 12 月 30 日再查一次的结果：4 笔都是状态 0、金额一致、没有上游交易号。
     */
    public function test_replay_of_the_four_orders_of_december_29(): void
    {
        config(['v2board.payg_plan_ids' => [52]]);
        foreach ([
            [19, 20, '美国静态家宽第11车', 250, 1, 500, 5, ['monthly' => 20, 'quarterly' => 57, 'half_yearly' => 108]],
            [52, 65, '上网按量', 100, 2, 500, 3, ['onetime' => 15]],
            [53, 65, '上网套餐·体验版（50G）', 50, 0, 100, 2, ['monthly' => 5, 'quarterly' => 14.25, 'half_yearly' => 27]],
            [54, 65, '上网套餐·轻享版（100G）', 100, 0, 400, 3, ['yearly' => 107, 'monthly' => 10, 'quarterly' => 28.5, 'half_yearly' => 54]],
        ] as [$id, $group, $name, $gb, $reset, $speed, $devices, $prices]) {
            (new Plan())->forceFill([
                'id' => $id, 'group_id' => $group, 'name' => $name, 'transfer_enable' => $gb, 'reset_traffic_method' => $reset,
                'speed_limit' => $speed, 'device_limit' => $devices, 'prices' => $prices, 'show' => true, 'sell' => true, 'renew' => true,
            ])->save();
        }
        $snapshot = function (int $planId, int $amount, array $granted, array $extra = []): array {
            $plan = Plan::find($planId);
            return $extra + [
                'name' => $plan->name, 'amount' => $amount, 'version' => 1, 'group_id' => $plan->group_id, 'granted_groups' => $granted,
                'options' => ['speed_limit' => $plan->speed_limit, 'addon_groups' => [], 'device_limit' => $plan->device_limit, 'transfer_enable' => $plan->transfer_enable],
                'reset_traffic_method' => $plan->reset_traffic_method,
            ];
        };
        $inviter = $this->user();
        $renewer = $this->user(['invite_user_id' => $inviter->id]);
        $newcomer = $this->user();
        $switcher = $this->user();
        $now = time();
        $migration = ['plan_id' => 19, 'before_order_id' => 38642];
        OrderOpenRecorder::restore($renewer, [
            'plan_id' => 19, 'group_id' => 20, 'expired_at' => $now + 107133, 'transfer_enable' => 375809638400, 'transfer_topup' => 107374182400,
            'u' => 35270306969, 'd' => 340575078164, 'speed_limit' => 500, 'device_limit' => 5,
            'plan_options' => ['speed_limit' => 500, 'addon_groups' => [], 'device_limit' => 5, 'granted_groups' => [], 'addon_migration' => $migration, 'transfer_enable' => 250],
            'next_reset_at' => $now + 107133, 'last_reset_at' => $now - 2484867, 'reset_count' => 9,
        ]);
        OrderOpenRecorder::restore($switcher, [
            'plan_id' => 54, 'group_id' => 65, 'expired_at' => $now - 175201, 'transfer_enable' => 107374182400, 'transfer_topup' => 0,
            'u' => 198072859, 'd' => 8229928650, 'speed_limit' => 400, 'device_limit' => 3,
            'plan_options' => ['speed_limit' => 400, 'addon_groups' => [], 'device_limit' => 3, 'granted_groups' => [66], 'transfer_enable' => 100],
            'next_reset_at' => $now + 233243, 'last_reset_at' => $now - 2445151, 'reset_count' => 9,
        ]);
        $before = array_map(fn (User $u) => $this->state($u), [$renewer, $newcomer, $switcher]);

        $orders = [
            99773 => $this->open($renewer->fresh(), ['plan_id' => 19, 'type' => Order::TYPE_RENEWAL, 'period' => 'quarterly', 'total_amount' => 5700, 'handling_amount' => 228,
                'plan_snapshot' => $snapshot(19, 5700, [], ['addon_migration' => $migration]), 'invite_user_id' => $inviter->id, 'commission_status' => 0, 'commission_balance' => 1710]),
            99697 => $this->open($newcomer->fresh(), ['plan_id' => 53, 'period' => 'quarterly', 'total_amount' => 1425, 'handling_amount' => 57, 'plan_snapshot' => $snapshot(53, 1425, [66])]),
            99776 => $this->open($switcher->fresh(), ['plan_id' => 52, 'period' => 'onetime', 'total_amount' => 1500, 'handling_amount' => 60, 'plan_snapshot' => $snapshot(52, 1500, [66, 67])]),
            99777 => $this->open($switcher->fresh(), ['plan_id' => 54, 'period' => 'monthly', 'total_amount' => 1000, 'handling_amount' => 40, 'plan_snapshot' => $snapshot(54, 1000, [66])]),
        ];
        // 重放和线上当时一致：99777 开通前是按量钱包（100 GB + 首充送的 10 GB）
        $this->assertSame([52, 118111600640], [(int) OrderOpenState::find($orders[99777]->id)->before['plan_id'], (int) OrderOpenState::find($orders[99777]->id)->before['transfer_enable']]);
        foreach ($orders as $order) {
            $this->says($order, 0);
        }
        // 对照：同一时间一笔正常付款的单
        $payer = $this->user();
        $paid = $this->open($payer, ['plan_id' => 54, 'total_amount' => 1000, 'handling_amount' => 40, 'plan_snapshot' => $snapshot(54, 1000, [66])]);
        $this->says($paid, 1);
        $payerState = $this->state($payer);
        $renewer->fresh()->increment('d', 3316845150);
        $switcher->fresh()->increment('d', 3463899817);

        $this->twoChecks();
        $this->later(11);
        foreach ($orders as $id => $order) {
            $this->assertSame('unpaid', $this->row($order)->verdict, $id . ' ' . $this->row($order)->last_error);
            $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        }
        $before[0]['d'] += 3316845150;
        $before[2]['d'] += 3463899817;
        foreach ([$renewer, $newcomer, $switcher] as $i => $user) {
            $this->assertEquals($before[$i], $this->state($user), '回到开通前：第 ' . ($i + 1) . ' 个用户');
            $this->assertSame(0, (int) $user->fresh()->banned);
        }
        $this->assertSame([1, 1, 2, 0], array_map(fn (User $u) => count($this->mails($u)), [$renewer, $newcomer, $switcher, $payer]));
        $this->assertSame(3, (int) $orders[99773]->fresh()->commission_status);
        $this->assertSame(0, PaygLog::where('user_id', $switcher->id)->count(), '首充赠送没被占用');
        $this->assertSame(['ok', $payerState], [$this->row($paid)->verdict, $this->state($payer)]);
    }

    // ───────────────────────── 不误伤付了款的 ─────────────────────────

    public function test_a_payment_that_shows_up_on_the_second_check_is_left_alone(): void
    {
        $user = $this->user();
        $order = $this->open($user);
        $state = $this->state($user);
        app('mailer')->getSymfonyTransport()->flush();
        $this->says($order, 0);
        $this->run_();
        $this->says($order, 1);
        $this->later(31);
        $this->assertSame('ok', $this->row($order)->verdict);
        $this->assertSame($state, $this->state($user));
        $this->assertSame([], $this->mails($user));
        admin_setting(['refund_enable' => 1]);
        $this->assertNotSame('payment_abnormal', RefundEligibility::check($user->fresh(), $order)['reason'], '核对清楚后可以照常申请退款');
    }

    public function test_gateway_errors_never_count_as_unpaid(): void
    {
        $user = $this->user();
        $order = $this->open($user);
        $this->says($order, 0);
        $this->run_();
        foreach ([31, 40, 130, 130] as $minutes) {
            $this->gateway[$order->callback_no] = null;
            $this->later($minutes);
        }
        $row = $this->row($order);
        $this->assertSame([PaymentVerification::VERDICT_ERROR, 1], [$row->verdict, $row->unpaid_count]);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        Bus::assertNotDispatched(SendTelegramJob::class);
    }

    public function test_when_the_gateway_forgets_known_payments_nothing_is_reverted(): void
    {
        $user = $this->user();
        $order = $this->open($user);
        $state = $this->state($user);
        $this->says($order, 0);
        $this->says($this->control, 0);   // 确认收过款的单也变成「未支付」：网关查单坏了
        $this->twoChecks();
        $this->assertHeld($order, '可能是网关查单出了问题');
        $this->assertSame($state, $this->state($user));
        $this->assertSame(1, $this->alertsLike('不能自动退回'));
        $this->later(61);
        $this->assertSame(1, $this->alertsLike('不能自动退回'), '每张单只告警一次');
        $this->assertStringContainsString('需要人工看的 1 笔', (new PaymentAlertDigest())->build(time() - 3600, Carbon::now()->getTimestamp())['content']);

        // 网关好了、这笔其实付过：正常结束
        $this->says($this->control, 1);
        $this->says($order, 1);
        $this->later(61);
        $this->assertSame('ok', $this->row($order)->verdict);
        $this->assertSame($state, $this->state($user));
    }

    public function test_status_zero_with_an_upstream_number_or_a_v1_gateway_keeps_the_old_handling(): void
    {
        $order = $this->open($this->user());
        $this->says($order, 0, ['api_trade_no' => '20261229000000001']);
        $this->run_();
        $this->assertSame([PaymentVerification::VERDICT_REFUNDED, 0], [$this->row($order)->verdict, $this->row($order)->unpaid_count]);

        $v1 = ['url' => 'https://gateway.test', 'pid' => '1', 'key' => 'k'];
        $this->assertFalse(UnpaidOrderService::looksUnpaid($v1, ['outcome' => 'found', 'status' => 0]));

        admin_setting(['unpaid_revert_enable' => 0]);
        $off = $this->open($this->user());
        $this->says($off, 0);
        $this->run_();
        $this->assertSame(PaymentVerification::VERDICT_REFUNDED, $this->row($off)->verdict, '关掉开关就回到只告警');
        $this->assertSame(Order::STATUS_COMPLETED, (int) $off->fresh()->status);
    }

    public function test_daily_limit_stops_a_mass_revert(): void
    {
        admin_setting(['unpaid_revert_daily_limit' => 2]);
        $orders = array_map(fn () => $this->open($this->user()), range(1, 3));
        foreach ($orders as $order) {
            $this->says($order, 0);
        }
        $this->twoChecks();
        $this->assertSame(['unpaid', 'unpaid', 'pending'], array_map(fn ($o) => $this->row($o)->verdict, $orders));
        $this->assertHeld($orders[2], '24 小时内已自动退回 2 笔');
        $this->later(24 * 60 + 5);
        $this->assertSame('unpaid', $this->row($orders[2])->verdict);
    }

    public function test_an_order_paid_through_another_link_is_not_reverted(): void
    {
        if (!Schema::hasTable('plugin_payment_attempts')) {
            Schema::create('plugin_payment_attempts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->string('subject_type', 16)->default('order');
                $table->string('callback_no')->nullable();
                $table->tinyInteger('status')->default(0);
            });
        }
        $order = $this->open($this->user());
        $this->says($order, 0);
        DB::table('plugin_payment_attempts')->insert([
            ['order_id' => $order->id, 'subject_type' => 'order', 'callback_no' => $order->callback_no, 'status' => 1],
            ['order_id' => $order->id, 'subject_type' => 'order', 'callback_no' => 'GWOTHER', 'status' => 3],
        ]);
        $this->twoChecks();
        $this->assertHeld($order, '另一条付款链接收到过钱');
    }

    public function test_later_orders_and_manual_changes_are_never_overwritten(): void
    {
        // 之后又续费、真付了款
        $user = $this->user();
        $order = $this->open($user);
        $renewal = $this->open($user->fresh(), ['type' => Order::TYPE_RENEWAL]);
        $this->says($order, 0);
        $this->says($renewal, 1);
        // 开通之后管理员手动加了 7 天
        $adjusted = $this->user();
        $adjustedOrder = $this->open($adjusted);
        $this->says($adjustedOrder, 0);
        $adjusted->refresh()->update(['expired_at' => $adjusted->expired_at + 7 * self::DAY]);
        $states = [$this->state($user), $this->state($adjusted)];

        $this->twoChecks();
        $this->assertHeld($order, '之后又有别的订单生效');
        $this->assertHeld($adjustedOrder, '开通之后账户又变过');
        $this->assertSame($states, [$this->state($user), $this->state($adjusted)]);
        $this->assertSame(2, $this->alertsLike('不能自动退回'));
    }

    public function test_waits_quietly_while_a_later_order_is_still_unpaid(): void
    {
        $user = $this->user();
        $order = $this->open($user);
        $this->says($order, 0);
        $pending = Order::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_RENEWAL,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_PENDING,
        ]);
        $this->twoChecks();
        $this->assertHeld($order, '之后还有一张没付完的订单');
        Bus::assertNotDispatched(SendTelegramJob::class);
        $pending->update(['status' => Order::STATUS_CANCELLED]);
        $this->later(11);
        $this->assertSame('unpaid', $this->row($order)->verdict);
    }

    // ───────────────────────── 各种订单 ─────────────────────────

    public function test_unpaid_plan_change_puts_the_old_plan_and_its_orders_back(): void
    {
        $user = $this->user();
        $old = $this->open($user);
        $this->says($old, 1);
        $user->fresh()->increment('d', 5 * self::GB);
        $before = $this->state($user);
        $upgrade = $this->open($user->fresh(), [
            'plan_id' => $this->onetime->id, 'period' => 'monthly', 'type' => Order::TYPE_UPGRADE,
            'surplus_order_ids' => [$old->id], 'surplus_amount' => 100, 'balance_amount' => 300,
        ]);
        $this->says($upgrade, 0);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $old->fresh()->status);
        $user->fresh()->increment('d', self::GB);

        $this->twoChecks();
        $this->assertSame('unpaid', $this->row($upgrade)->verdict, (string) $this->row($upgrade)->last_error);
        $before['d'] += self::GB;
        $this->assertEquals($before, $this->state($user));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $old->fresh()->status, '旧套餐的订单改回已完成，以后还能折抵');
        $this->assertSame(300, (int) $user->fresh()->balance, '余额抵扣退回');
        $this->assertSame(300, (int) BalanceLog::where('user_id', $user->id)->where('order_id', $upgrade->id)->value('amount'));
        $this->assertStringContainsString('¥3.00 已经退回您的余额', $this->mails($user)[0]);
    }

    public function test_unpaid_topup_and_reset_only_take_back_their_own_part(): void
    {
        $user = $this->user();
        $base = $this->open($user);
        $this->says($base, 1);
        $user->fresh()->update(['d' => 200 * self::GB]);
        $topup = $this->open($user->fresh(), ['type' => Order::TYPE_TRAFFIC_TOPUP, 'period' => 'traffic_topup', 'plan_snapshot' => ['topup_gb' => 30]]);
        $this->assertSame(280 * self::GB, (int) $user->fresh()->transfer_enable);
        // 加购没付；之后又加购一次，付了
        $paidTopup = $this->open($user->fresh(), ['type' => Order::TYPE_TRAFFIC_TOPUP, 'period' => 'traffic_topup', 'plan_snapshot' => ['topup_gb' => 10]]);
        $this->says($topup, 0);
        $this->says($paidTopup, 1);
        $this->twoChecks();
        $this->assertSame('unpaid', $this->row($topup)->verdict);
        $user->refresh();
        $this->assertSame([260 * self::GB, 10 * self::GB, 200 * self::GB], [(int) $user->transfer_enable, (int) $user->transfer_topup, (int) $user->d], '只收回没付款的 30 GB');
        $this->assertStringContainsString('您原来的套餐不受影响', $this->mails($user)[0]);

        // 流量重置包：清掉的已用量和一并收回的加购都还回去
        $reset = $this->open($user->fresh(), ['type' => Order::TYPE_RESET_TRAFFIC, 'period' => 'reset_traffic']);
        $this->says($reset, 0);
        $user->refresh();
        $this->assertSame([250 * self::GB, 0], [(int) $user->transfer_enable, (int) $user->d]);
        $user->increment('d', self::GB);
        $this->twoChecks();
        $user->refresh();
        $this->assertSame('unpaid', $this->row($reset)->verdict);
        $this->assertSame([260 * self::GB, 10 * self::GB, 201 * self::GB], [(int) $user->transfer_enable, (int) $user->transfer_topup, (int) $user->d]);
    }

    public function test_unpaid_wallet_recharge_only_leaves_the_wallet_smaller(): void
    {
        $user = $this->user(['plan_id' => $this->onetime->id, 'group_id' => $this->onetime->group_id, 'expired_at' => null, 'transfer_enable' => 170 * self::GB, 'd' => 20 * self::GB]);
        $order = Order::create([
            'user_id' => $user->id, 'plan_id' => $this->onetime->id, 'period' => 'onetime', 'type' => Order::TYPE_RENEWAL,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 700, 'status' => Order::STATUS_COMPLETED,
            'paid_at' => time() - 600, 'payment_id' => $this->payment->id, 'callback_no' => 'GWWALLET',
        ]);
        PaygLog::create(['user_id' => $user->id, 'plan_id' => $this->onetime->id, 'order_id' => $order->id, 'type' => PaygLog::TYPE_RECHARGE,
            'opening' => 0, 'amount' => 700, 'bytes' => 50 * self::GB, 'bonus_bytes' => 0, 'first_bonus_bytes' => 10 * self::GB]);
        $this->says($order, 0);
        $this->twoChecks();
        $user->refresh();
        $this->assertSame([110 * self::GB, 20 * self::GB], [(int) $user->transfer_enable, (int) $user->d]);
        $this->assertSame(0, PaygLog::where('order_id', $order->id)->count(), '首充赠送没被占用');
    }

    public function test_coupon_and_paid_commission_are_given_back(): void
    {
        $inviter = $this->user(['commission_balance' => 100, 'balance' => 50]);
        $coupon = Coupon::create(['code' => 'C1', 'name' => 'c', 'type' => 1, 'value' => 100, 'limit_use' => 4, 'started_at' => time() - 100, 'ended_at' => time() + self::DAY, 'show' => 1]);
        $user = $this->user(['invite_user_id' => $inviter->id]);
        $order = $this->open($user, ['coupon_id' => $coupon->id, 'invite_user_id' => $inviter->id, 'commission_status' => 2, 'commission_balance' => 120]);
        CommissionLog::create(['invite_user_id' => $inviter->id, 'user_id' => $user->id, 'trade_no' => $order->trade_no, 'order_amount' => 2000, 'get_amount' => 120]);
        $this->says($order, 0);
        $this->twoChecks();
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);
        $inviter->refresh();
        $this->assertSame([0, 30], [(int) $inviter->commission_balance, (int) $inviter->balance], '已经发出去的佣金扣回');
        $this->assertSame(3, (int) $order->fresh()->commission_status);
    }

    // ───────────────────────── 钱后来到了 ─────────────────────────

    public function test_money_arriving_later_opens_the_order_again(): void
    {
        $inviter = $this->user();
        $user = $this->user(['invite_user_id' => $inviter->id]);
        $order = $this->open($user, ['invite_user_id' => $inviter->id, 'commission_status' => 0, 'commission_balance' => 400]);
        $opened = $this->state($user);
        $this->says($order, 0);
        $this->twoChecks();
        $this->assertNull($user->fresh()->plan_id);
        $this->later(61);
        $this->assertNull($user->fresh()->plan_id, '还没到账');

        // 网关补推了一次回调：不直接信，先去查；查到仍没付就什么都不变
        $notify = fn () => (fn ($o, $p) => $this->handle($o->trade_no, $o->callback_no, $p->uuid))
            ->call(app(\App\Http\Controllers\V1\Guest\PaymentController::class), $order, $this->payment);
        $this->assertTrue($notify());
        $this->later(1);
        $this->assertNull($user->fresh()->plan_id);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);

        app('mailer')->getSymfonyTransport()->flush();
        $this->says($order, 1);
        $this->assertTrue($notify());
        $this->later(1);
        $user->refresh();
        $order->refresh();
        $this->assertSame([$this->plan->id, Order::STATUS_COMPLETED, 0], [(int) $user->plan_id, (int) $order->status, (int) $order->commission_status]);
        $this->assertSame($opened['transfer_enable'], (int) $user->transfer_enable);
        $row = $this->row($order);
        $this->assertSame(['ok', 1], [$row->verdict, $row->gateway_status]);
        $this->assertNotNull($row->reopened_at);
        $this->assertStringContainsString('已经给您开通了', $this->mails($user)[0]);
        $this->assertSame(1, BillingDocument::where('order_id', $order->id)->count(), '重新开收据');

        $state = $this->state($user);
        $this->later(120);
        $this->assertSame($state, $this->state($user));
        $this->assertCount(1, $this->mails($user));
    }

    public function test_money_arriving_after_a_new_purchase_goes_to_a_human(): void
    {
        $user = $this->user();
        $order = $this->open($user);
        $this->says($order, 0);
        $this->twoChecks();
        $again = $this->open($user->fresh());
        $this->says($again, 1);
        $state = $this->state($user);
        $this->says($order, 1);
        $this->later(61);
        $this->assertSame($state, $this->state($user));
        $this->assertSame(1, $this->alertsLike('钱到了，但不能自动开通'));
        $this->assertNull($this->row($order)->next_check_at);
        // 人工在网关把多付的那笔退了：不能当成「用户绕过我们退款」封号
        $this->says($order, 2);
        (new RefundWatchService())->recheckByCallbackNo((string) $order->callback_no, '退款推送');
        $this->assertSame(0, (int) $user->fresh()->banned);
    }

    public function test_late_check_schedule(): void
    {
        $this->assertSame(1000 + 3600, UnpaidOrderService::nextCheckAt(0, 1000));
        $this->assertSame(4 * self::DAY + self::DAY, UnpaidOrderService::nextCheckAt(0, 4 * self::DAY));
        $this->assertNull(UnpaidOrderService::nextCheckAt(0, 16 * self::DAY));
    }

    // ───────────────────────── 充值 ─────────────────────────

    private function recharge(User $user): RechargeOrder
    {
        $recharge = RechargeOrder::create([
            'user_id' => $user->id, 'trade_no' => Helper::generateOrderNo(), 'deposit_amount' => 5000, 'bonus_amount' => 500, 'total_credit' => 5500,
            'pay_amount' => 5200, 'handling_amount' => 200, 'payment_id' => $this->payment->id, 'status' => RechargeOrder::STATUS_PENDING, 'commission_balance' => 0,
        ]);
        $this->assertTrue($this->rechargeCallback($recharge, 'GWR' . $recharge->id));
        $recharge->refresh()->update(['paid_at' => time() - 600]);
        return $recharge->fresh();
    }

    private function rechargeCallback(RechargeOrder $recharge, string $callbackNo): bool
    {
        return app(RechargeService::class)->handleCallback($recharge->fresh(), $this->payment, $callbackNo, []);
    }

    public function test_unpaid_recharge_is_taken_back_and_credited_only_once_when_paid(): void
    {
        $user = $this->user(['balance' => 100]);
        $recharge = $this->recharge($user);
        $this->assertSame(5600, (int) $user->fresh()->balance);
        $this->says($recharge, 0);
        app('mailer')->getSymfonyTransport()->flush();
        $this->twoChecks();
        $this->assertSame('unpaid', $this->row($recharge)->verdict, (string) $this->row($recharge)->last_error);
        $this->assertSame([100, RechargeOrder::STATUS_CANCELLED], [(int) $user->fresh()->balance, (int) $recharge->fresh()->status]);
        $this->assertStringContainsString('您的充值没有付款成功', $this->mails($user)[0]);

        // 网关又推来同一条（错报的）成功回调：不能再入账
        $this->assertTrue($this->rechargeCallback($recharge, (string) $recharge->callback_no));
        $this->assertTrue($this->rechargeCallback($recharge, (string) $recharge->callback_no));
        $this->assertSame(100, (int) $user->fresh()->balance);
        $this->later(1);
        $this->assertSame(100, (int) $user->fresh()->balance);

        $this->says($recharge, 1);
        $this->later(61);
        $this->later(61);
        $this->assertSame([5600, RechargeOrder::STATUS_COMPLETED], [(int) $user->fresh()->balance, (int) $recharge->fresh()->status]);
        $this->assertSame('ok', $this->row($recharge)->verdict);
    }

    public function test_recharge_already_spent_goes_to_a_human(): void
    {
        $user = $this->user();
        $recharge = $this->recharge($user);
        $user->fresh()->update(['balance' => 1000]);
        $this->says($recharge, 0);
        $this->twoChecks();
        $this->assertHeld($recharge, '充值的余额已经花掉了一部分');
        $this->assertSame(1000, (int) $user->fresh()->balance);
    }

    public function test_orders_opened_before_the_upgrade_are_left_to_humans(): void
    {
        $user = $this->user();
        $order = $this->open($user);
        OrderOpenState::whereKey($order->id)->update(['after' => null]);
        $this->says($order, 0);
        $this->twoChecks();
        $this->assertHeld($order, '没有完整的开通记录');
    }
}
