<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\EmailVerification;
use App\Http\Requests\Admin\ConfigSave;
use App\Models\SubscribeTemplate;
use App\Services\Auth\GoogleLoginService;
use App\Services\Billing\BillingDocumentService;
use App\Services\Billing\BillingPayService;
use App\Services\Notification\NotificationPreference;
use App\Services\MailService;
use App\Services\Commission\CommissionNotifier;
use App\Services\Commission\WithdrawalConfig;
use App\Services\Recharge\RechargeConfig;
use App\Services\TelegramService;
use App\Services\ThemeService;
use App\Services\TicketAttachment\AttachmentConfig;
use App\Services\TicketAttachment\AttachmentStorageFactory;
use App\Utils\Dict;
use Illuminate\Http\Request;

class ConfigController extends Controller
{
    /**
     * 工单附件「测试存储连接」：用请求里的表单值（未保存也行）覆盖已保存配置，
     * 写入 → 读回 → 删除一个探针对象。失败把驱动侧的原话带回去，方便对照 R2 / MinIO 的报错。
     */
    public function testTicketAttachmentStorage(Request $request)
    {
        $override = array_filter(
            $request->only(array_keys(AttachmentConfig::DEFAULTS)),
            static fn($v) => $v !== null && $v !== ''
        );
        $config = AttachmentConfig::fromSettings($override);
        try {
            $storage = AttachmentStorageFactory::make($config);
            $storage->probe();
        } catch (\Throwable $e) {
            return $this->fail([400, '存储测试失败：' . $e->getMessage()]);
        }
        return $this->success([
            'driver' => $config->driver,
            'endpoint' => $config->driver === AttachmentConfig::DRIVER_S3
                ? ($config->s3['endpoint'] ?: "https://s3.{$config->s3['region']}.amazonaws.com")
                : storage_path('app/ticket-attachments'),
            'bucket' => $config->driver === AttachmentConfig::DRIVER_S3 ? $config->s3['bucket'] : null,
        ]);
    }

    public function getEmailTemplate()
    {
        $path = resource_path('views/mail/');
        $files = array_map(function ($item) use ($path) {
            return str_replace($path, '', $item);
        }, glob($path . '*'));
        return $this->success($files);
    }

    public function getThemeTemplate()
    {
        $path = public_path('theme/');
        $files = array_map(function ($item) use ($path) {
            return str_replace($path, '', $item);
        }, glob($path . '*'));
        return $this->success($files);
    }

    public function testSendMail(Request $request)
    {
        $mailLog = MailService::sendEmail([
            'email' => $request->user()->email,
            'subject' => 'This is xboard test email',
            'template_name' => 'notify',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'content' => 'This is xboard test email',
                'url' => admin_setting('app_url')
            ]
        ]);
        return response([
            'data' => $mailLog,
        ]);
    }
    public function setTelegramWebhook(Request $request)
    {
        $hookUrl = $this->resolveTelegramWebhookUrl();
        if (blank($hookUrl)) {
            return $this->fail([422, 'Telegram Webhook地址未配置']);
        }
        // 优先用独立的 telegram_webhook_secret（可单独轮换、与 bot_token 解耦）；
        // 未设置时回退到历史 md5(bot_token)，保证升级前部署不变行为。
        $botToken = $request->input('telegram_bot_token', admin_setting('telegram_bot_token'));
        $accessToken = (string) admin_setting('telegram_webhook_secret', '');
        if ($accessToken === '') {
            $accessToken = md5((string) $botToken);
        }
        $hookUrl .= '?' . http_build_query([
            'access_token' => $accessToken,
        ]);
        $telegramService = new TelegramService($request->input('telegram_bot_token'));
        $telegramService->getMe();
        $telegramService->setWebhook(url: $hookUrl);
        $telegramService->registerBotCommands();
        return $this->success([
            'success' => true,
            'webhook_url' => $hookUrl,
            'webhook_base_url' => $this->getTelegramWebhookBaseUrl(),
        ]);
    }

    public function fetch(Request $request)
    {
        $key = $request->input('key');
        $configMappings = $this->getConfigMappings();
        if ($key && isset($configMappings[$key])) {
            return $this->success([$key => $configMappings[$key]]);
        }

        return $this->success($configMappings);
    }

    /**
     * 获取配置映射数据
     * 
     * @return array 配置映射数组
     */
    private function getConfigMappings(): array
    {
        return [
            'invite' => [
                'invite_force' => (bool) admin_setting('invite_force', 0),
                'invite_commission' => admin_setting('invite_commission', 10),
                'invite_gen_limit' => admin_setting('invite_gen_limit', 5),
                'invite_custom_code_enable' => (bool) admin_setting('invite_custom_code_enable', 1),
                'invite_never_expire' => (bool) admin_setting('invite_never_expire', 0),
                'commission_first_time_enable' => (bool) admin_setting('commission_first_time_enable', 1),
                'commission_auto_check_enable' => (bool) admin_setting('commission_auto_check_enable', 1),
                'commission_withdraw_limit' => admin_setting('commission_withdraw_limit', 100),
                'commission_withdraw_method' => admin_setting('commission_withdraw_method', Dict::WITHDRAW_METHOD_WHITELIST_DEFAULT),
                'withdraw_close_enable' => (bool) admin_setting('withdraw_close_enable', 0),
                'commission_distribution_enable' => (bool) admin_setting('commission_distribution_enable', 0),
                'commission_distribution_l1' => admin_setting('commission_distribution_l1'),
                'commission_distribution_l2' => admin_setting('commission_distribution_l2'),
                'commission_distribution_l3' => admin_setting('commission_distribution_l3'),
                // 提现工作流：链列表 / 单笔上限 / USDT 参考汇率 / 是否必须二维码 / 结算感谢语（默认值集中在 WithdrawalConfig）
                ...WithdrawalConfig::fromSettings()->toAdminArray(),
                // 推广增长：被邀请人首单优惠（百分比，0 = 关）
                'invite_first_order_discount' => (int) admin_setting('invite_first_order_discount', 0),
                // 阶梯佣金比例（按付费被邀请人数取档）
                'commission_tier_enable' => (bool) admin_setting('commission_tier_enable', 0),
                'commission_tier_2_min' => (int) admin_setting('commission_tier_2_min', 10),
                'commission_tier_2_rate' => (int) admin_setting('commission_tier_2_rate', 15),
                'commission_tier_3_min' => (int) admin_setting('commission_tier_3_min', 30),
                'commission_tier_3_rate' => (int) admin_setting('commission_tier_3_rate', 20),
                'commission_period_auto_enable' => (bool) admin_setting('commission_period_auto_enable', 0),
                'commission_period_auto_min_invitees' => (int) admin_setting('commission_period_auto_min_invitees', 50),
                'commission_notify_enable' => (bool) admin_setting('commission_notify_enable', 1),
                // 入账通知多久一封：instant 每轮结算 / daily 每天 12:00 / weekly 每周一 12:00
                'commission_notify_frequency' => CommissionNotifier::frequency(),
                'commission_leaderboard_enable' => (bool) admin_setting('commission_leaderboard_enable', 0),
            ],
            'site' => [
                'logo' => admin_setting('logo'),
                'force_https' => (int) admin_setting('force_https', 0),
                'stop_register' => (int) admin_setting('stop_register', 0),
                'app_name' => admin_setting('app_name', 'XBoard'),
                'app_description' => admin_setting('app_description', 'XBoard is best!'),
                'app_url' => admin_setting('app_url'),
                'subscribe_url' => admin_setting('subscribe_url'),
                'try_out_plan_id' => (int) admin_setting('try_out_plan_id', 0),
                'try_out_hour' => (int) admin_setting('try_out_hour', 1),
                'tos_url' => admin_setting('tos_url'),
                'currency' => admin_setting('currency', 'CNY'),
                'currency_symbol' => admin_setting('currency_symbol', '¥'),
                'ticket_must_wait_reply' => (bool) admin_setting('ticket_must_wait_reply', 0),
            ],
            // 工单附件（存储驱动 / 体积与数量限制 / 自动清理）—— 默认值集中在 AttachmentConfig
            'ticket' => [
                ...AttachmentConfig::fromSettings()->toAdminArray(),
                // 工单分类：隐藏哪些分类（逗号分隔 code）、是否开放「建议与反馈」
                'ticket_category_hidden' => (string) admin_setting('ticket_category_hidden', ''),
                'ticket_feedback_enable' => (bool) (int) admin_setting('ticket_feedback_enable', 1),
            ],
            'subscribe' => [
                'plan_change_enable' => (bool) admin_setting('plan_change_enable', 1),
                'reset_traffic_method' => (int) admin_setting('reset_traffic_method', 0),
                'advance_cycle_used_ratio' => (float) admin_setting('advance_cycle_used_ratio', 0.95),
                'surplus_enable' => (bool) admin_setting('surplus_enable', 1),
                'addon_group_label' => (string) admin_setting('addon_group_label', ''),
                'auto_renew_enable' => (bool) admin_setting('auto_renew_enable', 1),
                'auto_renew_lead_hours' => (int) admin_setting('auto_renew_lead_hours', 24),
                'auto_renew_grace_hours' => (int) admin_setting('auto_renew_grace_hours', 72),
                'renew_prompt_days' => (int) admin_setting('renew_prompt_days', 7),
                'new_order_event_id' => (int) admin_setting('new_order_event_id', 0),
                'renew_order_event_id' => (int) admin_setting('renew_order_event_id', 0),
                'change_order_event_id' => (int) admin_setting('change_order_event_id', 0),
                'show_info_to_server_enable' => (bool) admin_setting('show_info_to_server_enable', 0),
                'show_protocol_to_server_enable' => (bool) admin_setting('show_protocol_to_server_enable', 0),
                'ticket_active_subscription_required' => (bool) admin_setting('ticket_active_subscription_required', 0),
                'default_remind_expire' => (bool) admin_setting('default_remind_expire', 1),
                'default_remind_traffic' => (bool) admin_setting('default_remind_traffic', 1),
                'subscribe_path' => admin_setting('subscribe_path', 's'),
            ],
            // 余额充值：开关、单笔上下限（元）、赠送档位、快捷金额 —— 默认值集中在 RechargeConfig
            'recharge' => RechargeConfig::fromSettings()->toAdminArray(),
            // 上网按量：认定哪些套餐、月度保底、首充 / 档位赠送、自动补充 —— 默认值集中在 PaygConfig
            'payg' => \App\Services\Payg\PaygConfig::fromSettings()->toAdminArray(),
            // 客户 AI 助手（MCP）：总开关、试点名单、接入地址、AI 下单总闸与上限 —— 默认值集中在 McpConfig
            'mcp' => \App\Services\Mcp\McpConfig::fromSettings()->toAdminArray(),
            'frontend' => [
                'frontend_theme' => admin_setting('frontend_theme', 'Xboard'),
                'frontend_theme_sidebar' => admin_setting('frontend_theme_sidebar', 'light'),
                'frontend_theme_header' => admin_setting('frontend_theme_header', 'dark'),
                'frontend_theme_color' => admin_setting('frontend_theme_color', 'default'),
                'frontend_background_url' => admin_setting('frontend_background_url'),
            ],
            // 用户访问记录（Rust 节点 → S3）：开关、批次间隔、保留天数和存储 —— 默认值集中在 AccessLogConfig
            'access_log' => \App\Services\AccessLog\AccessLogConfig::fromSettings()->toAdminArray(),
            // 滥用预警：开关、通知和各条判定的阈值，默认值集中在 AbuseConfig
            'abuse' => \App\Services\Abuse\AbuseConfig::fromSettings()->toAdminArray(),
            'server' => [
                'server_token' => admin_setting('server_token'),
                'server_pull_interval' => admin_setting('server_pull_interval', 60),
                'server_push_interval' => admin_setting('server_push_interval', 60),
                'device_limit_mode' => (int) admin_setting('device_limit_mode', 0),
                'server_ws_enable' => (bool) admin_setting('server_ws_enable', 1),
                'server_ws_url' => admin_setting('server_ws_url', ''),
            ],
            'email' => [
                'email_template' => admin_setting('email_template', 'default'),
                'email_host' => admin_setting('email_host'),
                'email_port' => admin_setting('email_port'),
                'email_username' => admin_setting('email_username'),
                'email_password' => admin_setting('email_password'),
                'email_encryption' => admin_setting('email_encryption'),
                'email_from_address' => admin_setting('email_from_address'),
                'remind_mail_enable' => (bool) admin_setting('remind_mail_enable', false),
                'remind_traffic_percent' => \App\Services\Billing\BillingDocumentService::trafficWarnPercent(),
                'remind_traffic_exhausted_enable' => \App\Services\Billing\BillingDocumentService::trafficExhaustedEnabled(),
                // 收据 / 续费账单（带 PDF）：付款开通后发收据；到期前 N 天发首张账单，到期前 24h 的提醒换成带账单的版本
                'billing_receipt_enable' => (bool) (int) admin_setting('billing_receipt_enable', 1),
                'billing_invoice_enable' => (bool) (int) admin_setting('billing_invoice_enable', 1),
                'billing_invoice_days' => (int) admin_setting('billing_invoice_days', 7),
                // 账单邮件里的免登录付款链接：开关、到期后仍能付的天数
                'billing_pay_link_enable' => BillingPayService::enabled(),
                'billing_pay_link_days' => BillingPayService::graceDays(),
                'billing_locale' => (string) admin_setting('billing_locale', 'zh-CN'),
                'billing_issuer' => (string) admin_setting('billing_issuer', ''),
                'billing_logo' => (string) admin_setting('billing_logo', ''),
                'billing_recommend_plan_ids' => (string) admin_setting('billing_recommend_plan_ids', ''),
                'billing_expired_enable' => (bool) (int) admin_setting('billing_expired_enable', 1),
                'billing_winback_enable' => (bool) (int) admin_setting('billing_winback_enable', 1),
                'billing_winback_days' => (string) admin_setting('billing_winback_days', '7,30'),
                'billing_winback_coupon' => (string) admin_setting('billing_winback_coupon', ''),
                'mail_digest_enable' => (bool) (int) admin_setting('mail_digest_enable', 1),
                // 归档存储位置（本地 / S3 兼容）与保留期；投递日志的保留期也在这里
                // 已续费 / 已失效的账单记录保留天数，0 = 永久（收据始终保留，只存内容快照、不存 PDF 文件）
                'billing_invoice_retention_days' => BillingDocumentService::invoiceRetentionDays(),
                'mail_log_retention_days' => (int) admin_setting('mail_log_retention_days', 180),
                // 通知偏好：哪些类别允许用户自己关掉、页脚链接文案、批量邮件要不要带 List-Unsubscribe 头
                'notify_optional_categories' => implode(',', NotificationPreference::optionalCategories()),
                'notify_footer_label' => (string) admin_setting('notify_footer_label', ''),
                'notify_list_unsubscribe_enable' => NotificationPreference::listUnsubscribeEnabled(),
                // 邮箱软验证（注册 / 付款后发一次性链接，宽限期过后限制）
                'email_verify_nudge_enable' => EmailVerification::enabled(),
                'email_verify_grace_days' => EmailVerification::graceDays(),
                'email_verify_restrict_mode' => EmailVerification::restrictMode(),
                'email_verify_remind_days' => EmailVerification::remindDaysBefore(),
                'email_verify_mx_check' => EmailVerification::mxCheckEnabled(),
            ],
            'telegram' => [
                'telegram_bot_enable' => (bool) admin_setting('telegram_bot_enable', 0),
                'telegram_bot_token' => admin_setting('telegram_bot_token'),
                'telegram_webhook_secret' => admin_setting('telegram_webhook_secret'),
                'telegram_webhook_url' => admin_setting('telegram_webhook_url'),
                'telegram_discuss_link' => admin_setting('telegram_discuss_link')
            ],
            'app' => [
                'windows_version' => admin_setting('windows_version', ''),
                'windows_download_url' => admin_setting('windows_download_url', ''),
                'macos_version' => admin_setting('macos_version', ''),
                'macos_download_url' => admin_setting('macos_download_url', ''),
                'android_version' => admin_setting('android_version', ''),
                'android_download_url' => admin_setting('android_download_url', '')
            ],
            'safe' => [
                'email_verify' => (bool) admin_setting('email_verify', 0),
                'safe_mode_enable' => (bool) admin_setting('safe_mode_enable', 0),
                'secure_path' => admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))),
                'email_whitelist_enable' => (bool) admin_setting('email_whitelist_enable', 0),
                'email_whitelist_suffix' => admin_setting('email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT),
                'email_gmail_limit_enable' => (bool) admin_setting('email_gmail_limit_enable', 0),
                'captcha_enable' => (bool) admin_setting('captcha_enable', 0),
                'captcha_type' => admin_setting('captcha_type', 'recaptcha'),
                'recaptcha_key' => admin_setting('recaptcha_key', ''),
                'recaptcha_site_key' => admin_setting('recaptcha_site_key', ''),
                'recaptcha_v3_secret_key' => admin_setting('recaptcha_v3_secret_key', ''),
                'recaptcha_v3_site_key' => admin_setting('recaptcha_v3_site_key', ''),
                'recaptcha_v3_score_threshold' => admin_setting('recaptcha_v3_score_threshold', 0.5),
                'turnstile_secret_key' => admin_setting('turnstile_secret_key', ''),
                'turnstile_site_key' => admin_setting('turnstile_site_key', ''),
                'google_login_enable' => (bool) admin_setting('google_login_enable', 0),
                'google_client_id' => admin_setting('google_client_id', ''),
                'google_client_secret' => admin_setting('google_client_secret', ''),
                'google_redirect_uri' => admin_setting('google_redirect_uri', ''),
                'google_callback_url' => app(GoogleLoginService::class)->callbackUri(request()),
                'register_limit_by_ip_enable' => (bool) admin_setting('register_limit_by_ip_enable', 0),
                'register_limit_count' => admin_setting('register_limit_count', 3),
                'register_limit_expire' => admin_setting('register_limit_expire', 60),
                'password_limit_enable' => (bool) admin_setting('password_limit_enable', 1),
                'password_limit_count' => admin_setting('password_limit_count', 5),
                'password_limit_expire' => admin_setting('password_limit_expire', 60),
                'admin_session_days' => \App\Services\AuthService::adminSessionDays(),
                // 保持向后兼容
                'recaptcha_enable' => (bool) admin_setting('captcha_enable', 0)
            ],
            'subscribe_template' => [
                'subscribe_template_singbox' => $this->formatTemplateContent(
                    subscribe_template('singbox') ?? '',
                    'json'
                ),
                'subscribe_template_clash' => subscribe_template('clash') ?? '',
                'subscribe_template_clashmeta' => subscribe_template('clashmeta') ?? '',
                'subscribe_template_stash' => subscribe_template('stash') ?? '',
                'subscribe_template_surge' => subscribe_template('surge') ?? '',
                'subscribe_template_surfboard' => subscribe_template('surfboard') ?? ''
            ]
        ];
    }

    public function save(ConfigSave $request)
    {
        $data = $request->validated();

        $templateKeys = [
            'subscribe_template_singbox' => 'singbox',
            'subscribe_template_clash' => 'clash',
            'subscribe_template_clashmeta' => 'clashmeta',
            'subscribe_template_stash' => 'stash',
            'subscribe_template_surge' => 'surge',
            'subscribe_template_surfboard' => 'surfboard',
        ];

        foreach ($data as $k => $v) {
            if (isset($templateKeys[$k])) {
                SubscribeTemplate::setContent($templateKeys[$k], $v);
                continue;
            }
            if ($k == 'frontend_theme') {
                $themeService = app(ThemeService::class);
                $themeService->switch($v);
            }
            admin_setting([$k => $v]);
        }

        return $this->success(true);
    }

    /**
     * 格式化模板内容
     * 
     * @param mixed $content 模板内容
     * @param string $format 输出格式 (json|string)
     * @return string 格式化后的内容
     */
    private function formatTemplateContent(mixed $content, string $format = 'string'): string
    {
        return match ($format) {
            'json' => match (true) {
                    is_array($content) => json_encode(
                        value: $content,
                        flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ),

                    is_string($content) && str($content)->isJson() => rescue(
                        callback: fn() => json_encode(
                            value: json_decode($content, associative: true, flags: JSON_THROW_ON_ERROR),
                            flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        ),
                        rescue: $content,
                        report: false
                    ),

                    default => str($content)->toString()
                },

            default => str($content)->toString()
        };
    }

    private function getTelegramWebhookBaseUrl(): ?string
    {
        $customUrl = trim((string) admin_setting('telegram_webhook_url', ''));
        if ($customUrl !== '') {
            return rtrim($customUrl, '/');
        }

        $appUrl = trim((string) admin_setting('app_url', ''));
        if ($appUrl !== '') {
            return rtrim($appUrl, '/');
        }

        return null;
    }

    private function resolveTelegramWebhookUrl(): ?string
    {
        $baseUrl = $this->getTelegramWebhookBaseUrl();
        if (!$baseUrl) {
            return null;
        }

        if (str_contains($baseUrl, '/api/v1/guest/telegram/webhook')) {
            return $baseUrl;
        }

        return $baseUrl . '/api/v1/guest/telegram/webhook';
    }
}
