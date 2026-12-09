<?php

namespace Tests\Feature;

use App\Jobs\FetchRefundApiTradeNoJob;
use App\Jobs\SendTelegramJob;
use App\Models\AccountDeletion;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\RefundQr;
use App\Models\RefundRequest;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\AccountDeletion\AccountDeletionService;
use App\Services\EmailVerification;
use App\Services\OrderService;
use App\Services\Refund\RefundQrImage;
use App\Services\Refund\RefundQrRetention;
use App\Services\Refund\RefundQrStorage;
use App\Services\Refund\RefundService;
use App\Utils\Helper;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * 收款码放私有 S3 桶（docs/self-service-refund.md「收款码」）：库里只留 key，后台和机器人经后端取图，
 * 申请没成不留对象，老图能搬进桶，用完按保留期删。桶用内存里的假 S3 代替。
 */
class RefundQrObjectStorageTest extends TestCase
{
    use RefreshDatabase;

    private const BOT_TOKEN = 'test-refund-bot-token-0123456789abcdefghij';
    private const PASSWORD = 'secret-pass-123';
    private const DAY = 86400;

    private Plan $plan;
    private Payment $payment;

    /** @var array<string,string> 假桶：路径 → 内容 */
    private array $objects = [];
    /** @var list<string> 收到的请求：「方法 路径」 */
    private array $calls = [];
    private bool $bucketDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Cache::flush();
        Bus::fake([SendTelegramJob::class, FetchRefundApiTradeNoJob::class]);
        config(['v2board.email_verify_nudge_enable' => 0]);
        EmailVerification::$dnsResolver = fn (string $domain) => true;
        $group = new ServerGroup();
        $group->name = '基础';
        $group->save();
        $this->plan = Plan::create([
            'name' => '标准套餐', 'group_id' => $group->id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => null, 'reset_traffic_method' => 1,
            'prices' => ['monthly' => 20],
        ]);
        $this->payment = Payment::create([
            'uuid' => Str::random(8), 'payment' => 'EPay', 'name' => '支付宝', 'enable' => true,
            'config' => ['url' => 'https://gateway.test', 'pid' => '1', 'key' => 'k'],
        ]);
        admin_setting(['refund_enable' => 1, 'refund_traffic_limit_mb' => 1024, 'refund_window_hours' => 48, 'refund_bot_token' => self::BOT_TOKEN]);
    }

    protected function tearDown(): void
    {
        EmailVerification::$dnsResolver = null;
        parent::tearDown();
    }

    // ───────────────────────── 工具 ─────────────────────────

    /** 把收款码存储换成接着假桶的 S3 */
    private function useBucket(): void
    {
        $handler = function (RequestInterface $request) {
            $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AKTEST/', $request->getHeaderLine('authorization'));
            $path = rawurldecode($request->getUri()->getPath());
            $this->calls[] = $request->getMethod() . ' ' . $path;
            if ($this->bucketDown) {
                return Create::promiseFor(new Response(503, [], '<Error><Code>ServiceUnavailable</Code></Error>'));
            }
            return Create::promiseFor(match ($request->getMethod()) {
                'PUT' => $this->storeObject($path, (string) $request->getBody()),
                'GET' => isset($this->objects[$path])
                    ? new Response(200, ['Content-Type' => 'image/jpeg'], $this->objects[$path])
                    : new Response(404, [], '<Error><Code>NoSuchKey</Code></Error>'),
                'DELETE' => $this->removeObject($path),
                default => new Response(405),
            });
        };
        $this->app->instance(RefundQrStorage::class, new RefundQrStorage([
            'endpoint' => 'https://acct.r2.cloudflarestorage.com',
            'bucket' => 'refund-qr-test',
            'access_key' => 'AKTEST',
            'secret_key' => 'secret',
            'region' => 'auto',
            'prefix' => 'refund-qr',
        ], new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false])));
    }

    private function storeObject(string $path, string $body): Response
    {
        $this->objects[$path] = $body;
        return new Response(200);
    }

    private function removeObject(string $path): Response
    {
        unset($this->objects[$path]);
        return new Response(204);
    }

    private function objectFor(RefundQr $qr): ?string
    {
        return $this->objects['/refund-qr-test/' . $qr->object_key] ?? null;
    }

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => Hash::make(self::PASSWORD),
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => null, 'group_id' => null, 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
            'expired_at' => null, 'remind_expire' => 1, 'remind_traffic' => 0,
        ]);
    }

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

    private function qrDataUrl(): string
    {
        $image = imagecreatetruecolor(300, 300);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 20, 20, 80, 80, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    private function qr(): RefundQrImage
    {
        return RefundQrImage::fromInput($this->qrDataUrl());
    }

    private function refundFor(?User $user = null): RefundRequest
    {
        $user ??= $this->user();
        return (new RefundService())->request($user->fresh(), $this->paidOrder($user), qr: $this->qr());
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    private function bot(string $path, array $data = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . self::BOT_TOKEN])->json('GET', '/api/v2/refund-bot' . $path, $data);
    }

    /** 退款单直接改成结束状态（状态流转本身在 SelfServiceRefundTest 里测） */
    private function close(RefundRequest $refund, string $status, int $resolvedAt): void
    {
        RefundRequest::where('id', $refund->id)->update(['status' => $status, 'resolved_at' => $resolvedAt]);
    }

    // ───────────────────────── 用例 ─────────────────────────

    public function test_without_bucket_settings_images_stay_in_the_database_as_before(): void
    {
        $this->assertSame(RefundQrStorage::DRIVER_DB, RefundQrStorage::make()->driver());
        $refund = $this->refundFor();
        $qr = RefundQr::find($refund->id);
        $this->assertNull($qr->object_key);
        $this->assertNotNull($qr->data);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($qr->binary())[2]);
        $this->assertArrayNotHasKey('data', $qr->toArray(), '序列化时不带 base64');
    }

    public function test_storage_follows_the_ticket_attachment_bucket(): void
    {
        $s3 = [
            'ticket_attachment_s3_endpoint' => 'https://acct.r2.cloudflarestorage.com/',
            'ticket_attachment_s3_bucket' => 'tickets',
            'ticket_attachment_s3_access_key' => 'AK',
            'ticket_attachment_s3_secret_key' => 'SK',
            'ticket_attachment_s3_prefix' => 'ticket-attachments',
        ];
        // 附件存本地：收款码存库里，哪怕 S3 那几项填着
        admin_setting($s3 + ['ticket_attachment_driver' => 'local']);
        $this->assertSame(RefundQrStorage::DRIVER_DB, (new RefundQrStorage())->driver());

        // 附件用 S3：同一个桶、同一套密钥，前缀换成收款码自己的
        admin_setting(['ticket_attachment_driver' => 's3']);
        $info = (new RefundQrStorage())->describe();
        $this->assertSame(['driver' => 's3', 'endpoint' => 'acct.r2.cloudflarestorage.com', 'bucket' => 'tickets', 'prefix' => 'refund-qr', 'region' => 'auto', 'public' => false], $info);
        $this->artisan('refund:qr-storage')->expectsOutputToContain('工单附件的 S3 桶 tickets')->doesntExpectOutputToContain('对外可读')->assertExitCode(0);

        // 附件配了公开访问地址：提示桶是公开的
        admin_setting(['ticket_attachment_s3_public_url' => 'https://cdn.example.test']);
        $this->assertTrue((new RefundQrStorage())->describe()['public']);
        $this->artisan('refund:qr-storage')->expectsOutputToContain('对外可读')->assertExitCode(0);

        // 密钥没填全：存库里
        admin_setting(['ticket_attachment_s3_secret_key' => '']);
        $this->assertSame(RefundQrStorage::DRIVER_DB, (new RefundQrStorage())->driver());
    }

    public function test_application_puts_the_image_in_the_bucket_and_panel_and_bot_read_it_through_the_backend(): void
    {
        $this->useBucket();
        $user = $this->user();
        $order = $this->paidOrder($user);
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->qrDataUrl()])
            ->assertOk()->json('data.id');

        $qr = RefundQr::find($id);
        $this->assertNull($qr->data, '库里不再有图');
        $this->assertMatchesRegularExpression('#^refund-qr/\d{4}/\d{2}/[0-9a-f-]{36}\.enc$#', $qr->object_key, 'key 是随机的，不含单号和用户');
        // 桶里是密文：附件桶是公开的，拿到地址也只能下到乱码
        $sealed = $this->objectFor($qr);
        $this->assertNotNull($sealed);
        $this->assertStringStartsWith('XQR1', $sealed);
        $this->assertFalse(@getimagesizefromstring($sealed));
        $stored = RefundQrStorage::make()->get($qr->object_key);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($stored)[2]);
        $this->assertSame(strlen($stored), $qr->bytes);
        $this->assertStringNotContainsString(substr($stored, 100, 64), $sealed);

        // 后台：详情只说有没有，图经后端转成 data URL
        $admin = $this->user(['is_admin' => 1]);
        Sanctum::actingAs($admin, ['admin']);
        $this->getJson($this->adminPath('/refund/detail?id=' . $id))->assertOk()
            ->assertJsonPath('data.has_qr', true)->assertJsonPath('data.qr_purged_at', null);
        $dataUrl = $this->getJson($this->adminPath('/refund/qr?id=' . $id))->assertOk()->json('data.data_url');
        $this->assertSame('data:image/jpeg;base64,' . base64_encode($stored), $dataUrl);

        // 机器人：交到群里之后取原始字节
        RefundRequest::where('id', $id)->update(['locked_at' => time()]);
        $this->assertSame($stored, $this->bot('/qr', ['id' => $id])->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent());

        // 密文绑定 key：挪到别的 key 下、或被改过，都解不开
        $this->objects['/refund-qr-test/refund-qr/moved.enc'] = $sealed;
        try {
            RefundQrStorage::make()->get('refund-qr/moved.enc');
            $this->fail('挪了位置的密文不该解得开');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('解不开', $e->getMessage());
        }
        $this->objects['/refund-qr-test/' . $qr->object_key] = substr($sealed, 0, -1) . chr(ord(substr($sealed, -1)) ^ 1);
        $this->getJson($this->adminPath('/refund/qr?id=' . $id))->assertStatus(500);
        $this->objects['/refund-qr-test/' . $qr->object_key] = $sealed;

        // 桶暂时连不上：后台提示稍后再试，机器人拿到 503（它会改发纯文字卡片），都不会把别的东西当图
        $this->bucketDown = true;
        $this->getJson($this->adminPath('/refund/qr?id=' . $id))->assertStatus(500);
        $this->bot('/qr', ['id' => $id])->assertStatus(503)->assertJsonPath('error.reason', 'unavailable');
        $this->assertTrue(RefundQr::availableFor($id), '取不到不等于没有');
    }

    public function test_bucket_outage_refuses_the_application_and_leaves_the_account_untouched(): void
    {
        $this->useBucket();
        $this->bucketDown = true;
        $user = $this->user();
        $order = $this->paidOrder($user);
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->qrDataUrl()])
            ->assertStatus(400)->assertJsonPath('data.reason', 'qr_upload_failed');

        $this->assertSame(0, RefundRequest::count());
        $this->assertSame($this->plan->id, (int) $user->fresh()->plan_id, '套餐没有被停用');
        $this->assertSame(['PUT', 'PUT'], array_map(fn ($c) => explode(' ', $c)[0], $this->calls), '重试一次');
    }

    public function test_failed_application_does_not_leave_the_object_behind(): void
    {
        $this->useBucket();
        $user = $this->user();
        $order = $this->paidOrder($user);
        admin_setting(['refund_window_hours' => 1]);
        $order->update(['paid_at' => time() - 7200]);

        Sanctum::actingAs($user);
        $this->postJson('/api/v1/user/refund/apply', ['trade_no' => $order->trade_no, 'qr_code' => $this->qrDataUrl()])
            ->assertStatus(400)->assertJsonPath('data.reason', 'window_passed');
        $this->assertSame([], $this->objects);
        $this->assertSame(0, RefundQr::count());
    }

    public function test_migrate_moves_database_images_into_the_bucket(): void
    {
        // 老版本：图在库里
        $first = $this->refundFor();
        $second = $this->refundFor();
        $original = RefundQr::find($first->id)->binary();
        $this->close($second, RefundRequest::STATUS_CANCELLED, time());

        $this->useBucket();
        $this->artisan('refund:qr-storage', ['--migrate' => true, '--dry-run' => true])->assertExitCode(0);
        $this->assertSame([], $this->objects, 'dry-run 不动');
        $this->assertNotNull(RefundQr::find($first->id)->data);

        $this->artisan('refund:qr-storage', ['--migrate' => true])
            ->expectsOutputToContain('到期的先删掉 1 张')
            ->expectsOutputToContain('搬进 S3 1 张')
            ->expectsOutputToContain('数据库里 0 张，S3 里 1 张，已删除 1 张')
            ->assertExitCode(0);

        $moved = RefundQr::find($first->id);
        $this->assertNull($moved->data);
        $this->assertNotSame($original, $this->objectFor($moved), '桶里是密文');
        $this->assertSame($original, RefundQrStorage::make()->get($moved->object_key));
        $this->assertSame($original, $moved->binary());
        $this->assertCount(1, $this->objects);
        $cancelled = RefundQr::find($second->id);
        $this->assertNotNull($cancelled->purged_at);
        $this->assertNull($cancelled->data);

        // 再跑一次没事可做
        $this->artisan('refund:qr-storage', ['--migrate' => true])->expectsOutputToContain('已经没有要搬的')->assertExitCode(0);
    }

    public function test_migrate_keeps_the_database_copy_when_the_bucket_fails(): void
    {
        $refund = $this->refundFor();
        $this->useBucket();
        $this->bucketDown = true;
        $this->artisan('refund:qr-storage', ['--migrate' => true])->expectsOutputToContain('没搬成 1 张')->assertExitCode(1);
        $qr = RefundQr::find($refund->id);
        $this->assertNull($qr->object_key);
        $this->assertNotNull($qr->data);
    }

    public function test_probe_checks_write_read_delete(): void
    {
        $this->artisan('refund:qr-storage', ['--probe' => true])->expectsOutputToContain('工单附件没有用 S3')->assertExitCode(1);
        $this->useBucket();
        $this->artisan('refund:qr-storage', ['--probe' => true])->expectsOutputToContain('S3 检查通过')->assertExitCode(0);
        $this->assertSame([], $this->objects, '探针对象删掉了');
        $this->bucketDown = true;
        $this->artisan('refund:qr-storage', ['--probe' => true])->expectsOutputToContain('S3 检查没通过')->assertExitCode(1);
    }

    public function test_prune_deletes_images_that_are_no_longer_needed(): void
    {
        config(['refund.qr.retention_days' => 30]);
        $this->useBucket();
        $now = time();

        $open = $this->refundFor();
        $recent = $this->refundFor();
        $this->close($recent, RefundRequest::STATUS_REFUNDED, $now - 29 * self::DAY);
        $old = $this->refundFor();
        $this->close($old, RefundRequest::STATUS_REFUNDED, $now - 31 * self::DAY);
        $oldRejected = $this->refundFor();
        $this->close($oldRejected, RefundRequest::STATUS_REJECTED, $now - 31 * self::DAY);
        $cancelled = $this->refundFor();
        $this->close($cancelled, RefundRequest::STATUS_CANCELLED, $now);
        $deletedUser = $this->user();
        $gone = $this->refundFor($deletedUser);
        $this->close($gone, RefundRequest::STATUS_REJECTED, $now);
        User::where('id', $deletedUser->id)->update(['account_deleted_at' => $now]);
        $orphan = $this->refundFor();
        RefundRequest::where('id', $orphan->id)->delete();
        $this->assertCount(7, $this->objects);

        $this->artisan('refund:prune-qr', ['--dry-run' => true])->expectsOutputToContain('[dry-run] 删除收款码 5 张')->assertExitCode(0);
        $this->assertCount(7, $this->objects);

        $this->artisan('refund:prune-qr')->expectsOutputToContain('删除收款码 5 张')->assertExitCode(0);
        $kept = [$open->id, $recent->id];
        foreach ([$open, $recent, $old, $oldRejected, $cancelled, $gone, $orphan] as $refund) {
            $qr = RefundQr::find($refund->id);
            $keep = in_array($refund->id, $kept, true);
            $this->assertSame($keep, $qr->purged_at === null, "退款单 {$refund->id}");
            $this->assertSame($keep, $this->objectFor($qr) !== null, "退款单 {$refund->id} 的对象");
        }

        // 删掉之后：后台说「已删除」，机器人 404，再跑一次没事做
        $admin = $this->user(['is_admin' => 1]);
        Sanctum::actingAs($admin, ['admin']);
        $this->getJson($this->adminPath('/refund/detail?id=' . $old->id))->assertOk()
            ->assertJsonPath('data.has_qr', false)->assertJsonPath('data.qr_purged_at', RefundQr::find($old->id)->purged_at);
        $this->assertStringContainsString('按保留期删除', $this->getJson($this->adminPath('/refund/qr?id=' . $old->id))->assertStatus(400)->json('message'));
        RefundRequest::where('id', $old->id)->update(['locked_at' => $now, 'amount_cash' => 2000]);
        $this->bot('/qr', ['id' => $old->id])->assertStatus(404);
        $this->assertSame(['purged' => 0, 'failed' => 0], RefundQrRetention::prune(time()));
    }

    public function test_prune_retries_tomorrow_when_the_bucket_is_down(): void
    {
        $this->useBucket();
        $refund = $this->refundFor();
        $this->close($refund, RefundRequest::STATUS_CANCELLED, time());
        $this->bucketDown = true;
        $this->artisan('refund:prune-qr')->expectsOutputToContain('1 张没删掉，明天再试')->assertExitCode(0);
        $this->assertNull(RefundQr::find($refund->id)->purged_at);
        $this->bucketDown = false;
        $this->artisan('refund:prune-qr')->expectsOutputToContain('删除收款码 1 张')->assertExitCode(0);
        $this->assertSame([], $this->objects);
    }

    public function test_account_deletion_removes_the_users_payment_codes_right_away(): void
    {
        admin_setting(['account_deletion_enable' => 1]);
        $this->useBucket();
        $user = $this->user();
        $refund = $this->refundFor($user);
        $this->close($refund, RefundRequest::STATUS_REJECTED, time());
        $other = $this->refundFor();

        Sanctum::actingAs($user->fresh());
        $this->postJson('/api/v1/user/account-deletion/apply', [
            'method' => 'password', 'password' => self::PASSWORD, 'agree_terms' => true, 'terms_version' => '2026-12-09',
        ])->assertOk();
        $deletion = AccountDeletion::firstOrFail();
        AccountDeletion::where('id', $deletion->id)->update(['due_at' => time() - 1]);
        User::where('id', $user->id)->update(['deletion_due_at' => time() - 1]);

        $this->assertSame([$deletion->id], (new AccountDeletionService())->run(time())['completed']);
        $this->assertNotNull(RefundQr::find($refund->id)->purged_at);
        $this->assertNull($this->objectFor(RefundQr::find($refund->id)));
        $this->assertNull(RefundQr::find($other->id)->purged_at, '别人的不动');
        $this->assertNotNull($this->objectFor(RefundQr::find($other->id)));
    }
}
