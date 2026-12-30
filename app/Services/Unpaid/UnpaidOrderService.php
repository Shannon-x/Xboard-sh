<?php

namespace App\Services\Unpaid;

use App\Models\BalanceLog;
use App\Models\BillingDocument;
use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\PaygLog;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RechargeOrder;
use App\Models\RefundRequest;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\BalanceLedger;
use App\Services\OrderService;
use App\Services\PaymentEnforcement;
use App\Services\PaymentVerificationService;
use App\Services\Recharge\RechargeService;
use App\Services\Refund\OrderOpenRecorder;
use App\Services\Refund\RefundEligibility;
use App\Services\Refund\RefundTraffic;
use App\Services\TelegramService;
use App\Support\AdminAlert;
use App\Support\EpayOrderQuery;
use App\Support\EpayV2;
use App\Support\PaymentSessions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 开通了、但钱其实没收到的单：自动退回开通前，钱后来到了再自动开通。
 *
 * 起因（2026-12-29）：支付网关发了带签名的「支付成功」回调，几分钟后查单却是「未支付」，之后一直是。
 * 付款那一步不变（收到回调立刻开通，付了款的用户不用等），由付款事后核验（PaymentVerificationService）发现后自己改回来：
 *
 *   1. 核验查到「未支付」→ 记一次，RECHECK_DELAY 后再查；
 *   2. 第二次仍是「未支付」→ 过一遍保护条件 → 退回开通前、订单取消、佣金作废、发邮件告诉用户。不封号；
 *   3. 退回之后继续查（nextCheckAt），查到钱到了就重新开通、恢复佣金、再发一封邮件。
 *
 * 宁可漏退也不能误伤付了款的用户，下面任一条不满足就不动账户、告警给人：
 *   - 只认 V2 网关明确回答的「状态 0」，且没有支付宝 / 微信侧的交易号（有就说明付过）；网络、验签、限流等
 *     出错一律不算。V1 网关退款后也显示 0，分不清，不走这里；
 *   - 动手前先拿同一支付通道最近一笔确认收过款的单去查：它也查不出「已支付」就是网关查单坏了，全部先不动；
 *   - 24 小时内最多自动退回 dailyLimit() 笔，再多就停下等人看；
 *   - 这张单的另一条支付会话收到过钱（用户换过支付方式）、在走退款、用户被封禁的不动；
 *   - 之后又有别的单生效、开通之后账户被改过的不动（照快照恢复会冲掉后来的东西）。
 *
 * 加锁顺序：核验行 → 用户 → 订单 → 邀请人，与 RefundService 一致；充值单是 核验行 → 充值单 → 用户，与入账一致。
 */
final class UnpaidOrderService
{
    /** 连续几次查到「未支付」才退回 */
    public const CONFIRMATIONS = 2;
    /**
     * 第一次查到「未支付」后隔多久再查：30 分钟。第一次在开通后 5~10 分钟，所以最快约 40 分钟退回。
     * 比「网关查无此单」的 10 分钟长：那种是伪造的单，越快越好；这里宁可晚一点，也要给网关留出补记账的时间。
     */
    public const RECHECK_DELAY = 1800;
    /** 条件自己会变的，隔多久再试 */
    public const WAIT_RETRY = 600;
    /** 要人处理的，隔多久再查一次网关（期间查到已付就正常结束） */
    public const HOLD_RETRY = 3600;
    /** 一直在等、超过这么久也告警 */
    public const WAIT_ALERT_AFTER = 6 * 3600;
    /** 退回之后多久查一次有没有到账：前 3 天每小时（与退款回查的重试节奏一致），之后每天，到第 15 天为止 */
    public const LATE_HOURLY_FOR = 3 * 86400;
    public const LATE_DAILY_UNTIL = 15 * 86400;

    private const DEFAULT_DAILY_LIMIT = 10;
    /** 验证网关查单是否正常时，最多试几笔确认收过款的单 */
    private const CONTROL_SAMPLES = 3;

    /** @var callable(array, string): array */
    private $query;

    public function __construct(?callable $query = null)
    {
        $this->query = $query ?? [EpayOrderQuery::class, 'query'];
    }

    /** 总开关（系统设置 unpaid_revert_enable，默认开）。关掉后回到老行为：只告警，不处置 */
    public static function enabled(): bool
    {
        return (int) admin_setting('unpaid_revert_enable', 1) === 1;
    }

    /** 24 小时内最多自动退回几笔（系统设置 unpaid_revert_daily_limit） */
    public static function dailyLimit(): int
    {
        return max(0, (int) admin_setting('unpaid_revert_daily_limit', self::DEFAULT_DAILY_LIMIT));
    }

    /** 网关明确说这笔没付：V2、状态 0、没有支付宝 / 微信侧的交易号 */
    public static function looksUnpaid(array $config, array $result): bool
    {
        return EpayV2::enabledFor($config)
            && ($result['outcome'] ?? null) === EpayOrderQuery::FOUND
            && ($result['status'] ?? null) === 0
            && ($result['api_trade_no'] ?? null) === null
            && (int) ($result['refund_money'] ?? 0) === 0;
    }

    /** 这张单已经查到过「未支付」、还没有结论：期间不能申请退款（钱都没收到，退的就是我们的钱） */
    public static function isSuspect(PaymentVerification $row): bool
    {
        return (int) $row->unpaid_count > 0 && in_array($row->verdict, PaymentVerification::RETRYABLE, true);
    }

    /**
     * 已退回的单又收到同一笔流水的「支付成功」回调：不直接信（当初就是错报的），让下一轮马上去查网关。
     *
     * @return bool 这张单确实是被退回的
     */
    public static function expedite(string $subjectType, int $subjectId, string $callbackNo): bool
    {
        $row = PaymentVerification::where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->where('verdict', PaymentVerification::VERDICT_UNPAID)
            ->where('callback_no', $callbackNo)
            ->first();
        if (!$row) {
            return false;
        }
        $row->next_check_at = Carbon::now()->getTimestamp();
        $row->save();
        return true;
    }

    // ───────────────────────── 退回 ─────────────────────────

    /** 网关又说了一次「未支付」：次数不够就等下次，够了就退回。由付款核验调用，返回落库后的核验行。 */
    public function observe(PaymentVerification $row, Payment $payment): PaymentVerification
    {
        $now = Carbon::now()->getTimestamp();
        $row->unpaid_count = (int) $row->unpaid_count + 1;
        $row->unpaid_since ??= $now;
        $row->verdict = PaymentVerification::VERDICT_PENDING;
        if ($row->unpaid_count < self::CONFIRMATIONS) {
            $row->last_error = '网关显示未支付（第 ' . $row->unpaid_count . ' 次），稍后复查';
            $row->next_check_at = $now + self::RECHECK_DELAY;
            $row->save();
            return $row;
        }
        $row->save();

        try {
            $this->assertSafeToAct($row, $payment, $now);
            $done = DB::transaction(function () use ($row, $now) {
                $locked = PaymentVerification::lockForUpdate()->find($row->id);
                if (!$locked || $locked->verdict !== PaymentVerification::VERDICT_PENDING) {
                    return null;   // 并发的另一轮已经处理过
                }
                $snapshot = $locked->subject_type === PaymentVerification::SUBJECT_RECHARGE
                    ? $this->revertRecharge($locked)
                    : $this->revertOrder($locked);
                $locked->verdict = PaymentVerification::VERDICT_UNPAID;
                $locked->last_error = '网关 ' . $locked->unpaid_count . ' 次查询都是未支付，已退回开通前';
                $locked->reverted_at = $now;
                $locked->reopened_at = null;
                $locked->alerted_at = $now;
                $locked->next_check_at = $now + self::HOLD_RETRY;
                $locked->revert_snapshot = $snapshot;
                $locked->save();
                return $locked;
            });
        } catch (UnpaidHold $hold) {
            return $this->hold($row, $hold, $now);
        } catch (\Throwable $e) {
            Log::error('[unpaid] 自动退回失败，已回滚', ['subject' => $row->subject_type . ':' . $row->subject_id, 'error' => $e->getMessage()]);
            return $this->hold($row, UnpaidHold::manual('退回时出错，已回滚：' . mb_substr($e->getMessage(), 0, 120)), $now);
        }
        if ($done === null) {
            return $row->refresh();
        }
        $row->setRawAttributes($done->getAttributes(), true);

        Log::warning('[unpaid] 没收到钱，已退回开通前', [
            'subject' => $row->subject_type . ':' . $row->subject_id, 'user_id' => $row->user_id, 'kind' => $row->revert_snapshot['kind'] ?? null,
        ]);
        UnpaidNotifier::reverted($row);
        $this->alertReverted($row);
        return $row;
    }

    /** 与账户无关的保护：网关查单是不是正常、今天是不是退得太多了。不通过就抛 UnpaidHold */
    private function assertSafeToAct(PaymentVerification $row, Payment $payment, int $now): void
    {
        $limit = self::dailyLimit();
        if (PaymentVerification::where('reverted_at', '>', $now - 86400)->count() >= $limit) {
            throw UnpaidHold::manual("24 小时内已自动退回 {$limit} 笔，先停下来等人确认");
        }
        if (PaymentSessions::paidByAnother((string) $row->subject_type, (int) $row->subject_id, (string) $row->callback_no)) {
            throw UnpaidHold::manual('这张单的另一条付款链接收到过钱（用户换过支付方式）');
        }
        if (!$this->gatewayAnswersCorrectly($row, $payment)) {
            throw UnpaidHold::manual('同一通道确认收过款的单现在也查不出「已支付」，可能是网关查单出了问题');
        }
    }

    /** 拿同一支付通道最近确认收过款的单去查：至少有一笔仍是「已支付」，才能相信网关说的「未支付」 */
    private function gatewayAnswersCorrectly(PaymentVerification $row, Payment $payment): bool
    {
        $samples = PaymentVerification::where('verdict', PaymentVerification::VERDICT_OK)
            ->where('payment_id', $payment->id)->where('gateway_status', 1)->whereNull('refunded_at')
            ->where('id', '!=', $row->id)
            ->orderByDesc('id')->limit(self::CONTROL_SAMPLES)->pluck('callback_no');
        foreach ($samples as $callbackNo) {
            $result = ($this->query)((array) $payment->config, (string) $callbackNo);
            if (($result['outcome'] ?? null) === EpayOrderQuery::FOUND && ($result['status'] ?? null) === 1) {
                return true;
            }
        }
        return false;
    }

    private function hold(PaymentVerification $row, UnpaidHold $hold, int $now): PaymentVerification
    {
        $row->last_error = mb_substr('没收到钱，' . ($hold->wait ? '等一会儿再退回：' : '未自动退回：') . $hold->getMessage(), 0, 255);
        $row->next_check_at = $now + ($hold->wait ? self::WAIT_RETRY : self::HOLD_RETRY);
        $row->save();
        if ($hold->wait && $now - (int) $row->unpaid_since < self::WAIT_ALERT_AFTER) {
            return $row;
        }
        // 条件更新抢到告警权：每张单只告警一次
        if (PaymentVerification::where('id', $row->id)->whereNull('alerted_at')->update(['alerted_at' => $now]) === 1) {
            $row->alerted_at = $now;
            $this->alert($row, '❔ <b>这笔没收到钱，但不能自动退回，请人工看一下</b>', [
                '原因：' . TelegramService::escapeHtml($hold->getMessage()),
                '账户没有动过；系统每小时会再查一次，查到已付款就自动结束。',
            ]);
        }
        return $row;
    }

    /** 须在事务里调用。返回写进 revert_snapshot 的记录 */
    private function revertOrder(PaymentVerification $row): array
    {
        $user = User::lockForUpdate()->find($row->user_id);
        $order = Order::lockForUpdate()->find($row->subject_id);
        if (!$user || !$order) {
            throw UnpaidHold::manual('用户或订单已经不在了');
        }
        if (!in_array((int) $order->status, [Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED], true)
            || (string) $order->callback_no !== (string) $row->callback_no) {
            throw UnpaidHold::manual('订单状态或流水号已经变过');
        }
        if ($user->banned) {
            throw UnpaidHold::manual('账户已被封禁');
        }
        if (RefundRequest::isOfficialFor((int) $order->id) || RefundRequest::hasOpenFor((int) $user->id)) {
            throw UnpaidHold::manual('有退款申请在处理。这笔钱没收到，请不要给用户退款');
        }
        $this->assertNothingLater($order);

        $snapshot = ['kind' => null, 'user_before' => OrderOpenRecorder::stateOf($user)];
        $usage = $this->usageOfEarlierOrders($user, $order);
        $usedBefore = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $snapshot = array_merge($snapshot, match (true) {
            (string) $order->period === Plan::PERIOD_TRAFFIC_TOPUP => $this->takeBackTopup($user, $order),
            (string) $order->period === Plan::PERIOD_RESET_TRAFFIC => $this->undoTrafficReset($user, $order),
            RefundTraffic::stackedGrant($order) !== null => $this->takeBackWalletRecharge($user, $order),
            default => $this->restoreAccount($user, $order),
        });
        if ((int) ($user->u ?? 0) + (int) ($user->d ?? 0) !== $usedBefore) {
            $this->rebaseline($user, $usage);
        }

        // 按量钱包的入账记录一并删掉：留着的话首充赠送算用过了，用户真正充值时就拿不到
        $snapshot['payg_logs'] = PaygLog::where('order_id', $order->id)->count();
        PaygLog::where('order_id', $order->id)->delete();

        $commission = (new PaymentEnforcement())->revokeOrderCommission((int) $order->id);
        if ($commission !== null) {
            $snapshot['commission'] = $commission;
        }
        // 套餐变更折抵掉的旧订单改回「已完成」：它们的钱是真付过的，以后换套餐还要照常折抵
        $sources = (int) $order->type === Order::TYPE_UPGRADE ? RefundEligibility::surplusSourceIds($order) : [];
        if ($sources !== []) {
            Order::whereIn('id', $sources)->where('user_id', $order->user_id)
                ->where('status', Order::STATUS_DISCOUNTED)->update(['status' => Order::STATUS_COMPLETED]);
            $snapshot['restored_orders'] = $sources;
        }
        // 与取消待付单一样：余额抵扣退回、优惠券用量恢复。重新开通时 reopenFromCancelled 会重新占用
        $balance = max(0, (int) ($order->balance_amount ?? 0));
        if ($balance > 0) {
            $user->balance = (int) ($user->balance ?? 0) + $balance;
            $user->save();
            BalanceLedger::record($user, BalanceLog::TYPE_ORDER_CANCEL, $balance,
                BalanceLedger::orderCtx($order, '订单没有付款成功，退回余额抵扣'));
            $snapshot['balance_returned'] = $balance;
        }
        (new OrderService($order))->restoreCouponUsage($order);

        // 误开的收据作废：面板里不能留着一张没付过钱的「已付款」收据；真付了款会重新开
        $snapshot['receipt_no'] = BillingDocument::where('order_id', $order->id)->where('kind', BillingDocument::KIND_RECEIPT)->value('doc_no');
        BillingDocument::where('order_id', $order->id)->where('kind', BillingDocument::KIND_RECEIPT)->delete();

        // 保留 paid_at / callback_no 作对账。带着流水号的已取消单，迟到的回调不会直接把它重新开通
        Order::whereKey($order->id)->update(['status' => Order::STATUS_CANCELLED, 'receipt_sent_at' => null]);
        return $snapshot;
    }

    /**
     * 之后的订单：没付完的等它有结果（用户可能正在付，2 小时不付会自动取消）；已生效的，先等它自己核验完
     * —— 它也没收到钱就会先被退回，再轮到这张；它确实付了款，照快照恢复会把它冲掉，交给人。
     * 流量加购、按量钱包续充这类只加减流量的单与先后无关，不受后面已生效的单影响。
     */
    private function assertNothingLater(Order $order): void
    {
        $later = Order::where('user_id', $order->user_id)->where('id', '>', $order->id)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
            ->get(['id', 'status', 'payment_id', 'callback_no']);
        if ($later->contains(fn (Order $o) => in_array((int) $o->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true))) {
            throw UnpaidHold::wait('之后还有一张没付完的订单');
        }
        $discounted = (int) $order->status === Order::STATUS_DISCOUNTED;
        if ($later->isEmpty() || (!$discounted && $this->independentOfLaterOrders($order))) {
            if ($discounted) {
                throw UnpaidHold::manual('这张单已经折抵进别的订单');
            }
            return;
        }
        $settled = PaymentVerification::where('subject_type', PaymentVerification::SUBJECT_ORDER)
            ->whereIn('subject_id', $later->pluck('id'))
            ->whereNotIn('verdict', PaymentVerification::RETRYABLE)->pluck('subject_id')->map(fn ($id) => (int) $id)->all();
        $gateways = Payment::whereIn('payment', PaymentVerificationService::GATEWAY_METHODS)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $checking = $later->contains(fn (Order $o) => in_array((int) $o->payment_id, $gateways, true)
            && !in_array((int) $o->id, $settled, true)
            && (string) $o->callback_no !== 'manual_operation');
        if ($checking) {
            throw UnpaidHold::wait('之后的订单也还在核对付款');
        }
        throw UnpaidHold::manual($discounted ? '这张单已经折抵进后来付了款的订单' : '之后又有别的订单生效，恢复到开通前会冲掉它');
    }

    private function independentOfLaterOrders(Order $order): bool
    {
        return in_array((string) $order->period, [Plan::PERIOD_TRAFFIC_TOPUP, Plan::PERIOD_RESET_TRAFFIC], true)
            || RefundTraffic::stackedGrant($order) !== null;
    }

    /** 新购 / 续费 / 换套餐 / 一次性套餐：照开通前的快照恢复，开通之后用掉的流量记进恢复后的已用里 */
    private function restoreAccount(User $user, Order $order): array
    {
        $state = OrderOpenState::find($order->id);
        if (!$state || $state->after === null) {
            throw UnpaidHold::manual('没有完整的开通记录，不知道开通前是什么样');
        }
        if (!self::untouchedSinceOpen($user, $state)) {
            throw UnpaidHold::manual('开通之后账户又变过（手动调整、礼品卡、提前开新周期等），恢复会冲掉这些改动');
        }
        if ((int) $order->type === Order::TYPE_UPGRADE && RefundEligibility::upgradeProblem($order, $state) !== null) {
            throw UnpaidHold::manual('这张换套餐的单折抵关系比较特殊（按量钱包，或旧订单已变动）');
        }
        $used = RefundTraffic::usedSince($user, $state);
        $restored = (array) $state->before;
        $restored['d'] = (int) ($restored['d'] ?? 0) + $used;
        OrderOpenRecorder::restore($user, $restored);
        return ['kind' => 'restored', 'traffic_used' => $used];
    }

    /** 套餐、到期、额度和开通那一刻一样（中间正常重置过流量的，加购部分随之收回，也算没动过） */
    private static function untouchedSinceOpen(User $user, OrderOpenState $state): bool
    {
        $after = (array) $state->after;
        $now = OrderOpenRecorder::stateOf($user);
        $same = static fn (string $field, ?int $expected): bool => ($now[$field] === null ? null : (int) $now[$field]) === $expected;
        foreach (['plan_id', 'group_id', 'expired_at'] as $field) {
            if (!$same($field, isset($after[$field]) ? (int) $after[$field] : null)) {
                return false;
            }
        }
        $enable = (int) ($after['transfer_enable'] ?? 0);
        $topup = (int) ($after['transfer_topup'] ?? 0);
        if ((int) $now['transfer_enable'] === $enable && (int) $now['transfer_topup'] === $topup) {
            return true;
        }
        return self::resetSince($user, $state)
            && (int) $now['transfer_enable'] === $enable - $topup && (int) $now['transfer_topup'] === 0;
    }

    private static function resetSince(User $user, OrderOpenState $state): bool
    {
        return TrafficResetLog::where('user_id', $user->id)->where('id', '>', (int) $state->reset_log_id)->exists();
    }

    /** 流量加购：把这一单加的流量减掉。周期已经重置过的，加购部分当时就收回了，不再减 */
    private function takeBackTopup(User $user, Order $order): array
    {
        $bytes = max(0, (int) ($order->plan_snapshot['topup_gb'] ?? 0)) * OrderService::BYTES_PER_GB;
        $bytes = min($bytes, (int) ($user->transfer_topup ?? 0));
        $user->transfer_enable = (int) ($user->transfer_enable ?? 0) - $bytes;
        $user->transfer_topup = (int) ($user->transfer_topup ?? 0) - $bytes;
        $user->save();
        return ['kind' => 'topup', 'bytes' => $bytes];
    }

    /** 流量重置包：把清掉的已用量加回来（清零时一并收回的加购也还回去）。之后又重置过的，本来就该清零，不动 */
    private function undoTrafficReset(User $user, Order $order): array
    {
        $state = OrderOpenState::find($order->id);
        if (!$state || $state->after === null) {
            throw UnpaidHold::manual('没有完整的开通记录，不知道重置前用了多少流量');
        }
        if (self::resetSince($user, $state)) {
            return ['kind' => 'reset', 'bytes' => 0];
        }
        $before = (array) $state->before;
        $topup = (int) ($before['transfer_topup'] ?? 0) - (int) ($state->after['transfer_topup'] ?? 0);
        $user->u = (int) ($user->u ?? 0) + (int) ($before['u'] ?? 0);
        $user->d = (int) ($user->d ?? 0) + (int) ($before['d'] ?? 0);
        $user->transfer_enable = (int) ($user->transfer_enable ?? 0) + $topup;
        $user->transfer_topup = (int) ($user->transfer_topup ?? 0) + $topup;
        $user->save();
        return ['kind' => 'reset', 'bytes' => (int) ($before['u'] ?? 0) + (int) ($before['d'] ?? 0)];
    }

    /** 按量钱包续充：只从钱包里减掉这一笔（含赠送），期间用掉的从原余额扣 */
    private function takeBackWalletRecharge(User $user, Order $order): array
    {
        $bytes = (int) RefundTraffic::stackedGrant($order);
        $user->transfer_enable = (int) ($user->transfer_enable ?? 0) - $bytes;
        $user->save();
        return ['kind' => 'wallet', 'bytes' => $bytes];
    }

    /**
     * 更早那些单「开通后用了多少流量」，退回之前先算好。退回会把已用量整段搬动，它们记下的基线就不准了：
     * 接连两张都没收到钱时，后一张退回之后再算前一张，同一段用量会数两遍。
     *
     * @return array<int, int> 订单 id => 字节
     */
    private function usageOfEarlierOrders(User $user, Order $order): array
    {
        return OrderOpenState::where('user_id', $user->id)->where('order_id', '<', $order->id)
            ->orderByDesc('order_id')->limit(20)->get()
            ->mapWithKeys(fn (OrderOpenState $s) => [(int) $s->order_id => RefundTraffic::usedSince($user, $s)])->all();
    }

    /** 按退回后的已用量重新定基线，让更早那些单的用量和退回前算出来的一样 */
    private function rebaseline(User $user, array $usage): void
    {
        $total = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $resetLogId = (int) (TrafficResetLog::where('user_id', $user->id)->max('id') ?? 0);
        foreach ($usage as $orderId => $used) {
            OrderOpenState::whereKey($orderId)->update(['traffic_baseline' => max(0, $total - $used), 'reset_log_id' => $resetLogId]);
        }
    }

    /** 充值单：把入账的钱（含赠送）从余额里扣回来。余额不够说明已经花掉了，花到哪去要人看 */
    private function revertRecharge(PaymentVerification $row): array
    {
        $recharge = RechargeOrder::lockForUpdate()->find($row->subject_id);
        $user = $recharge ? User::lockForUpdate()->find($recharge->user_id) : null;
        if (!$recharge || !$user) {
            throw UnpaidHold::manual('用户或充值单已经不在了');
        }
        if ((int) $recharge->status !== RechargeOrder::STATUS_COMPLETED || (string) $recharge->callback_no !== (string) $row->callback_no) {
            throw UnpaidHold::manual('充值单状态或流水号已经变过');
        }
        $credit = (int) $recharge->total_credit;
        if ((int) $user->balance < $credit) {
            throw UnpaidHold::manual('充值的余额已经花掉了一部分，现在只剩 ¥' . PaymentEnforcement::yuan((int) $user->balance));
        }
        $user->balance = (int) $user->balance - $credit;
        $user->save();
        BalanceLedger::record($user, BalanceLog::TYPE_RECHARGE, -$credit, [
            'ref_type' => 'recharge', 'ref_id' => (string) $recharge->trade_no, 'remark' => '充值没有付款成功，撤回入账',
        ]);
        $receiptNo = BillingDocument::where('recharge_id', $recharge->id)->value('doc_no');
        BillingDocument::where('recharge_id', $recharge->id)->delete();
        $recharge->status = RechargeOrder::STATUS_CANCELLED;
        $recharge->save();
        return ['kind' => 'recharge', 'balance_taken' => $credit, 'receipt_no' => $receiptNo];
    }

    // ───────────────────────── 钱后来到了 ─────────────────────────

    /**
     * 已退回的单继续查网关，查到已付就重新开通。
     *
     * @return array{checked: int, reopened: int}
     */
    public function recheckReverted(int $limit = 50, int $sleepMs = 200): array
    {
        $stats = ['checked' => 0, 'reopened' => 0];
        $rows = PaymentVerification::where('verdict', PaymentVerification::VERDICT_UNPAID)
            ->where('next_check_at', '<=', Carbon::now()->getTimestamp())
            ->orderBy('next_check_at')->limit($limit)->get();
        foreach ($rows as $row) {
            $stats['checked']++;
            $stats['reopened'] += (int) $this->recheckOne($row);
            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }
        return $stats;
    }

    private function recheckOne(PaymentVerification $row): bool
    {
        $now = Carbon::now()->getTimestamp();
        $payment = Payment::find($row->payment_id);
        $subject = (new PaymentVerificationService($this->query))->subjectFor((string) $row->subject_type, (int) $row->subject_id);
        if (!$payment || $subject === null) {
            $row->next_check_at = null;
            $row->save();
            return false;
        }
        $result = ($this->query)((array) $payment->config, (string) $row->callback_no);
        $row->attempts = (int) $row->attempts + 1;
        $row->checked_at = $now;
        $row->next_check_at = self::nextCheckAt((int) $row->reverted_at, $now);
        if (($result['outcome'] ?? null) !== EpayOrderQuery::FOUND || ($result['status'] ?? null) === 0) {
            $row->save();
            return false;
        }

        $row->gateway_status = $result['status'];
        $row->gateway_money = $result['money'];
        $issue = PaymentVerificationService::issueOf($result, $subject);
        if ($issue !== null) {
            $row->save();
            $this->stopForManual($row, '网关状态变了，但不是正常的已付款：' . $issue[1]);
            return false;
        }
        $row->save();
        return $this->reopen($row, $payment);
    }

    public static function nextCheckAt(int $revertedAt, int $now): ?int
    {
        $age = $now - $revertedAt;
        if ($age < self::LATE_HOURLY_FOR) {
            return $now + 3600;
        }
        return $age < self::LATE_DAILY_UNTIL ? $now + 86400 : null;
    }

    private function reopen(PaymentVerification $row, Payment $payment): bool
    {
        if ($row->subject_type === PaymentVerification::SUBJECT_RECHARGE) {
            $recharge = RechargeOrder::find($row->subject_id);
            $outcome = app(RechargeService::class)->recreditReverted($recharge, $payment, (string) $row->callback_no);
            if (!in_array($outcome, ['late', 'duplicate'], true)) {
                $this->stopForManual($row, '钱到了，但充值单没能重新入账（' . $outcome . '）');
                return false;
            }
            $fresh = $outcome === 'late';
        } else {
            // 与「取消之后才付款」走同一套安全闸门：折抵的旧单还在、余额够扣、之后没有别的单生效、没隔太久
            $order = Order::find($row->subject_id);
            $outcome = (new OrderService($order))->reopenFromCancelled((string) $row->callback_no, (int) $payment->id, true);
            $order->refresh();
            $opened = in_array((int) $order->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED], true);
            if (!$opened && $outcome === 'error') {
                return false;   // 事务已回滚，按原节奏下次再试
            }
            if (!$opened) {
                $this->stopForManual($row, '钱到了，但不能自动开通（之后又有新订单、隔得太久，或余额 / 折抵 / 优惠券对不上了），请手动开通或退款');
                return false;
            }
            $this->restoreCommission($row, $order);
            // 开通不了会停在「开通中」并另行告警，条件恢复后自动开通：这时还不能告诉用户已经开通
            $fresh = $outcome === 'reopened' && (int) $order->status === Order::STATUS_COMPLETED;
        }

        $row->verdict = PaymentVerification::VERDICT_OK;
        $row->reopened_at = Carbon::now()->getTimestamp();
        $row->next_check_at = null;
        $row->unpaid_count = 0;
        $row->last_error = '退回之后钱到了，已重新开通';
        // 从新的付款时间起重新走退款回查
        $row->forceFill(['recheck_stage' => 0, 'recheck_at' => null])->save();
        Log::info('[unpaid] 钱到了，已重新开通', ['subject' => $row->subject_type . ':' . $row->subject_id, 'user_id' => $row->user_id]);
        if ($fresh) {
            UnpaidNotifier::reopened($row);
        }
        $this->alert($row, '✅ <b>之前没收到钱的单，现在到账了，已自动开通</b>', []);
        return true;
    }

    /** 退回时作废的佣金改回待确认，之后照常结算。已经发过又没能全扣回来的，再发一次会多给，交给人 */
    private function restoreCommission(PaymentVerification $row, Order $order): void
    {
        $revoked = ((array) $row->revert_snapshot)['commission'] ?? null;
        if (!is_array($revoked)) {
            return;
        }
        if (PaymentEnforcement::commissionShortOf($revoked) > 0) {
            $this->alert($row, '⚠️ <b>这张单重新开通了，但它的邀请佣金要人工核对</b>', ['退回时佣金没有全部扣回来，所以没有自动恢复。']);
            return;
        }
        Order::whereKey($order->id)->where('commission_status', PaymentEnforcement::COMMISSION_INVALID)->update(['commission_status' => 0]);
    }

    private function stopForManual(PaymentVerification $row, string $reason): void
    {
        $row->next_check_at = null;
        $row->last_error = mb_substr($reason, 0, 255);
        $row->save();
        $this->alert($row, '⚠️ <b>之前没收到钱、已退回的单，需要人工处理</b>', [TelegramService::escapeHtml($reason)]);
    }

    // ───────────────────────── 告警 ─────────────────────────

    private function alertReverted(PaymentVerification $row): void
    {
        $details = ['网关两次查询都是「未支付」，已把账户恢复到开通前并邮件通知用户，没有封号。之后查到钱到了会自动开通。'];
        $commission = ((array) $row->revert_snapshot)['commission'] ?? null;
        if (is_array($commission)) {
            $details[] = (string) PaymentEnforcement::commissionLine($row, $commission);
        }
        $this->alert($row, '↩️ <b>一笔没收到钱的单，已自动退回开通前</b>', $details);
    }

    /** @param list<string> $details 已转义的说明行 */
    private function alert(PaymentVerification $row, string $headline, array $details): void
    {
        $esc = [TelegramService::class, 'escapeHtml'];
        $user = $row->user_id ? User::find($row->user_id) : null;
        AdminAlert::send(implode("\n", [
            $headline,
            PaymentEnforcement::kindOf($row) . '：<code>' . $esc(PaymentEnforcement::tradeNoOf($row)) . '</code> ¥' . PaymentEnforcement::yuan((int) $row->expected_amount),
            '用户：' . ($user ? $esc((string) $user->email) . '（#' . $user->id . '）' : '已不存在'),
            ...$details,
        ]), 'html', true);
    }
}
