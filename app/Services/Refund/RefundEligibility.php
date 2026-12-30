<?php

namespace App\Services\Refund;

use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Payg\PaygConfig;
use App\Services\Unpaid\UnpaidOrderService;

/**
 * 一张订单现在能不能自助退款，以及能退多少。用户端「申请退款」按钮、提交申请时的复核都用这一处。
 *
 * 结果里 eligible=false 时 reason 是给前端 / 机器人的代码（文案在各端自己的语言文件里）：
 *   disabled            功能没开
 *   in_progress         这张订单已有退款在处理
 *   already_refunded    这张订单已经退过款
 *   rejected            这张订单的退款申请被拒绝过，不能再申请（「收款码无效」拒绝的除外：可以重新申请，
 *                       但仍在原来的时间窗内，见 RefundRequest::REJECT_QR_INVALID）
 *   not_completed       订单不是已完成（未付 / 已取消 / 已被套餐变更折抵）
 *   type_unsupported    订单类型不支持自助退款（流量重置、流量加购；套餐变更没打开，或是换进 / 换出按量钱包的…）
 *   manual_order        后台人工补单 / 没有付款记录
 *   free_order          实付为 0
 *   payment_unsupported 网关那部分不是用易支付（支付宝、微信）付的，比如 USDT：退款要支付商经手，只有易支付的能退
 *   window_passed       超过了可申请的时间（付款时间 + 时间窗；管理员用 refund:extend 给这张订单延期过的，按更晚的那个）
 *   account_restricted  账户被封禁
 *   other_in_progress   该用户有另一笔退款在处理
 *   quota_reached       已达到每位用户的退款次数上限：最近 refund_quota_days 天（默认 30）里已退款的单数到了
 *                       refund_max_per_user（默认 1），即距上次退款不满 30 天；结果里的 quota_until 是可以再申请的时间。
 *                       refund_quota_days = 0 时按终身累计（quota_until 为 null）
 *   no_snapshot         订单没有开通快照（功能上线前开通的订单）
 *   pending_order       之后还有未支付的订单，先取消它
 *   superseded          之后又有新的订单生效，账户已不是这张订单开通后的样子
 *   payment_abnormal    这笔付款在网关核验里有异常
 *   traffic_exceeded    付款后已用流量超过上限（这张订单买的流量 × 比例，有封顶，见 RefundSettings::trafficLimitFor）
 *
 * 按量充值（按量钱包的首充、续充）也可以退，不受「订单类型」设置限制：上限按这一笔买的流量算（赠送不算）；
 * 续充退款只从钱包里减掉这一笔，期间用掉的流量从原余额扣（见 RefundTraffic::stackedGrant）。
 *
 * 套餐变更（补差价换套餐）在后台打开 refund_upgrade 后也可以退：退这一单实付的差价（网关 + 余额），
 * 账户回到换之前的旧套餐（旧到期日、旧周期的已用量，换之后用掉的流量记进旧套餐的已用里），
 * 被它折抵掉的旧订单在退款完成时从「已折抵」改回「已完成」（RefundService::complete），旧套餐的钱本来就没退，
 * 所以以后再换套餐还能照常折抵。流量上限按新套餐的流量算。被折抵的旧订单之后又有变化的（不再是已折抵）不能退。
 *
 * 付款方式：网关实付的部分只认易支付（插件 EPay，即支付宝、微信），群里的支付商（牛牛支付）只能退这一种；
 * USDT 等其他网关付的单不能自助退款。纯余额支付的单退回余额，不经过支付商，照常可以退。
 */
final class RefundEligibility
{
    /** 网关实付部分能自助退款的支付插件（v2_payment.payment） */
    public const REFUNDABLE_GATEWAYS = ['EPay'];

    /**
     * @return array{eligible: bool, reason: ?string, window_hours: int, deadline_at: ?int,
     *     traffic_used: ?int, traffic_limit: int, quota_until: ?int, amount_total: int, amount_cash: int,
     *     amount_handling: int, amount_balance: int}
     */
    public static function check(User $user, Order $order, ?RefundSettings $settings = null): array
    {
        $settings ??= RefundSettings::fromSettings();
        $amounts = self::amounts($order, $settings);
        $paidAt = (int) ($order->paid_at ?? 0);

        $result = [
            'eligible' => false,
            'reason' => null,
            'window_hours' => $settings->windowHours,
            'deadline_at' => self::deadlineFor($order, $settings),
            'traffic_used' => null,
            'traffic_limit' => $settings->trafficLimitFor(RefundTraffic::purchasedBytes($order)),
            'quota_until' => null,
        ] + $amounts;
        $deny = static fn (string $reason): array => ['reason' => $reason] + $result;

        if (!$settings->enabled) {
            return $deny('disabled');
        }

        // 这张订单最近一张退款单：处理中 / 已退款 / 被拒绝过的都不能再申请；用户自己撤销的可以重新申请。
        // 以「收款码无效」被拒绝的也可以：用户重新上传收款码再申请，时间窗、流量上限照旧（不因被拒绝而延长）
        $existing = RefundRequest::where('order_id', $order->id)
            ->whereIn('status', [...RefundRequest::OPEN, RefundRequest::STATUS_REFUNDED, RefundRequest::STATUS_REJECTED])
            ->orderByDesc('id')
            ->first(['id', 'status', 'reject_code']);
        if ($existing !== null && !$existing->allowsResubmit()) {
            return $deny(match ($existing->status) {
                RefundRequest::STATUS_REFUNDED => 'already_refunded',
                RefundRequest::STATUS_REJECTED => 'rejected',
                default => 'in_progress',
            });
        }

        if ((int) $order->status !== Order::STATUS_COMPLETED) {
            return $deny('not_completed');
        }
        if (!self::typeSupported($order, $settings)) {
            return $deny('type_unsupported');
        }
        if ($paidAt <= 0 || (string) $order->callback_no === 'manual_operation') {
            return $deny('manual_order');
        }
        if ($amounts['amount_total'] <= 0) {
            return $deny('free_order');
        }
        if (!self::paymentSupported($order)) {
            return $deny('payment_unsupported');
        }
        if (time() > (int) self::deadlineFor($order, $settings)) {
            return $deny('window_passed');
        }
        if ($user->banned) {
            return $deny('account_restricted');
        }
        if (RefundRequest::hasOpenFor((int) $user->id)) {
            return $deny('other_in_progress');
        }
        if (($quota = self::quotaBlock($user, $settings)) !== false) {
            return ['reason' => 'quota_reached', 'quota_until' => $quota] + $result;
        }

        $state = OrderOpenState::find($order->id);
        if (!$state || !is_array($state->before)) {
            return $deny('no_snapshot');
        }
        if ((int) $order->type === Order::TYPE_UPGRADE && ($problem = self::upgradeProblem($order, $state)) !== null) {
            return $deny($problem);
        }

        // 之后的订单：还没付的要先取消（处理期间付了款会开通在已恢复的账户上）；已生效的说明账户已经
        // 不是这张订单开通后的样子了，恢复快照会冲掉后面那一单
        $later = Order::where('user_id', $user->id)->where('id', '>', $order->id)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
            ->pluck('status')->map(fn ($s) => (int) $s)->all();
        if (array_diff($later, [Order::STATUS_PENDING]) !== []) {
            return $deny('superseded');
        }
        if ($later !== []) {
            return $deny('pending_order');
        }

        $verification = PaymentVerification::where('subject_type', PaymentVerification::SUBJECT_ORDER)
            ->where('subject_id', $order->id)->first(['verdict', 'refunded_at', 'unpaid_count']);
        if ($verification && ($verification->refunded_at !== null || in_array($verification->verdict, PaymentVerification::ANOMALIES, true)
            || UnpaidOrderService::isSuspect($verification))) {
            return $deny('payment_abnormal');
        }

        $used = RefundTraffic::usedSince($user, $state);
        $result['traffic_used'] = $used;
        if ($used > $result['traffic_limit']) {
            return ['reason' => 'traffic_exceeded'] + $result;
        }

        return ['eligible' => true] + $result;
    }

    /**
     * 次数限制：最近 refund_quota_days 天里（按退款申请的提交时间算）已经退成功的单数到了 refund_max_per_user，就不能再退。
     * 只数「已退款」的单：被拒绝的、用户撤销的、群里退回的都没退钱，不算一次；还在处理中的单另由 other_in_progress 拦着。
     * 同一邮箱以前注销掉的账号退过的也算（见 ReturningUser）。
     *
     * @return int|null|false 没到上限返回 false；到了返回可以再申请的时间（终身累计时没有这个时间，返回 null）
     */
    public static function quotaBlock(User $user, RefundSettings $settings, ?int $now = null): int|null|false
    {
        if ($settings->maxPerUser <= 0) {
            return false;
        }
        $now ??= time();
        $since = $settings->quotaSince($now);
        $times = RefundRequest::whereIn('user_id', \App\Services\AccountDeletion\ReturningUser::lineage($user))
            ->where('status', RefundRequest::STATUS_REFUNDED)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>', $since))
            ->orderByDesc('created_at')
            ->limit($settings->maxPerUser)
            ->pluck('created_at')
            ->map(fn ($at) => (int) $at)
            ->all();
        if (count($times) < $settings->maxPerUser) {
            return false;
        }
        // 周期内最早计数的那一张滑出周期，次数就空出一个：上限 1 次时就是上一次申请的时间 + 30 天
        return $since === null ? null : (int) end($times) + $settings->quotaDays * 86400;
    }

    /**
     * 这张订单最晚什么时候能申请退款：付款时间 + 时间窗；管理员用 refund:extend 延期过的（refund_extended_until），
     * 取两者里更晚的那个 —— 延期只会放宽、不会把本来还在窗内的单缩短。没付款的返回 null。
     * 「收款码无效」/ 支付商退回之后重新申请的截止时间也是它（RefundRequest::resubmitUntil）。
     */
    public static function deadlineFor(Order $order, ?RefundSettings $settings = null): ?int
    {
        return self::deadlineFrom((int) ($order->paid_at ?? 0), $order->refund_extended_until, $settings);
    }

    public static function deadlineFrom(int $paidAt, mixed $extendedUntil, ?RefundSettings $settings = null): ?int
    {
        if ($paidAt <= 0) {
            return null;
        }
        $settings ??= RefundSettings::fromSettings();
        return max($paidAt + $settings->windowSeconds(), (int) ($extendedUntil ?? 0));
    }

    /**
     * 全额退款的构成：网关实付（手续费按设置决定退不退）原路退回，余额抵扣的部分退回余额。
     * 优惠券 / 折扣没有付过钱，不涉及。
     *
     * @return array{amount_total: int, amount_cash: int, amount_handling: int, amount_balance: int}
     */
    public static function amounts(Order $order, RefundSettings $settings): array
    {
        $cash = max(0, (int) $order->total_amount);
        $handling = $settings->feeRefundable && $cash > 0 ? max(0, (int) ($order->handling_amount ?? 0)) : 0;
        $balance = max(0, (int) ($order->balance_amount ?? 0));
        return [
            'amount_total' => $cash + $handling + $balance,
            'amount_cash' => $cash + $handling,
            'amount_handling' => $handling,
            'amount_balance' => $balance,
        ];
    }

    /**
     * 网关实付那部分是不是用能自助退款的方式付的。纯余额支付（网关实付为 0）不经过支付商，算支持。
     * 注：EPay 插件也配过 USDT、Stripe 通道（早已停用，那些单早过了时间窗），这里只看插件，不再细分。
     */
    public static function paymentSupported(Order $order): bool
    {
        if ((int) $order->total_amount <= 0) {
            return true;
        }
        $gateway = $order->payment_id ? Payment::whereKey($order->payment_id)->value('payment') : null;
        return self::gatewayRefundable($gateway);
    }

    /** 这个支付插件付的单能不能自助退款（收银台据此决定显示不显示退款说明） */
    public static function gatewayRefundable(?string $gateway): bool
    {
        return $gateway !== null && in_array($gateway, self::REFUNDABLE_GATEWAYS, true);
    }

    /**
     * 套餐变更单能不能照快照换回去：
     *   - 折抵超过新套餐价、多出来的已经退进余额（refund_amount）的，那笔余额可能已经花掉，不退
     *     （这种单网关实付一般是 0，前面 free_order 就拦下了，这里兜底）；
     *   - 换之前是按量钱包的，钱包的折抵按整个钱包算（PaygService::applySurplus），快照换回去对不上账，不退；
     *   - 被折抵掉的旧订单必须还都是「已折抵」：退款完成时要把它们改回「已完成」，中间被别的单动过就对不上了。
     */
    public static function upgradeProblem(Order $order, OrderOpenState $state): ?string
    {
        if ((int) ($order->refund_amount ?? 0) > 0) {
            return 'type_unsupported';
        }
        $beforePlan = $state->before['plan_id'] ?? null;
        if ($beforePlan !== null && PaygConfig::fromSettings()->isPaygPlanId($beforePlan)) {
            return 'type_unsupported';
        }
        $sources = self::surplusSourceIds($order);
        if ($sources !== []) {
            $still = Order::whereIn('id', $sources)->where('user_id', $order->user_id)
                ->where('status', Order::STATUS_DISCOUNTED)->count();
            if ($still !== count($sources)) {
                return 'superseded';
            }
        }
        return null;
    }

    /** 套餐变更单折抵掉的旧订单 id */
    public static function surplusSourceIds(Order $order): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) ($order->surplus_order_ids ?? [])))));
    }

    private static function typeSupported(Order $order, RefundSettings $settings): bool
    {
        if (in_array((string) $order->period, [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_TRAFFIC_TOPUP], true)) {
            return false;
        }
        // 按量钱包：首充（新购）和续充（续费）都能退，不看「订单类型」设置 —— 那是给周期套餐的续费准备的。
        // 从包月换过来的那一单是套餐变更，牵涉折抵，不退
        if (PaygConfig::fromSettings()->isPaygPlanId($order->plan_id)) {
            return in_array((int) $order->type, [Order::TYPE_NEW_PURCHASE, Order::TYPE_RENEWAL], true);
        }
        if ((int) $order->type === Order::TYPE_UPGRADE) {
            return $settings->upgrade;
        }
        return in_array((int) $order->type, $settings->orderTypes, true);
    }
}
