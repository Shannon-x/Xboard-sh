<?php
namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\User\AccountDeletionController;
use App\Http\Controllers\V1\User\CommController;
use App\Http\Controllers\V1\User\AdvanceCycleController;
use App\Http\Controllers\V1\User\BanController;
use App\Http\Controllers\V1\User\BillingController;
use App\Http\Controllers\V1\User\CouponController;
use App\Http\Controllers\V1\User\EmailVerifyController;
use App\Http\Controllers\V1\User\GiftCardController;
use App\Http\Controllers\V1\User\InviteController;
use App\Http\Controllers\V1\User\KnowledgeController;
use App\Http\Controllers\V1\User\McpAuthorizeController;
use App\Http\Controllers\V1\User\McpTokenController;
use App\Http\Controllers\V1\User\NoticeController;
use App\Http\Controllers\V1\User\NotificationController;
use App\Http\Controllers\V1\User\OrderController;
use App\Http\Controllers\V1\User\PaygController;
use App\Http\Controllers\V1\User\PlanController;
use App\Http\Controllers\V1\User\ServerController;
use App\Http\Controllers\V1\User\StatController;
use App\Http\Controllers\V1\User\TelegramController;
use App\Http\Controllers\V1\User\TicketAttachmentController;
use App\Http\Controllers\V1\User\TicketController;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Controllers\V1\User\RefundController;
use App\Http\Controllers\V1\User\WithdrawController;
use Illuminate\Contracts\Routing\Registrar;

class UserRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'user',
            'middleware' => 'user'
        ], function ($router) {
            // User
            $router->get('/resetSecurity', [UserController::class, 'resetSecurity']);
            $router->get('/info', [UserController::class, 'info']);
            $router->post('/changePassword', [UserController::class, 'changePassword']);
            $router->post('/update', [UserController::class, 'update']);
            $router->get('/getSubscribe', [UserController::class, 'getSubscribe']);
            $router->get('/getStat', [UserController::class, 'getStat']);
            $router->get('/checkLogin', [UserController::class, 'checkLogin']);
            $router->post('/transfer', [UserController::class, 'transfer']);
            $router->post('/getQuickLoginUrl', [UserController::class, 'getQuickLoginUrl']);
            $router->get('/getActiveSession', [UserController::class, 'getActiveSession']);
            $router->post('/removeActiveSession', [UserController::class, 'removeActiveSession']);
            $router->post('/logout', [UserController::class, 'logout']);
            $router->get('/traffic/advance-cycle/preview', [AdvanceCycleController::class, 'preview']);
            $router->post('/traffic/advance-cycle', [AdvanceCycleController::class, 'advance']);
            // Order
            $router->post('/order/save', [OrderController::class, 'save']);
            $router->post('/order/checkout', [OrderController::class, 'checkout']);
            $router->get('/order/check', [OrderController::class, 'check']);
            $router->get('/order/detail', [OrderController::class, 'detail']);
            $router->get('/order/fetch', [OrderController::class, 'fetch']);
            $router->get('/order/getPaymentMethod', [OrderController::class, 'getPaymentMethod']);
            $router->post('/order/cancel', [OrderController::class, 'cancel']);
            // Plan
            $router->get('/plan/fetch', [PlanController::class, 'fetch']);
            $router->post('/plan/quote', [PlanController::class, 'quote'])
                ->middleware('throttle:plan-quote');
            // 售罄套餐的到货提醒（登记 / cancel=1 取消）；已登记进 sufe-middleware-rs 的路径表
            $router->post('/plan/restock-notify', [PlanController::class, 'restockNotify'])
                ->middleware('throttle:restock-notify');
            // 上网按量：扣费明细（近 3 个月用量与保底、充值与赠送、自动补充）；已登记进中间件路径表
            $router->get('/payg/ledger', [PaygController::class, 'ledger']);
            // Invite
            // GET save 保留给老前端（无参随机码）；POST save 支持自定义 code；同方法双路由
            $router->get('/invite/save', [InviteController::class, 'save'])
                ->middleware('throttle:invite-save');
            $router->post('/invite/save', [InviteController::class, 'save'])
                ->middleware('throttle:invite-save');
            $router->post('/invite/delete', [InviteController::class, 'delete'])
                ->middleware('throttle:invite-delete');
            $router->get('/invite/fetch', [InviteController::class, 'fetch']);
            $router->get('/invite/details', [InviteController::class, 'details']);
            $router->get('/invite/users', [InviteController::class, 'users']);
            // 周期返佣申请（达标后申请、站长后台审核）；已登记进 sufe-middleware-rs 的 pathname.rs
            $router->post('/invite/period/apply', [InviteController::class, 'applyPeriod'])
                ->middleware('throttle:invite-save');
            // Notice
            $router->get('/notice/fetch', [NoticeController::class, 'fetch']);
            // Ticket
            $router->post('/ticket/reply', [TicketController::class, 'reply']);
            $router->post('/ticket/close', [TicketController::class, 'close']);
            $router->post('/ticket/save', [TicketController::class, 'save']);
            $router->get('/ticket/fetch', [TicketController::class, 'fetch']);
            $router->post('/ticket/withdraw', [TicketController::class, 'withdraw']);
            // Ticket attachment（先上传拿 id，再随 save / reply 的 attachment_ids 绑定）
            // 新增端点务必同步到 sufe-middleware-rs 的 pathname.rs 路径表，否则 stealth 模式下永久 404
            $router->post('/ticket/attachment/upload', [TicketAttachmentController::class, 'upload'])
                ->middleware('throttle:ticket-attachment-upload');
            $router->post('/ticket/attachment/delete', [TicketAttachmentController::class, 'delete']);
            // Commission withdraw（新工作流；/ticket/withdraw 保留给老前端并已转发到同一服务）
            // 同样需要登记进 sufe-middleware-rs 的 pathname.rs
            $router->get('/withdraw/config', [WithdrawController::class, 'config']);
            $router->get('/withdraw/fetch', [WithdrawController::class, 'fetch']);
            $router->post('/withdraw/apply', [WithdrawController::class, 'apply'])
                ->middleware('throttle:withdraw-apply');
            $router->post('/withdraw/cancel', [WithdrawController::class, 'cancel']);
            $router->post('/withdraw/saved/clear', [WithdrawController::class, 'clearSaved']);
            // Refund：付款后限时自助退款（资格、申请、撤销、我的退款单）
            $router->get('/refund/check', [RefundController::class, 'check']);
            $router->get('/refund/fetch', [RefundController::class, 'fetch']);
            $router->post('/refund/apply', [RefundController::class, 'apply'])
                ->middleware('throttle:refund-apply');
            $router->post('/refund/cancel', [RefundController::class, 'cancel'])
                ->middleware('throttle:refund-apply');
            // 自助注销：规则与能否申请 / 发邮箱验证码 / 申请 / 撤回（四条都登记进 sufe-middleware-rs 的 pathname.rs）。
            // 冷静期里中间件 User 只放行 status、cancel 等几条，见 User::PENDING_DELETION_ALLOWED
            $router->get('/account-deletion/status', [AccountDeletionController::class, 'status']);
            $router->post('/account-deletion/send-code', [AccountDeletionController::class, 'sendCode'])
                ->middleware('throttle:account-deletion');
            $router->post('/account-deletion/apply', [AccountDeletionController::class, 'apply'])
                ->middleware('throttle:account-deletion');
            $router->post('/account-deletion/cancel', [AccountDeletionController::class, 'cancel'])
                ->middleware('throttle:account-deletion');
            // 封禁详情与申诉（都登记进 sufe-middleware-rs 的 pathname.rs）；被封的账号还能调哪些见 User::BANNED_ALLOWED
            $router->get('/ban/status', [BanController::class, 'status']);
            $router->post('/ban/appeal', [BanController::class, 'appeal'])
                ->middleware('throttle:ban-appeal');
            // Billing：收据 / 账单归档、余额流水、邮箱投递自测
            $router->get('/billing/documents', [BillingController::class, 'documents']);
            $router->get('/balance/log', [BillingController::class, 'balanceLog']);
            $router->post('/mail/test', [BillingController::class, 'mailTest'])
                ->middleware('throttle:mail-test');
            // 通知设置：按类别开关邮件（两条都要登记进 sufe-middleware-rs 的 pathname.rs）
            $router->get('/notify/prefs', [NotificationController::class, 'prefs']);
            $router->post('/notify/prefs/save', [NotificationController::class, 'save']);
            // 邮箱验证：状态 / 重发验证邮件 / 申请换邮箱（登记进中间件路径表）
            $router->get('/email-verify/status', [EmailVerifyController::class, 'status']);
            $router->post('/email-verify/send', [EmailVerifyController::class, 'send'])
                ->middleware('throttle:email-verify-send');
            $router->post('/email-verify/change', [EmailVerifyController::class, 'change'])
                ->middleware('throttle:email-verify-send');
            // 输入邮件里的 6 位验证码（登记进中间件路径表）。服务层按验证码计错满 5 次作废，这里只防刷
            $router->post('/email-verify/confirm-code', [EmailVerifyController::class, 'confirmCode'])
                ->middleware('throttle:email-verify-code');
            // AI 助手（MCP）令牌：查看 / 生成 / 吊销（三条都登记进中间件路径表）
            $router->get('/mcp/token/fetch', [McpTokenController::class, 'fetch']);
            $router->post('/mcp/token/create', [McpTokenController::class, 'create'])
                ->middleware('throttle:mcp-token');
            $router->post('/mcp/token/revoke', [McpTokenController::class, 'revoke']);
            // AI 助手一键授权：网站授权页的查看 / 允许 / 拒绝（三条都登记进中间件路径表）
            $router->get('/mcp/authorize/fetch', [McpAuthorizeController::class, 'show']);
            $router->post('/mcp/authorize/approve', [McpAuthorizeController::class, 'approve'])
                ->middleware('throttle:mcp-token');
            $router->post('/mcp/authorize/deny', [McpAuthorizeController::class, 'deny']);
            // Server
            $router->get('/server/fetch', [ServerController::class, 'fetch']);
            // 订阅里放哪些节点、自建分组（两条都登记进 sufe-middleware-rs 的 pathname.rs）
            $router->get('/server/selection', [ServerController::class, 'selection']);
            $router->post('/server/selection/save', [ServerController::class, 'saveSelection'])
                ->middleware('throttle:60,1');
            // Coupon
            $router->post('/coupon/check', [CouponController::class, 'check'])
                ->middleware('throttle:coupon-check');
            // Gift Card
            $router->post('/gift-card/check', [GiftCardController::class, 'check'])
                ->middleware('throttle:gift-card-check');
            $router->post('/gift-card/redeem', [GiftCardController::class, 'redeem'])
                ->middleware('throttle:gift-card-redeem');
            $router->get('/gift-card/history', [GiftCardController::class, 'history']);
            $router->get('/gift-card/detail', [GiftCardController::class, 'detail']);
            $router->get('/gift-card/types', [GiftCardController::class, 'types']);
            // Telegram
            $router->get('/telegram/getBotInfo', [TelegramController::class, 'getBotInfo']);
            // Comm
            $router->get('/comm/config', [CommController::class, 'config']);
            $router->Post('/comm/getStripePublicKey', [CommController::class, 'getStripePublicKey']);
            // Knowledge
            $router->get('/knowledge/fetch', [KnowledgeController::class, 'fetch']);
            $router->get('/knowledge/getCategory', [KnowledgeController::class, 'getCategory']);
            // Stat
            $router->get('/stat/getTrafficLog', [StatController::class, 'getTrafficLog']);
        });
    }
}
