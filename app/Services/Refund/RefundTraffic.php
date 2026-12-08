<?php

namespace App\Services\Refund;

use App\Models\OrderOpenState;
use App\Models\TrafficResetLog;
use App\Models\User;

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
}
