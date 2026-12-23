<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\Order;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserBan;
use App\Services\AuthService;
use App\Services\EnforcedUserPurge;
use App\Services\PaymentEnforcement;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 封禁 → 通知用户 → 用户登录申诉 → 在工单里沟通 → 通过（解封）或驳回。见 docs/ban-appeal.md
 */
class UserBanTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'secret-pass-123';
    private const APPEAL = '我没有共享账号，家里有三台设备同时在用，请核实。';

    private User $admin;
    private string $adminAuth;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Cache::flush();
        Bus::fake([SendTelegramJob::class]);
        config(['v2board.app_name' => '测试站', 'v2board.app_url' => 'https://site.example.test', 'v2board.email_template' => 'editorial']);
        $this->admin = $this->user(['email' => 'admin@example.test', 'is_admin' => 1]);
        $this->adminAuth = (new AuthService($this->admin))->generateAdminAuthData('1.2.3.4', 'Test')['auth_data'];
    }

    // ───────────────────────── 工具 ─────────────────────────

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => Hash::make(self::PASSWORD),
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32), 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0,
        ]);
    }

    private function admin(string $method, string $path, array $data = [])
    {
        app('auth')->forgetGuards();
        $base = '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        return $this->withHeader('Authorization', $this->adminAuth)->json($method, $base . $path, $data);
    }

    private function ban(User $user, array $data = [])
    {
        return $this->admin('POST', '/user/ban', $data + ['scope' => 'selected', 'user_ids' => [$user->id], 'reason_code' => 'sharing']);
    }

    private function login(User $user): ?string
    {
        app('auth')->forgetGuards();
        return $this->withoutHeader('Authorization')
            ->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->json('data.auth_data');
    }

    private function as(string $auth, string $method, string $path, array $data = [])
    {
        app('auth')->forgetGuards();
        return $this->withHeader('Authorization', $auth)->json($method, '/api/v1/user' . $path, $data);
    }

    /** @return list<array{to:string,subject:string,html:string}> */
    private function mails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => [
            'to' => $m->getOriginalMessage()->getTo()[0]->getAddress(),
            'subject' => $m->getOriginalMessage()->getSubject(),
            'html' => (string) $m->getOriginalMessage()->getHtmlBody(),
        ])->values()->all();
    }

    private function lastMail(): array
    {
        $mails = $this->mails();
        $this->assertNotEmpty($mails, '应当发出过邮件');
        return end($mails);
    }

    // ───────────────────────── 封禁与通知 ─────────────────────────

    public function test_ban_records_the_reason_and_mails_the_user(): void
    {
        $user = $this->user();
        $this->ban($user, ['reason' => "6 个城市同时在线\n<b>请勿共享</b>", 'note' => '内部：第二次了'])
            ->assertOk()->assertJsonPath('data.banned', 1);

        $this->assertTrue((bool) $user->fresh()->banned);
        $ban = UserBan::activeFor($user->id);
        $this->assertSame(['admin', 'sharing', $this->admin->id], [$ban->source, $ban->reason_code, $ban->operator_id]);
        $this->assertEqualsWithDelta(time(), $ban->banned_at, 5);
        $this->assertNotNull($ban->notified_at);

        $mail = $this->lastMail();
        $this->assertSame($user->email, $mail['to']);
        $this->assertStringContainsString('您的账号已被封禁', $mail['subject']);
        $this->assertStringContainsString('账号共享', $mail['html']);
        $this->assertStringContainsString('&lt;b&gt;请勿共享&lt;/b&gt;', $mail['html'], '管理员填的内容要转义');
        $this->assertStringContainsString('https://site.example.test/appeal', $mail['html']);
        $this->assertStringNotContainsString('第二次了', $mail['html'], '内部备注不能发给用户');
    }

    public function test_ban_can_skip_the_mail_and_old_admin_frontends_still_work(): void
    {
        $quiet = $this->user();
        $this->ban($quiet, ['notify' => false])->assertOk();
        $this->assertSame([], $this->mails());
        $this->assertNull(UserBan::activeFor($quiet->id)->notified_at);

        // 老后台前端只传用户编号：照样封，按默认发通知
        $plain = $this->user();
        $this->admin('POST', '/user/ban', ['scope' => 'selected', 'user_ids' => [$plain->id]])->assertOk();
        $this->assertSame('other', UserBan::activeFor($plain->id)->reason_code);
        $this->assertSame($plain->email, $this->lastMail()['to']);

        admin_setting(['ban_notify_enable' => 0]);
        $off = $this->user();
        $this->admin('POST', '/user/ban', ['scope' => 'selected', 'user_ids' => [$off->id]])->assertOk();
        $this->assertCount(1, $this->mails());
    }

    #[DataProvider('mailThemes')]
    public function test_every_mail_theme_renders_the_notice(string $theme): void
    {
        config(['v2board.email_template' => $theme]);
        $user = $this->user();
        $this->ban($user, ['reason' => '补充说明在这里'])->assertOk();
        $mail = $this->lastMail();
        foreach (['账号共享', '补充说明在这里', '查看详情并申诉', $user->email] as $text) {
            $this->assertStringContainsString($text, $mail['html']);
        }
    }

    public static function mailThemes(): array
    {
        return [['default'], ['classic'], ['editorial']];
    }

    public function test_batch_ban_skips_already_banned_users_and_the_operator(): void
    {
        $banned = $this->user();
        $this->ban($banned, ['reason' => '原来的原因'])->assertOk();
        $fresh = $this->user();
        $this->admin('POST', '/user/ban', [
            'scope' => 'selected', 'user_ids' => [$banned->id, $fresh->id, $this->admin->id], 'reason_code' => 'multi_account',
        ])->assertOk()->assertJsonPath('data.banned', 1)->assertJsonPath('data.skipped', 2);
        $this->assertSame('原来的原因', UserBan::activeFor($banned->id)->reason);
        $this->assertFalse((bool) $this->admin->fresh()->banned);

        // 补填原因、补发通知
        $this->ban($banned, ['reason_code' => 'abuse', 'reason' => '新的说明', 'update_existing' => true])
            ->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame(1, UserBan::where('user_id', $banned->id)->count());
        $this->assertSame(['abuse', '新的说明'], [UserBan::activeFor($banned->id)->reason_code, UserBan::activeFor($banned->id)->reason]);
        $this->assertStringContainsString('新的说明', $this->lastMail()['html']);
    }

    public function test_a_ban_request_that_names_nobody_is_refused(): void
    {
        $user = $this->user();
        // 少传了 user_ids：以前会当成「全部用户」
        $this->admin('POST', '/user/ban', ['reason_code' => 'sharing'])->assertStatus(422);
        $this->admin('POST', '/user/ban', ['id' => $user->id, 'filter' => []])->assertStatus(422);
        $this->assertFalse((bool) $user->fresh()->banned);
        $this->assertSame(0, UserBan::count());

        $this->admin('POST', '/user/ban', ['scope' => 'all', 'reason_code' => 'terms'])->assertOk()->assertJsonPath('data.banned', 1);
    }

    public function test_editing_the_user_goes_through_the_same_path(): void
    {
        $user = $this->user();
        $this->admin('POST', '/user/update', ['id' => $user->id, 'banned' => 1, 'ban_reason_code' => 'terms', 'remarks' => 'x'])->assertOk();
        $this->assertSame('terms', UserBan::activeFor($user->id)->reason_code);
        $this->assertSame('x', $user->fresh()->remarks);
        $this->assertStringContainsString('已被封禁', $this->lastMail()['subject']);

        // 封禁没变时编辑别的字段：不多记一笔，也不把他写申诉的登录踢掉
        $auth = $this->login($user);
        $this->admin('POST', '/user/update', ['id' => $user->id, 'banned' => 1, 'remarks' => 'y'])->assertOk();
        $this->assertSame(1, UserBan::where('user_id', $user->id)->count());
        $this->as($auth, 'GET', '/ban/status')->assertOk();

        $this->admin('POST', '/user/update', ['id' => $user->id, 'banned' => 0])->assertOk();
        $this->assertFalse((bool) $user->fresh()->banned);
        $this->assertNull(UserBan::activeFor($user->id));
        $this->assertStringContainsString('已恢复正常', $this->lastMail()['subject']);

        $this->admin('POST', '/user/update', ['id' => $this->admin->id, 'banned' => 1])->assertStatus(400);
    }

    // ───────────────────────── 受限登录 ─────────────────────────

    public function test_banned_user_can_log_in_but_only_reach_the_appeal(): void
    {
        $user = $this->user(['last_login_at' => 1000]);
        $this->ban($user, ['reason' => '说明'])->assertOk();
        $auth = $this->login($user);
        $this->assertNotNull($auth);
        $this->assertSame(1000, (int) $user->fresh()->last_login_at, '登录申诉不算一次正常登录');

        $this->as($auth, 'GET', '/info')->assertOk()->assertJsonPath('data.banned', true);
        $this->as($auth, 'GET', '/ban/status')->assertOk()
            ->assertJsonPath('data.reason_code', 'sharing')->assertJsonPath('data.reason', '说明')
            ->assertJsonPath('data.appeal.can_submit', true)->assertJsonPath('data.appeal.max', 2);
        foreach ([['GET', '/getSubscribe'], ['GET', '/order/fetch'], ['POST', '/order/save'], ['POST', '/ticket/save'],
            ['POST', '/ticket/close'], ['POST', '/changePassword'], ['POST', '/transfer'], ['GET', '/resetSecurity']] as [$method, $path]) {
            $this->as($auth, $method, $path)->assertStatus(423)->assertJsonPath('error.reason', 'banned');
        }
    }

    public function test_switch_off_restores_the_old_lockout(): void
    {
        $user = $this->user();
        $this->ban($user)->assertOk();
        $auth = $this->login($user);
        admin_setting(['ban_appeal_enable' => 0]);
        $this->as($auth, 'GET', '/info')->assertStatus(403);
        $this->assertNull($this->login($user));
        $this->assertStringNotContainsString('/ticket', $this->lastMail()['html']);
    }

    public function test_banned_staff_and_wrong_passwords_stay_locked_out(): void
    {
        $staff = $this->user(['is_staff' => 1]);
        $this->ban($staff)->assertOk();
        $this->assertNull($this->login($staff));

        $user = $this->user();
        $this->ban($user)->assertOk();
        $this->withoutHeader('Authorization')->postJson('/api/v1/passport/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertStatus(400)->assertJsonMissing(['message' => __('Your account has been suspended')]);
    }

    // ───────────────────────── 申诉 ─────────────────────────

    public function test_appeal_conversation_and_approval(): void
    {
        $user = $this->user();
        $this->ban($user)->assertOk();
        $auth = $this->login($user);

        $this->as($auth, 'POST', '/ban/appeal', ['message' => '太短'])->assertStatus(400)->assertJsonPath('error.reason', 'message_length');
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk()
            ->assertJsonPath('data.appeal.state', 'pending')->assertJsonPath('data.appeal.blocker', 'open');
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertStatus(400)->assertJsonPath('error.reason', 'open');
        $ticket = Ticket::where('user_id', $user->id)->sole();
        $this->assertSame(['appeal', Ticket::STATUS_OPENING], [$ticket->category, (int) $ticket->status]);

        $this->admin('GET', '/ban/overview')->assertOk()->assertJsonPath('data.appealing', 1)->assertJsonPath('data.waiting_reply', 1);
        $this->admin('POST', '/ban/fetch', ['status' => 'appealing'])->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.appeal_waiting', true)->assertJsonPath('data.0.user.email', $user->email);

        // 管理员在工单里追问：邮件指到申诉页
        $this->admin('POST', '/ticket/reply', ['id' => $ticket->id, 'message' => '请提供设备截图'])->assertOk();
        $this->assertStringContainsString('申诉有新回复', $this->lastMail()['subject']);
        $this->assertStringContainsString('/appeal', $this->lastMail()['html']);

        $this->as($auth, 'POST', '/ticket/reply', ['id' => $ticket->id, 'message' => '截图在附件'])->assertOk();
        $this->as($auth, 'GET', '/ticket/fetch?id=' . $ticket->id)->assertOk()->assertJsonCount(3, 'data.message');

        $this->admin('POST', '/ban/lift', ['user_id' => $user->id, 'message' => '核实是家庭共用，已恢复'])->assertOk()
            ->assertJsonPath('data.appeal_state', 'approved');
        $this->assertFalse((bool) $user->fresh()->banned);
        $this->assertSame(Ticket::STATUS_CLOSED, (int) $ticket->fresh()->status);
        $this->assertSame('核实是家庭共用，已恢复', TicketMessage::where('ticket_id', $ticket->id)->orderByDesc('id')->value('message'));
        $mail = $this->lastMail();
        $this->assertStringContainsString('已恢复正常', $mail['subject']);
        $this->assertStringContainsString('核实是家庭共用', $mail['html']);
        // 解封后同一个登录直接能用
        $this->as($auth, 'GET', '/order/fetch')->assertOk();
        $this->as($auth, 'GET', '/ban/status')->assertOk()->assertJsonPath('data.banned', false)
            ->assertJsonPath('data.lift_message', '核实是家庭共用，已恢复');
    }

    public function test_rejection_keeps_the_ban_and_limits_further_appeals(): void
    {
        $user = $this->user();
        $this->ban($user)->assertOk();
        $auth = $this->login($user);
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk();
        $ban = UserBan::activeFor($user->id);

        $this->admin('POST', '/ban/reject', ['id' => $ban->id])->assertStatus(422);
        $this->admin('POST', '/ban/reject', ['id' => $ban->id, 'message' => '6 个城市同时在线，不是家庭共用'])->assertOk()
            ->assertJsonPath('data.appeal_state', 'rejected');
        $this->assertTrue((bool) $user->fresh()->banned);
        $this->assertStringContainsString('申诉未通过', $this->lastMail()['subject']);
        $this->assertStringContainsString('再次提交申诉', $this->lastMail()['html']);
        $this->as($auth, 'POST', '/ticket/reply', ['id' => $ban->appeal_ticket_id, 'message' => '我不服'])->assertStatus(400);

        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk()->assertJsonPath('data.appeal.used', 2);
        $this->admin('POST', '/ban/reject', ['id' => $ban->id, 'message' => '维持原结论'])->assertOk();
        $this->assertStringContainsString('不再接受新的申诉', $this->lastMail()['html']);
        $this->as($auth, 'GET', '/ban/status')->assertJsonPath('data.appeal.blocker', 'limit');
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertStatus(400)->assertJsonPath('error.reason', 'limit');
        $this->admin('POST', '/ban/reject', ['id' => $ban->id, 'message' => 'x'])->assertStatus(400);
    }

    public function test_ban_without_appeal_and_final_rejection(): void
    {
        $user = $this->user();
        $this->ban($user, ['allow_appeal' => false])->assertOk();
        $this->assertStringContainsString('不接受在线申诉', $this->lastMail()['html']);
        $auth = $this->login($user);
        admin_setting(['ticket_attachment_enable' => 1]);
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertStatus(400)->assertJsonPath('error.reason', 'not_allowed');
        $this->as($auth, 'POST', '/ticket/attachment/upload', ['name' => 'a.png', 'content' => 'AA=='])->assertStatus(423);

        $final = $this->user();
        $this->ban($final)->assertOk();
        $auth = $this->login($final);
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk();
        $this->admin('POST', '/ban/reject', ['id' => UserBan::activeFor($final->id)->id, 'message' => '证据确凿', 'final' => true])->assertOk();
        $this->as($auth, 'GET', '/ban/status')->assertJsonPath('data.appeal.blocker', 'not_allowed')->assertJsonPath('data.appeal.state', 'rejected');
    }

    public function test_banned_user_can_only_reply_to_the_appeal_and_not_flood_it(): void
    {
        $user = $this->user();
        $old = Ticket::create(['user_id' => $user->id, 'subject' => '旧工单', 'level' => 0, 'reply_status' => 0]);
        $this->ban($user)->assertOk();
        $auth = $this->login($user);
        $this->as($auth, 'POST', '/ticket/reply', ['id' => $old->id, 'message' => 'hi'])->assertStatus(423);

        // 手上有没关的旧工单不影响申诉
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk();
        $id = UserBan::activeFor($user->id)->appeal_ticket_id;
        for ($i = 0; $i < 4; $i++) {
            $this->as($auth, 'POST', '/ticket/reply', ['id' => $id, 'message' => "补充 {$i}"])->assertOk();
        }
        $this->as($auth, 'POST', '/ticket/reply', ['id' => $id, 'message' => '再补充'])->assertStatus(400)->assertJsonPath('error.reason', 'waiting');
        $this->admin('POST', '/ticket/reply', ['id' => $id, 'message' => '收到'])->assertOk();
        $this->as($auth, 'POST', '/ticket/reply', ['id' => $id, 'message' => '谢谢'])->assertOk();

        // 用户自己开不出 appeal 分类的工单
        $other = $this->user();
        $this->as($this->login($other), 'POST', '/ticket/save', ['subject' => 's', 'level' => 0, 'message' => 'm', 'category' => 'appeal'])->assertStatus(400);
    }

    public function test_answered_appeals_stay_open_for_a_week(): void
    {
        $user = $this->user();
        $this->ban($user)->assertOk();
        $auth = $this->login($user);
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk();
        $id = UserBan::activeFor($user->id)->appeal_ticket_id;
        $this->admin('POST', '/ticket/reply', ['id' => $id, 'message' => '请补充'])->assertOk();

        DB::table('v2_ticket')->where('id', $id)->update(['updated_at' => time() - 3 * 86400]);
        $this->artisan('check:ticket');
        $this->assertSame(Ticket::STATUS_OPENING, (int) Ticket::find($id)->status);
        DB::table('v2_ticket')->where('id', $id)->update(['updated_at' => time() - 8 * 86400]);
        $this->artisan('check:ticket');
        $this->assertSame(Ticket::STATUS_CLOSED, (int) Ticket::find($id)->status);
        // 没有结论的关单：还能再申诉
        $this->as($auth, 'GET', '/ban/status')->assertJsonPath('data.appeal.state', 'closed')->assertJsonPath('data.appeal.can_submit', true);
    }

    // ───────────────────────── 付款异常自动封禁 ─────────────────────────

    /** @return array{User, PaymentVerification, Plan} */
    private function enforced(int $daysAgo = 0): array
    {
        $group = new ServerGroup();
        $group->name = '基础';
        $group->save();
        $plan = Plan::create(['name' => '标准套餐', 'group_id' => $group->id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'reset_traffic_method' => 1, 'prices' => ['monthly' => 20]]);
        $user = $this->user(['plan_id' => $plan->id, 'group_id' => $group->id, 'transfer_enable' => 1000, 'expired_at' => time() + 90 * 86400]);
        $order = Order::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'period' => 'monthly', 'type' => 1,
            'trade_no' => Helper::generateOrderNo(), 'total_amount' => 2000, 'status' => Order::STATUS_COMPLETED, 'created_at' => time() - 400 * 86400]);
        $row = PaymentVerification::create(['subject_type' => 'order', 'subject_id' => $order->id, 'user_id' => $user->id,
            'payment_id' => 1, 'expected_amount' => 2000, 'verdict' => 'refunded', 'checked_at' => time()]);
        $at = time() - $daysAgo * 86400;
        (new PaymentEnforcement())->enforce($row, '网关退款', function (PaymentVerification $v) use ($at) {
            $v->refunded_at = $at;
        });
        return [$user->fresh(), $row->fresh(), $plan];
    }

    public function test_payment_enforcement_notifies_and_the_plan_can_be_restored(): void
    {
        [$user, , $plan] = $this->enforced();
        $this->assertNull($user->plan_id);
        $this->assertSame('payment', UserBan::activeFor($user->id)->source);
        $mail = $this->lastMail();
        $this->assertStringContainsString('付款异常', $mail['html']);
        $this->assertStringContainsString(date('Y-m-d', time() + 180 * 86400), $mail['html'], '写明自动删号的日期');

        $this->admin('GET', '/ban/detail?user_id=' . $user->id)->assertOk()
            ->assertJsonPath('data.ban.restorable_plan.plan_name', '标准套餐')
            ->assertJsonPath('data.ban.source', 'payment');
        $this->admin('POST', '/ban/lift', ['user_id' => $user->id, 'restore_plan' => true])->assertOk();
        $user->refresh();
        $this->assertSame([$plan->id, 1000, false], [(int) $user->plan_id, (int) $user->transfer_enable, (bool) $user->banned]);
        $this->assertGreaterThan(time() + 80 * 86400, (int) $user->expired_at);
        $this->assertStringContainsString('原来的套餐已恢复', $this->lastMail()['html']);
    }

    public function test_automatic_deletion_waits_for_the_appeal_and_ignores_later_manual_bans(): void
    {
        [$user] = $this->enforced(181);
        $auth = $this->login($user);
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk();
        $purge = app(EnforcedUserPurge::class);
        $this->assertStringContainsString('还没处理完', $purge->blocker($user, time()));
        $this->admin('POST', '/ban/reject', ['id' => UserBan::activeFor($user->id)->id, 'message' => '核实无误'])->assertOk();
        $this->assertNull($purge->blocker($user->fresh(), time()));

        // 误判解封之后，管理员又因为别的原因封了：不能因为那次旧处置满了 180 天就把人删掉
        $this->admin('POST', '/ban/lift', ['user_id' => $user->id])->assertOk();
        $this->ban($user)->assertOk();
        $this->assertStringContainsString('账号共享', $purge->blocker($user->fresh(), time()));
    }

    // ───────────────────────── 早期封禁 ─────────────────────────

    public function test_bans_made_outside_the_panel_still_get_an_appeal(): void
    {
        $user = $this->user();
        User::whereKey($user->id)->update(['banned' => 1]);
        $auth = $this->login($user);
        $this->as($auth, 'GET', '/ban/status')->assertOk()->assertJsonPath('data.banned_at', null)->assertJsonPath('data.appeal.can_submit', true);
        $this->as($auth, 'POST', '/ban/appeal', ['message' => self::APPEAL])->assertOk();
        $this->assertSame(['legacy', 1], [UserBan::activeFor($user->id)->source, UserBan::where('user_id', $user->id)->count()]);
    }

    public function test_migration_backfills_existing_bans(): void
    {
        $legacy = $this->user(['banned' => 1]);
        $this->user(['banned' => 0]);
        [$enforced] = $this->enforced(10);
        UserBan::query()->delete();
        (require database_path('migrations/2026_12_24_000001_create_user_ban_table.php'))->up();
        $this->assertSame(2, UserBan::count());
        $this->assertSame(['legacy', null], [UserBan::activeFor($legacy->id)->source, UserBan::activeFor($legacy->id)->banned_at]);
        $row = UserBan::activeFor($enforced->id);
        $this->assertSame(['payment', 'payment'], [$row->source, $row->reason_code]);
        $this->assertEqualsWithDelta(time() - 10 * 86400, $row->banned_at, 5);
        // 默认允许申诉
        $this->assertTrue($row->allow_appeal);
    }
}
