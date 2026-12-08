<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletion;
use App\Models\User;
use App\Services\AccountDeletion\AccountDeletionEligibility;
use App\Services\AccountDeletion\AccountDeletionException;
use App\Services\AccountDeletion\AccountDeletionService;
use App\Services\AccountDeletion\AccountDeletionSettings;
use App\Services\AccountDeletion\DeletionCode;
use Illuminate\Http\Request;

/**
 * 用户端自助注销：规则与能否申请、发邮箱验证码、申请、撤回。
 *
 * 申请成功那一刻套餐和订阅链接就停用，账号进入冷静期；冷静期里登录只能看进度、撤回或退出
 * （中间件 User 只放行 status / cancel 等几条）。四条路径都登记在 sufe-middleware-rs 的 pathname.rs。
 */
class AccountDeletionController extends Controller
{
    /** 不能申请 / 出错时给用户看的兜底文案（前端按 reason 代码显示自己语言的文案） */
    private const MESSAGES = AccountDeletionEligibility::MESSAGES + [
        'verify_required' => '请输入密码或邮箱验证码',
        'password_wrong' => '密码不正确',
        'password_locked' => '密码错误次数过多，请稍后再试或改用邮箱验证码',
        'code_wrong' => '验证码不正确或已过期',
        'code_cooldown' => '验证码刚发过，请稍后再试',
        'code_daily_limit' => '今天发送验证码的次数已达上限，请明天再试或改用密码验证',
        'forfeit_unconfirmed' => '账户里还有余额或佣金，注销后会作废，请确认',
        'terms_unconfirmed' => '请先阅读并同意注销须知',
        'not_found' => '没有可以撤回的注销申请',
    ];

    /**
     * 设置页「注销账号」用：规则（冷静期、保留期）、现在能不能申请（不能的原因）、会作废的余额 / 佣金、
     * 进行中的申请（冷静期里显示倒计时和撤回）。
     */
    public function status(Request $request)
    {
        $user = User::findOrFail($request->user()->id);
        $settings = AccountDeletionSettings::fromSettings();
        $pending = AccountDeletionService::pendingFor($user);
        return $this->success([
            'policy' => $settings->policy(),
            'blockers' => $pending ? [] : AccountDeletionEligibility::blockers($user, $settings),
            'forfeit' => [
                'balance' => max(0, (int) $user->balance),
                'commission_balance' => max(0, (int) $user->commission_balance),
            ],
            'email' => (string) $user->email,
            'request' => AccountDeletionService::present($pending),
        ]);
    }

    /** 给账号邮箱发 6 位验证码（不记得密码、用 Google 登录的用户用） */
    public function sendCode(Request $request)
    {
        $user = User::findOrFail($request->user()->id);
        $blockers = AccountDeletionEligibility::blockers($user, AccountDeletionSettings::fromSettings());
        if ($blockers !== []) {
            return $this->refused(AccountDeletionException::blocked($blockers[0]));
        }
        try {
            return $this->success(DeletionCode::send($user));
        } catch (AccountDeletionException $e) {
            return $this->refused($e);
        }
    }

    public function apply(Request $request)
    {
        $data = $request->validate([
            'method' => 'required|string|in:' . AccountDeletion::VERIFY_PASSWORD . ',' . AccountDeletion::VERIFY_EMAIL_CODE,
            'password' => 'nullable|string|max:128',
            'email_code' => 'nullable|string|max:16',
            'reason' => 'nullable|string|in:' . implode(',', AccountDeletion::REASONS),
            'reason_text' => 'nullable|string|max:500',
            'terms_version' => 'nullable|string|max:32|regex:/^[A-Za-z0-9._\-]+$/',
            'agree_terms' => 'required|boolean',
            'confirm_forfeit' => 'nullable|boolean',
        ]);
        $user = User::findOrFail($request->user()->id);
        try {
            $deletion = (new AccountDeletionService())->request($user, $data, [
                'ip' => $request->ip(),
                'ua' => (string) $request->userAgent(),
            ]);
        } catch (AccountDeletionException $e) {
            return $this->refused($e);
        }
        return $this->success(AccountDeletionService::present($deletion));
    }

    public function cancel(Request $request)
    {
        $user = User::findOrFail($request->user()->id);
        try {
            $deletion = (new AccountDeletionService())->cancel($user);
        } catch (AccountDeletionException $e) {
            return $this->refused($e);
        }
        return $this->success(AccountDeletionService::present($deletion));
    }

    private function refused(AccountDeletionException $e)
    {
        $reason = $e->reason;
        $code = str_starts_with($reason, 'blocked:') ? substr($reason, strlen('blocked:')) : $reason;
        return $this->fail([400, self::MESSAGES[$code] ?? $e->getMessage()], ['reason' => $code]);
    }
}
