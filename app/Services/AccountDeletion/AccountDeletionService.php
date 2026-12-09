<?php

namespace App\Services\AccountDeletion;

use App\Jobs\SendEmailJob;
use App\Models\AccountDeletion;
use App\Models\BalanceLog;
use App\Models\InviteCode;
use App\Models\Ticket;
use App\Models\User;
use App\Services\BalanceLedger;
use App\Services\Mail\MailLane;
use App\Services\Refund\OrderOpenRecorder;
use App\Services\Refund\RefundQrRetention;
use App\Services\UserDeletionService;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

/**
 * 用户自助注销：申请 → 冷静期 → 到期自动执行（匿名化 + 存档）→ 保留期满自动清除。
 *
 *   申请   pending    验证密码或邮箱验证码。套餐立刻停用（套餐、流量、增值组清空，自动续费 / 按量自动补充关掉），
 *                     申请前的状态存进 freeze_snapshot；订阅链接和节点随之失效。账号还能登录，但只能看注销进度、撤回
 *   撤回   cancelled  冷静期内（还没执行之前）用户登录后撤回：套餐照 freeze_snapshot 原样恢复（到期时间不顺延）
 *   执行   completed  冷静期满由 account:process-deletions 自动执行，不需要管理员确认：
 *                     先整理证据存档（AccountDeletionArchive），再把账号匿名化——邮箱换成占位值（释放唯一约束，
 *                     可以用同一邮箱重新注册）、密码 / 订阅令牌 / UUID 换掉、Telegram 解绑、登录会话全部注销、
 *                     余额和佣金作废（金额记进存档和余额流水）、邀请码作废、被邀请人的邀请关系断开
 *   清除   purged     存档保留期满：匿名账号连同订单、工单等原始记录按后台「删除用户」的删法删掉，
 *                     存档里的邮箱、IP、证据清空，只留这一行的日期
 *
 * 加锁顺序：用户 → 注销申请，与申请时一致。
 */
final class AccountDeletionService
{
    /** 密码错满这么多次（每小时）就先锁住，改用邮箱验证码或稍后再试 */
    public const PASSWORD_MAX_ATTEMPTS = 5;

    /** 冷静期里停用的那几项，以及停用后的值 */
    private const FROZEN = [
        'plan_id' => null,
        'group_id' => null,
        'plan_options' => null,
        'transfer_enable' => 0,
        'transfer_topup' => 0,
        'auto_renew' => 0,
        'payg_auto_topup' => 0,
    ];

    /** 冷静期结束时自动执行；撤回之前都还是 pending */
    public function request(User $user, array $input, array $context = []): AccountDeletion
    {
        $settings = AccountDeletionSettings::fromSettings();
        $method = (string) ($input['method'] ?? '');

        if (empty($input['agree_terms'])) {
            throw new AccountDeletionException('terms_unconfirmed', '请先阅读并同意注销须知');
        }

        $deletion = DB::transaction(function () use ($user, $input, $context, $settings, $method) {
            $locked = User::lockForUpdate()->find($user->id);
            if (!$locked) {
                throw new AccountDeletionException('not_found', '账号不存在');
            }
            $blockers = AccountDeletionEligibility::blockers($locked, $settings);
            if ($blockers !== []) {
                throw AccountDeletionException::blocked($blockers[0]);
            }
            $this->verify($locked, $method, $input);

            $balance = (int) $locked->balance;
            $commission = (int) $locked->commission_balance;
            if (($balance > 0 || $commission > 0) && empty($input['confirm_forfeit'])) {
                throw new AccountDeletionException('forfeit_unconfirmed', '账户里还有余额或佣金，注销后会作废，请确认');
            }

            $now = time();
            $snapshot = $this->stateOf($locked);
            $this->applyState($locked, self::FROZEN + ['deletion_due_at' => $now + $settings->coolingSeconds()]);

            $deletion = new AccountDeletion([
                'user_id' => (int) $locked->id,
                'email' => strtolower((string) $locked->email),
                'status' => AccountDeletion::STATUS_PENDING,
                'requested_at' => $now,
                'due_at' => $now + $settings->coolingSeconds(),
                'verify_method' => $method,
                'request_ip' => isset($context['ip']) ? mb_substr((string) $context['ip'], 0, 64) : null,
                'request_ua' => isset($context['ua']) ? mb_substr((string) $context['ua'], 0, 255) : null,
                'terms_version' => isset($input['terms_version']) ? mb_substr((string) $input['terms_version'], 0, 32) : null,
                'reason' => in_array($input['reason'] ?? null, AccountDeletion::REASONS, true) ? $input['reason'] : null,
                'reason_text' => ($text = trim((string) ($input['reason_text'] ?? ''))) !== '' ? mb_substr($text, 0, 500) : null,
                'freeze_snapshot' => $snapshot,
                'meta' => [
                    // 申请那一刻的规则：用户同意的就是这一份（冷静期多长、存档留多久、余额多少会作废）
                    'rules' => [
                        'cooling_days' => $settings->coolingDays,
                        'retention_days' => $settings->retentionDays,
                        'rejoin_no_newbie' => $settings->rejoinNoNewbie,
                    ],
                    'forfeit_confirmed' => ['balance' => $balance, 'commission_balance' => $commission],
                ],
            ]);
            $deletion->log('requested');
            $deletion->save();
            return $deletion;
        });

        Log::info('[account-deletion] 用户申请注销', ['user_id' => $deletion->user_id, 'due_at' => $deletion->due_at]);
        $this->mail((string) $deletion->email, (int) $deletion->user_id, '注销申请已受理', $this->requestedText($deletion));
        return $deletion;
    }

    /** 冷静期里撤回：套餐照申请前恢复 */
    public function cancel(User $user): AccountDeletion
    {
        $deletion = DB::transaction(function () use ($user) {
            $locked = User::lockForUpdate()->find($user->id);
            $deletion = $locked ? AccountDeletion::where('user_id', $locked->id)
                ->where('status', AccountDeletion::STATUS_PENDING)
                ->lockForUpdate()->orderByDesc('id')->first() : null;
            if (!$locked || !$deletion) {
                throw new AccountDeletionException('not_found', '没有可以撤回的注销申请');
            }

            $restore = ['deletion_due_at' => null];
            if ($this->stillFrozen($locked)) {
                $restore = (array) ($deletion->freeze_snapshot ?? []) + $restore;
            } else {
                // 冷静期里后台给这个账号改过套餐：以后台改的为准，不拿旧快照覆盖
                $meta = (array) ($deletion->meta ?? []);
                $meta['warnings'][] = 'restore_skipped';
                $deletion->meta = $meta;
                Log::warning('[account-deletion] 冷静期内账号被改过，撤回时未恢复申请前的套餐', ['user_id' => $locked->id]);
            }
            $this->applyState($locked, $restore);

            $deletion->status = AccountDeletion::STATUS_CANCELLED;
            $deletion->cancelled_at = time();
            $deletion->log('cancelled');
            $deletion->save();
            return $deletion;
        });

        Log::info('[account-deletion] 用户撤回注销', ['user_id' => $deletion->user_id]);
        $this->mail((string) $deletion->email, (int) $deletion->user_id, '注销申请已撤回',
            "您已撤回账号注销申请，账号恢复正常使用，套餐已恢复到申请前的状态（到期时间不因冷静期顺延）。\n\n如果这不是您本人的操作，请立即修改密码。");
        return $deletion;
    }

    /**
     * 冷静期满的申请自动执行，保留期满的存档自动清除。account:process-deletions 每小时跑一次。
     *
     * @return array{completed: list<int>, skipped: array<int, string>, purged: list<int>}
     */
    public function run(int $now, int $limit = 100, bool $dryRun = false): array
    {
        $completed = [];
        $skipped = [];
        $due = AccountDeletion::where('status', AccountDeletion::STATUS_PENDING)
            ->where('due_at', '<=', $now)
            ->orderBy('due_at')
            ->limit(max(1, $limit))
            ->pluck('id');
        foreach ($due as $id) {
            if ($dryRun) {
                $completed[] = (int) $id;
                continue;
            }
            try {
                $result = $this->execute((int) $id, $now);
            } catch (\Throwable $e) {
                Log::error('[account-deletion] 执行注销出错', ['id' => $id, 'error' => $e->getMessage()]);
                $result = '执行出错：' . mb_substr($e->getMessage(), 0, 120);
            }
            if ($result === true) {
                $completed[] = (int) $id;
            } elseif (is_string($result)) {
                $skipped[(int) $id] = $result;
            }
        }

        $purged = [];
        $expired = AccountDeletion::where('status', AccountDeletion::STATUS_COMPLETED)
            ->where('purge_at', '<=', $now)
            ->orderBy('purge_at')
            ->limit(max(1, $limit))
            ->pluck('id');
        foreach ($expired as $id) {
            if ($dryRun) {
                $purged[] = (int) $id;
                continue;
            }
            try {
                if ($this->purge((int) $id, $now)) {
                    $purged[] = (int) $id;
                }
            } catch (\Throwable $e) {
                Log::error('[account-deletion] 清除存档出错', ['id' => $id, 'error' => $e->getMessage()]);
                $skipped[(int) $id] = '清除出错：' . mb_substr($e->getMessage(), 0, 120);
            }
        }

        if (!$dryRun) {
            // 撤回过的申请：账号还在，申请记录里的 IP 等过了保留期也不再留
            $settings = AccountDeletionSettings::fromSettings();
            AccountDeletion::where('status', AccountDeletion::STATUS_CANCELLED)
                ->where('cancelled_at', '<', $now - $settings->retentionSeconds())
                ->delete();
        }

        return ['completed' => $completed, 'skipped' => $skipped, 'purged' => $purged];
    }

    /**
     * 执行一笔到期的注销。
     *
     * @return true|string|null 执行了返回 true；这一轮先不执行返回原因（下一轮再试）；已不需要执行返回 null
     */
    public function execute(int $deletionId, int $now): bool|string|null
    {
        $outcome = DB::transaction(function () use ($deletionId, $now) {
            $peek = AccountDeletion::find($deletionId);
            if (!$peek) {
                return null;
            }
            $user = User::lockForUpdate()->find($peek->user_id);
            $deletion = AccountDeletion::lockForUpdate()->find($deletionId);
            if (!$deletion || $deletion->status !== AccountDeletion::STATUS_PENDING || (int) $deletion->due_at > $now) {
                return null;
            }
            if (!$user) {
                // 冷静期里账号被后台直接删掉了：没有东西可匿名化，申请记成已完成
                $deletion->status = AccountDeletion::STATUS_COMPLETED;
                $deletion->completed_at = $now;
                $deletion->purge_at = $now + self::retentionSecondsFor($deletion);
                $deletion->log('completed', '账号已不存在（冷静期内被后台删除）');
                $deletion->save();
                return ['done' => $deletion, 'email' => null];
            }
            $blockers = AccountDeletionEligibility::forExecution($user);
            if ($blockers !== []) {
                $why = AccountDeletionEligibility::MESSAGES[$blockers[0]] ?? $blockers[0];
                $meta = (array) ($deletion->meta ?? []);
                if (($meta['last_skip'] ?? null) !== $blockers[0]) {
                    $meta['last_skip'] = $blockers[0];
                    $deletion->meta = $meta;
                    $deletion->log('skipped', $why);
                    $deletion->save();
                }
                return $why;
            }

            $email = (string) $user->email;
            $deletion->evidence = AccountDeletionArchive::build($user, $deletion, $now);
            $deletion->forfeited_balance = max(0, (int) $user->balance);
            $deletion->forfeited_commission = max(0, (int) $user->commission_balance);

            $this->anonymize($user, $deletion, $now);

            $deletion->status = AccountDeletion::STATUS_COMPLETED;
            $deletion->completed_at = $now;
            $deletion->purge_at = $now + self::retentionSecondsFor($deletion);
            $deletion->log('completed');
            $deletion->save();
            return ['done' => $deletion, 'email' => $email];
        });

        if (!is_array($outcome)) {
            return $outcome;
        }
        /** @var AccountDeletion $deletion */
        $deletion = $outcome['done'];
        Log::warning('[account-deletion] 冷静期满，已注销账号', ['user_id' => $deletion->user_id, 'deletion_id' => $deletion->id]);
        // 退款时上传的收款码（个人收款信息）跟保存的提现地址一样不再需要。桶里的对象删除不可回滚，
        // 放在事务提交之后；这次没删掉的，每天的 refund:prune-qr 按「账号已注销」再删
        try {
            RefundQrRetention::purgeForUser((int) $deletion->user_id, $now);
        } catch (\Throwable $e) {
            Log::warning('[account-deletion] 删退款收款码出错，留给 refund:prune-qr', ['user_id' => $deletion->user_id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
        if ($outcome['email']) {
            $this->mail($outcome['email'], null, '账号已注销', $this->completedText($deletion));
        }
        return true;
    }

    /** 存档保留期满：删掉匿名账号及其原始记录，存档里的个人信息清空 */
    public function purge(int $deletionId, int $now): bool
    {
        $deletion = AccountDeletion::find($deletionId);
        if (!$deletion || $deletion->status !== AccountDeletion::STATUS_COMPLETED || (int) $deletion->purge_at > $now) {
            return false;
        }
        $user = User::find($deletion->user_id);
        if ($user && $user->account_deleted_at !== null) {
            // 与后台「删除用户」同一套删法；锁内再确认一次它还是注销后的匿名账号
            (new UserDeletionService())->delete($user, null, fn (User $locked) => $locked->account_deleted_at !== null, 'account_deletion_purge');
        }
        return (bool) DB::transaction(function () use ($deletionId, $now) {
            $deletion = AccountDeletion::lockForUpdate()->find($deletionId);
            if (!$deletion || $deletion->status !== AccountDeletion::STATUS_COMPLETED) {
                return false;
            }
            $deletion->email = null;
            $deletion->evidence = null;
            $deletion->freeze_snapshot = null;
            $deletion->request_ip = null;
            $deletion->request_ua = null;
            $deletion->reason_text = null;
            $deletion->status = AccountDeletion::STATUS_PURGED;
            $deletion->purged_at = $now;
            $deletion->log('purged');
            $deletion->save();
            return true;
        });
    }

    /** 用户端看的注销进度 */
    public static function present(?AccountDeletion $deletion): ?array
    {
        if (!$deletion) {
            return null;
        }
        return [
            'id' => (int) $deletion->id,
            'status' => $deletion->status,
            'requested_at' => (int) $deletion->requested_at,
            'due_at' => (int) $deletion->due_at,
            'cancelled_at' => $deletion->cancelled_at,
            'completed_at' => $deletion->completed_at,
            'can_cancel' => $deletion->status === AccountDeletion::STATUS_PENDING,
        ];
    }

    /** 当前进行中的申请（冷静期） */
    public static function pendingFor(User $user): ?AccountDeletion
    {
        if ($user->deletion_due_at === null) {
            return null;
        }
        return AccountDeletion::where('user_id', $user->id)->where('status', AccountDeletion::STATUS_PENDING)
            ->orderByDesc('id')->first();
    }

    // ───────────────────────── 内部 ─────────────────────────

    private function verify(User $user, string $method, array $input): void
    {
        if ($method === AccountDeletion::VERIFY_PASSWORD) {
            $key = 'account_deletion_pw:' . $user->id;
            if (RateLimiter::tooManyAttempts($key, self::PASSWORD_MAX_ATTEMPTS)) {
                throw new AccountDeletionException('password_locked', '密码错误次数过多，请稍后再试或改用邮箱验证码');
            }
            $password = (string) ($input['password'] ?? '');
            if ($password === '' || !Helper::multiPasswordVerify($user->password_algo, $user->password_salt, $password, $user->password)) {
                RateLimiter::hit($key, 3600);
                throw new AccountDeletionException('password_wrong', '密码不正确');
            }
            RateLimiter::clear($key);
            return;
        }
        if ($method === AccountDeletion::VERIFY_EMAIL_CODE) {
            if (!DeletionCode::verify($user, (string) ($input['email_code'] ?? ''))) {
                throw new AccountDeletionException('code_wrong', '验证码不正确或已过期');
            }
            return;
        }
        throw new AccountDeletionException('verify_required', '请输入密码或邮箱验证码');
    }

    /**
     * 匿名化（须在事务里、已锁住用户行）。账号这一行留着，订单、工单、退款单等在保留期内仍挂在它下面，
     * 财务统计不受影响；能认出是谁的字段全部换掉。
     */
    private function anonymize(User $user, AccountDeletion $deletion, int $now): void
    {
        $userId = (int) $user->id;

        // 余额作废要进余额流水（财务对账）；佣金余额没有流水表，金额记在存档和 forfeited_commission
        $balance = (int) $user->balance;
        if ($balance !== 0) {
            $user->balance = 0;
            $user->save();
            BalanceLedger::record($user, BalanceLog::TYPE_ACCOUNT_DELETED, -$balance, [
                'ref_type' => 'account_deletion',
                'ref_id' => (string) $deletion->id,
                'remark' => '注销账号，余额作废',
            ]);
        }

        $user->forceFill([
            'email' => self::placeholderEmail($userId),
            'password' => Hash::make(bin2hex(random_bytes(24))),
            'password_algo' => null,
            'password_salt' => null,
            'token' => Helper::guid(),
            'uuid' => Helper::guid(true),
            'telegram_id' => null,
            'commission_balance' => 0,
            'banned' => 1,
            'remind_expire' => 0,
            'remind_traffic' => 0,
            'auto_renew' => 0,
            'payg_auto_topup' => 0,
            'plan_id' => null,
            'group_id' => null,
            'plan_options' => null,
            'admin_group_ids' => null,
            'subscribe_prefs' => null,
            'transfer_enable' => 0,
            'transfer_topup' => 0,
            'last_login_ip' => null,
            'deletion_due_at' => null,
            'account_deleted_at' => $now,
        ]);
        // 占位邮箱没有验证这回事：清掉验证状态，后台列表不再显示「待验证」（原来的验证时间已记在存档里）
        foreach (['email_verify_token', 'email_verify_code', 'email_verify_pending_email', 'email_verify_started_at', 'email_verified_at', 'email_verify_source', 'email_verify_reminded_at'] as $column) {
            if (Schema::hasColumn('v2_user', $column)) {
                $user->setAttribute($column, null);
            }
        }
        $user->save();

        // 所有登录会话、AI 助手令牌
        $user->tokens()->delete();
        if (Schema::hasTable('v2_mcp_oauth_grant')) {
            DB::table('v2_mcp_oauth_grant')->where('user_id', $userId)->delete();
        }
        // 邀请码作废（留墓碑占住字符串，外流的邀请链接不会被别人抢注），被邀请人不再给他返佣
        InviteCode::where('user_id', $userId)->where('status', InviteCode::STATUS_UNUSED)
            ->update(['status' => InviteCode::STATUS_DELETED, 'updated_at' => $now]);
        User::where('invite_user_id', $userId)->update(['invite_user_id' => null]);
        // 保存的提现收款地址、到货提醒（按邮箱登记的）不再需要
        if (Schema::hasTable('v2_user_payout_profile')) {
            DB::table('v2_user_payout_profile')->where('user_id', $userId)->delete();
        }
        if (Schema::hasTable('v2_plan_restock_notify')) {
            DB::table('v2_plan_restock_notify')->where('user_id', $userId)->delete();
        }
        // 没关的工单关掉（内容留在原表里作证据，保留期满随账号一起删）
        Ticket::where('user_id', $userId)->where('status', Ticket::STATUS_OPENING)
            ->update(['status' => Ticket::STATUS_CLOSED, 'updated_at' => $now]);
    }

    /** 注销后 users 表里的邮箱：.invalid 是保留域名，永远收不到信，也不会和真实邮箱撞上 */
    public static function placeholderEmail(int $userId): string
    {
        return 'deleted-' . $userId . '@account-deleted.invalid';
    }

    /** 冷静期里账号还是停用时的样子（后台没动过） */
    private function stillFrozen(User $user): bool
    {
        return $user->plan_id === null && $user->group_id === null && (int) $user->transfer_enable === 0;
    }

    private function stateOf(User $user): array
    {
        $state = OrderOpenRecorder::stateOf($user);
        $state['auto_renew'] = (int) ($user->auto_renew ?? 0);
        $state['payg_auto_topup'] = (int) ($user->payg_auto_topup ?? 0);
        return $state;
    }

    /**
     * 把一组字段写回用户。UserObserver 在 plan_id / expired_at 变了而 next_reset_at 没变时会重算重置日：
     * 照快照恢复时重置相关的三个字段保存后再直接写一遍，不让它被重算覆盖（同 RefundService::applyState）。
     */
    private function applyState(User $user, array $state): void
    {
        foreach ($state as $field => $value) {
            $user->setAttribute($field, $field === 'reset_count' ? (int) $value : $value);
        }
        $user->save();
        $pin = array_intersect_key($state, array_flip(['next_reset_at', 'last_reset_at', 'reset_count']));
        if (array_key_exists('reset_count', $pin)) {
            $pin['reset_count'] = (int) $pin['reset_count'];
        }
        if ($pin !== []) {
            DB::table('v2_user')->where('id', $user->id)->update($pin);
            $user->setRawAttributes(array_merge($user->getAttributes(), $pin), true);
        }
    }

    private function requestedText(AccountDeletion $deletion): string
    {
        $rules = (array) (((array) $deletion->meta)['rules'] ?? []);
        $years = self::retentionLabel((int) ($rules['retention_days'] ?? AccountDeletionSettings::DEFAULT_RETENTION_DAYS));
        return "我们已收到您的账号注销申请。\n\n"
            . "· 套餐和订阅链接已立即停用。\n"
            . '· 账号将在 ' . date('Y-m-d H:i', (int) $deletion->due_at) . " 自动注销。在此之前登录网站即可撤回，套餐会恢复。\n"
            . '· 注销后，原邮箱、订单与支付记录、退款与工单记录会保留 ' . $years . "用于处理纠纷和拒付，到期自动清除；其余个人信息立即清除。\n"
            . "· 注销后可以用同一邮箱重新注册。\n\n"
            . '如果这不是您本人的操作，请立即登录撤回并修改密码。';
    }

    private function completedText(AccountDeletion $deletion): string
    {
        $rules = (array) (((array) $deletion->meta)['rules'] ?? []);
        $years = self::retentionLabel((int) ($rules['retention_days'] ?? AccountDeletionSettings::DEFAULT_RETENTION_DAYS));
        return "您的账号已按申请注销，无法再登录。\n\n"
            . '按注销须知，原邮箱、订单与支付记录、退款与工单记录将保留至 ' . date('Y-m-d', (int) $deletion->purge_at)
            . '（' . $years . "）用于处理纠纷和拒付，到期自动清除。\n\n"
            . '感谢您一直以来的使用。如需再次使用，可以用同一邮箱重新注册。';
    }

    /** 1095 天 → 3 年；不是整年的按天 */
    /** 存档保留多久按用户申请时同意的规则算（记在 meta.rules），之后后台改设置不影响已提交的申请 */
    private static function retentionSecondsFor(AccountDeletion $deletion): int
    {
        $days = (int) ((((array) ($deletion->meta ?? []))['rules'] ?? [])['retention_days'] ?? 0);
        return $days > 0 ? $days * 86400 : AccountDeletionSettings::fromSettings()->retentionSeconds();
    }

    public static function retentionLabel(int $days): string
    {
        return $days % 365 === 0 ? ($days / 365) . ' 年' : $days . ' 天';
    }

    private function mail(string $email, ?int $userId, string $subject, string $content): void
    {
        if ($email === '' || str_ends_with($email, '.invalid')) {
            return;
        }
        $name = admin_setting('app_name', 'XBoard');
        try {
            // 交易类邮件（不带 category）：不受通知偏好影响
            SendEmailJob::dispatch(array_filter([
                'email' => $email,
                'user_id' => $userId,
                'subject' => $subject . ' - ' . $name,
                'template_name' => 'notify',
                'template_value' => ['name' => $name, 'url' => admin_setting('app_url'), 'content' => $content],
            ], fn ($v) => $v !== null), MailLane::INSTANT);
        } catch (\Throwable $e) {
            Log::warning('[account-deletion] 通知邮件入队失败', ['email' => $email, 'error' => $e->getMessage()]);
        }
    }
}
