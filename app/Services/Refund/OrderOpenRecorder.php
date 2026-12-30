<?php

namespace App\Services\Refund;

use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\TrafficResetLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 在订单开通时记下几样只有那一刻才知道的东西（v2_order_open_state）：
 *   - 开通前的用户状态：自助退款要把账户恢复到「没买过这一单」的样子（新购 = 回到没有套餐或
 *     过期的旧套餐；续费 = 回到续费前的到期日和额度）；
 *   - 开通后的已用流量基线：之后「付款后用了多少」= 现在的 u + d − 基线（中途有流量重置的把
 *     重置前的用量加回来，见 RefundTraffic）；
 *   - 开通后的用户状态：没收到钱要自动退回时（App\Services\Unpaid），先核对账户在开通之后没被改过。
 *
 * 由 OrderService::open() 在同一事务里调用。任何失败只记日志，绝不能打断开通：
 * 少一条记录的后果只是这张订单不能自助退款。
 */
final class OrderOpenRecorder
{
    /** 一张订单开通时可能改动的用户字段 */
    public const STATE_FIELDS = [
        'plan_id', 'group_id', 'expired_at', 'transfer_enable', 'transfer_topup', 'u', 'd',
        'speed_limit', 'device_limit', 'plan_options', 'next_reset_at', 'last_reset_at', 'reset_count',
    ];

    /**
     * 哪些订单值得记：只有可能开放自助退款的类型（新购 / 续费 / 套餐变更的周期或一次性套餐）。
     * 流量重置包不能自助退款，记它是为了没收到钱时能把清掉的用量加回去。
     * 套餐变更的快照是换套餐之前的样子（旧套餐、旧到期日、旧周期的已用量），退款时照它换回去。
     */
    public static function wanted(Order $order): bool
    {
        return in_array((int) $order->type, [...RefundSettings::RECORDED_TYPES, Order::TYPE_RESET_TRAFFIC], true);
    }

    /** 开通前（刚锁住用户行、还没做任何改动时）取一份状态 */
    public static function capture(?User $user): ?array
    {
        if (!$user) {
            return null;
        }
        try {
            return self::stateOf($user);
        } catch (\Throwable $e) {
            Log::warning('[refund] 开通前快照失败', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /** 开通完成（用户与订单都已保存）后落库 */
    public static function store(Order $order, ?array $before, ?User $user): void
    {
        if ($before === null || !$user || !self::wanted($order)) {
            return;
        }
        try {
            OrderOpenState::updateOrCreate(['order_id' => (int) $order->id], [
                'user_id' => (int) $user->id,
                'before' => $before,
                'after' => self::stateOf($user),
                'traffic_baseline' => (int) ($user->u ?? 0) + (int) ($user->d ?? 0),
                'reset_log_id' => (int) (TrafficResetLog::where('user_id', $user->id)->max('id') ?? 0),
                'opened_at' => time(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[refund] 开通快照落库失败', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /** 用户当前在 STATE_FIELDS 上的取值（时间一律存时间戳，plan_options 存数组） */
    public static function stateOf(User $user): array
    {
        $state = [];
        foreach (self::STATE_FIELDS as $field) {
            $value = $user->getAttribute($field);
            if ($value instanceof \DateTimeInterface) {
                $value = $value->getTimestamp();
            }
            $state[$field] = $value;
        }
        return $state;
    }

    /**
     * 把一份状态写回用户并保存。UserObserver 在 plan_id / expired_at 变了而 next_reset_at 没变时会按月度规则
     * 重算重置日：这里是照快照原样恢复，重置相关的三个字段保存后再直接写一遍，不让它被重算覆盖。
     */
    public static function restore(User $user, array $state): void
    {
        self::apply($user, $state);
        $user->save();
        $pin = array_intersect_key($state, array_flip(['next_reset_at', 'last_reset_at', 'reset_count']));
        if (array_key_exists('reset_count', $pin)) {
            $pin['reset_count'] = (int) $pin['reset_count'];
        }
        if ($pin !== []) {
            DB::table('v2_user')->where('id', $user->id)->update($pin);
            $user->setRawAttributes(array_merge($user->getAttributes(), $pin), true);
        }
    }

    /** 把一份状态写回用户（不保存，由调用方 save） */
    public static function apply(User $user, array $state): void
    {
        foreach (self::STATE_FIELDS as $field) {
            if (array_key_exists($field, $state)) {
                // reset_count 是非空列，老用户的快照里可能是 null
                $user->setAttribute($field, $field === 'reset_count' ? (int) $state[$field] : $state[$field]);
            }
        }
    }
}
