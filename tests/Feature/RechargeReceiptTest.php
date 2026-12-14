<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\BillingDocument;
use App\Models\Payment;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Services\Billing\BillingArchive;
use App\Services\Billing\BillingDocumentService;
use App\Services\Recharge\RechargeService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 余额充值到账后开收据：与套餐订单收据同一套（kind = receipt、状态 paid、能下载 PDF、发邮件），
 * 金额 = 充值 + 支付手续费，付款时间取到账时间；列表里挂充值单号，订单页据此显示「下载收据」。
 * 每张充值单至多一份；没到账的不开；旧单可用 billing:recharge-receipts 补开（默认不发邮件）。
 */
class RechargeReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Storage::fake('local');
        Bus::fake([SendTelegramJob::class]);
        config(['v2board.email_verify_nudge_enable' => 0]);
    }

    private function user(): User
    {
        return User::create([
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'balance' => 0, 'transfer_enable' => 0,
        ]);
    }

    private function payment(): Payment
    {
        return Payment::create([
            'uuid' => Str::random(8), 'payment' => 'EPay', 'name' => '微信支付',
            'config' => ['url' => 'https://pay.test', 'pid' => '1001', 'key' => 'k1'], 'enable' => true,
            'handling_fee_percent' => 4,
        ]);
    }

    /** ¥50 充值 + ¥2 手续费，付 ¥52（与 #6468 那一笔同样的结构） */
    private function recharge(User $user, Payment $payment, array $attributes = []): RechargeOrder
    {
        return RechargeOrder::create($attributes + [
            'user_id' => $user->id, 'trade_no' => Helper::generateOrderNo(), 'deposit_amount' => 5000,
            'bonus_amount' => 0, 'total_credit' => 5000, 'pay_amount' => 5200, 'handling_amount' => 200,
            'payment_id' => $payment->id, 'payment_method' => 'EPay', 'status' => RechargeOrder::STATUS_PENDING,
        ]);
    }

    private function sent()
    {
        return app('mailer')->getSymfonyTransport()->messages();
    }

    public function test_a_credited_recharge_gets_one_receipt_with_amount_fee_and_paid_time(): void
    {
        $user = $this->user();
        $recharge = $this->recharge($user, $this->payment());

        $this->assertSame('credited', app(RechargeService::class)->confirmByAdmin($recharge, null));
        $recharge->refresh();
        $this->assertSame(5000, (int) $user->fresh()->balance);

        $doc = BillingDocument::sole();
        $this->assertSame([BillingDocument::KIND_RECEIPT, (int) $recharge->id, null, 5200, (int) $user->id],
            [$doc->kind, $doc->recharge_id, $doc->order_id, (int) $doc->amount, (int) $doc->user_id]);
        $this->assertStringStartsWith('RC-', $doc->doc_no);
        $this->assertNotNull($doc->sent_at, '像订单收据一样发了邮件');
        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString($doc->doc_no, $this->sent()->first()->getOriginalMessage()->getSubject());

        $data = $doc->payload;
        $this->assertSame((string) $recharge->trade_no, $data['trade_no']);
        $this->assertSame('余额充值', $data['order_type']);
        $this->assertSame('账户余额充值', $data['items'][0]['name']);
        $this->assertSame(5000, $data['items'][0]['amount']);
        $this->assertSame([5000, 200], array_column($data['totals'], 'amount'));
        $this->assertSame(5200, $data['total']);
        $this->assertSame(5200, $data['payments'][0]['amount']);
        $this->assertSame('微信支付', $data['payment_method']);
        $this->assertSame(0, $data['balance_due']);
        $this->assertSame(
            BillingDocumentService::withLocale(fn () => app(BillingDocumentService::class)->rechargeReceipt($recharge))['paid_at'],
            $data['paid_at']
        );
        $this->assertStringContainsString(date('Y', (int) $recharge->paid_at), $data['paid_at']);

        // PDF 正文（mPDF 压缩了内容流，这里断言喂给它的 HTML）
        $html = view('billing.pdf.document', $data + ['logo_data' => null])->render();
        foreach (['收据', '账户余额充值', '¥50.00', '¥2.00', '¥52.00', (string) $recharge->trade_no, '已付款'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        // 重复确认 / 重复派发不会再开、再发
        app(RechargeService::class)->confirmByAdmin($recharge->fresh(), null);
        \App\Jobs\SendBillingMailJob::dispatchRecharge($recharge);
        $this->assertSame(1, BillingDocument::count());
        $this->assertCount(1, $this->sent());
    }

    public function test_bonus_is_shown_but_not_counted_as_paid(): void
    {
        $user = $this->user();
        $recharge = $this->recharge($user, $this->payment(), [
            'deposit_amount' => 10000, 'bonus_amount' => 1000, 'total_credit' => 11000,
            'pay_amount' => 10000, 'handling_amount' => null,
        ]);
        app(RechargeService::class)->confirmByAdmin($recharge, null);

        $data = BillingDocument::sole()->payload;
        $this->assertSame(10000, $data['total']);
        $this->assertSame([10000], array_column($data['totals'], 'amount'), '没有手续费就不列手续费行');
        $this->assertSame(['充值赠送 ¥10.00，共入账 ¥110.00'], $data['items'][0]['details']);
    }

    public function test_user_list_links_the_receipt_to_the_recharge_and_it_downloads(): void
    {
        $user = $this->user();
        $recharge = $this->recharge($user, $this->payment());
        app(RechargeService::class)->confirmByAdmin($recharge, null);
        $doc = BillingDocument::sole();

        Sanctum::actingAs($user);
        $list = $this->getJson('/api/v1/user/billing/documents')->assertStatus(200)->json('data');
        $this->assertCount(1, $list);
        $this->assertSame([BillingDocument::KIND_RECEIPT, 'paid', 5200, $doc->doc_no, (string) $recharge->trade_no, BillingDocument::TYPE_RECHARGE],
            [$list[0]['kind'], $list[0]['status'], $list[0]['amount'], $list[0]['doc_no'], $list[0]['order_trade_no'], $list[0]['type']]);

        $resp = $this->get($list[0]['download_path'])->assertStatus(200);
        $resp->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $resp->getContent());
    }

    public function test_pending_recharges_get_no_receipt_and_the_switch_turns_it_off(): void
    {
        $user = $this->user();
        $recharge = $this->recharge($user, $this->payment());
        $this->assertNull(app(BillingDocumentService::class)->rechargeReceipt($recharge));

        admin_setting(['billing_receipt_enable' => 0]);
        app(RechargeService::class)->confirmByAdmin($recharge, null);
        $this->assertSame(0, BillingDocument::count());
        $this->assertCount(0, $this->sent());
    }

    public function test_backfill_command_stores_receipts_for_old_recharges_without_mailing(): void
    {
        $user = $this->user();
        $payment = $this->payment();
        $old = $this->recharge($user, $payment, ['status' => RechargeOrder::STATUS_COMPLETED, 'paid_at' => strtotime('2026-12-14 15:00:05')]);
        $pending = $this->recharge($user, $payment);

        $this->artisan('billing:recharge-receipts', ['--id' => [$old->trade_no]])->assertSuccessful();
        $doc = BillingDocument::sole();
        $this->assertSame((int) $old->id, $doc->recharge_id);
        $this->assertNull($doc->sent_at);
        $this->assertCount(0, $this->sent());
        $this->assertStringContainsString('2026', $doc->payload['paid_at']);

        // 再跑一次不重复开；待支付的不开
        $this->artisan('billing:recharge-receipts')->assertSuccessful();
        $this->assertSame(1, BillingDocument::count());
        $this->assertSame(0, BillingDocument::where('recharge_id', $pending->id)->count());

        // 后台重发照快照发出
        $admin = User::create(['email' => 'admin@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'is_admin' => 1]);
        Sanctum::actingAs($admin, ['admin']);
        $path = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $rows = $this->getJson($path . '/billing/document/fetch')->assertStatus(200)->json('data');
        $this->assertSame([(int) $old->id, (string) $old->trade_no], [$rows[0]['recharge_id'], $rows[0]['order_trade_no']]);
        $this->postJson($path . '/billing/document/resend', ['id' => $doc->id])->assertStatus(200);
        $this->assertCount(1, $this->sent());
        $this->assertNotNull($doc->fresh()->sent_at);
    }

    public function test_snapshot_is_rebuilt_from_the_recharge_when_missing(): void
    {
        $user = $this->user();
        $recharge = $this->recharge($user, $this->payment(), ['status' => RechargeOrder::STATUS_COMPLETED, 'paid_at' => time()]);
        $docs = app(BillingDocumentService::class);
        $data = BillingDocumentService::withLocale(fn () => $docs->rechargeReceipt($recharge));
        $doc = app(BillingArchive::class)->storeRecharge($recharge, $data);
        $this->assertSame(5200, app(BillingArchive::class)->rebuildData($doc, $docs)['total']);
    }
}
