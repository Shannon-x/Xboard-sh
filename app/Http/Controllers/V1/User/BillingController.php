<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\BalanceLog;
use App\Models\BillingDocument;
use App\Models\Order;
use App\Models\RechargeOrder;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Billing\BillingDocumentService;
use App\Services\Billing\BillingPayService;
use App\Services\MailService;
use App\Support\PageParams;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * 用户端财务：收据 / 账单归档列表、余额流水、邮箱投递自测。
 */
class BillingController extends Controller
{
    /** 我的收据与账单：最近 200 份，新的在前 */
    public function documents(Request $request)
    {
        $user = User::find($request->user()->id);
        $docs = BillingDocument::where('user_id', $user->id)->orderBy('id', 'desc')->limit(200)->get();
        // 收据挂它的订单，账单挂免登录付款链接下的那一单（有的话）
        $tradeNos = Order::whereIn('id', $docs->map(fn (BillingDocument $d) => $d->order_id ?: $d->pay_order_id)->filter()->all())->pluck('trade_no', 'id');
        // 退款凭证挂在退款单上（order_id 为空），订单号从退款单取，面板才能从凭证跳回那张订单
        $refundTradeNos = RefundRequest::whereIn('id', $docs->pluck('refund_id')->filter()->all())->pluck('trade_no', 'id');
        // 余额充值收据挂在充值单上：订单号取充值单号，订单页按单号找到这张收据显示「下载收据」
        $rechargeTradeNos = RechargeOrder::whereIn('id', $docs->pluck('recharge_id')->filter()->all())->pluck('trade_no', 'id');
        // 下载链接一小时后失效；面板据 download_expires_at 在过期前重新拉一次列表
        $expires = time() + BillingDocument::LINK_TTL;
        return $this->success($docs->map(fn (BillingDocument $d) => [
            'id' => (int) $d->id,
            // 按量月度保底凭证也是 kind = receipt（状态恒为 paid）：没改过的面板照收据显示；type / title 给新面板细分用
            'kind' => $d->kind,
            'type' => $d->listType(),
            'title' => $d->listTitle(),
            'doc_no' => $d->doc_no,
            'stage' => $d->stage,
            'amount' => (int) $d->amount,
            'status' => $d->statusFor($user),
            'created_at' => (int) $d->created_at,
            'sent_at' => $d->sent_at ? (int) $d->sent_at : null,
            'channel' => $d->channel,
            'order_trade_no' => ($d->order_id ?: $d->pay_order_id)
                ? ($tradeNos[$d->order_id ?: $d->pay_order_id] ?? null)
                : ($d->refund_id
                    ? ($refundTradeNos[$d->refund_id] ?? null)
                    : ($d->recharge_id ? ($rechargeTradeNos[$d->recharge_id] ?? null) : null)),
            'expired_at' => $d->expired_at ? (int) $d->expired_at : null,
            'download_path' => $d->downloadPath($expires),
            'download_expires_at' => $expires,
            // 待付款的账单：与邮件里同一个免登录付款页（登录状态下打开也一样能付）
            'pay_path' => $d->kind === BillingDocument::KIND_INVOICE && $d->statusFor($user) === 'open' && BillingPayService::linkable($d) ? $d->payPath() : null,
        ])->values());
    }

    /** 余额流水（分页），同时带当前余额 */
    public function balanceLog(Request $request)
    {
        $request->validate([
            // 页码封顶：PHP_INT_MAX 能过 integer 校验，forPage 相乘溢出成 float，PHP 8.5 转回 int 时告警 → 500
            'page' => 'nullable|integer|min:1|max:' . PageParams::MAX_PAGE,
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $page = max(1, (int) $request->input('page', 1));
        $size = max(1, min(100, (int) $request->input('pageSize', 20)));
        $userId = (int) $request->user()->id;

        $query = BalanceLog::where('user_id', $userId);
        $total = (clone $query)->count();
        $rows = $query->orderBy('id', 'desc')->forPage($page, $size)->get();

        return response([
            'data' => $rows->map(fn (BalanceLog $r) => [
                'id' => (int) $r->id,
                'type' => $r->type,
                'amount' => (int) $r->amount,
                'balance_after' => (int) $r->balance_after,
                'remark' => $r->remark,
                'order_trade_no' => $r->ref_type === 'order' ? $r->ref_id : null,
                'created_at' => (int) $r->created_at,
            ])->values(),
            'total' => $total,
            'balance' => (int) (User::where('id', $userId)->value('balance') ?? 0),
        ]);
    }

    /**
     * 退信后用户自助「重新测试邮箱」：发一封最短的测试邮件，发成功即由 DeliveryMonitor 自动解除暂停投递标记。
     * 10 分钟一次，防止把一个被抑制的地址反复往 SMTP 塞。
     */
    public function mailTest(Request $request)
    {
        $user = User::find($request->user()->id);
        if (!$user || !$user->email) {
            return $this->fail([400, __('billing.mail_test.no_email')]);
        }
        if (!Cache::add('billing:mail_test:' . $user->id, time(), 600)) {
            return $this->fail([400, __('billing.mail_test.too_often')]);
        }
        $log = BillingDocumentService::withLocale(function () use ($user) {
            $data = app(BillingDocumentService::class)->testMail($user);
            return MailService::deliver($user->email, $data['subject'], 'billing.mail.test', $data, [], (int) $user->id);
        });
        $ok = $log['error'] === null;
        return $this->success([
            'ok' => $ok,
            'category' => $ok ? null : $log['category'],
            'message' => BillingDocumentService::withLocale(fn () => $ok ? __('billing.mail_test.ok') : __('billing.mail_test.failed_' . $log['category'])),
        ]);
    }
}
