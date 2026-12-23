<?php

namespace App\Services\AccountDeletion;

use App\Models\AccountDeletion;
use App\Models\BillingDocument;
use App\Models\CommissionWithdrawal;
use App\Models\Order;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RechargeOrder;
use App\Models\RefundRequest;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserBan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 注销执行时整理的证据存档（存进 v2_account_deletion.evidence）。
 *
 * 用于日后处理拒付、投诉和纠纷：账号是谁、什么时候注册、买过什么、付款走的哪条通道和流水号、
 * 退过什么款、开过什么工单、被封过没有、什么时候从哪个 IP 申请的注销、同意的是哪一版须知。
 *
 * 订单、工单等原始记录在保留期内也还在原表里（挂在匿名化后的账号上），这里再存一份快照，
 * 原表被别的清理任务动过也不影响查证。流量明细不存，只存累计用量。
 */
final class AccountDeletionArchive
{
    /** 每类明细最多存多少条（新的在前），一般账号远远到不了 */
    public const LIMIT = 500;

    public const VERSION = 1;

    public static function build(User $user, AccountDeletion $deletion, int $now): array
    {
        $userId = (int) $user->id;
        $frozen = (array) ($deletion->freeze_snapshot ?? []);
        $planBefore = isset($frozen['plan_id']) && $frozen['plan_id'] ? Plan::find((int) $frozen['plan_id']) : null;
        $inviter = $user->invite_user_id ? User::find((int) $user->invite_user_id) : null;

        $paid = Order::where('user_id', $userId)->whereIn('status', [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED]);

        return [
            'version' => self::VERSION,
            'generated_at' => $now,
            'account' => [
                'user_id' => $userId,
                'email' => (string) $user->email,
                'registered_at' => (int) $user->created_at,
                'last_login_at' => $user->last_login_at ? (int) $user->last_login_at : null,
                'email_verified_at' => $user->email_verified_at ? (int) $user->email_verified_at : null,
                'telegram_id' => $user->telegram_id ? (string) $user->telegram_id : null,
                'invite_user_id' => $user->invite_user_id ? (int) $user->invite_user_id : null,
                'inviter_email' => $inviter && $inviter->account_deleted_at === null ? (string) $inviter->email : null,
                'invite_code' => $user->invite_code ?: null,
                'invitee_count' => User::where('invite_user_id', $userId)->count(),
                'remarks' => $user->remarks ?: null,
                'balance' => (int) $user->balance,
                'commission_balance' => (int) $user->commission_balance,
                // 申请注销前的套餐（冷静期里套餐是停用的，这里记申请前的样子）
                'plan_id' => $planBefore?->id ?? ($frozen['plan_id'] ?? null),
                'plan_name' => $planBefore?->name,
                'expired_at' => isset($frozen['expired_at']) ? ($frozen['expired_at'] === null ? null : (int) $frozen['expired_at']) : null,
                'transfer_enable' => (int) ($frozen['transfer_enable'] ?? 0),
                'traffic_used' => (int) ($frozen['u'] ?? $user->u ?? 0) + (int) ($frozen['d'] ?? $user->d ?? 0),
            ],
            'request' => [
                'requested_at' => (int) $deletion->requested_at,
                'due_at' => (int) $deletion->due_at,
                'ip' => $deletion->request_ip,
                'user_agent' => $deletion->request_ua,
                'verify_method' => $deletion->verify_method,
                'terms_version' => $deletion->terms_version,
                'reason' => $deletion->reason,
                'reason_text' => $deletion->reason_text,
            ],
            'orders_summary' => [
                'count' => Order::where('user_id', $userId)->count(),
                'paid_count' => (clone $paid)->count(),
                'paid_total' => (int) (clone $paid)->sum('total_amount'),
            ],
            'orders' => self::orders($userId),
            'recharges' => self::recharges($userId),
            'refunds' => self::refunds($userId),
            'tickets' => self::tickets($userId),
            'withdrawals' => self::withdrawals($userId),
            'enforcements' => self::enforcements($userId),
            'bans' => self::bans($userId),
            'documents' => self::documents($userId),
        ];
    }

    private static function orders(int $userId): array
    {
        $plans = [];
        return Order::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)
            ->with('payment:id,name,payment')
            ->get()
            ->map(function (Order $o) use (&$plans) {
                $snapshot = (array) ($o->plan_snapshot ?? []);
                $planName = $snapshot['name'] ?? null;
                if ($planName === null && $o->plan_id) {
                    $plans[$o->plan_id] ??= Plan::where('id', $o->plan_id)->value('name');
                    $planName = $plans[$o->plan_id];
                }
                return [
                    'trade_no' => (string) $o->trade_no,
                    'type' => (int) $o->type,
                    'status' => (int) $o->status,
                    'plan_id' => $o->plan_id ? (int) $o->plan_id : null,
                    'plan_name' => $planName,
                    'period' => $o->period,
                    'total_amount' => (int) $o->total_amount,
                    'balance_amount' => (int) ($o->balance_amount ?? 0),
                    'handling_amount' => (int) ($o->handling_amount ?? 0),
                    'discount_amount' => (int) ($o->discount_amount ?? 0),
                    'coupon_id' => $o->coupon_id ? (int) $o->coupon_id : null,
                    'payment' => $o->payment ? trim($o->payment->name . ' (' . $o->payment->payment . ')') : null,
                    'callback_no' => $o->callback_no ?: null,
                    'created_at' => (int) $o->created_at,
                    'paid_at' => $o->paid_at ? (int) $o->paid_at : null,
                ];
            })->all();
    }

    private static function recharges(int $userId): array
    {
        if (!Schema::hasTable('v2_recharge_order')) {
            return [];
        }
        return RechargeOrder::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (RechargeOrder $r) => [
                'trade_no' => (string) $r->trade_no,
                'status' => (int) $r->status,
                'pay_amount' => (int) $r->pay_amount,
                'total_credit' => (int) $r->total_credit,
                'payment_method' => $r->payment_method,
                'callback_no' => $r->callback_no ?: null,
                'created_at' => (int) $r->created_at,
                'paid_at' => $r->paid_at ? (int) $r->paid_at : null,
            ])->all();
    }

    private static function refunds(int $userId): array
    {
        if (!Schema::hasTable('v2_refund_request')) {
            return [];
        }
        return RefundRequest::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (RefundRequest $r) => [
                'refund_no' => (string) $r->refund_no,
                'trade_no' => (string) $r->trade_no,
                'status' => (string) $r->status,
                'amount_total' => (int) $r->amount_total,
                'amount_cash' => (int) $r->amount_cash,
                'callback_no' => $r->callback_no ?: null,
                'created_at' => (int) $r->created_at,
                'resolved_at' => $r->resolved_at ? (int) $r->resolved_at : null,
            ])->all();
    }

    private static function tickets(int $userId): array
    {
        $tickets = Ticket::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)->get();
        if ($tickets->isEmpty()) {
            return [];
        }
        $counts = DB::table('v2_ticket_message')->whereIn('ticket_id', $tickets->pluck('id')->all())
            ->groupBy('ticket_id')->selectRaw('ticket_id, COUNT(*) AS c')->pluck('c', 'ticket_id');
        return $tickets->map(fn (Ticket $t) => [
            'id' => (int) $t->id,
            'subject' => (string) $t->subject,
            'status' => (int) $t->status,
            'messages' => (int) ($counts[$t->id] ?? 0),
            'created_at' => (int) $t->created_at,
            'updated_at' => (int) $t->updated_at,
        ])->all();
    }

    private static function withdrawals(int $userId): array
    {
        if (!Schema::hasTable('v2_commission_withdrawal')) {
            return [];
        }
        return CommissionWithdrawal::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (CommissionWithdrawal $w) => [
                'id' => (int) $w->id,
                'amount' => (int) $w->amount,
                'status' => (int) $w->status,
                'chain_code' => $w->chain_code,
                'address' => $w->address,
                'txid' => $w->txid,
                'created_at' => (int) $w->created_at,
                'settled_at' => $w->settled_at ? (int) $w->settled_at : null,
            ])->all();
    }

    /** 付款异常的自动处置（封号）记录 */
    private static function enforcements(int $userId): array
    {
        if (!Schema::hasTable('v2_payment_verification')) {
            return [];
        }
        return PaymentVerification::where('user_id', $userId)->whereNotNull('enforce_snapshot')
            ->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (PaymentVerification $v) => [
                'subject' => $v->subject_type . '#' . $v->subject_id,
                'verdict' => $v->verdict,
                'callback_no' => $v->callback_no ?: null,
                'checked_at' => $v->checked_at ? (int) $v->checked_at : null,
                'snapshot' => $v->enforce_snapshot,
            ])->all();
    }

    /** 封禁记录：什么时候因为什么封的、怎么解封的 */
    private static function bans(int $userId): array
    {
        if (!Schema::hasTable('v2_user_ban')) {
            return [];
        }
        return UserBan::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (UserBan $b) => [
                'source' => $b->source,
                'reason_code' => $b->reason_code,
                'reason' => $b->reason,
                'note' => $b->note,
                'banned_at' => $b->banned_at,
                'appeal_ticket_id' => $b->appeal_ticket_id,
                'appeal_state' => $b->appealState(),
                'lifted_at' => $b->lifted_at,
                'lift_message' => $b->lift_message,
            ])->all();
    }

    /** 收据 / 账单 / 退款凭证的编号（PDF 本身可以按编号重建） */
    private static function documents(int $userId): array
    {
        if (!Schema::hasTable('v2_billing_document')) {
            return [];
        }
        return BillingDocument::where('user_id', $userId)->orderByDesc('id')->limit(self::LIMIT)
            ->get(['kind', 'doc_no', 'amount', 'order_id', 'created_at'])
            ->map(fn (BillingDocument $d) => [
                'kind' => (string) $d->kind,
                'doc_no' => (string) $d->doc_no,
                'amount' => (int) $d->amount,
                'order_id' => $d->order_id ? (int) $d->order_id : null,
                'created_at' => (int) $d->created_at,
            ])->all();
    }
}
