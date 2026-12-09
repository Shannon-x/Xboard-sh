<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Jobs\SendTelegramJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\PaymentLinkReport;
use App\Services\PaymentService;
use App\Support\PaymentLinkStats;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 支付通道拉取统计：下单拿收款链接的成功 / 失败按通道计数、失败按原因归类，进 23:30 日报；
 * 白天失败偏多或拉到链接没人付时告警（按二项检验判断，见 PaymentLinkReport）。
 */
class PaymentLinkStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Bus::fake([SendTelegramJob::class]);
        User::create([
            'email' => 'admin@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'is_admin' => 1, 'telegram_id' => 10001,
        ]);
    }

    private function payment(string $name = '支付宝支付'): Payment
    {
        return Payment::create(['uuid' => Str::random(8), 'payment' => 'EPay', 'name' => $name, 'config' => ['url' => 'https://pay.test', 'pid' => '1', 'key' => 'a'], 'enable' => true]);
    }

    /** @param callable(): array $pay */
    private function checkout(callable $pay): CheckoutService
    {
        return new class ($pay) extends CheckoutService {
            public function __construct(private $pay)
            {
            }

            protected function gateway(Payment $payment): PaymentService
            {
                $pay = $this->pay;
                return new class ($pay) extends PaymentService {
                    public function __construct(private $pay)
                    {
                    }

                    public function pay($order)
                    {
                        return ($this->pay)();
                    }
                };
            }
        };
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

    public function test_request_payment_counts_success_and_failure_with_gateway_reason(): void
    {
        $payment = $this->payment();
        $ok = $this->checkout(fn () => ['type' => 1, 'data' => 'https://pay.test/submit']);
        $ok->requestPayment($payment, 'order', 1, 'T1', 1, 1000);
        $ok->requestPayment($payment, 'order', 1, 'T1', 1, 1000); // 同一单连点：不重复计
        $ok->requestPayment($payment, 'order', 2, 'T2', 1, 1000);

        $fail = $this->checkout(function () {
            PaymentLinkStats::reason('单笔交易金额[1.00/20.00]');
            throw new ApiException('支付通道暂时不可用，请稍后重试或更换支付方式');
        });
        try {
            $fail->requestPayment($payment, 'order', 3, 'T3', 1, 5000);
            $this->fail('应当把网关错误抛给用户');
        } catch (ApiException $e) {
            $this->assertStringContainsString('支付通道暂时不可用', $e->getMessage());
        }

        $raw = $this->checkout(fn () => throw new \RuntimeException('cURL error 28: Operation timed out'));
        try {
            $raw->requestPayment($payment, 'order', 4, 'T4', 1, 1000);
        } catch (\RuntimeException $e) {
        }

        $day = PaymentLinkStats::day(date('Ymd'))[$payment->id];
        $this->assertSame(2, $day['ok']);
        $this->assertSame(2, $day['fail']);
        $this->assertSame(1, $day['reasons']['单笔限额']['count']);
        $this->assertSame('单笔交易金额[1.00/20.00]', $day['reasons']['单笔限额']['sample']);
        $this->assertSame(1, $day['reasons']['网关连不上']['count'], '插件没留原话时用异常信息归类');
    }

    public function test_reason_does_not_leak_into_the_next_request(): void
    {
        $payment = $this->payment();
        PaymentLinkStats::reason('请使用国内IP');   // 上一个请求留下的（Octane 下静态变量跨请求）
        $fail = $this->checkout(fn () => throw new ApiException('支付通道配置有误'));
        try {
            $fail->requestPayment($payment, 'order', 1, 'T1', 1, 1000);
        } catch (ApiException $e) {
        }
        $reasons = PaymentLinkStats::day(date('Ymd'))[$payment->id]['reasons'];
        $this->assertArrayNotHasKey('限国内IP', $reasons);
        $this->assertArrayHasKey('签名或配置错误', $reasons);
    }

    public function test_categories(): void
    {
        $this->assertSame('无可用通道', PaymentLinkStats::category('失败：未适配到通道，请检查金额是否符合'));
        $this->assertSame('无可用通道', PaymentLinkStats::category('无满足收款规则金额通道'));
        $this->assertSame('限国内IP', PaymentLinkStats::category('请使用国内IP访问'));
        $this->assertSame('通道维护', PaymentLinkStats::category('收银台维护中'));
        $this->assertSame('单号重复', PaymentLinkStats::category('商户交易订单已存在'));
        $this->assertSame('跳转地址不认', PaymentLinkStats::category('跳转地址不认：wxapi.example'));
        $this->assertSame('其他', PaymentLinkStats::category('奇怪的错误'));
    }

    public function test_daily_lines_show_counts_reasons_and_conversion(): void
    {
        $payment = $this->payment('微信支付');
        $now = time();
        foreach (['A', 'B', 'C', 'D'] as $no) {
            PaymentLinkStats::record($payment->id, $no, PaymentLinkStats::OK, '', $now);
        }
        PaymentLinkStats::record($payment->id, 'E', PaymentLinkStats::FAIL, '失败：未适配到通道', $now);
        $user = User::create(['email' => 'u@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32)]);
        $plan = Plan::create(['name' => '月付', 'group_id' => 1, 'show' => true, 'sell' => true, 'renew' => true, 'transfer_enable' => 100, 'prices' => ['monthly' => 10]]);
        Order::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 1000, 'status' => Order::STATUS_COMPLETED,
            'payment_id' => $payment->id, 'paid_at' => $now,
        ]);

        $text = implode("\n", (new PaymentLinkReport())->dailyLines(Carbon::today()));
        $this->assertStringContainsString("#{$payment->id} 微信支付：成功 4、失败 1（失败率 20%），已付 1（转化 25%）", $text);
        $this->assertStringContainsString('无可用通道 1 次', $text);
    }

    public function test_daily_report_command_includes_link_section(): void
    {
        $payment = $this->payment();
        PaymentLinkStats::record($payment->id, 'A', PaymentLinkStats::OK);
        $this->artisan('payment:verify-report', ['--no-send' => true])
            ->expectsOutputToContain('支付通道拉取（成功 / 失败 / 已付）')
            ->assertSuccessful();
    }

    public function test_health_alerts_once_when_most_attempts_fail(): void
    {
        $payment = $this->payment();
        $now = time();
        PaymentLinkStats::record($payment->id, 'A', PaymentLinkStats::OK, '', $now);
        PaymentLinkStats::record($payment->id, 'B', PaymentLinkStats::OK, '', $now);
        foreach (['C', 'D', 'E'] as $no) {
            PaymentLinkStats::record($payment->id, $no, PaymentLinkStats::FAIL, '无满足收款规则金额通道', $now);
        }

        $report = new PaymentLinkReport();
        $this->assertSame(1, $report->checkHealth($now));
        $this->assertSame(0, $report->checkHealth($now + 60), '3 小时内不重复');
        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('拉取 5 次，失败 3 次（60%）', $alerts[0]);
        $this->assertStringContainsString('无可用通道', $alerts[0]);
    }

    public function test_health_stays_quiet_below_thresholds_and_for_disabled_channels(): void
    {
        $payment = $this->payment();
        $now = time();
        PaymentLinkStats::record($payment->id, 'A', PaymentLinkStats::OK, '', $now);
        PaymentLinkStats::record($payment->id, 'B', PaymentLinkStats::OK, '', $now);
        PaymentLinkStats::record($payment->id, 'C', PaymentLinkStats::FAIL, 'x', $now);
        PaymentLinkStats::record($payment->id, 'D', PaymentLinkStats::FAIL, 'x', $now);
        // 4 次里失败 2 次：健康通道（失败率 10%）也有约 5% 的机会碰上，不算异常
        $this->assertSame(0, (new PaymentLinkReport())->checkHealth($now));

        foreach (['E', 'F', 'G'] as $no) {
            PaymentLinkStats::record($payment->id, $no, PaymentLinkStats::FAIL, 'x', $now);
        }
        $payment->update(['enable' => false]);
        $this->assertSame(0, (new PaymentLinkReport())->checkHealth($now), '停用的通道不告警');
        Bus::assertNotDispatched(SendTelegramJob::class);
    }

    public function test_health_alerts_on_a_moderate_failure_rate_once_the_sample_is_large(): void
    {
        $payment = $this->payment();
        $now = time();
        for ($i = 0; $i < 100; $i++) {
            PaymentLinkStats::record($payment->id, "n{$i}", $i < 30 ? PaymentLinkStats::FAIL : PaymentLinkStats::OK, '无满足收款规则金额通道', $now);
        }

        // 以前要失败过半才响；100 次失败 30 次在健康通道上几乎不可能
        $this->assertSame(1, (new PaymentLinkReport())->checkHealth($now));
        $alerts = $this->alerts();
        $this->assertStringContainsString('拉取 100 次，失败 30 次（30%）', $alerts[0]);
        $this->assertStringContainsString('平时不超过 10%', $alerts[0]);
    }

    public function test_health_uses_the_channels_own_failure_rate_when_it_is_usually_flaky(): void
    {
        $payment = $this->payment();
        $now = Carbon::today()->setTime(20, 0)->timestamp;
        // 前 7 天：100 次拉取失败 40 次，这个通道平时就这样
        for ($i = 0; $i < 100; $i++) {
            PaymentLinkStats::record($payment->id, "old{$i}", $i < 40 ? PaymentLinkStats::FAIL : PaymentLinkStats::OK, 'x', $now - 2 * 86400);
        }
        PaymentLinkStats::record($payment->id, 'A', PaymentLinkStats::OK, '', $now);
        PaymentLinkStats::record($payment->id, 'B', PaymentLinkStats::OK, '', $now);
        foreach (['C', 'D', 'E'] as $no) {
            PaymentLinkStats::record($payment->id, $no, PaymentLinkStats::FAIL, 'x', $now);
        }

        // 同样 5 次失败 3 次，在平时失败 10% 的通道上会响（见上面的测试），这里不响
        $this->assertSame(0, (new PaymentLinkReport())->checkHealth($now));
        Bus::assertNotDispatched(SendTelegramJob::class);
    }

    /** 前 7 天：$links 次拉成功，付了 $paid 笔 */
    private function seedBaseline(Payment $payment, int $links, int $paid, int $now): void
    {
        $user = User::create(['email' => 'u@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32)]);
        $plan = Plan::create(['name' => '月付', 'group_id' => 1, 'show' => true, 'sell' => true, 'renew' => true, 'transfer_enable' => 100, 'prices' => ['monthly' => 10]]);
        for ($i = 0; $i < $links; $i++) {
            PaymentLinkStats::record($payment->id, "old{$i}", PaymentLinkStats::OK, '', $now - 2 * 86400);
        }
        for ($i = 0; $i < $paid; $i++) {
            Order::create([
                'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
                'trade_no' => Helper::generateOrderNo(), 'total_amount' => 1000, 'status' => Order::STATUS_COMPLETED,
                'payment_id' => $payment->id, 'paid_at' => $now - 2 * 86400,
            ]);
        }
    }

    /** 最近 2 小时（刚拉的 10 分钟之前）拉成功 $count 次 */
    private function recentLinks(Payment $payment, int $count, int $now): void
    {
        for ($i = 0; $i < $count; $i++) {
            PaymentLinkStats::record($payment->id, "new{$i}", PaymentLinkStats::OK, '', $now - 900 - $i * 60);
        }
    }

    public function test_health_alerts_when_links_are_created_but_nobody_pays(): void
    {
        $payment = $this->payment();
        $now = Carbon::today()->setTime(20, 0)->timestamp;
        $this->seedBaseline($payment, 40, 20, $now); // 转化 50%
        $this->recentLinks($payment, 8, $now);       // 0.5⁸ ≈ 0.4%

        $this->assertSame(1, (new PaymentLinkReport())->checkHealth($now));
        $alerts = $this->alerts();
        $this->assertStringContainsString('拉到链接却没人付款', $alerts[0]);
        $this->assertStringContainsString('近 7 天转化 50%', $alerts[0]);
    }

    public function test_unpaid_alert_needs_more_links_on_a_low_conversion_channel(): void
    {
        $payment = $this->payment();
        $now = Carbon::today()->setTime(20, 0)->timestamp;
        $this->seedBaseline($payment, 50, 10, $now); // 转化 20%

        // 以前 6 个链接没人付就响；转化 20% 的通道健康时也有 0.8⁶ ≈ 26% 的机会这样
        $this->recentLinks($payment, 6, $now);
        $this->assertSame(0, (new PaymentLinkReport())->checkHealth($now));
        Bus::assertNotDispatched(SendTelegramJob::class);

        // 21 个都没人付：0.8²¹ ≈ 0.9%，低于 1%
        $this->recentLinks($payment, 21, $now);
        $this->assertSame(1, (new PaymentLinkReport())->checkHealth($now));
        $this->assertStringContainsString('最近 2 小时拉成功 21 次', $this->alerts()[0]);
    }

    public function test_unpaid_alert_stays_quiet_when_someone_paid_recently(): void
    {
        $payment = $this->payment();
        $now = Carbon::today()->setTime(20, 0)->timestamp;
        $this->seedBaseline($payment, 40, 20, $now);
        $this->recentLinks($payment, 10, $now);
        Order::create([
            'user_id' => User::where('email', 'u@example.test')->value('id'), 'plan_id' => Plan::value('id'),
            'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE, 'trade_no' => Helper::generateOrderNo(),
            'total_amount' => 1000, 'status' => Order::STATUS_COMPLETED, 'payment_id' => $payment->id, 'paid_at' => $now - 1200,
        ]);

        $this->assertSame(0, (new PaymentLinkReport())->checkHealth($now));
    }
}
