<?php
namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\Admin\AbuseController;
use App\Http\Controllers\V2\Admin\AccessLogController;
use App\Http\Controllers\V2\Admin\AccessStatController;
use App\Http\Controllers\V2\Admin\NodeTrafficController;
use App\Http\Controllers\V2\Admin\AuthController;
use App\Http\Controllers\V2\Admin\BanController;
use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Controllers\V2\Admin\SecurityController;
use App\Http\Controllers\V2\Admin\NotificationController;
use App\Http\Controllers\V2\Admin\PlanController;
use App\Http\Controllers\V2\Admin\Server\GroupController;
use App\Http\Controllers\V2\Admin\Server\RouteController;
use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Controllers\V2\Admin\OrderController;
use App\Http\Controllers\V2\Admin\RechargeController;
use App\Http\Controllers\V2\Admin\UserController;
use App\Http\Controllers\V2\Admin\StatController;
use App\Http\Controllers\V2\Admin\DashboardController;
use App\Http\Controllers\V2\Admin\NoticeController;
use App\Http\Controllers\V2\Admin\TicketAttachmentController;
use App\Http\Controllers\V2\Admin\TicketController;
use App\Http\Controllers\V2\Admin\CouponController;
use App\Http\Controllers\V2\Admin\GiftCardController;
use App\Http\Controllers\V2\Admin\KnowledgeController;
use App\Http\Controllers\V2\Admin\PaymentController;
use App\Http\Controllers\V2\Admin\SystemController;
use App\Http\Controllers\V2\Admin\ThemeController;
use App\Http\Controllers\V2\Admin\TrafficResetController;
use App\Http\Controllers\V2\Admin\CommissionPeriodController;
use App\Http\Controllers\V2\Admin\WithdrawController;
use App\Http\Controllers\V2\Admin\BillingController;
use App\Http\Controllers\V2\Admin\AccountDeletionController;
use App\Http\Controllers\V2\Admin\RefundController;
use App\Http\Controllers\V2\Admin\MailController;
use App\Http\Controllers\V2\Admin\McpController;
use Illuminate\Contracts\Routing\Registrar;

class AdminRoute
{
    public function map(Registrar $router)
    {
        $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

        // 后台登录与两步验证：同样藏在 secure_path 之下，但还没有会话，所以不挂 admin 中间件。
        // 限流键见 RouteServiceProvider（admin-login / admin-two-factor）；挑战本身错满 5 次作废。
        $router->group([
            'prefix' => $securePath . '/auth',
        ], function ($router) {
            $router->post('/login', [AuthController::class, 'login'])->middleware('throttle:admin-login');
            $router->post('/two-factor/setup', [AuthController::class, 'setup'])->middleware('throttle:admin-two-factor');
            $router->post('/two-factor/confirm', [AuthController::class, 'confirm'])->middleware('throttle:admin-two-factor');
            $router->post('/two-factor/verify', [AuthController::class, 'verify'])->middleware('throttle:admin-two-factor');
        });

        $router->group([
            'prefix' => $securePath,
            'middleware' => ['admin', 'log'],
        ], function ($router) {
            // Security：账号安全页（两步验证 / 会话 / 登录记录）
            $router->group([
                'prefix' => 'security'
            ], function ($router) {
                $router->get('/two-factor', [SecurityController::class, 'status']);
                $router->post('/two-factor/setup', [SecurityController::class, 'setup']);
                $router->post('/two-factor/confirm', [SecurityController::class, 'confirm']);
                $router->post('/two-factor/recovery-codes', [SecurityController::class, 'regenerateRecoveryCodes']);
                $router->get('/sessions', [SecurityController::class, 'sessions']);
                $router->post('/sessions/revoke', [SecurityController::class, 'revokeSession']);
                $router->post('/sessions/revoke-others', [SecurityController::class, 'revokeOtherSessions']);
                $router->post('/sessions/revoke-user', [SecurityController::class, 'revokeUserSessions']);
                $router->get('/api-tokens', [SecurityController::class, 'apiTokens']);
                $router->post('/api-tokens/create', [SecurityController::class, 'createApiToken']);
                $router->post('/api-tokens/revoke', [SecurityController::class, 'revokeApiToken']);
                $router->get('/login-log', [SecurityController::class, 'loginLog']);
            });

            // Config
            $router->group([
                'prefix' => 'config'
            ], function ($router) {
                $router->get('/fetch', [ConfigController::class, 'fetch']);
                $router->post('/save', [ConfigController::class, 'save']);
                $router->get('/getEmailTemplate', [ConfigController::class, 'getEmailTemplate']);
                $router->get('/getThemeTemplate', [ConfigController::class, 'getThemeTemplate']);
                $router->post('/setTelegramWebhook', [ConfigController::class, 'setTelegramWebhook']);
                $router->post('/testSendMail', [ConfigController::class, 'testSendMail']);
                $router->post('/testTicketAttachmentStorage', [ConfigController::class, 'testTicketAttachmentStorage']);
            });

            // Plan
            $router->group([
                'prefix' => 'plan'
            ], function ($router) {
                $router->get('/fetch', [PlanController::class, 'fetch']);
                $router->post('/save', [PlanController::class, 'save']);
                $router->post('/drop', [PlanController::class, 'drop']);
                $router->post('/update', [PlanController::class, 'update']);
                $router->post('/sort', [PlanController::class, 'sort']);
            });

            // Server
            $router->group([
                'prefix' => 'server/group'
            ], function ($router) {
                $router->get('/fetch', [GroupController::class, 'fetch']);
                $router->post('/save', [GroupController::class, 'save']);
                $router->post('/drop', [GroupController::class, 'drop']);
            });
            $router->group([
                'prefix' => 'server/route'
            ], function ($router) {
                $router->get('/fetch', [RouteController::class, 'fetch']);
                $router->post('/save', [RouteController::class, 'save']);
                $router->post('/drop', [RouteController::class, 'drop']);
            });
            $router->group([
                'prefix' => 'server/manage'
            ], function ($router) {
                $router->get('/getNodes', [ManageController::class, 'getNodes']);
                $router->post('/sort', [ManageController::class, 'sort']);
            });

            // 节点更新接口
            $router->group([
                'prefix' => 'server/manage'
            ], function ($router) {
                $router->post('/update', [ManageController::class, 'update']);
                $router->post('/save', [ManageController::class, 'save']);
                $router->post('/drop', [ManageController::class, 'drop']);
                $router->post('/copy', [ManageController::class, 'copy']);
                $router->post('/sort', [ManageController::class, 'sort']);
            });

            // Order
            $router->group([
                'prefix' => 'order'
            ], function ($router) {
                $router->any('/fetch', [OrderController::class, 'fetch']);
                $router->post('/update', [OrderController::class, 'update']);
                $router->post('/assign', [OrderController::class, 'assign']);
                $router->post('/paid', [OrderController::class, 'paid']);
                $router->post('/cancel', [OrderController::class, 'cancel']);
                $router->post('/detail', [OrderController::class, 'detail']);
            });

            // Recharge：余额充值单（列表、详情、手动确认到账、取消、概览）
            $router->group([
                'prefix' => 'recharge'
            ], function ($router) {
                $router->any('/fetch', [RechargeController::class, 'fetch']);
                $router->post('/detail', [RechargeController::class, 'detail']);
                $router->post('/paid', [RechargeController::class, 'paid']);
                $router->post('/cancel', [RechargeController::class, 'cancel']);
                $router->get('/stats', [RechargeController::class, 'stats']);
            });

            // User
            $router->group([
                'prefix' => 'user'
            ], function ($router) {
                $router->any('/fetch', [UserController::class, 'fetch']);
                $router->post('/update', [UserController::class, 'update']);
                $router->get('/getUserInfoById', [UserController::class, 'getUserInfoById']);
                $router->post('/generate', [UserController::class, 'generate']);
                $router->post('/dumpCSV', [UserController::class, 'dumpCSV']);
                $router->post('/sendMail', [UserController::class, 'sendMail']);
                $router->post('/ban', [UserController::class, 'ban']);
                // 邮箱验证：标记已验证 / 重发验证邮件 / 重新要求验证
                $router->post('/emailVerify', [UserController::class, 'emailVerify']);
                $router->post('/resetSecret', [UserController::class, 'resetSecret']);
                // /setInviteUser 路由对应的 UserController::setInviteUser 方法从未实现，
                // 访问会抛 BadMethodCallException → 500 + 栈泄露。直接删掉死路由。
                // admin 端修改邀请人的能力已经合并进 /user/update（接收 invite_user_email 字段）。
                $router->post('/destroy', [UserController::class, 'destroy']);
            });

            // 封禁记录与申诉：封禁在 user/ban，这里看记录、解封、驳回申诉、改设置
            $router->group([
                'prefix' => 'ban'
            ], function ($router) {
                $router->any('/fetch', [BanController::class, 'fetch']);
                $router->get('/overview', [BanController::class, 'overview']);
                $router->any('/detail', [BanController::class, 'detail']);
                $router->post('/lift', [BanController::class, 'lift']);
                $router->post('/reject', [BanController::class, 'reject']);
                $router->post('/config/save', [BanController::class, 'saveConfig']);
            });

            // Mcp：客户 AI 助手的调用记录、AI 建的单、客户连着的 AI 软件（可替客户断开）
            $router->group([
                'prefix' => 'mcp'
            ], function ($router) {
                $router->get('/stats', [McpController::class, 'stats']);
                $router->any('/log/fetch', [McpController::class, 'fetchLog']);
                $router->any('/connection/fetch', [McpController::class, 'fetchConnections']);
                $router->post('/connection/revoke', [McpController::class, 'revokeConnection']);
            });

            // Stat
            // 用户访问记录：全部 POST、不以 fetch / detail 结尾，只读令牌调不到，每次查看都进审计日志
            $router->group([
                'prefix' => 'accessLog'
            ], function ($router) {
                $router->post('/overview', [AccessLogController::class, 'overview']);
                $router->post('/summary', [AccessLogController::class, 'summary']);
                $router->post('/query', [AccessLogController::class, 'query']);
                $router->post('/queries', [AccessLogController::class, 'queries']);
                $router->post('/result', [AccessLogController::class, 'result']);
                $router->post('/testStorage', [AccessLogController::class, 'testStorage']);
            });
            // 访问分析（按天汇总的站点、节点、出站、端口、时段、用户、来源网段）：同样全部 POST
            $router->group([
                'prefix' => 'accessStat'
            ], function ($router) {
                $router->post('/overview', [AccessStatController::class, 'overview']);
                $router->post('/rank', [AccessStatController::class, 'rank']);
                $router->post('/siteUsers', [AccessStatController::class, 'siteUsers']);
                $router->post('/nodes', [AccessStatController::class, 'nodes']);
                $router->post('/hours', [AccessStatController::class, 'hours']);
                $router->post('/users', [AccessStatController::class, 'users']);
            });
            // 节点流量（全部节点，含 Go 版 V2bX）：节点详情里有用户，同样全部 POST
            $router->group([
                'prefix' => 'nodeTraffic'
            ], function ($router) {
                $router->post('/overview', [NodeTrafficController::class, 'overview']);
                $router->post('/node', [NodeTrafficController::class, 'node']);
            });
            // 滥用预警：和访问记录一样全部 POST，只读令牌调不到，每次查看和处理都进审计日志
            $router->group([
                'prefix' => 'abuse'
            ], function ($router) {
                $router->post('/overview', [AbuseController::class, 'overview']);
                $router->post('/alerts', [AbuseController::class, 'alerts']);
                $router->post('/handle', [AbuseController::class, 'handle']);
                $router->post('/exemptions', [AbuseController::class, 'exemptions']);
                $router->post('/exempt', [AbuseController::class, 'exempt']);
                $router->post('/unexempt', [AbuseController::class, 'unexempt']);
            });
            $router->group([
                'prefix' => 'stat'
            ], function ($router) {
                $router->get('/getOverride', [StatController::class, 'getOverride']);
                $router->get('/getStats', [StatController::class, 'getStats']);
                $router->get('/getDashboard', [DashboardController::class, 'getDashboard']);
                $router->get('/getIncome', [DashboardController::class, 'getIncome']);
                $router->get('/getServerLastRank', [StatController::class, 'getServerLastRank']);
                $router->get('/getServerYesterdayRank', [StatController::class, 'getServerYesterdayRank']);
                $router->get('/getOrder', [StatController::class, 'getOrder']);
                $router->any('/getStatUser', [StatController::class, 'getStatUser']);
                $router->get('/getRanking', [StatController::class, 'getRanking']);
                $router->get('/getStatRecord', [StatController::class, 'getStatRecord']);
                $router->get('/getTrafficRank', [StatController::class, 'getTrafficRank']);
            });

            // Notice
            $router->group([
                'prefix' => 'notice'
            ], function ($router) {
                $router->get('/fetch', [NoticeController::class, 'fetch']);
                $router->post('/save', [NoticeController::class, 'save']);
                $router->post('/update', [NoticeController::class, 'update']);
                $router->post('/drop', [NoticeController::class, 'drop']);
                $router->post('/show', [NoticeController::class, 'show']);
                $router->post('/sort', [NoticeController::class, 'sort']);
            });

            // Ticket
            $router->group([
                'prefix' => 'ticket'
            ], function ($router) {
                $router->any('/fetch', [TicketController::class, 'fetch']);
                $router->post('/reply', [TicketController::class, 'reply']);
                $router->post('/close', [TicketController::class, 'close']);
                $router->post('/update', [TicketController::class, 'update']);
                $router->get('/stat', [TicketController::class, 'stat']);
                $router->post('/attachment/upload', [TicketAttachmentController::class, 'upload']);
                $router->post('/attachment/delete', [TicketAttachmentController::class, 'delete']);
            });

            // Commission withdraw 结算工作流
            $router->group([
                'prefix' => 'withdraw'
            ], function ($router) {
                $router->any('/fetch', [WithdrawController::class, 'fetch']);
                $router->get('/stats', [WithdrawController::class, 'stats']);
                $router->get('/detail', [WithdrawController::class, 'detail']);
                $router->get('/rate', [WithdrawController::class, 'rate']);
                $router->post('/settle', [WithdrawController::class, 'settle']);
                $router->post('/reject', [WithdrawController::class, 'reject']);
            });

            // 周期返佣申请：大推广者达标后申请，这里审核
            $router->group([
                'prefix' => 'commission-period'
            ], function ($router) {
                $router->any('/fetch', [CommissionPeriodController::class, 'fetch']);
                $router->get('/stats', [CommissionPeriodController::class, 'stats']);
                $router->post('/approve', [CommissionPeriodController::class, 'approve']);
                $router->post('/reject', [CommissionPeriodController::class, 'reject']);
            });

            // Refund：自助退款单的处理（与 Telegram 群里的按钮同一套流程）和退款规则 / 机器人设置
            $router->group([
                'prefix' => 'refund'
            ], function ($router) {
                $router->any('/fetch', [RefundController::class, 'fetch']);
                $router->get('/stats', [RefundController::class, 'stats']);
                $router->get('/detail', [RefundController::class, 'detail']);
                $router->get('/qr', [RefundController::class, 'qr']);
                $router->post('/claim', [RefundController::class, 'claim']);
                $router->post('/release', [RefundController::class, 'release']);
                $router->post('/complete', [RefundController::class, 'complete']);
                $router->post('/reject', [RefundController::class, 'reject']);
                $router->post('/reopen', [RefundController::class, 'reopen']);
                $router->get('/config', [RefundController::class, 'config']);
                $router->post('/config/save', [RefundController::class, 'saveConfig']);
                $router->post('/config/token', [RefundController::class, 'rotateToken']);
            });

            // 账号注销：注销申请与证据存档（只读，按原邮箱搜）和冷静期 / 保留期设置。执行是定时任务自动做的
            $router->group([
                'prefix' => 'account-deletion'
            ], function ($router) {
                $router->any('/fetch', [AccountDeletionController::class, 'fetch']);
                $router->get('/stats', [AccountDeletionController::class, 'stats']);
                $router->get('/detail', [AccountDeletionController::class, 'detail']);
                $router->get('/config', [AccountDeletionController::class, 'config']);
                $router->post('/config/save', [AccountDeletionController::class, 'saveConfig']);
            });

            // Billing：归档的收据 / 账单（查询、重发）与余额流水（查询、手工调整）
            $router->group([
                'prefix' => 'billing'
            ], function ($router) {
                $router->any('/document/fetch', [BillingController::class, 'fetchDocuments']);
                $router->post('/document/resend', [BillingController::class, 'resendDocument']);
                $router->any('/balance/log', [BillingController::class, 'balanceLog']);
                $router->post('/balance/adjust', [BillingController::class, 'adjustBalance']);
            });

            // Mail：投递日志、统计、暂停投递的用户与解除
            $router->group([
                'prefix' => 'mail'
            ], function ($router) {
                $router->any('/log/fetch', [MailController::class, 'fetch']);
                $router->get('/stats', [MailController::class, 'stats']);
                $router->any('/suppressed', [MailController::class, 'suppressed']);
                $router->post('/unsuppress', [MailController::class, 'unsuppress']);
            });

            // Notify：通知偏好（退订统计、单用户偏好、代改、换凭据）
            $router->group([
                'prefix' => 'notify'
            ], function ($router) {
                $router->get('/stats', [NotificationController::class, 'stats']);
                $router->any('/fetch', [NotificationController::class, 'fetch']);
                $router->any('/log', [NotificationController::class, 'log']);
                $router->post('/save', [NotificationController::class, 'save']);
                $router->post('/rotate', [NotificationController::class, 'rotate']);
            });

            // Coupon
            $router->group([
                'prefix' => 'coupon'
            ], function ($router) {
                $router->any('/fetch', [CouponController::class, 'fetch']);
                $router->post('/generate', [CouponController::class, 'generate']);
                $router->post('/drop', [CouponController::class, 'drop']);
                $router->post('/show', [CouponController::class, 'show']);
                $router->post('/update', [CouponController::class, 'update']);
            });

            // Gift Card
            $router->group([
                'prefix' => 'gift-card'
            ], function ($router) {
                // Template management
                $router->any('/templates', [GiftCardController::class, 'templates']);
                $router->post('/create-template', [GiftCardController::class, 'createTemplate']);
                $router->post('/update-template', [GiftCardController::class, 'updateTemplate']);
                $router->post('/delete-template', [GiftCardController::class, 'deleteTemplate']);

                // Code management
                $router->post('/generate-codes', [GiftCardController::class, 'generateCodes']);
                $router->any('/codes', [GiftCardController::class, 'codes']);
                $router->post('/toggle-code', [GiftCardController::class, 'toggleCode']);
                $router->get('/export-codes', [GiftCardController::class, 'exportCodes']);
                $router->post('/update-code', [GiftCardController::class, 'updateCode']);
                $router->post('/delete-code', [GiftCardController::class, 'deleteCode']);

                // Usage records
                $router->any('/usages', [GiftCardController::class, 'usages']);

                // Statistics
                $router->any('/statistics', [GiftCardController::class, 'statistics']);
                $router->get('/types', [GiftCardController::class, 'types']);
            });

            // Knowledge
            $router->group([
                'prefix' => 'knowledge'
            ], function ($router) {
                $router->get('/fetch', [KnowledgeController::class, 'fetch']);
                $router->get('/getCategory', [KnowledgeController::class, 'getCategory']);
                $router->post('/save', [KnowledgeController::class, 'save']);
                $router->post('/show', [KnowledgeController::class, 'show']);
                $router->post('/drop', [KnowledgeController::class, 'drop']);
                $router->post('/sort', [KnowledgeController::class, 'sort']);
            });

            // Payment  
            $router->group([
                'prefix' => 'payment'
            ], function ($router) {
                $router->get('/fetch', [PaymentController::class, 'fetch']);
                $router->get('/detail', [PaymentController::class, 'detail']);
                $router->get('/getPaymentMethods', [PaymentController::class, 'getPaymentMethods']);
                $router->post('/getPaymentForm', [PaymentController::class, 'getPaymentForm']);
                $router->post('/save', [PaymentController::class, 'save']);
                $router->post('/drop', [PaymentController::class, 'drop']);
                $router->post('/show', [PaymentController::class, 'show']);
                $router->post('/sort', [PaymentController::class, 'sort']);
            });

            // System
            $router->group([
                'prefix' => 'system'
            ], function ($router) {
                $router->get('/getSystemStatus', [SystemController::class, 'getSystemStatus']);
                $router->get('/getQueueStats', [SystemController::class, 'getQueueStats']);
                $router->get('/getQueueWorkload', [SystemController::class, 'getQueueWorkload']);
                $router->get('/getMailRelayStats', [SystemController::class, 'getMailRelayStats']);
                $router->get('/getMonitorReport', [SystemController::class, 'getMonitorReport']);
                $router->get('/getQueueMasters', '\\Laravel\\Horizon\\Http\\Controllers\\MasterSupervisorController@index');
                $router->get('/getHorizonFailedJobs', [SystemController::class, 'getHorizonFailedJobs']);
                $router->any('/getAuditLog', [SystemController::class, 'getAuditLog']);
            });

            // Update
            // $router->group([
            //     'prefix' => 'update'
            // ], function ($router) {
            //     $router->get('/check', [UpdateController::class, 'checkUpdate']);
            //     $router->post('/execute', [UpdateController::class, 'executeUpdate']);
            // });

            // Theme
            $router->group([
                'prefix' => 'theme'
            ], function ($router) {
                $router->get('/getThemes', [ThemeController::class, 'getThemes']);
                $router->post('/upload', [ThemeController::class, 'upload']);
                $router->post('/delete', [ThemeController::class, 'delete']);
                $router->post('/saveThemeConfig', [ThemeController::class, 'saveThemeConfig']);
                $router->post('/getThemeConfig', [ThemeController::class, 'getThemeConfig']);
            });

            // Plugin
            $router->group([
                'prefix' => 'plugin'
            ], function ($router) {
                $router->get('/types', [\App\Http\Controllers\V2\Admin\PluginController::class, 'types']);
                $router->get('/getPlugins', [\App\Http\Controllers\V2\Admin\PluginController::class, 'index']);
                $router->post('/upload', [\App\Http\Controllers\V2\Admin\PluginController::class, 'upload']);
                $router->post('/delete', [\App\Http\Controllers\V2\Admin\PluginController::class, 'delete']);
                $router->post('install', [\App\Http\Controllers\V2\Admin\PluginController::class, 'install']);
                $router->post('uninstall', [\App\Http\Controllers\V2\Admin\PluginController::class, 'uninstall']);
                $router->post('enable', [\App\Http\Controllers\V2\Admin\PluginController::class, 'enable']);
                $router->post('disable', [\App\Http\Controllers\V2\Admin\PluginController::class, 'disable']);
                $router->get('config', [\App\Http\Controllers\V2\Admin\PluginController::class, 'getConfig']);
                $router->post('config', [\App\Http\Controllers\V2\Admin\PluginController::class, 'updateConfig']);
                $router->post('upgrade', [\App\Http\Controllers\V2\Admin\PluginController::class, 'upgrade']);
            });

            // 流量重置管理
            $router->group([
                'prefix' => 'traffic-reset'
            ], function ($router) {
                $router->get('logs', [TrafficResetController::class, 'logs']);
                $router->get('stats', [TrafficResetController::class, 'stats']);
                $router->get('user/{userId}/history', [TrafficResetController::class, 'userHistory']);
                $router->post('reset-user', [TrafficResetController::class, 'resetUser']);
            });
        });

    }
}
