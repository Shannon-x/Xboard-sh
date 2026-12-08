<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\AccountDeletion;
use App\Models\BalanceLog;
use App\Models\Coupon;
use App\Models\InviteCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\ServerGroup;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AccountDeletion\AccountDeletionService;
use App\Services\AccountDeletion\ReturningUser;
use App\Services\Commission\InviteDiscount;
use App\Services\CouponService;
use App\Services\EmailVerification;
use App\Services\EnforcedUserPurge;
use App\Services\OrderService;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 用户自助注销：申请（密码或邮箱验证码）→ 冷静期（套餐停用、订阅失效、只能看进度和撤回）→
 * 期满自动执行（证据存档 + 匿名化，邮箱释放可重新注册）→ 保留期满自动清除。
 */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'secret-pass-123';
    private const DAY = 86400;

    private Plan $plan;
    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Cache::flush();
        Bus::fake([SendTelegramJob::class]);
        config(['v2board.email_verify_nudge_enable' => 0, 'v2board.app_name' => '苏菲家宽', 'v2board.email_template' => 'editorial']);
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
        admin_setting(['account_deletion_enable' => 1]);
    }

    protected function tearDown(): void
    {
        EmailVerification::$dnsResolver = null;
        parent::tearDown();
    }

    // ───────────────────────── 工具 ─────────────────────────

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => Hash::make(self::PASSWORD),
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => null, 'group_id' => null, 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
            'expired_at' => null, 'remind_expire' => 1, 'remind_traffic' => 1,
        ]);
    }

    /** 有套餐的用户：走真实开通流程 */
    private function subscriber(array $attributes = []): User
    {
        $user = $this->user($attributes);
        $this->paidOrder($user);
        return $user->fresh();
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

    private function apply(array $data = [])
    {
        return $this->postJson('/api/v1/user/account-deletion/apply', $data + [
            'method' => 'password', 'password' => self::PASSWORD, 'agree_terms' => true, 'terms_version' => '2026-12-09',
        ]);
    }

    /** 让冷静期到点（服务里用的是 time()） */
    private function due(AccountDeletion $deletion): void
    {
        AccountDeletion::where('id', $deletion->id)->update(['due_at' => time() - 1]);
        User::where('id', $deletion->user_id)->update(['deletion_due_at' => time() - 1]);
    }

    private function subjects(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()
            ->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();
    }

    private function recipients(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()
            ->map(fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress())->all();
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    // ───────────────────────── 申请 ─────────────────────────

    public function test_status_lists_policy_blockers_and_what_will_be_forfeited(): void
    {
        $user = $this->subscriber(['balance' => 1234, 'commission_balance' => 500]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/user/account-deletion/status')->assertOk()
            ->assertJsonPath('data.policy.enabled', true)
            ->assertJsonPath('data.policy.cooling_days', 7)
            ->assertJsonPath('data.policy.retention_days', 1095)
            ->assertJsonPath('data.blockers', [])
            ->assertJsonPath('data.forfeit.balance', 1234)
            ->assertJsonPath('data.forfeit.commission_balance', 500)
            ->assertJsonPath('data.request', null);

        admin_setting(['account_deletion_enable' => 0]);
        $this->getJson('/api/v1/user/account-deletion/status')->assertJsonPath('data.blockers', ['disabled']);
        $this->apply()->assertStatus(400)->assertJsonPath('data.reason', 'disabled');
    }

    public function test_guest_config_only_advertises_when_enabled(): void
    {
        $this->getJson('/api/v1/guest/comm/config')->assertOk()
            ->assertJsonPath('data.account_deletion_enable', 1)
            ->assertJsonPath('data.account_deletion_cooling_days', 7)
            ->assertJsonPath('data.account_deletion_retention_days', 1095);
        admin_setting(['account_deletion_enable' => 0]);
        $data = $this->getJson('/api/v1/guest/comm/config')->json('data');
        $this->assertSame(0, $data['account_deletion_enable']);
        $this->assertArrayNotHasKey('account_deletion_retention_days', $data);
    }

    public function test_applying_freezes_the_plan_and_locks_the_panel_until_cancelled(): void
    {
        $user = $this->subscriber(['auto_renew' => 1]);
        $before = $user->only(['plan_id', 'group_id', 'transfer_enable', 'expired_at', 'u', 'd', 'token', 'uuid']);
        $this->assertNotNull($before['plan_id']);
        Sanctum::actingAs($user);

        $res = $this->apply(['reason' => 'too_expensive', 'reason_text' => '太贵了'])->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.can_cancel', true);
        $this->assertEqualsWithDelta(time() + 7 * self::DAY, $res->json('data.due_at'), 5);

        $user->refresh();
        $this->assertNull($user->plan_id, '套餐立刻停用');
        $this->assertNull($user->group_id);
        $this->assertSame(0, (int) $user->transfer_enable);
        $this->assertSame(0, (int) $user->auto_renew);
        $this->assertNotNull($user->deletion_due_at);
        $this->assertSame($before['token'], $user->token, '冷静期里不换令牌：撤回后原订阅链接接着能用');

        $deletion = AccountDeletion::firstOrFail();
        $this->assertSame($user->email, $deletion->email);
        $this->assertSame('password', $deletion->verify_method);
        $this->assertSame('2026-12-09', $deletion->terms_version);
        $this->assertSame('too_expensive', $deletion->reason);
        $this->assertSame($before['plan_id'], $deletion->freeze_snapshot['plan_id']);
        $this->assertSame(1095, $deletion->meta['rules']['retention_days']);
        $this->assertContains('注销申请已受理 - 苏菲家宽', $this->subjects());

        // 订阅链接失效；面板只放行注销进度 / 撤回 / 个人信息，其余 423（不是 401/403，前端不会把人踢回登录页）
        $this->get('/api/v1/client/subscribe?token=' . $user->token)->assertStatus(403);
        $this->getJson('/api/v1/user/info')->assertOk()->assertJsonPath('data.deletion_due_at', $user->deletion_due_at);
        $this->getJson('/api/v1/user/account-deletion/status')->assertOk()->assertJsonPath('data.request.status', 'pending');
        $this->getJson('/api/v1/user/getSubscribe')->assertStatus(423);
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $this->plan->id, 'period' => 'monthly'])->assertStatus(423);
        $this->apply()->assertStatus(423);

        // 撤回：套餐照申请前恢复，订阅链接恢复
        $this->postJson('/api/v1/user/account-deletion/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $user->refresh();
        foreach (['plan_id', 'group_id', 'transfer_enable', 'expired_at', 'u', 'd', 'token', 'uuid'] as $field) {
            $this->assertEquals($before[$field], $user->{$field}, $field);
        }
        $this->assertSame(1, (int) $user->auto_renew);
        $this->assertNull($user->deletion_due_at);
        $this->getJson('/api/v1/user/getSubscribe')->assertOk();
        $this->assertContains('注销申请已撤回 - 苏菲家宽', $this->subjects());
        $this->postJson('/api/v1/user/account-deletion/cancel')->assertStatus(400)->assertJsonPath('data.reason', 'not_found');
    }

    public function test_cancel_keeps_plan_changes_an_admin_made_during_cooling(): void
    {
        $user = $this->subscriber();
        Sanctum::actingAs($user);
        $this->apply()->assertOk();
        User::where('id', $user->id)->update(['plan_id' => $this->plan->id, 'group_id' => $this->plan->group_id, 'transfer_enable' => 5]);

        $this->postJson('/api/v1/user/account-deletion/cancel')->assertOk();
        $this->assertSame(5, (int) $user->fresh()->transfer_enable, '后台在冷静期里改过的不拿旧快照覆盖');
        $this->assertContains('restore_skipped', AccountDeletion::first()->meta['warnings']);
    }

    public function test_verification_by_password_or_email_code(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->apply(['password' => 'wrong'])->assertStatus(400)->assertJsonPath('data.reason', 'password_wrong');
        $this->apply(['method' => 'email_code', 'email_code' => '123456'])->assertStatus(400)->assertJsonPath('data.reason', 'code_wrong');
        $this->apply(['agree_terms' => false])->assertStatus(400)->assertJsonPath('data.reason', 'terms_unconfirmed');

        $this->postJson('/api/v1/user/account-deletion/send-code')->assertOk();
        $this->postJson('/api/v1/user/account-deletion/send-code')->assertStatus(400)->assertJsonPath('data.reason', 'code_cooldown');
        $this->assertSame([$user->email], array_values(array_unique($this->recipients())));
        $body = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody();
        $this->assertSame(1, preg_match('/(\d{6})/', strip_tags($body), $m));

        $this->apply(['method' => 'email_code', 'email_code' => $m[1], 'password' => null])->assertOk();
        $this->assertSame('email_code', AccountDeletion::first()->verify_method);
    }

    public function test_password_attempts_are_limited(): void
    {
        Sanctum::actingAs($this->user());
        for ($i = 0; $i < AccountDeletionService::PASSWORD_MAX_ATTEMPTS; $i++) {
            $this->apply(['password' => 'wrong-' . $i])->assertJsonPath('data.reason', 'password_wrong');
        }
        $this->apply()->assertStatus(400)->assertJsonPath('data.reason', 'password_locked');
    }

    public function test_money_in_flight_blocks_and_balance_must_be_acknowledged(): void
    {
        $user = $this->user(['balance' => 800]);
        Sanctum::actingAs($user);

        $this->apply()->assertStatus(400)->assertJsonPath('data.reason', 'forfeit_unconfirmed');

        $pending = Order::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_PENDING,
        ]);
        $this->apply(['confirm_forfeit' => true])->assertStatus(400)->assertJsonPath('data.reason', 'unpaid_order');
        $pending->update(['status' => Order::STATUS_CANCELLED]);

        $order = $this->paidOrder($user);
        RefundRequest::create([
            'refund_no' => 'RF' . Str::random(8), 'user_id' => $user->id, 'order_id' => $order->id, 'trade_no' => $order->trade_no,
            'status' => RefundRequest::STATUS_PENDING, 'amount_total' => 2000, 'amount_cash' => 2000, 'amount_handling' => 0, 'amount_balance' => 0,
            'order_type' => 1, 'period' => 'monthly', 'paid_at' => time(), 'traffic_used' => 0, 'traffic_limit' => 0, 'window_hours' => 48,
            'cancel_until' => time() + 600,
        ]);
        $this->getJson('/api/v1/user/account-deletion/status')->assertJsonPath('data.blockers', ['refund_in_progress']);
        $this->apply(['confirm_forfeit' => true])->assertStatus(400)->assertJsonPath('data.reason', 'refund_in_progress');
        RefundRequest::query()->update(['status' => RefundRequest::STATUS_REJECTED]);

        $this->apply(['confirm_forfeit' => true])->assertOk();
        $this->assertSame(['balance' => 800, 'commission_balance' => 0], AccountDeletion::first()->meta['forfeit_confirmed']);
    }

    public function test_staff_accounts_cannot_self_delete(): void
    {
        Sanctum::actingAs($this->user(['is_staff' => 1]));
        $this->apply()->assertStatus(400)->assertJsonPath('data.reason', 'staff_account');
    }

    // ───────────────────────── 执行 ─────────────────────────

    public function test_due_request_is_executed_automatically_with_evidence_kept(): void
    {
        $inviter = $this->user();
        $user = $this->subscriber(['balance' => 300, 'commission_balance' => 150, 'telegram_id' => 7788, 'invite_user_id' => $inviter->id, 'email_verify_started_at' => time() - 3600]);
        $email = $user->email;
        $order = Order::where('user_id', $user->id)->firstOrFail();
        $invitee = $this->user(['invite_user_id' => $user->id]);
        InviteCode::forceCreate(['user_id' => $user->id, 'code' => 'MYCODE01', 'status' => InviteCode::STATUS_UNUSED, 'pv' => 0]);
        $ticket = Ticket::create(['user_id' => $user->id, 'subject' => '连不上', 'level' => 1, 'status' => Ticket::STATUS_OPENING, 'reply_status' => 0]);
        $user->createToken('other-session');
        Sanctum::actingAs($user);
        $this->apply(['confirm_forfeit' => true])->assertOk();
        $deletion = AccountDeletion::firstOrFail();

        // 冷静期没到：不执行
        $service = new AccountDeletionService();
        $this->assertSame([], $service->run(time())['completed']);

        // 申请之后后台改了保留期：已提交的申请仍按用户同意时的 3 年算
        admin_setting(['account_deletion_retention_days' => 30]);
        $this->due($deletion);
        $this->artisan('account:process-deletions')->assertExitCode(0);

        $deletion->refresh();
        $this->assertSame(AccountDeletion::STATUS_COMPLETED, $deletion->status);
        $this->assertEqualsWithDelta(time() + 1095 * self::DAY, $deletion->purge_at, 5);
        $this->assertSame(300, $deletion->forfeited_balance);
        $this->assertSame(150, $deletion->forfeited_commission);

        // 存档：原邮箱、订单与支付流水号、工单、申请时的 IP / 须知版本
        $evidence = $deletion->evidence;
        $this->assertSame($email, $deletion->email);
        $this->assertSame($email, $evidence['account']['email']);
        $this->assertSame('7788', $evidence['account']['telegram_id']);
        $this->assertSame($this->plan->id, $evidence['account']['plan_id']);
        $this->assertSame($order->trade_no, $evidence['orders'][0]['trade_no']);
        $this->assertSame($order->callback_no, $evidence['orders'][0]['callback_no']);
        $this->assertSame('支付宝 (EPay)', $evidence['orders'][0]['payment']);
        $this->assertSame(2000, $evidence['orders_summary']['paid_total']);
        $this->assertSame('连不上', $evidence['tickets'][0]['subject']);
        $this->assertSame('2026-12-09', $evidence['request']['terms_version']);
        $this->assertSame('127.0.0.1', $evidence['request']['ip']);

        // 匿名化：邮箱释放、凭据全换、会话注销、余额作废进流水
        $user->refresh();
        $this->assertSame(AccountDeletionService::placeholderEmail($user->id), $user->email);
        $this->assertNotNull($user->account_deleted_at);
        $this->assertNull($user->deletion_due_at);
        $this->assertTrue($user->banned);
        $this->assertNull($user->telegram_id);
        $this->assertNull($user->email_verify_started_at, '占位邮箱不该显示成「待验证」');
        $this->assertSame(0, (int) $user->balance);
        $this->assertSame(0, (int) $user->commission_balance);
        $this->assertFalse(Hash::check(self::PASSWORD, $user->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame($inviter->id, (int) $user->invite_user_id, '他自己的邀请人不动（邀请人的统计要对得上）');
        $this->assertNull($invitee->fresh()->invite_user_id, '他邀请的人不再给他返佣');
        $this->assertSame(InviteCode::STATUS_DELETED, (int) InviteCode::where('code', 'MYCODE01')->toBase()->value('status'));
        $this->assertSame(Ticket::STATUS_CLOSED, (int) $ticket->fresh()->status);
        $this->assertTrue(Order::where('id', $order->id)->exists(), '订单留在原表里，财务统计不变');
        $log = BalanceLog::where('user_id', $user->id)->where('type', BalanceLog::TYPE_ACCOUNT_DELETED)->firstOrFail();
        $this->assertSame(-300, (int) $log->amount);

        // 通知发到原邮箱
        $this->assertContains('账号已注销 - 苏菲家宽', $this->subjects());
        $this->assertContains($email, $this->recipients());

        // 原邮箱登不上了
        $this->postJson('/api/v1/passport/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertStatus(400);
    }

    public function test_execution_waits_while_an_order_is_being_opened(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);
        $this->apply()->assertOk();
        $deletion = AccountDeletion::firstOrFail();
        $this->due($deletion);
        Order::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'period' => 'monthly', 'type' => Order::TYPE_NEW_PURCHASE,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_PROCESSING, 'paid_at' => time(),
        ]);

        $result = (new AccountDeletionService())->run(time());
        $this->assertSame([], $result['completed']);
        $this->assertArrayHasKey($deletion->id, $result['skipped']);
        $this->assertSame('order_processing', $deletion->fresh()->meta['last_skip']);

        Order::query()->update(['status' => Order::STATUS_COMPLETED]);
        $this->assertSame([$deletion->id], (new AccountDeletionService())->run(time())['completed']);
    }

    public function test_retention_expiry_purges_the_shell_account_and_archive(): void
    {
        $user = $this->subscriber();
        Sanctum::actingAs($user);
        $this->apply()->assertOk();
        $deletion = AccountDeletion::firstOrFail();
        $this->due($deletion);
        (new AccountDeletionService())->run(time());

        // 没到保留期：什么都不删
        $this->assertSame([], (new AccountDeletionService())->run(time())['purged']);
        AccountDeletion::where('id', $deletion->id)->update(['purge_at' => time() - 1]);
        $this->assertSame([$deletion->id], (new AccountDeletionService())->run(time())['purged']);

        $deletion->refresh();
        $this->assertSame(AccountDeletion::STATUS_PURGED, $deletion->status);
        $this->assertNull($deletion->email);
        $this->assertNull($deletion->evidence);
        $this->assertNull($deletion->request_ip);
        $this->assertNull(User::find($user->id));
        $this->assertSame(0, Order::where('user_id', $user->id)->count());
    }

    public function test_enforced_purge_leaves_self_deleted_accounts_to_the_archive_retention(): void
    {
        $user = $this->subscriber();
        Sanctum::actingAs($user);
        $this->apply()->assertOk();
        $deletion = AccountDeletion::firstOrFail();
        $this->due($deletion);
        (new AccountDeletionService())->run(time());
        // 注销后的账号是 banned=1；就算以前有过付款异常处置，也不归 180 天删号管
        PaymentVerification::create([
            'subject_type' => 'order', 'subject_id' => 1, 'user_id' => $user->id, 'expected_amount' => 2000, 'verdict' => 'refunded',
            'attempts' => 1, 'miss_count' => 0, 'checked_at' => time() - 200 * self::DAY, 'enforce_snapshot' => ['banned' => true],
        ]);
        $this->assertArrayNotHasKey($user->id, app(EnforcedUserPurge::class)->pending());
        $this->assertNotNull(User::find($user->id));
    }

    // ───────────────────────── 重新注册 ─────────────────────────

    private function deleteAccount(User $user): void
    {
        Sanctum::actingAs($user);
        $this->apply(['confirm_forfeit' => true])->assertOk();
        $deletion = AccountDeletion::where('user_id', $user->id)->firstOrFail();
        $this->due($deletion);
        (new AccountDeletionService())->run(time());
        $this->assertSame(AccountDeletion::STATUS_COMPLETED, $deletion->fresh()->status);
        $this->app['auth']->forgetGuards();
    }

    public function test_same_email_can_register_again_without_newbie_benefits(): void
    {
        admin_setting(['try_out_plan_id' => $this->plan->id, 'try_out_hour' => 24, 'invite_first_order_discount' => 10]);
        $inviter = $this->user();
        $old = $this->user(['email' => 'back@example.test']);
        $coupon = Coupon::create([
            'name' => '新人券', 'code' => 'NEWBIE', 'type' => 1, 'value' => 500, 'show' => 1, 'limit_use_with_user' => 1,
            'started_at' => time() - 60, 'ended_at' => time() + self::DAY,
        ]);
        $this->paidOrder($old, ['coupon_id' => $coupon->id]);
        $this->deleteAccount($old);

        $this->postJson('/api/v1/passport/auth/register', ['email' => 'back@example.test', 'password' => self::PASSWORD])->assertOk();
        $new = User::findByExactEmail('back@example.test');
        $this->assertNotNull($new);
        $this->assertNotSame($old->id, $new->id);
        $this->assertNull($new->plan_id, '注销过的邮箱重新注册不送试用');
        $this->assertTrue(ReturningUser::noNewbie('back@example.test'));
        $this->assertSame([$new->id, $old->id], ReturningUser::lineage($new));

        $new->update(['invite_user_id' => $inviter->id]);
        $this->assertFalse(InviteDiscount::eligible($new->fresh()), '没有被邀请人首单折扣');

        $couponService = new CouponService('NEWBIE');
        $couponService->setUserId($new->id);
        $this->assertFalse($couponService->checkLimitUseWithUser(), '每人限用一次的券，旧账号用过就算用过');

        // 开关关掉：和全新用户一样
        admin_setting(['account_deletion_rejoin_no_newbie' => 0]);
        $this->assertFalse(ReturningUser::noNewbie('back@example.test'));
        $this->assertTrue(InviteDiscount::eligible($new->fresh()));
        $this->assertTrue($couponService->checkLimitUseWithUser());
        $this->postJson('/api/v1/passport/auth/register', ['email' => 'fresh@example.test', 'password' => self::PASSWORD])->assertOk();
        $this->assertSame($this->plan->id, (int) User::findByExactEmail('fresh@example.test')->plan_id, '普通新用户照常送试用');
    }

    // ───────────────────────── 后台 ─────────────────────────

    public function test_admin_can_search_archive_by_original_email_but_not_edit_the_shell(): void
    {
        $user = $this->subscriber(['email' => 'gone@example.test']);
        $this->deleteAccount($user);
        $admin = $this->user(['is_admin' => 1]);
        Sanctum::actingAs($admin, ['admin']);

        $this->getJson($this->adminPath('/account-deletion/fetch?keyword=gone@example'))->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.email', 'gone@example.test')
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.paid_count', 1);
        $id = AccountDeletion::first()->id;
        $this->getJson($this->adminPath('/account-deletion/detail?id=' . $id))->assertOk()
            ->assertJsonPath('data.evidence.account.email', 'gone@example.test');
        $this->getJson($this->adminPath('/account-deletion/stats'))->assertJsonPath('data.completed', 1);

        $this->postJson($this->adminPath('/user/update'), ['id' => $user->id, 'email' => 'x@example.test'])->assertStatus(400);

        $this->postJson($this->adminPath('/account-deletion/config/save'), ['account_deletion_cooling_days' => 3, 'account_deletion_retention_days' => 730])
            ->assertOk()->assertJsonPath('data.settings.account_deletion_cooling_days', 3);
        $this->postJson($this->adminPath('/account-deletion/config/save'), ['account_deletion_retention_days' => 5])->assertStatus(422);
    }
}
