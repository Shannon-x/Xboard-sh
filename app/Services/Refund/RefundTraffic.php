<?php

namespace App\Services\Refund;

use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\PaygLog;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Payg\PaygConfig;

/**
 * 「这张订单开通之后用了多少流量」（字节，已乘节点倍率，与用户看到的已用流量同口径）。
 *
 * 开通后那一刻的 u + d 记作基线，之后的用量 = 现在的 u + d − 基线。开通后若发生过流量重置
 * （到了重置日、后台手动重置…），计数器被清零过：把每次重置前累计到的量加回来。
 * 重置记录按 id 取「开通之后新产生的」，不依赖时间戳精度。
 */
final class RefundTraffic
{
    public static function usedSince(User $user, OrderOpenState $state): int
    {
        $start = max(0, (int) $state->traffic_baseline);
        $used = 0;
        $resets = TrafficResetLog::where('user_id', $user->id)
            ->where('id', '>', (int) $state->reset_log_id)
            ->orderBy('id')
            ->get(['id', 'old_total', 'new_total']);
        foreach ($resets as $reset) {
            $used += max(0, (int) $reset->old_total - $start);
            $start = max(0, (int) $reset->new_total);
        }
        $current = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        return $used + max(0, $current - $start);
    }

    /**
     * 这张订单买到的流量（字节，不含赠送），流量上限按它的百分比算（RefundSettings::trafficLimitFor）。
     *
     *   - 按量充值：开通时记在 v2_payg_log 的 bytes（这一笔买的 GB；档位赠送、首充赠送另记，不算）；
     *   - 普通套餐：下单时的规格快照（自选流量的套餐每单不同），没有快照的老订单看套餐现在的流量。
     *
     * 算不出来（不限量、套餐已删）返回 null，上限退回封顶。
     */
    public static function purchasedBytes(Order $order): ?int
    {
        $paid = PaygLog::where('order_id', $order->id)
            ->whereIn('type', [PaygLog::TYPE_RECHARGE, PaygLog::TYPE_AUTO_TOPUP])
            ->value('bytes');
        if ($paid !== null && (int) $paid > 0) {
            return (int) $paid;
        }
        $gb = ((array) ($order->plan_snapshot ?? []))['options']['transfer_enable'] ?? null;
        if (!is_numeric($gb) || (int) $gb <= 0) {
            $gb = $order->plan_id ? Plan::whereKey($order->plan_id)->value('transfer_enable') : null;
        }
        return is_numeric($gb) && (int) $gb > 0 ? (int) $gb * PaygConfig::BYTES_PER_GB : null;
    }

    /**
     * 按量钱包的续充：这一笔叠加进钱包的全部流量（买的 + 档位赠送 + 首充赠送）。
     * 退这种单不能照开通前的快照恢复 —— 快照里的已用量是旧的，冻结期间钱包还在用，恢复快照会把这段用量抹掉；
     * 期间扣过的月度保底也会被冲回去。所以只把这一笔从钱包里减掉（拒绝 / 撤销时再加回来），已用量原样保留：
     * 这期间用掉的流量就从原来的余额里扣。
     *
     * 不是续充（开新钱包的首充、普通套餐）返回 null，照快照恢复。
     */
    public static function stackedGrant(Order $order): ?int
    {
        $log = PaygLog::where('order_id', $order->id)
            ->whereIn('type', [PaygLog::TYPE_RECHARGE, PaygLog::TYPE_AUTO_TOPUP])
            ->where('opening', 0)
            ->first(['bytes', 'bonus_bytes', 'first_bonus_bytes']);
        if (!$log) {
            return null;
        }
        return max(0, (int) $log->bytes + (int) $log->bonus_bytes + (int) $log->first_bonus_bytes);
    }
}
