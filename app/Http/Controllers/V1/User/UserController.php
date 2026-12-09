<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Services\Commission\CommissionTransfer;
use App\Services\Commission\InviteDiscount;
use App\Services\EmailVerification;
use App\Http\Requests\User\UserChangePassword;
use App\Http\Requests\User\UserTransfer;
use App\Http\Requests\User\UserUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\AuthService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class UserController extends Controller
{
    protected $loginService;

    public function __construct(
        LoginService $loginService
    ) {
        $this->loginService = $loginService;
    }

    public function getActiveSession(Request $request)
    {
        $user = $request->user();
        $authService = new AuthService($user);
        return $this->success($authService->getSessions());
    }

    public function removeActiveSession(Request $request)
    {
        // 缺参或传数组原来在 removeSession(string) 处 TypeError → 500
        $request->validate([
            'session_id' => 'required|integer|min:1',
        ]);
        $user = $request->user();
        $authService = new AuthService($user);
        return $this->success($authService->removeSession((string) $request->input('session_id')));
    }

    public function logout(Request $request)
    {
        // instanceof 防 TransientToken；sanctum guard 下 Bearer 请求恒为 PersonalAccessToken
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }
        return $this->success(true);
    }

    public function checkLogin(Request $request)
    {
        $data = [
            'is_login' => $request->user()?->id ? true : false
        ];
        if ($request->user()?->is_admin) {
            $data['is_admin'] = true;
        }
        return $this->success($data);
    }

    public function changePassword(UserChangePassword $request)
    {
        $user = $request->user();

        // 老密码错误计数：原实现完全不限流，已盗 token 的攻击者可在线撞库 old_password，得手后改密 + 踢掉所有 session
        // 这里复用 PASSWORD_ERROR_LIMIT cache key 与登录共享同一窗口（按 user.email），命中规则同 LoginService
        $email = (string) ($user->email ?? '');
        if ((int) admin_setting('password_limit_enable', true) && $email !== '') {
            $key = \App\Utils\CacheKey::get('PASSWORD_ERROR_LIMIT', $email);
            $errorCount = (int) \Illuminate\Support\Facades\Cache::get($key, 0);
            if ($errorCount >= (int) admin_setting('password_limit_count', 5)) {
                return $this->fail([429, __('There are too many password errors, please try again after :minute minutes.', [
                    'minute' => admin_setting('password_limit_expire', 60),
                ])]);
            }
        }

        if (
            !Helper::multiPasswordVerify(
                $user->password_algo,
                $user->password_salt,
                $request->input('old_password'),
                $user->password
            )
        ) {
            if ((int) admin_setting('password_limit_enable', true) && $email !== '') {
                $key = \App\Utils\CacheKey::get('PASSWORD_ERROR_LIMIT', $email);
                $errorCount = (int) \Illuminate\Support\Facades\Cache::get($key, 0);
                \Illuminate\Support\Facades\Cache::put(
                    $key,
                    $errorCount + 1,
                    60 * (int) admin_setting('password_limit_expire', 60)
                );
            }
            return $this->fail([400, __('The old password is wrong')]);
        }
        $user->password = password_hash($request->input('new_password'), PASSWORD_DEFAULT);
        $user->password_algo = NULL;
        $user->password_salt = NULL;
        if (!$user->save()) {
            return $this->fail([400, __('Save failed')]);
        }

        // 改密成功后清掉错误计数，避免合法用户被自己之前的错试影响
        if ($email !== '') {
            \Illuminate\Support\Facades\Cache::forget(\App\Utils\CacheKey::get('PASSWORD_ERROR_LIMIT', $email));
        }

        $currentToken = $user->currentAccessToken();
        if ($currentToken) {
            $user->tokens()->where('id', '!=', $currentToken->id)->delete();
        } else {
            $user->tokens()->delete();
        }

        return $this->success(true);
    }

    public function info(Request $request)
    {
        $user = User::where('id', $request->user()->id)
            ->select([
                'email',
                'transfer_enable',
                'last_login_at',
                'created_at',
                'banned',
                'remind_expire',
                'remind_traffic',
                'mail_suppressed_at',
                'mail_suppressed_reason',
                'email_verified_at',
                'email_verify_started_at',
                'email_verify_sent_at',
                'email_verify_pending_email',
                'email_verify_token_expires_at',
                'email_verify_code',
                'email_verify_code_attempts',
                'auto_renew',
                'payg_auto_topup',
                'expired_at',
                'balance',
                'commission_balance',
                'plan_id',
                'plan_options',
                'discount',
                'commission_rate',
                'telegram_id',
                'uuid',
                // 注销冷静期：预定执行注销的时间。有值时前端只显示注销进度和撤回（其余接口返回 423）
                'deletion_due_at',
            ])
            ->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        $user['avatar_url'] = 'https://cdn.v2ex.com/gravatar/' . md5($user->email) . '?s=64&d=identicon';
        // 邮箱软验证状态（横幅、倒计时、限制态）；派生键，老前端不读
        $user['email_verification'] = EmailVerification::view($user);
        // 被邀请人首单优惠：百分比 + 本人是否还能享受（有邀请人、尚无有效订单）
        $user['invite_first_order_discount'] = InviteDiscount::percent();
        $user['invite_first_order_discount_eligible'] = InviteDiscount::eligible($request->user());
        // 验证码哈希 / 计次 / 有效期只给 view() 派生 code_sent 用，不下发
        unset($user['email_verify_sent_at'], $user['email_verify_pending_email'], $user['email_verify_token_expires_at'], $user['email_verify_code'], $user['email_verify_code_attempts']);
        if (!$request->boolean('include_addon_groups') && $user->plan_options) {
            $user->plan_options = array_intersect_key($user->plan_options, \App\Services\PlanCustomizationService::LIMITS);
        }
        return $this->success($user);
    }

    public function getStat(Request $request)
    {
        $stat = [
            Order::where('status', 0)
                ->where('user_id', $request->user()->id)
                ->count(),
            Ticket::where('status', 0)
                ->where('user_id', $request->user()->id)
                ->count(),
            User::where('invite_user_id', $request->user()->id)
                ->count()
        ];
        return $this->success($stat);
    }

    public function getSubscribe(Request $request)
    {
        $user = User::where('id', $request->user()->id)
            ->select([
                'plan_id',
                'token',
                'expired_at',
                'u',
                'd',
                'transfer_enable',
                'email',
                'uuid',
                'device_limit',
                'speed_limit',
                'next_reset_at',
                'plan_options',
                'transfer_topup',
                'admin_group_ids'
            ])
            ->first();
        if (!$user) {
            return $this->fail([400, __('The user does not exist')]);
        }
        $customizer = app(\App\Services\PlanCustomizationService::class);
        $planModel = null;
        if ($user->plan_id) {
            $planModel = Plan::find($user->plan_id);
            if (!$planModel) {
                return $this->fail([400, __('Subscription plan does not exist')]);
            }
            $user['plan'] = $customizer->forLegacyUser($planModel, $user);
        }
        $user['subscribe_url'] = Helper::getSubscribeUrl($user['token']);
        $userService = new UserService();
        $user['reset_day'] = $userService->getResetDay($user);
        // 续费助手、流量加购要用到上面没 select 的列（余额、折扣、banned 等），单独取一份完整的
        $fullUser = User::find($request->user()->id);
        // 纯新增键，旧前端不读：本周期流量加购规则 / 已加购量，以及此刻生效的增值线路（带展示名）。
        // topupSummary 要看 banned：传精简后的 $user 时它读到 null，封禁用户也显示可加购
        $user['traffic_topup'] = $customizer->topupSummary($planModel, $fullUser);
        $user['addon_groups'] = $customizer->addonGroupsForUser($planModel, $user);
        $user['renew'] = app(\App\Services\RenewService::class)->payload($fullUser);
        // 上网按量钱包摘要（按量余额、本月用量、保底、自动补充）；不是按量套餐时为 null。纯新增键
        $user['payg'] = app(\App\Services\Payg\PaygService::class)->status($fullUser);
        if (!$request->boolean('include_addon_groups') && $user->plan_options) {
            $user->plan_options = array_intersect_key($user->plan_options, \App\Services\PlanCustomizationService::LIMITS);
        } elseif ($user->plan_options) {
            // granted_groups 在响应里始终是「此刻生效」的集合（套餐实时包含 ∪ 已购 ∪ 管理员授予），
            // 前端据此判断哪些增值线路已解锁；它是派生键，回传时服务端忽略。
            $options = $user->plan_options;
            $options[\App\Services\PlanCustomizationService::GRANTED_KEY] = $user->addonGroupIds();
            $user->plan_options = $options;
        }
        $user = HookManager::filter('user.subscribe.response', $user);
        return $this->success($user);
    }

    public function resetSecurity(Request $request)
    {
        $user = $request->user();
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        if (!$user->save()) {
            return $this->fail([400, __('Reset failed')]);
        }
        return $this->success(Helper::getSubscribeUrl($user->token));
    }

    public function update(UserUpdate $request)
    {
        $updateData = $request->only([
            'remind_expire',
            'remind_traffic',
            'auto_renew',
            'payg_auto_topup',
        ]);

        $user = $request->user();
        try {
            $user->update($updateData);
            // 老前端走这条改到期 / 流量提醒：同步成偏好记录（来源 legacy），与新的通知设置页保持一致
            \App\Services\Notification\NotificationPreference::syncLegacy($user, $updateData, \App\Models\UserNotificationPref::SOURCE_LEGACY, $request->ip());
        } catch (\Exception $e) {
            return $this->fail([400, __('Save failed')]);
        }

        return $this->success(true);
    }

    public function transfer(UserTransfer $request)
    {
        // 门槛（邮箱软验证、可选的人数门槛）与划转本身都在 CommissionTransfer，AI 助手走同一套
        CommissionTransfer::assertAllowed($request->user());
        try {
            CommissionTransfer::move((int) $request->user()->id, (int) $request->input('transfer_amount'));
        } catch (\Exception $e) {
            return $this->fail([400, $e->getMessage()]);
        }
        return $this->success(true);
    }

    public function getQuickLoginUrl(Request $request)
    {
        $user = $request->user();

        // redirect[]=x 原来在 generateQuickLoginUrl(?string) 处 TypeError → 500；非字符串按未传处理
        $redirect = $request->input('redirect');
        $url = $this->loginService->generateQuickLoginUrl($user, is_string($redirect) ? $redirect : null);
        return $this->success($url);
    }
}
