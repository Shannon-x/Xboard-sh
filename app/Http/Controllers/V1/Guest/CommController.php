<?php

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\Controller;
use App\Services\Commission\InviteDiscount;
use App\Services\Mcp\McpConfig;
use App\Services\Plugin\HookManager;
use App\Services\Recharge\RechargeConfig;
use App\Services\AccountDeletion\AccountDeletionSettings;
use App\Services\Refund\RefundSettings;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Support\Facades\Http;

class CommController extends Controller
{
    public function config()
    {
        $data = [
            'tos_url' => admin_setting('tos_url'),
            'is_email_verify' => (int) admin_setting('email_verify', 0) ? 1 : 0,
            'is_invite_force' => (int) admin_setting('invite_force', 0) ? 1 : 0,
            'email_whitelist_suffix' => (int) admin_setting('email_whitelist_enable', 0)
                ? Helper::getEmailSuffix()
                : 0,
            'is_captcha' => (int) admin_setting('captcha_enable', 0) ? 1 : 0,
            'captcha_type' => admin_setting('captcha_type', 'recaptcha'),
            'recaptcha_site_key' => admin_setting('recaptcha_site_key'),
            'recaptcha_v3_site_key' => admin_setting('recaptcha_v3_site_key'),
            'recaptcha_v3_score_threshold' => admin_setting('recaptcha_v3_score_threshold', 0.5),
            'turnstile_site_key' => admin_setting('turnstile_site_key'),
            'app_description' => admin_setting('app_description'),
            'app_url' => admin_setting('app_url'),
            'logo' => admin_setting('logo'),
            'google_login_enable' => (int) admin_setting('google_login_enable', 0) ? 1 : 0,
            'google_login_url' => url('/api/v1/passport/auth/google/redirect'),
            // 增值节点组在用户端的区块标题（站点级）；空字符串 = 前端用 i18n 默认
            'addon_group_label' => (string) admin_setting('addon_group_label', ''),
            // 被邀请人首单优惠百分比（0 = 关）：注册页 / 套餐页据此提示「通过邀请注册首单 x 折」
            'invite_first_order_discount' => InviteDiscount::percent(),
            // AI 助手总开关：前台首页的 AI 助手版块只在打开时显示（游客也要知道，所以放在这里）
            'ai_assistant_enable' => McpConfig::fromSettings()->enabled ? 1 : 0,
            // 自助退款：首页 / 套餐页的「N 小时内符合条件全额退款」宣传和服务条款里的退款条款只在打开时出现
            // （游客下单前就要看到，所以放在这里）。数字跟后台设置走，前端不写死
            ...RefundSettings::fromSettings()->toGuestArray(),
            // 自助注销：开着时带上冷静期和存档保留期，服务条款和设置页的注销入口据此显示
            ...AccountDeletionSettings::fromSettings()->toGuestArray(),
            // 保持向后兼容
            'is_recaptcha' => (int) admin_setting('captcha_enable', 0) ? 1 : 0,
            // 余额充值：开关、金额上下限（元）、赠送档位、快捷金额
            ...RechargeConfig::fromSettings()->toGuestArray(),
        ];

        $data = HookManager::filter('guest_comm_config', $data);

        return $this->success($data);
    }
}
