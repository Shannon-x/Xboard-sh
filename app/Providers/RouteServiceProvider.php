<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        // HTTPS scheme is forced per-request via middleware (Octane-safe).
        parent::boot();
        $this->configureRateLimiters();
    }

    /**
     * Passport 接口限流。
     *
     * 注意：限流键优先用 email（攻击者知道账号但需要枚举密码/验证码），辅以 IP 兜底。
     * 部署 CDN 时务必正确配置 TrustProxies，否则所有请求都会聚到 CDN 出口 IP，触发全站限流。
     */
    protected function configureRateLimiters(): void
    {
        $byEmailOrIp = static function (Request $request, string $tag): string {
            // email 可能被构造成数组（email[]=x），(string) 强转会抛 Array to string 变成 500
            $email = $request->input('email');
            $email = is_string($email) ? strtolower(trim($email)) : '';
            return $email !== '' ? "{$tag}:email:{$email}" : "{$tag}:ip:{$request->ip()}";
        };

        RateLimiter::for('passport-login', function (Request $request) use ($byEmailOrIp) {
            return [
                Limit::perMinute(10)->by($byEmailOrIp($request, 'login')),
                Limit::perMinute(60)->by('login:ip:' . $request->ip()),
            ];
        });

        // 后台登录（secure_path 之下）：密码错 5 次另有一小时锁定，这里只拦脚本式撞库；
        // 两步验证的挑战错满 5 次即作废，限流只防刷
        RateLimiter::for('admin-login', function (Request $request) use ($byEmailOrIp) {
            return [
                Limit::perMinute(5)->by($byEmailOrIp($request, 'admin_login')),
                Limit::perMinute(20)->by('admin_login:ip:' . $request->ip()),
            ];
        });
        RateLimiter::for('admin-two-factor', function (Request $request) {
            return Limit::perMinute(20)->by('admin_2fa:ip:' . $request->ip());
        });

        RateLimiter::for('passport-register', function (Request $request) use ($byEmailOrIp) {
            return [
                Limit::perMinute(5)->by($byEmailOrIp($request, 'register')),
                Limit::perHour(20)->by('register:ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('passport-forget', function (Request $request) use ($byEmailOrIp) {
            return [
                Limit::perMinute(3)->by($byEmailOrIp($request, 'forget')),
                Limit::perHour(10)->by('forget:ip:' . $request->ip()),
            ];
        });

        // Email 验证码：单邮箱已有 60 秒 cache 锁，这里再加 IP 维度反扫
        RateLimiter::for('passport-email-verify', function (Request $request) use ($byEmailOrIp) {
            return [
                Limit::perMinute(2)->by($byEmailOrIp($request, 'email_verify')),
                Limit::perHour(20)->by('email_verify:ip:' . $request->ip()),
            ];
        });

        // 价值型 bearer 接口（coupon / gift-card 的 check / redeem）：
        // 仅靠登录态保护时，单账号可高速枚举兑换码 / 优惠码。这里按「用户 + IP」双维度限流，
        // 阈值远高于正常使用，只拦截枚举类滥用。未取到用户时退化为 IP 维度（不会因 user 为空而漏限）。
        $byUserOrIp = static function (Request $request, string $tag): string {
            $uid = $request->user()?->id;
            return $uid ? "{$tag}:user:{$uid}" : "{$tag}:ip:{$request->ip()}";
        };

        // 自选套餐报价：下单前的纯只读计算，且 guest 端无鉴权。每次调用都要取套餐、
        // 跑完整的规格校验再逐项计价，是有 DB 读 + 计算成本的 POST，不限流时任何人
        // 都能无限调用。但它返回的只是本就公开的定价，没有 coupon / gift-card 那种
        // 枚举价值，所以这里防的是资源耗尽而非枚举，阈值取得比那两个宽。
        // 前端对规格变更做了 250ms 防抖，拖动滑块的中间态不会发请求，认真配置一轮
        // 也远到不了每分钟 40 次。
        //
        // 兜底键刻意用 `plan_quote_ip:` 而不是 `plan_quote:ip:`：未登录时
        // $byUserOrIp 本身就会退化成 `plan_quote:ip:<ip>`，若兜底沿用同一前缀，
        // 两条 Limit 会落在**同一个 key** 上被重复计数（coupon-check 那组是 bearer
        // 接口、不存在未登录调用才没暴露这个问题，此处不能照抄）。
        RateLimiter::for('plan-quote', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(40)->by($byUserOrIp($request, 'plan_quote')),
                Limit::perMinute(120)->by('plan_quote_ip:' . $request->ip()),
            ];
        });

        // 到货提醒登记：游客端只要一个邮箱就能登记，要防的是拿它给别人的邮箱成批登记（每个登记最多一封信）。
        // 正常用户在套餐页点几下就够了；兜底键前缀与上面同理，不能和 $byUserOrIp 的 `restock:ip:` 撞同一个 key。
        RateLimiter::for('restock-notify', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(6)->by($byUserOrIp($request, 'restock')),
                Limit::perHour(30)->by('restock_ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('coupon-check', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(20)->by($byUserOrIp($request, 'coupon_check')),
                Limit::perMinute(60)->by('coupon_check:ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('gift-card-check', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(10)->by($byUserOrIp($request, 'giftcard_check')),
                Limit::perMinute(30)->by('giftcard_check:ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('gift-card-redeem', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(5)->by($byUserOrIp($request, 'giftcard_redeem')),
                Limit::perMinute(20)->by('giftcard_redeem:ip:' . $request->ip()),
            ];
        });

        // 邀请码写操作：自定义码开放后，无限流的 save 可被脚本批量抢注品牌词 /
        // 通过「already taken」报错枚举他站用户的自定义码。阈值远高于手动操作频率。
        RateLimiter::for('invite-save', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(10)->by($byUserOrIp($request, 'invite_save')),
                Limit::perMinute(30)->by('invite_save:ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('invite-delete', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(10)->by($byUserOrIp($request, 'invite_delete')),
                Limit::perMinute(30)->by('invite_delete:ip:' . $request->ip()),
            ];
        });

        // 工单附件上传：体积 / 每日额度在业务层另有限制，这里只拦脚本式高频写入。
        // 剪贴板连续粘贴几张截图也远到不了每分钟 20 次。
        RateLimiter::for('ticket-attachment-upload', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(20)->by($byUserOrIp($request, 'ticket_attachment_upload')),
                Limit::perMinute(60)->by('ticket_attachment_upload:ip:' . $request->ip()),
            ];
        });

        // 附件下载是免登录的能力 URL（128 位随机 key），按 IP 限流防枚举扫描；
        // 一个工单详情页几十张图的正常加载不会触碰这个阈值。
        // 提现申请：每人同时只能有一笔待处理，限流只防脚本刷提交
        RateLimiter::for('withdraw-apply', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(5)->by($byUserOrIp($request, 'withdraw_apply')),
                Limit::perMinute(20)->by('withdraw_apply:ip:' . $request->ip()),
            ];
        });

        // 退款申请 / 撤销：每次都要锁账户并冻结或恢复套餐，一人同时只能有一笔，限流只防脚本来回刷
        // 自助注销：发验证码 / 申请 / 撤回。密码错次数另在服务里按账号计（每小时 5 次）
        RateLimiter::for('account-deletion', function (Request $request) use ($byUserOrIp) {
            return [
                Limit::perMinute(6)->by($byUserOrIp($request, 'account_deletion')),
                Limit::perMinute(20)->by('account_deletion_ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('refund-apply', function (Request $request) use ($byUserOrIp) {
            return [
                // 收款码图片不对会被打回来重传，给 6 次
                Limit::perMinute(6)->by($byUserOrIp($request, 'refund_apply')),
                Limit::perMinute(20)->by('refund_apply_ip:' . $request->ip()),
            ];
        });

        RateLimiter::for('ticket-attachment-download', function (Request $request) {
            return Limit::perMinute(240)->by('ticket_attachment_download:ip:' . $request->ip());
        });

        // 收据 / 账单每次下载都按快照现生成 PDF（约 0.1 秒 CPU），比工单附件收得紧一些
        RateLimiter::for('billing-document-download', function (Request $request) {
            return Limit::perMinute(30)->by('billing_document_download:ip:' . $request->ip());
        });

        // 易支付事件推送：网关一般一次一条，限流只防有人拿这个地址刷网关查询
        RateLimiter::for('epay-event', function (Request $request) {
            return Limit::perMinute(60)->by('epay_event:ip:' . $request->ip());
        });

        // 账单免登录付款：凭据是 128 位签名，限流只防枚举扫描；付款页 4 秒轮询一次状态，远到不了每分钟 60 次
        RateLimiter::for('billing-pay', function (Request $request) {
            return Limit::perMinute(60)->by('billing_pay:ip:' . $request->ip());
        });

        // 下单 / 取消要碰支付网关和余额，收得紧一些
        RateLimiter::for('billing-pay-action', function (Request $request) {
            return Limit::perMinute(10)->by('billing_pay_action:ip:' . $request->ip());
        });

        // AI 助手令牌生成：每人最多 5 个由服务层卡住，这里只防脚本刷
        RateLimiter::for('mcp-token', function (Request $request) use ($byUserOrIp) {
            return Limit::perMinute(5)->by($byUserOrIp($request, 'mcp_token'));
        });

        // AI 助手一键授权：动态注册每次连接只调一次，收得紧；授权入口和换令牌按 IP 防刷
        RateLimiter::for('mcp-oauth-register', function (Request $request) {
            return Limit::perHour(20)->by('mcp_oauth_register:ip:' . $request->ip());
        });
        RateLimiter::for('mcp-oauth', function (Request $request) {
            return Limit::perMinute(60)->by('mcp_oauth:ip:' . $request->ip());
        });

        // 邮箱投递自测：控制器里还有 10 分钟一次的业务限制，这里只防脚本刷
        RateLimiter::for('mail-test', function (Request $request) use ($byUserOrIp) {
            return Limit::perMinute(3)->by($byUserOrIp($request, 'mail_test'));
        });

        // 免登录通知偏好页：凭据是 128 位随机 key，限流只防枚举；一键退订 / 保存收得更紧
        // 群管理机器人的入群门槛查询：调用方只有机器人一台机器，按 IP 给足余量，只防密钥泄露后被拿来撞库
        RateLimiter::for('telegram-gate', function (Request $request) {
            return Limit::perMinute(120)->by('telegram_gate:ip:' . $request->ip());
        });
        RateLimiter::for('telegram-gate-bind', function (Request $request) {
            return Limit::perMinute(20)->by('telegram_gate_bind:user:' . ($request->user()?->id ?? $request->ip()));
        });
        RateLimiter::for('notify-pref', function (Request $request) {
            return Limit::perMinute(30)->by('notify_pref:ip:' . $request->ip());
        });
        RateLimiter::for('notify-pref-action', function (Request $request) {
            return Limit::perMinute(10)->by('notify_pref_action:ip:' . $request->ip());
        });
        // 邮箱验证邮件的重发 / 换邮箱：服务层另有 60 秒冷却与每日 5 封的上限，这里只防刷
        RateLimiter::for('email-verify-send', function (Request $request) {
            $key = $request->user()?->id ? 'u:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(5)->by('email_verify_send:' . $key);
        });
        // 填验证码：服务层按验证码错满 5 次作废，这里放宽到每分钟 20 次只防脚本撞库
        RateLimiter::for('email-verify-code', function (Request $request) {
            $key = $request->user()?->id ? 'u:' . $request->user()->id : 'ip:' . $request->ip();
            return Limit::perMinute(20)->by('email_verify_code:' . $key);
        });
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();

        //
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/web.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        Route::group([
            'prefix' => '/api/v1',
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) {
            foreach (glob(app_path('Http//Routes//V1') . '/*.php') as $file) {
                $this->app->make('App\\Http\\Routes\\V1\\' . basename($file, '.php'))->map($router);
            }
        });


        Route::group([
            'prefix' => '/api/v2',
            'middleware' => 'api',
            'namespace' => $this->namespace
        ], function ($router) {
            foreach (glob(app_path('Http//Routes//V2') . '/*.php') as $file) {
                $this->app->make('App\\Http\\Routes\\V2\\' . basename($file, '.php'))->map($router);
            }
        });
    }
}
