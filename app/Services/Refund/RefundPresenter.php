<?php

namespace App\Services\Refund;

use App\Models\BillingDocument;
use App\Models\Order;
use App\Models\PaymentVerification;
use App\Models\RefundQr;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\PaymentEnforcement;

/**
 * 退款单给各端的样子：用户端只给进度；后台拿完整的「卡片」数据；机器人拿的是给支付商看的那一份
 * （groupCard），只有订单号、交易号、金额这些付款信息。
 *
 * 群是发给支付商的：套餐、用量、用户邮箱、退款原因、拒绝理由、佣金这些都属于自己的业务信息，
 * 不在卡片上显示还不够，这里干脆不下发给机器人，免得哪天机器人改了排版又带出去。
 * 唯一的例外是群里退回时的理由（bounce_reason）：那是群里的人自己选的、自己写的，本来就在群里。
 */
final class RefundPresenter
{
    /** 用户端：订单页的退款进度 */
    public static function forUser(RefundRequest $refund): array
    {
        $doc = BillingDocument::where('refund_id', $refund->id)->first();
        $expires = time() + BillingDocument::LINK_TTL;
        return [
            'id' => (int) $refund->id,
            'refund_no' => (string) $refund->refund_no,
            'trade_no' => (string) $refund->trade_no,
            'status' => self::userStatus($refund),
            'amount_total' => (int) $refund->amount_total,
            'amount_cash' => (int) $refund->amount_cash,
            'amount_balance' => (int) $refund->amount_balance,
            'payment_name' => $refund->payment_name,
            'plan_name' => $refund->plan_name,
            'reason' => $refund->reason,
            'requested_at' => (int) $refund->created_at,
            'claimed_at' => $refund->claimed_at ? (int) $refund->claimed_at : null,
            'resolved_at' => $refund->resolved_at ? (int) $refund->resolved_at : null,
            'reject_reason' => $refund->status === RefundRequest::STATUS_REJECTED ? $refund->reject_reason : null,
            // 收款码无效被拒绝的：重新申请的截止时间（就是付款后的时间窗，可能已经过了；能不能申请仍以 check 的 eligibility 为准）
            'resubmit_until' => $refund->resubmitUntil(RefundSettings::fromSettings()->windowSeconds()),
            // 冷静期内、且还没被认领时可以自己撤销；cancel_until 是这个机会的截止时间
            'can_cancel' => $refund->canCancel(),
            'cancel_until' => $refund->canCancel() ? (int) $refund->cancel_until : null,
            'document' => $doc ? [
                'doc_no' => (string) $doc->doc_no,
                'download_path' => $doc->downloadPath($expires),
                'download_expires_at' => $expires,
            ] : null,
        ];
    }

    /**
     * 用户看到的状态。撤回待确认是商户和支付商之间的事，结果出来之前用户看到的还是撤回前那一步
     * （待处理 / 处理中），前台不用认识这个状态。
     */
    private static function userStatus(RefundRequest $refund): string
    {
        if ($refund->status !== RefundRequest::STATUS_WITHDRAWING) {
            return (string) $refund->status;
        }
        $from = ((array) ($refund->meta ?? []))['withdraw']['from'] ?? null;
        return $from === RefundRequest::STATUS_PENDING ? RefundRequest::STATUS_PENDING : RefundRequest::STATUS_PROCESSING;
    }

    /**
     * 后台列表 / 详情。含用户与业务信息，不要拿去给机器人（机器人用 groupCard）。
     *
     * @param array<int, User>|null $users 批量时预取的用户（省 N+1）；不传则现查
     */
    public static function card(RefundRequest $refund, ?array $users = null): array
    {
        $user = $users !== null ? ($users[$refund->user_id] ?? null) : User::find($refund->user_id);
        $paid = Order::where('user_id', $refund->user_id)->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED]);
        $meta = (array) ($refund->meta ?? []);
        $verification = PaymentVerification::where('subject_type', PaymentVerification::SUBJECT_ORDER)
            ->where('subject_id', $refund->order_id)->first(['verdict', 'gateway_status', 'refunded_at', 'checked_at']);
        // 只取有没有、删没删，不把图（库里的 base64）带出来
        $qr = RefundQr::whereKey($refund->id)->first(['refund_id', 'purged_at']);

        return [
            'id' => (int) $refund->id,
            'refund_no' => (string) $refund->refund_no,
            'status' => (string) $refund->status,
            'status_label' => RefundRequest::LABELS[$refund->status] ?? (string) $refund->status,
            'trade_no' => (string) $refund->trade_no,
            'order_id' => (int) $refund->order_id,
            'order_type' => (int) $refund->order_type,
            'order_type_label' => Order::$typeMap[(int) $refund->order_type] ?? '',
            'period' => (string) $refund->period,
            'period_label' => self::periodLabel((string) $refund->period),
            'plan_name' => (string) $refund->plan_name,
            'amount_total' => (int) $refund->amount_total,
            'amount_cash' => (int) $refund->amount_cash,
            'amount_handling' => (int) $refund->amount_handling,
            'amount_balance' => (int) $refund->amount_balance,
            'currency_symbol' => (string) admin_setting('currency_symbol', '¥'),
            'payment_name' => $refund->payment_name,
            'callback_no' => $refund->callback_no,
            'api_trade_no' => $refund->api_trade_no,
            // 收款码本身只在详情里给（RefundController::qr），列表只说有没有；过了保留期删掉的给删除时间
            'has_qr' => $qr !== null && $qr->purged_at === null,
            'qr_purged_at' => $qr?->purged_at,
            'paid_at' => (int) $refund->paid_at,
            'requested_at' => (int) $refund->created_at,
            'claimed_at' => $refund->claimed_at ? (int) $refund->claimed_at : null,
            'resolved_at' => $refund->resolved_at ? (int) $refund->resolved_at : null,
            // 冷静期与撤销通道：can_cancel 为真时用户还能撤销，后台这时只能认领 / 拒绝，不能直接确认已退款
            'cancel_until' => $refund->cancel_until !== null ? (int) $refund->cancel_until : null,
            'locked_at' => $refund->locked_at !== null ? (int) $refund->locked_at : null,
            'can_cancel' => $refund->canCancel(),
            // 这张单进不进支付商的群：纯余额支付的不进，只在后台处理
            'goes_to_group' => (int) $refund->amount_cash > 0,
            'in_group' => $refund->visibleToGroup(),
            'window_hours' => (int) $refund->window_hours,
            // 付款后可申请退款的截止时间（按现在的设置）：以「收款码无效」拒绝后用户重新申请也得在这之前
            'apply_deadline' => (int) $refund->paid_at > 0 ? (int) $refund->paid_at + RefundSettings::fromSettings()->windowSeconds() : null,
            'traffic_used' => (int) $refund->traffic_used,
            'traffic_limit' => (int) $refund->traffic_limit,
            'reason' => $refund->reason,
            'reason_text' => $refund->reason_text,
            'user' => [
                'id' => (int) $refund->user_id,
                'email' => $user?->email,
                'registered_at' => $user ? (int) $user->created_at : null,
                'banned' => (bool) ($user?->banned),
                // 这张退款单对应的订单在完成前仍算已付，所以「累计已付」含它
                'paid_orders' => (int) (clone $paid)->count(),
                'paid_total' => (int) (clone $paid)->sum('total_amount'),
                'refund_count' => (int) RefundRequest::where('user_id', $refund->user_id)
                    ->where('status', RefundRequest::STATUS_REFUNDED)->count(),
            ],
            'handler_name' => $refund->handler_name,
            'handler_tg_id' => $refund->handler_tg_id ? (int) $refund->handler_tg_id : null,
            'reject_code' => $refund->reject_code,
            'reject_reason' => $refund->reject_reason,
            // 已交给群的单在后台点了拒绝：from 是撤回前那一步，by / at 是谁、什么时候发起的；
            // outcome 有值说明已经了结（rejected = 支付商确认没退过，refunded = 支付商其实已经退了）
            'withdraw' => isset($meta['withdraw']) && is_array($meta['withdraw']) ? array_filter([
                'from' => $meta['withdraw']['from'] ?? null,
                'by' => $meta['withdraw']['by'] ?? null,
                'at' => isset($meta['withdraw']['at']) ? (int) $meta['withdraw']['at'] : null,
                'outcome' => $meta['withdraw']['outcome'] ?? null,
                'confirmed_by' => $meta['withdraw']['confirmed_by'] ?? null,
                'confirmed_at' => isset($meta['withdraw']['confirmed_at']) ? (int) $meta['withdraw']['confirmed_at'] : null,
            ], fn ($v) => $v !== null) : null,
            // 支付商在群里退回的：from 是退回前那一步，by / tg_id / at 是谁、什么时候点的；理由就是 reject_reason
            'bounce' => isset($meta['bounce']) && is_array($meta['bounce']) ? array_filter([
                'from' => $meta['bounce']['from'] ?? null,
                'by' => $meta['bounce']['by'] ?? null,
                'tg_id' => isset($meta['bounce']['tg_id']) ? (int) $meta['bounce']['tg_id'] : null,
                'at' => isset($meta['bounce']['at']) ? (int) $meta['bounce']['at'] : null,
            ], fn ($v) => $v !== null) : null,
            // 这张是重新申请的：上一张（退款单号）因收款码无效被拒绝或被支付商退回
            'resubmit_of' => isset($meta['resubmit_of']) ? (string) $meta['resubmit_of'] : null,
            'gateway_refund_no' => $refund->gateway_refund_no,
            // 这笔付款在网关核验里的结论：退款前先看一眼，异常的不要退
            'payment_check' => $verification ? [
                'verdict' => (string) $verification->verdict,
                'label' => PaymentVerification::LABELS[$verification->verdict] ?? (string) $verification->verdict,
                'abnormal' => in_array($verification->verdict, PaymentVerification::ANOMALIES, true),
            ] : null,
            'commission' => isset($meta['commission']) ? [
                'summary' => ltrim(PaymentEnforcement::commissionSummary($meta['commission']), '；'),
                'short' => PaymentEnforcement::commissionShortOf($meta['commission']),
            ] : null,
            'warnings' => array_values(array_unique((array) ($meta['warnings'] ?? []))),
            'timeline' => array_values((array) ($refund->timeline ?? [])),
            'card_version' => (int) $refund->card_version,
            'tg_chat_id' => $refund->tg_chat_id ? (int) $refund->tg_chat_id : null,
            'tg_message_id' => $refund->tg_message_id ? (int) $refund->tg_message_id : null,
            'remind_count' => (int) $refund->remind_count,
        ];
    }

    /**
     * @param iterable<RefundRequest> $refunds
     * @return list<array>
     */
    public static function cards(iterable $refunds): array
    {
        $list = collect($refunds);
        $users = User::whereIn('id', $list->pluck('user_id')->unique()->all())->get()->keyBy('id')->all();
        return $list->map(fn (RefundRequest $r) => self::card($r, $users))->values()->all();
    }

    /**
     * 机器人发到群里的卡片：只有支付商退款用得上的付款信息，和用户上传的收款码。
     *
     * 没有套餐、周期、用量、用户、退款原因、拒绝理由、佣金、核验结论；时间线也只留动作和处理人
     * （申请那一条的操作人是用户邮箱，这里去掉）。商户在后台拒绝的理由不下发；群里退回的理由是群里的人
     * 自己选的、自己写的，随卡片带回去（bounce_reason），卡片上写明为什么退回的。
     */
    public static function groupCard(RefundRequest $refund): array
    {
        $order = Order::find($refund->order_id, ['id', 'total_amount', 'handling_amount']);
        $meta = (array) ($refund->meta ?? []);
        $timeline = [];
        $handedOver = false;
        foreach ((array) ($refund->timeline ?? []) as $entry) {
            $action = (string) ($entry['action'] ?? '');
            // 交给群之前的事（用户申请、冷静期里被拒又撤回拒绝）和支付商无关，不下发；
            // 从第一条交接或处理人的动作起才算群里的记录
            $handedOver = $handedOver || !in_array($action, ['requested', 'rejected', 'reopened', 'cancelled'], true);
            if (!$handedOver) {
                continue;
            }
            // withdraw_requested 是商户在后台发起的撤回：只说「商户要撤回」，不带后台账号
            $staff = in_array($action, ['claimed', 'released', 'refunded', 'withdraw_confirmed', 'bounced'], true);
            $timeline[] = array_filter([
                'at' => (int) ($entry['at'] ?? 0),
                'action' => $action,
                'actor' => $staff ? ($entry['actor'] ?? null) : null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        return [
            'id' => (int) $refund->id,
            'refund_no' => (string) $refund->refund_no,
            'status' => (string) $refund->status,
            'status_label' => RefundRequest::LABELS[$refund->status] ?? (string) $refund->status,
            'trade_no' => (string) $refund->trade_no,
            // 支付商认的两个号：系统单号是它自己的交易号（回调里的 trade_no），接口单号是支付宝 / 微信侧的交易号
            // （申请后向网关查，查到之前是 null）。我们的订单号对支付商没用，机器人不显示
            'callback_no' => $refund->callback_no,
            'api_trade_no' => $refund->api_trade_no,
            // 有收款码时机器人用 GET /refund-bot/qr?id= 取图，卡片以图片 + 说明文字的形式发出
            'has_qr' => RefundQr::availableFor((int) $refund->id),
            'payment_name' => $refund->payment_name,
            // 要原路退回的金额，以及这笔订单当时在网关实付了多少（手续费不退时两者不同，支付商按前者做部分退款）
            'amount_cash' => (int) $refund->amount_cash,
            'amount_paid' => $order ? (int) $order->total_amount + (int) ($order->handling_amount ?? 0) : null,
            'currency_symbol' => (string) admin_setting('currency_symbol', '¥'),
            'paid_at' => (int) $refund->paid_at,
            // 交到群里的时间（不是用户申请的时间：冷静期那一段和支付商无关）
            'submitted_at' => (int) ($refund->locked_at ?? $refund->created_at),
            'claimed_at' => $refund->claimed_at ? (int) $refund->claimed_at : null,
            'resolved_at' => $refund->resolved_at ? (int) $refund->resolved_at : null,
            'handler_name' => $refund->handler_name,
            'handler_tg_id' => $refund->handler_tg_id ? (int) $refund->handler_tg_id : null,
            'gateway_refund_no' => $refund->gateway_refund_no,
            // 这张单在群里被撤回过（旧卡片停在「已撤回 · 不用退款」），商户又撤回了拒绝：现在这张是重新发出来的
            'reissued' => !empty($meta['reissued_at']),
            // 用户重新申请的：同一张订单上一张退款单被退回 / 因收款码无效被拒绝过，这张带的是新传的收款码
            'resubmitted' => !empty($meta['resubmit_of']),
            // 在群里被退回的单：退回时选的 / 写的理由（不是在群里退回的一律 null，商户的拒绝理由不进群）
            'bounce_reason' => $refund->bouncedInGroup() ? (string) $refund->reject_reason : null,
            'timeline' => $timeline,
            'card_version' => (int) $refund->card_version,
            'tg_chat_id' => $refund->tg_chat_id ? (int) $refund->tg_chat_id : null,
            'tg_message_id' => $refund->tg_message_id ? (int) $refund->tg_message_id : null,
            'remind_count' => (int) $refund->remind_count,
        ];
    }

    /**
     * @param iterable<RefundRequest> $refunds
     * @return list<array>
     */
    public static function groupCards(iterable $refunds): array
    {
        return collect($refunds)->map(fn (RefundRequest $r) => self::groupCard($r))->values()->all();
    }

    private static function periodLabel(string $period): string
    {
        $key = 'billing.period.' . $period;
        $label = trans($key, [], 'zh-CN');
        return $label === $key ? $period : (string) $label;
    }
}
