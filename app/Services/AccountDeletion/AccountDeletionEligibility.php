<?php

namespace App\Services\AccountDeletion;

use App\Models\CommissionWithdrawal;
use App\Models\Order;
use App\Models\RechargeOrder;
use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * 现在能不能申请注销。返回挡住申请的原因代码，前端按代码显示自己语言的文案和去处理的链接。
 *
 * 钱还在路上的情况一律先处理完再注销：注销后账号没法登录，退款、开通、提现都没人能跟进了。
 */
final class AccountDeletionEligibility
{
    public const MESSAGES = [
        'disabled' => '暂未开放自助注销，请联系客服',
        'staff_account' => '管理员 / 客服账号不能自助注销',
        'banned' => '账号已被封禁，不能自助注销，请联系客服',
        'already_pending' => '注销申请已提交，正在冷静期中',
        'already_deleted' => '账号已注销',
        'refund_in_progress' => '有一笔退款正在处理，请等它处理完再注销',
        'unpaid_order' => '有还没支付的订单，请先支付或取消',
        'order_processing' => '有一张订单正在开通，请稍后再试',
        'withdrawal_in_progress' => '有一笔佣金提现正在处理，请等它处理完再注销',
    ];

    /**
     * @return list<string> 挡住申请的原因（空数组 = 可以申请）。执行注销时复核用 forExecution
     */
    public static function blockers(User $user, AccountDeletionSettings $settings): array
    {
        $blockers = [];
        if (!$settings->enabled) {
            $blockers[] = 'disabled';
        }
        if ($user->account_deleted_at !== null) {
            return ['already_deleted'];
        }
        if ($user->deletion_due_at !== null) {
            return ['already_pending'];
        }
        if ($user->is_admin || $user->is_staff) {
            $blockers[] = 'staff_account';
        }
        if ($user->banned) {
            $blockers[] = 'banned';
        }
        return array_values(array_unique(array_merge($blockers, self::moneyInFlight($user))));
    }

    /**
     * 执行注销前在锁内复核：冷静期里用户自己下不了单，但后台可以替他开单 / 改成管理员。
     * 拦下的这一轮先不执行，下一轮再看（待支付的订单超时会被 check:order 自动取消）。
     *
     * @return list<string>
     */
    public static function forExecution(User $user): array
    {
        $blockers = [];
        if ($user->is_admin || $user->is_staff) {
            $blockers[] = 'staff_account';
        }
        return array_merge($blockers, self::moneyInFlight($user));
    }

    /** @return list<string> */
    private static function moneyInFlight(User $user): array
    {
        $blockers = [];
        if (RefundRequest::where('user_id', $user->id)->whereIn('status', RefundRequest::OPEN)->exists()) {
            $blockers[] = 'refund_in_progress';
        }
        $unpaid = Order::where('user_id', $user->id)->where('status', Order::STATUS_PENDING)->exists()
            || (Schema::hasTable('v2_recharge_order')
                && RechargeOrder::where('user_id', $user->id)->where('status', RechargeOrder::STATUS_PENDING)->exists());
        if ($unpaid) {
            $blockers[] = 'unpaid_order';
        }
        if (Order::where('user_id', $user->id)->where('status', Order::STATUS_PROCESSING)->exists()) {
            $blockers[] = 'order_processing';
        }
        if (Schema::hasTable('v2_commission_withdrawal')
            && CommissionWithdrawal::where('user_id', $user->id)->where('status', CommissionWithdrawal::STATUS_PENDING)->exists()) {
            $blockers[] = 'withdrawal_in_progress';
        }
        return $blockers;
    }
}
