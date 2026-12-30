<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Exceptions\OrderNeedsManualReview;
use App\Jobs\OrderHandleJob;
use App\Jobs\SendBillingMailJob;
use App\Models\Coupon;
use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Refund\OrderOpenRecorder;
use App\Services\Billing\BillingDocumentService;
use App\Services\EmailVerification;
use App\Services\Commission\CommissionPolicy;
use App\Services\Commission\InviteDiscount;
use App\Services\Payg\PaygConfig;
use App\Services\Payg\PaygService;
use App\Services\Plugin\HookManager;
use App\Support\AdminAlert;
use App\Support\PaymentGatewayBinding;
use App\Support\PaymentMetrics;
use App\Utils\Helper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Services\PlanService;

class OrderService
{
    public const BYTES_PER_GB = 1073741824;

    /**
     * 迟到支付自动复活的最大迟到窗口（秒）。
     * 网关收款会话存活期是分钟级（BEpusdt 默认 10 分钟、易支付类同量级），正常迟到
     * 支付都发生在下单后极短时间内；超过该窗口的「复活」更可能是重放或异常场景，
     * 且折抵快照的价值漂移开始不可忽略，一律转人工。
     */
    private const REOPEN_MAX_LATE_SECONDS = 86400;

    /**
     * 同一用户刚开通过同套餐同周期的订单后，多久之内再下同样的单需要客户显式确认（秒）。
     * 余额足额时「下单即扣款、付款即开通」，页面数据没刷新的客户会以为没买成功再点一次；
     * 每一次都是合法新订单（上一单已完成，isNotCompleteOrderByUserId 拦不住），余额被连扣。
     */
    public const REPEAT_CONFIRM_SECONDS = 600;

    const STR_TO_TIME = [
        Plan::PERIOD_MONTHLY => 1,
        Plan::PERIOD_QUARTERLY => 3,
        Plan::PERIOD_HALF_YEARLY => 6,
        Plan::PERIOD_YEARLY => 12,
        Plan::PERIOD_TWO_YEARLY => 24,
        Plan::PERIOD_THREE_YEARLY => 36
    ];
    // 折抵计值里「一个月」按 30 天算（当前周期另有 28 天下限，见 getRemainingCycleRatios）。
    private const SURPLUS_MONTH_SECONDS = 30 * 86400;
    public $order;
    public $user;

    public function __construct(Order $order)
    {
        $this->order = $order;
    }

    /**
     * Create an order from a request.
     *
     * @param User $user
     * @param Plan $plan
     * @param string $period
     * @param string|null $couponCode
     * @return Order
     * @throws ApiException
     */
    public static function createFromRequest(
        User $user,
        Plan $plan,
        string $period,
        ?string $couponCode = null,
        ?array $options = null,
        ?int $expectedAmount = null,
    ): Order {
        $userService = app(UserService::class);
        $planService = new PlanService($plan);

        $planService->validatePurchase($user, $period);
        HookManager::call('order.create.before', [$user, $plan, $period, $couponCode]);

        return DB::transaction(function () use ($user, $plan, $period, $couponCode, $userService, $options, $expectedAmount) {
            $user = User::lockForUpdate()->find($user->id);
            if (!$user) {
                throw new ApiException(__('The user does not exist'));
            }
            if ($userService->isNotCompleteOrderByUserId($user->id)) {
                throw new ApiException(__('You have an unpaid or pending order, please try again later or cancel it'));
            }
            // 自助退款处理期间账户处于冻结（已恢复到那张订单开通前）：这时下的新单会被「拒绝退款 → 恢复套餐」冲掉
            if (RefundRequest::hasOpenFor((int) $user->id)) {
                throw new ApiException('您有一笔退款正在处理，处理完成或撤销申请后才能下新单');
            }
            $plan = Plan::lockForUpdate()->findOrFail($plan->id);
            (new PlanService($plan))->validatePurchase($user, $period);
            $quote = app(PlanCustomizationService::class)->quote($plan, $period, $options, $user);
            if ($expectedAmount !== null && $expectedAmount !== $quote['amount']) {
                throw new ApiException('套餐价格已更新，请重新确认报价');
            }

            $newPeriod = PlanService::getPeriodKey($period);

            $order = new Order([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => $newPeriod,
                'trade_no' => Helper::generateOrderNo(),
                'total_amount' => $quote['amount'],
                ...($quote['snapshot'] ? ['plan_snapshot' => $quote['snapshot']] : []),
            ]);

            $orderService = new self($order);

            $orderService->setOrderType($user);

            // 套餐折抵必须先于优惠券/VIP 折扣计算。优惠券只能减少剩余应付额，
            // 不能把已计算出的旧套餐剩余价值继续放大。
            $fixedTopupPrice = $period === Plan::PERIOD_TRAFFIC_TOPUP && !empty($quote['snapshot']['price_overridden']);
            if ($fixedTopupPrice && $couponCode) {
                throw new ApiException('线路流量包使用固定最终价，不叠加优惠券');
            }
            if ($couponCode && $order->total_amount > 0) {
                $orderService->applyCoupon($couponCode);
            }

            // 被邀请人首单优惠：与优惠券取较大者，之后由 setVipDiscount 一并从应付额里扣
            if ($order->total_amount > 0 && !$fixedTopupPrice) {
                $orderService->applyInviteFirstOrderDiscount($user);
            }

            if ($order->total_amount > 0 && !$fixedTopupPrice) {
                $orderService->setVipDiscount($user);
            }

            if ($user->balance && $order->total_amount > 0) {
                $orderService->handleUserBalance($user, $userService);
            }

            // 必须在 handleUserBalance 之后调用：佣金基数为净现金应付额，
            // 余额抵扣部分（含来自佣金转入的余额）不计入返佣，防止套利环路。
            $orderService->setInvite(user: $user);

            if (!$order->save()) {
                throw new ApiException(__('Failed to create order'));
            }

            HookManager::call('order.create.after', $order);
            // 兼容旧钩子
            HookManager::call('order.after_create', $order);

            return $order;
        });
    }

    public function open(): void
    {
        $order = $this->order;
        $plan = Plan::find($order->plan_id);
        // 加购包快照没有 options / group_id：它不碰套餐规格，这里不回填。
        if ($plan && $order->plan_snapshot && isset($order->plan_snapshot['options'])) {
            $plan = clone $plan;
            $snapshot = $order->plan_snapshot;
            // 只把三项资源回填到 Plan：addon_groups / granted_groups 不是 Plan 属性，
            // 它们由下面的 plan_options 写入承接，不能混进套餐字段。
            $plan->forceFill(array_intersect_key($snapshot['options'], PlanCustomizationService::LIMITS) + [
                'name' => $snapshot['name'], 'group_id' => $snapshot['group_id'],
                'reset_traffic_method' => $snapshot['reset_traffic_method'],
            ]);
        }

        HookManager::call('order.open.before', $order);


        $undeliverable = DB::transaction(function () use ($order, $plan) {
            $this->user = User::lockForUpdate()->find($order->user_id);
            // 自助退款要用：开通前的用户状态，只有这一刻拿得到（见 OrderOpenRecorder）
            $stateBeforeOpen = OrderOpenRecorder::wanted($order) ? OrderOpenRecorder::capture($this->user) : null;
            // 加购包要在任何副作用（checkAndReset、折抵标记）之前判断订阅还在不在：
            // 付款晚于到期 / 期间换了套餐 / 被封，这份流量已经没有可加的订阅，等多久都不会好。
            if ((string) $order->period === Plan::PERIOD_TRAFFIC_TOPUP) {
                if (!$this->user) {
                    throw new OrderNeedsManualReview('流量加购的用户不存在，中止自动开通转人工处理');
                }
                $problem = self::topupSubscriptionProblem($this->user, $order);
                if ($problem !== null) {
                    return $this->refundUndeliverableTopup($order, $problem);
                }
            }
            if (isset($order->plan_snapshot['options'], $order->plan_snapshot['pricing_context'])) {
                $currentPlan = Plan::find($order->plan_id);
                $groups = $currentPlan ? app(PlanCustomizationService::class)->purchaseTrafficGroups(
                    $currentPlan, $order->plan_snapshot['options'], $this->user
                ) : null;
                if ($groups !== ($order->plan_snapshot['pricing_context']['addon_group_ids'] ?? null)) {
                    throw new OrderNeedsManualReview('套餐加量的线路权限已变化，中止自动开通转人工处理');
                }
            }
            // 已报价的旧订单按原金额履约，但不能冲掉迁移后为本周期补的授权。
            // 仅信任服务端保存的订单 ID 截止线；新订单、显式取消和换套餐不适用。
            $migration = $this->user->plan_options[PlanCustomizationService::MIGRATION_KEY] ?? null;
            $preserveMigratedOptions = !$order->plan_snapshot && $plan && is_array($migration)
                && (int) $this->user->plan_id === (int) $plan->id
                && (int) ($migration['plan_id'] ?? 0) === (int) $plan->id
                && (int) $order->id > 0 && (int) $order->id <= (int) ($migration['before_order_id'] ?? 0)
                && !empty($this->user->plan_options[PlanCustomizationService::ADDON_KEY]);
            if ($preserveMigratedOptions) {
                $plan = app(PlanCustomizationService::class)->forGrandfatheredUser($plan, $this->user);
                $plan = clone $plan;
                // A subsequently purchased larger tier must not be reset to the historic base by a late old order.
                $plan->forceFill(array_intersect_key($this->user->plan_options, PlanCustomizationService::LIMITS));
            }

            // 必须在 checkAndReset 之前：到了重置日它会把已用清零，重算出来的剩余价值就虚高了。
            $this->reconcileSurplusAtOpen($order);

            if (
                !in_array((string) $order->period, [Plan::PERIOD_RESET_TRAFFIC], true)
                && (int) $order->type !== Order::TYPE_UPGRADE
            ) {
                app(TrafficResetService::class)->checkAndReset($this->user, TrafficResetLog::SOURCE_ORDER);
                $this->user->refresh();
            }

            if ($order->surplus_order_ids) {
                $surplusIds = array_values(array_filter(array_map('intval', (array) $order->surplus_order_ids)));
                // 条件更新：只允许「已完成 → 已折抵」。affected 数不足说明部分折抵源
                // 已被其他订单折抵（典型：取消单复活与重下的新单引用同一批折抵源，
                // 先开通的一单消耗后另一单又完成支付）。此时继续开通等于同一批旧订单
                // 的剩余价值被折抵两次，必须中止转人工；事务回滚不留半套状态。
                $marked = Order::whereIn('id', $surplusIds)
                    ->where('status', Order::STATUS_COMPLETED)
                    ->update(['status' => Order::STATUS_DISCOUNTED]);
                if ($marked !== count($surplusIds)) {
                    PaymentMetrics::warn('order.open.surplus_conflict', [
                        'trade_no' => (string) $order->trade_no,
                        'expected' => count($surplusIds),
                        'marked' => (int) $marked,
                    ]);
                    throw new OrderNeedsManualReview('折抵源订单状态已变化（疑似重复折抵），中止自动开通转人工');
                }
            }

            match ((string) $order->period) {
                Plan::PERIOD_ONETIME => $this->buyByOneTime($order, $plan),
                Plan::PERIOD_RESET_TRAFFIC => $this->resetTrafficForOrder(),
                Plan::PERIOD_TRAFFIC_TOPUP => $this->applyTrafficTopup($order),
                default => $this->buyByPeriod($order, $plan),
            };

            // 加购包只加流量：限速 / 设备数 / 增值组 / 套餐规格一律不碰。
            $isTopup = (string) $order->period === Plan::PERIOD_TRAFFIC_TOPUP;
            // Keep legacy resets unchanged; custom resets preserve the purchased speed/devices.
            if (!$isTopup && ($order->period !== Plan::PERIOD_RESET_TRAFFIC || (!$order->plan_snapshot && !$this->user->plan_options))) {
                $this->setSpeedLimit($plan->speed_limit);
                $this->setDeviceLimit($plan->device_limit);
            }
            if (!$isTopup && $order->period !== Plan::PERIOD_RESET_TRAFFIC) {
                if (!$preserveMigratedOptions && ($order->plan_snapshot || $this->user->plan_options)) {
                    $options = $order->plan_snapshot['options'] ?? null;
                    // granted_groups（套餐赠送 ∪ 客户已购的增值组）随快照落到用户身上：
                    // 节点可见性与节点端名单只读这个键，管理员之后改套餐配置不影响已购用户。
                    if ($options !== null && array_key_exists(PlanCustomizationService::GRANTED_KEY, $order->plan_snapshot)) {
                        $options[PlanCustomizationService::GRANTED_KEY] = $order->plan_snapshot[PlanCustomizationService::GRANTED_KEY];
                    }
                    if ($options !== null && isset($order->plan_snapshot[PlanCustomizationService::GRANDFATHER_KEY])) {
                        $options[PlanCustomizationService::GRANDFATHER_KEY] = $order->plan_snapshot[PlanCustomizationService::GRANDFATHER_KEY];
                    }
                    if ($options !== null && isset($order->plan_snapshot[PlanCustomizationService::MIGRATION_KEY])) {
                        $options[PlanCustomizationService::MIGRATION_KEY] = $order->plan_snapshot[PlanCustomizationService::MIGRATION_KEY];
                    }
                    $this->user->plan_options = $options;
                }
            }

            if ((int) ($order->refund_amount ?? 0) > 0) {
                $this->user->balance = (int) ($this->user->balance ?? 0) + (int) $order->refund_amount;
            }

            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }
            if ((int) ($order->refund_amount ?? 0) > 0) {
                BalanceLedger::record($this->user, BalanceLog::TYPE_ORDER_REFUND, (int) $order->refund_amount,
                    BalanceLedger::orderCtx($order, '套餐变更：旧套餐折抵超出本单金额的部分退回'));
            }

            $order->status = Order::STATUS_COMPLETED;
            if (!$order->save()) {
                throw new \RuntimeException('订单信息保存失败');
            }
            OrderOpenRecorder::store($order, $stateBeforeOpen, $this->user);
            return null;
        });

        // 加购单没开通、钱退回了余额（或已被别处处理）：开通后的事件 / 钩子 / 收据一概不做。
        if ($undeliverable !== null) {
            if ($undeliverable['refunded']) {
                $message = "↩️ 流量加购单无法开通，已自动取消并把已付款项退回余额\n"
                    . "订单号：{$order->trade_no}\n"
                    . "用户ID：{$order->user_id}\n"
                    . '退回余额：¥' . number_format($undeliverable['amount'] / 100, 2) . "\n"
                    . "原因：{$undeliverable['problem']}";
                DB::afterCommit(fn () => AdminAlert::send($message));
            }
            return;
        }

        $eventId = $this->getOpenEventId($order);

        if ($eventId) {
            $this->openEvent($eventId);
        }

        HookManager::call('order.open.after', $order);

        // 付款开通后把用户纳入邮箱软验证（已纳入 / 已验证的不重复）。afterCommit 同收据：事务回滚了就不发
        if (EmailVerification::enabled()) {
            $userId = (int) $order->user_id;
            DB::afterCommit(function () use ($userId) {
                $user = User::find($userId);
                if ($user) {
                    EmailVerification::start($user, EmailVerification::SOURCE_ORDER);
                }
            });
        }

        // 付款开通后给用户发带 PDF 的收据。afterCommit：OrderHandleJob 把 open() 包在事务里，回滚了就不发
        if (BillingDocumentService::receiptEnabled()) {
            SendBillingMailJob::dispatchReceipt($order);
        }
    }


    public function setOrderType(User $user)
    {
        $order = $this->order;
        if ($order->period === Plan::PERIOD_TRAFFIC_TOPUP) {
            $order->type = Order::TYPE_TRAFFIC_TOPUP;
        } else if ($order->period === Plan::PERIOD_RESET_TRAFFIC) {
            $order->type = Order::TYPE_RESET_TRAFFIC;
        } else if ((int) $order->plan_id === (int) $user->plan_id && PaygService::isWallet($user)) {
            // 按量钱包再充值：同一按量套餐再买永远是续费，流量在开通时叠加（PaygService::deliver）。
            // 不能落进下面「规格变了 = 套餐变更」的分支：每次充值的 GB 不同，那会把钱包剩余流量折抵成钱，
            // 开通时又叠加回去，等于白送一份。
            $order->type = Order::TYPE_RENEWAL;
        } else if ($user->plan_id !== NULL && ($order->plan_id !== $user->plan_id || $this->hasChangedOptions($user)) && ($user->expired_at > time() || $user->expired_at === NULL)) {
            // 套餐变更：旧套餐立即终止，新套餐从支付完成时间重新开始。
            // 这条规则一次性消除三类问题：
            //   - 旧周期剩余时间吃新套餐额度、再叠加下一完整周期
            //   - 烧流量后降级按剩余流量/时间折抵，不按标价套现
            //   - pending 机制的双重权益/年付被砍 11 个月等坑
            if (!(int) admin_setting('plan_change_enable', 1))
                throw new ApiException('目前不允许更改订阅，请联系客服或提交工单操作');
            $order->type = Order::TYPE_UPGRADE;
            if ((int) admin_setting('surplus_enable', 1)) {
                $this->getSurplusValue($user, $order);
                $this->applySurplusDiscount($order);
            }
        } else if (($user->expired_at === null || $user->expired_at > time()) && $order->plan_id == $user->plan_id) { // 用户订阅未过期或按流量订阅 且购买订阅与当前订阅相同 === 续费
            $order->type = Order::TYPE_RENEWAL;
        } else { // 新购
            $order->type = Order::TYPE_NEW_PURCHASE;
        }
    }

    /**
     * 拦下「刚买过同一套餐同一周期」的再次下单，等客户确认后（confirm_repeat）再放行。
     * 只看已付款的单（开通中 / 已完成 / 已折抵）：待支付的单已由 isNotCompleteOrderByUserId 拦住，
     * 已取消的单没有扣到钱。错误体带 reason=repeat_order 和那一单的单号，主题据此弹确认框重提。
     */
    public static function assertNotRecentRepeat(User $user, Plan $plan, string $period): void
    {
        $recent = Order::where('user_id', $user->id)
            ->where('plan_id', $plan->id)
            ->where('period', PlanService::getPeriodKey($period))
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
            ->where('created_at', '>=', time() - self::REPEAT_CONFIRM_SECONDS)
            ->orderByDesc('id')
            ->first();
        if (!$recent) {
            return;
        }
        $minutes = max(1, (int) ceil((time() - (int) $recent->created_at) / 60));
        throw new ApiException(
            "你在 {$minutes} 分钟内已成功购买过同一套餐（订单 {$recent->trade_no}），为防止重复扣款，这次下单已暂停。确认还要再买一次请再次提交。",
            400,
            ['reason' => 'repeat_order', 'trade_no' => (string) $recent->trade_no, 'created_at' => (int) $recent->created_at],
        );
    }

    /**
     * 下单前预演 setOrderType：这张报价真下单会被判成续费还是套餐变更、折抵多少、折抵后应付多少。
     * 只在内存里建一个 Order 跑同一段逻辑，不落库、不锁行。续费助手让用户勾改增值线路时靠它
     * 把"改了线路 = 重开周期 + 折抵剩余价值"如实摆给用户看，而不是到收银台才发现金额变了。
     * VIP 折扣在折抵之后才算（与 createFromRequest 顺序一致），所以 payable 是折抵后、折扣前。
     *
     * @return array{type: int|null, surplus_amount: int, payable: int, blocked: string|null}
     */
    public static function previewOrderType(User $user, Plan $plan, string $period, array $quote): array
    {
        $order = new Order([
            'user_id' => $user->id, 'plan_id' => $plan->id,
            'period' => PlanService::getPeriodKey($period),
            'total_amount' => (int) $quote['amount'],
            ...(!empty($quote['snapshot']) ? ['plan_snapshot' => $quote['snapshot']] : []),
        ]);
        try {
            (new self($order))->setOrderType($user);
        } catch (ApiException $e) {
            return ['type' => null, 'surplus_amount' => 0, 'payable' => (int) $quote['amount'], 'blocked' => $e->getMessage()];
        }
        return [
            'type' => (int) $order->type,
            'surplus_amount' => (int) ($order->surplus_amount ?? 0),
            'payable' => (int) $order->total_amount,
            'blocked' => null,
        ];
    }

    private function hasChangedOptions(User $user): bool
    {
        $selected = $this->order->plan_snapshot['options'] ?? null;
        if (!$selected) {
            return false;
        }
        // 本周期加购的流量已加进 transfer_enable，比较规格时要剔掉，否则加购过的人续同一套餐会被误判成改规格。
        $baseTransfer = (int) $user->transfer_enable - (int) ($user->transfer_topup ?? 0);
        if ($selected['transfer_enable'] * self::BYTES_PER_GB !== $baseTransfer
            || (int) $selected['device_limit'] !== (int) $user->device_limit
            || (int) $selected['speed_limit'] !== (int) $user->speed_limit) {
            return true;
        }
        // 同套餐只多勾/少勾一个增值节点组也是「套餐变更」：旧周期折抵、新周期从付款时重开，
        // 否则用户在周期中途加购 10x 节点会被当成续费叠时长而拿不到节点。
        $wanted = array_map('intval', $selected[PlanCustomizationService::ADDON_KEY] ?? []);
        $owned = array_map('intval', $user->plan_options[PlanCustomizationService::ADDON_KEY] ?? []);
        sort($wanted);
        sort($owned);
        return $wanted !== $owned;
    }

    public function setVipDiscount(User $user)
    {
        $order = $this->order;
        $orderAmount = max(0, (int) $order->total_amount);
        $discountAmount = max(0, (int) round((float) ($order->discount_amount ?? 0)));
        if ($user->discount) {
            $discountAmount += (int) round($orderAmount * ($user->discount / 100));
        }
        $order->discount_amount = min($discountAmount, $orderAmount);
        $order->total_amount = $orderAmount - $order->discount_amount;
    }

    public function setInvite(User $user): void
    {
        $order = $this->order;
        if (!$user->invite_user_id) {
            return;
        }
        // 排除自邀：原实现没拦自指，自邀订单会让 inviter == 下单人，CheckCommission 仍会发佣金。
        // payHandle 层面有 $visited 防环，但脏数据落到 order.invite_user_id 后续 admin 查询/统计依旧会错。
        if ((int) $user->invite_user_id === (int) $user->id) {
            return;
        }

        // 原实现 `if ($user->invite_user_id && total_amount<=0) return` 会让 0 元订单（被余额/折扣抵掉）
        // 丢失 invite_user_id 字段。admin 端 is_commission 过滤、邀请关系回溯都会漏掉这类订单。
        // 现在改为：总是写 invite_user_id（保留邀请关系），只是当金额 0 时 commission_balance 自然算出 0。
        $order->invite_user_id = $user->invite_user_id;
        $inviter = User::find($user->invite_user_id);
        if (!$inviter)
            return;
        // 比例与方式（首单 / 周期）统一由 CommissionPolicy 决定：用户单设 > 阶梯 / 自动周期 > 站点默认。
        // 老的 truthy 语义（commission_rate 为 0/null 回落默认）保留在 CommissionPolicy 里，
        // 原因见那里的注释（XBoard-admin「清空比例 = 跟随默认」会下发 0）。
        $policy = CommissionPolicy::forInviter($inviter);
        $isCommission = $policy['mode'] === CommissionPolicy::MODE_PERIOD
            ? true
            : !$this->haveValidOrder($user);

        if (!$isCommission)
            return;
        $commissionRate = max(0, min(100, (float) $policy['rate']));
        // total_amount 已经是被折扣/余额抵扣后的最终金额，乘比例可能为 0（合法 → 不发佣金）
        $order->commission_balance = (int) floor(max(0, (int) $order->total_amount) * ($commissionRate / 100));
    }

    /**
     * 开通时按此刻的用量把折抵重算一遍，下单后又用掉的那部分不能既折成钱、又已经用掉。
     *
     * 折抵在下单时（setOrderType）就算好写进订单，旧套餐却要到开通时才收回：待支付最长 2 小时，
     * 迟到回调还能在 24 小时内重开。这段时间里旧套餐照常能用——不限时套餐 / 按量钱包的折抵按
     * 「剩余流量占比」算，下单时还剩 100 GB 折成钱、付款前把这 100 GB 用完，开通时折抵一分不少，
     * 等于旧流量既折了钱又用掉了；周期套餐也同理，只是还有时间比例兜着。
     *
     * 处理（在 open() 事务里、对已锁的用户行、任何收回旧套餐的动作之前）：
     *   - 重算的值比下单时少，但差额在容差内（几分钟正常使用 / 迟到回调期间时间流逝）：照原单开通；
     *   - 超出容差：先从本单要退回余额的部分（refund_amount）里扣回差额；
     *   - 扣完还超出容差：钱已经按原金额付了、新套餐价不能改，只能转人工，事务回滚、什么都不动。
     *
     * 容差 = max(surplus_drift_tolerance_min 分, 折抵总额 × surplus_drift_tolerance_ratio)，默认 ¥3 / 10%。
     * 重算只会往下修正：用户这段时间没用流量、或因计价口径算出来更多时，按下单时的金额，不额外加钱。
     */
    private function reconcileSurplusAtOpen(Order $order): void
    {
        if ((int) $order->type !== Order::TYPE_UPGRADE) {
            return;
        }
        $surplus = max(0, (int) ($order->surplus_amount ?? 0));
        $refund = max(0, (int) ($order->refund_amount ?? 0));
        $credited = $surplus + $refund;
        if ($credited <= 0) {
            return;
        }

        // 新单原价：折抵先于优惠券 / VIP / 余额从原价里扣，所以各段加回来就是原价
        // （折抵超过原价时 surplus_amount 已被封顶到原价、其余都是 0）。期间兜底计值要用它封顶。
        $price = $surplus
            + max(0, (int) round((float) ($order->discount_amount ?? 0)))
            + max(0, (int) ($order->balance_amount ?? 0))
            + max(0, (int) $order->total_amount);
        $probe = new Order([
            'user_id' => $order->user_id,
            'plan_id' => $order->plan_id,
            'period' => $order->period,
            'total_amount' => $price,
        ]);
        $probe->surplus_amount = 0;
        $this->getSurplusValue($this->user, $probe);
        $valueNow = max(0, (int) ($probe->surplus_amount ?? 0));

        $drift = $credited - $valueNow;
        $ratio = admin_setting('surplus_drift_tolerance_ratio', 0.1);
        $ratio = is_numeric($ratio) ? max(0.0, min(1.0, (float) $ratio)) : 0.1;
        $floor = admin_setting('surplus_drift_tolerance_min', 300);
        $floor = is_numeric($floor) ? max(0, (int) $floor) : 300;
        $tolerance = max($floor, (int) ceil($credited * $ratio));
        if ($drift <= $tolerance) {
            return;
        }

        $context = [
            'trade_no' => (string) $order->trade_no,
            'user_id' => (int) $order->user_id,
            'credited' => $credited,
            'value_now' => $valueNow,
            'refund' => $refund,
        ];
        $fromRefund = min($refund, $drift);
        if ($drift - $fromRefund > $tolerance) {
            PaymentMetrics::warn('order.open.surplus_drift_manual', $context);
            throw new OrderNeedsManualReview(sprintf(
                '下单后继续使用了旧套餐流量：折抵按下单时算 ¥%s，开通时旧套餐只剩 ¥%s，中止自动开通转人工',
                number_format($credited / 100, 2),
                number_format($valueNow / 100, 2)
            ));
        }

        $order->refund_amount = $refund - $fromRefund;
        PaymentMetrics::warn('order.open.surplus_drift_refund_cut', $context + ['cut' => $fromRefund]);
    }

    private function applySurplusDiscount(Order $order): void
    {
        $orderAmount = max(0, (int) $order->total_amount);
        $surplusAmount = max(0, (int) ($order->surplus_amount ?? 0));

        if ($surplusAmount >= $orderAmount) {
            $order->surplus_amount = $orderAmount;
            $order->refund_amount = $surplusAmount - $orderAmount;
            $order->total_amount = 0;
            return;
        }

        $order->surplus_amount = $surplusAmount;
        $order->refund_amount = 0;
        $order->total_amount = $orderAmount - $surplusAmount;
    }

    private function haveValidOrder(User $user): Order|null
    {
        return Order::where('user_id', $user->id)
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->first();
    }

    private function getSurplusValue(User $user, Order $order): void
    {
        if (PaygService::isWallet($user)) {
            // 按量钱包叠加了好几单，原算法只看最后一单会漏钱：按整个钱包的实付 × 剩余比例折抵
            app(PaygService::class)->applySurplus($user, $order);
            return;
        }
        if ($user->expired_at === null) {
            $lastOneTimeOrder = Order::where('user_id', $user->id)
                ->where('period', Plan::PERIOD_ONETIME)
                ->where('status', Order::STATUS_COMPLETED)
                ->orderBy('id', 'DESC')
                ->first();
            if (!$lastOneTimeOrder) {
                return;
            }

            $nowUserTraffic = Helper::transferToGB($this->getSurplusTrafficLimit($user));
            if (!$nowUserTraffic) {
                return;
            }

            $paidTotalAmount = (int) (($lastOneTimeOrder->total_amount ?? 0) + ($lastOneTimeOrder->balance_amount ?? 0));
            if (!$paidTotalAmount) {
                return;
            }

            $trafficUnitPrice = $paidTotalAmount / $nowUserTraffic;
            $notUsedTraffic = $nowUserTraffic - Helper::transferToGB((int) ($user->u ?? 0) + (int) ($user->d ?? 0));
            $result = $trafficUnitPrice * $notUsedTraffic;
            $order->surplus_amount = (int) ($result > 0 ? $result : 0);
            $order->surplus_order_ids = Order::where('user_id', $user->id)
                ->where('period', '!=', Plan::PERIOD_RESET_TRAFFIC)
                ->where('status', Order::STATUS_COMPLETED)
                ->pluck('id')
                ->all();
            return;
        }

        $this->getSurplusValueByPeriod($user, $order);
    }

    private function getSurplusValueByPeriod(User $user, Order $order): void
    {
        $completed = Order::query()
            ->where('user_id', $user->id)
            ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, Plan::PERIOD_ONETIME])
            ->where('status', Order::STATUS_COMPLETED)
            ->orderByDesc('id')
            ->get()
            ->filter(fn(Order $item) => self::periodMonths($item) > 0);

        $orders = $completed->filter(
            fn(Order $item) => self::localTime((int) $item->created_at)->addMonths(self::periodMonths($item))->timestamp > time()
        );

        // 「下单日 + 周期」只是订单覆盖期的近似：提前续费的单覆盖的是旧到期日之后那一段，
        // 补偿/人工延期的天数更没有任何订单对应。这类用户按下单日筛会一张单都剩不下，
        // 但 setOrderType 判套餐变更的前提恰恰是 expired_at > now —— 剩余天数被清零、折抵却是 ¥0。
        // 兜底只取最近一张已完成的周期单作计价基准，并且：
        //   - 折抵值仍按剩余时间×流量比例算，上限是这一张单的实付（不会超过用户真付过的钱）；
        //   - 只抵新单价格、不产生 refund_amount 退余额，零现金/余额流出。
        $fallback = false;
        if ($orders->isEmpty() && (int) $user->expired_at > time() && $completed->isNotEmpty()) {
            $orders = $completed->take(1);
            $fallback = true;
        }

        if ($orders->isEmpty()) {
            $order->surplus_amount = 0;
            $order->surplus_order_ids = [];
            return;
        }

        // surplus_amount 已在 applySurplusDiscount() 被封顶到订单价，超出部分作为 refund_amount
        // 单独退回余额（open() 内 user.balance += refund_amount）。因此 total+balance+surplus 已
        // 精确等于"消耗进该套餐的金额"，不能再减 refund_amount——否则退款被双扣（既进余额又从套餐
        // 折抵基数抹掉），客户每次"折抵超价退款"的套餐变更都会损失一笔=refund_amount 的钱。
        $orderAmountSum = (int) $orders->sum(fn(Order $item) => self::paidIntoOrder($item));
        $orderMonthSum = (int) $orders->sum(fn(Order $item) => self::periodMonths($item));
        if ($orderAmountSum <= 0 || $orderMonthSum <= 0) {
            $order->surplus_amount = 0;
            $order->surplus_order_ids = $orders->pluck('id')->all();
            return;
        }

        $now = time();
        $expiredAt = (int) $user->expired_at;
        if ($expiredAt <= $now) {
            $order->surplus_amount = 0;
            $order->surplus_order_ids = $orders->pluck('id')->all();
            return;
        }

        $trafficRatio = $this->getCurrentCycleTrafficRatio($user);
        [$currentCycleTimeRatio, , $cycleEnd] = $this->getRemainingCycleRatios($user, $now, $expiredAt);

        // 不能把几张单的钱、月数各自求和取均价再统一计值：续费是叠在旧周期后面的，旧单覆盖眼前这段、
        // 新单覆盖后面那段，均价会把两段的价格搅在一起——后一期更贵（续费带上增值线路、涨价后续费）
        // 就少折，更便宜就多折。#3440：¥50 旧单只剩几分钟 + ¥96 续费单一天没用，均价 ¥73 只折了
        // ¥75.55，应约 ¥96。改为逐张订单按各自月单价计值，见 valueRemainingByOrder()。
        $surplusAmount = min($orderAmountSum, $this->valueRemainingByOrder(
            $orders->values()->all(), $now, $cycleEnd, $expiredAt, min($currentCycleTimeRatio, $trafficRatio)
        ));
        if ($fallback) {
            $surplusAmount = min($surplusAmount, max(0, (int) $order->total_amount));
        }

        $order->surplus_amount = (int) max(0, $surplusAmount);
        $order->surplus_order_ids = $orders->pluck('id')->all();
    }

    /**
     * 剩余时间逐张订单计值。
     *
     * 续费叠加在旧到期日之后，剩余时间 [now, expiredAt] 里越靠后的一段越是由越新的订单付的钱。
     * 从 expiredAt 往前，每张单（由新到旧）认领自己周期长度（日历月，与 getTime() 开通时一致）的一段：
     *   - 落在当前周期之后的部分：按这张单实际覆盖的时长折算它的实付——一天没用的整月续费单就值它的实付；
     *   - 落在当前周期内的部分：当前周期整体按 min(剩余时间比, 剩余流量比) 打折，再按秒数分摊到各单。
     * 最老的一张不限段长，兜住剩下的全部时间（补偿/延期天数等），并沿用原公式的口径（月单价 × 秒数 / 30 天），
     * 所以只有一张单时结果与原来的均价公式逐分一致。
     * 任何一张单的计值都不超过它自己的实付：多出来的时间不会让一张单比买它花的钱还"值钱"。
     *
     * @param Order[] $orders 由新到旧（id 倒序）
     */
    private function valueRemainingByOrder(array $orders, int $now, int $cycleEnd, int $expiredAt, float $currentCycleValueRatio): float
    {
        $currentSeconds = max(0, $cycleEnd - $now);
        $oldest = count($orders) - 1;
        $segmentEnd = $expiredAt;
        $value = 0.0;
        foreach ($orders as $index => $item) {
            if ($segmentEnd <= $now) {
                break;
            }
            $months = self::periodMonths($item);
            if ($months <= 0) {
                continue;
            }
            $paid = self::paidIntoOrder($item);
            $unitAmount = $paid / $months;
            if ($index === $oldest) {
                $segmentStart = $now;
                $futurePart = max(0, $segmentEnd - max($segmentStart, $cycleEnd));
                $itemValue = $unitAmount * ($futurePart / self::SURPLUS_MONTH_SECONDS);
            } else {
                $coverStart = self::localTime($segmentEnd)->subMonthsNoOverflow($months)->timestamp;
                $segmentStart = max($now, $coverStart);
                $futurePart = max(0, $segmentEnd - max($segmentStart, $cycleEnd));
                $itemValue = $paid * ($futurePart / max(1, $segmentEnd - $coverStart));
            }
            $currentPart = max(0, min($segmentEnd, $cycleEnd) - $segmentStart);
            if ($currentSeconds > 0) {
                $itemValue += $unitAmount * $currentCycleValueRatio * ($currentPart / $currentSeconds);
            }
            $value += min($paid, $itemValue);
            $segmentEnd = $segmentStart;
        }

        return $value;
    }

    /**
     * 消耗进这张单的钱。surplus_amount 已在 applySurplusDiscount() 被封顶到订单价，超出部分作为
     * refund_amount 单独退回余额，所以这里不能再减 refund_amount（否则退款被双扣）。
     */
    private static function paidIntoOrder(Order $item): int
    {
        return max(0, (int) (($item->total_amount ?? 0) + ($item->balance_amount ?? 0) + ($item->surplus_amount ?? 0)));
    }

    private static function periodMonths(Order $item): int
    {
        return self::STR_TO_TIME[PlanService::getPeriodKey((string) $item->period)] ?? 0;
    }

    private function getCurrentCycleTrafficRatio(User $user): float
    {
        $totalTraffic = $this->getSurplusTrafficLimit($user);
        if ($totalTraffic <= 0) {
            return 0;
        }

        $usedTraffic = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        return max(0, min(1, ($totalTraffic - $usedTraffic) / $totalTraffic));
    }

    private function getSurplusTrafficLimit(User $user): int
    {
        // 折抵只按套餐基础配额算，本周期加购的流量不参与（它随换套餐一起失效，不作价）。
        $userTraffic = max(0, (int) ($user->transfer_enable ?? 0) - (int) ($user->transfer_topup ?? 0));
        if ($user->plan_options && $userTraffic > 0) {
            return min($userTraffic, (int) $user->plan_options['transfer_enable'] * self::BYTES_PER_GB);
        }
        $planTraffic = $user->plan
            ? max(0, (int) $user->plan->transfer_enable * self::BYTES_PER_GB)
            : 0;

        if ($userTraffic > 0 && $planTraffic > 0) {
            return min($userTraffic, $planTraffic);
        }

        return max($userTraffic, $planTraffic);
    }

    /**
     * @return array{0: float, 1: float, 2: int} [当前周期剩余比例, 未来周期月数(30 天口径), 当前周期结束时间]
     */
    private function getRemainingCycleRatios(User $user, int $now, int $expiredAt): array
    {
        $monthSeconds = self::SURPLUS_MONTH_SECONDS;
        $cycleEnd = (int) ($user->next_reset_at ?: 0);

        if ($cycleEnd <= $now || $cycleEnd > $expiredAt) {
            $cycleEnd = min($expiredAt, $now + $monthSeconds);
        }

        $cycleStart = (int) ($user->last_reset_at ?: 0);
        if ($cycleStart <= 0 || $cycleStart >= $cycleEnd) {
            $cycleStart = max($now - $monthSeconds, $cycleEnd - $monthSeconds);
        }

        // 当前周期按「一个月的价钱」计值，分母至少取 28 天（最短的自然月）。补偿/延期留下的
        // 短尾巴周期（如 8-21 补的 7 天被月度重置单独切成一段）若按自身长度算比例，剩 3.5 天
        // 会被当成半个月值钱；28–31 天的正常周期不受影响。
        $cycleSeconds = max(28 * 86400, $cycleEnd - $cycleStart);
        $currentRemainSeconds = max(0, $cycleEnd - $now);
        $futureSeconds = max(0, $expiredAt - $cycleEnd);

        return [
            min(1, $currentRemainSeconds / $cycleSeconds),
            $futureSeconds / $monthSeconds,
            $cycleEnd,
        ];
    }

    /**
     * 标记订单已支付。
     *
     * 行锁 + 事务保证同一笔 trade_no 并发 webhook 只会成功翻转状态一次：
     *   1. lockForUpdate 必须在 DB::transaction 内才真正持锁（autocommit 下立即释放）；
     *   2. 锁内重新读取 status，已 PROCESSING/COMPLETED 的视为重复回调，幂等返回 true；
     *   3. 状态翻转 commit 后再 dispatchSync 开通逻辑——保留同步派发避免对队列 worker
     *      产生硬依赖，升级镜像后即使 Horizon 没起来也不会卡单；
     *   4. 任何环节抛异常都不向网关暴露，避免 webhook 重投把订单锁死在 PROCESSING。
     */
    public function paid(
        string $callbackNo,
        ?int $callbackPaymentId = null,
        bool $requireGatewayMatch = false
    ): bool
    {
        $tradeNo = $this->order->trade_no;

        if (trim($callbackNo) === '') {
            PaymentMetrics::warn('order.paid.callback_missing', ['trade_no' => $tradeNo]);
            return false;
        }

        try {
            $action = DB::transaction(function () use ($tradeNo, $callbackNo, $callbackPaymentId, $requireGatewayMatch) {
                $locked = Order::where('trade_no', $tradeNo)->lockForUpdate()->first();
                if (!$locked) {
                    return 'missing';
                }
                if ($locked->status !== Order::STATUS_PENDING) {
                    PaymentMetrics::inc('order.paid.duplicate', [
                        'status' => (string) $locked->status,
                    ]);
                    if (
                        in_array((int) $locked->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED], true)
                        && hash_equals((string) ($locked->callback_no ?? ''), $callbackNo)
                    ) {
                        return 'duplicate';
                    }
                    return 'unexpected';
                }
                // 同源判定与 controller 预检一致（插件类 + 商户凭证指纹），但必须在持有
                // 行锁后重做一遍：预检与此处之间 payment_id 可能被并发 checkout 改写。
                if (
                    $requireGatewayMatch
                    && !PaymentGatewayBinding::equivalent(
                        $locked->payment_id === null ? null : (int) $locked->payment_id,
                        $callbackPaymentId
                    )
                ) {
                    PaymentMetrics::warn('webhook.payment_id_mismatch', [
                        'trade_no' => $tradeNo,
                        'order_payment_id' => $locked->payment_id,
                        'callback_payment_id' => $callbackPaymentId,
                    ]);
                    return 'gateway_mismatch';
                }
                if (
                    $callbackPaymentId !== null
                    && !$this->reservePaymentCallback($locked, $callbackPaymentId, $callbackNo)
                ) {
                    return 'callback_conflict';
                }
                $locked->status = Order::STATUS_PROCESSING;
                $locked->paid_at = time();
                $locked->callback_no = $callbackNo;
                if (!$locked->save()) {
                    throw new \RuntimeException('order save failed');
                }
                $this->order = $locked;
                return 'paid';
            });
        } catch (\Throwable $e) {
            Log::error('OrderService::paid transaction failed', [
                'trade_no' => $tradeNo,
                'message' => $e->getMessage(),
            ]);
            PaymentMetrics::inc('order.paid.exception');
            return false;
        }

        if (in_array($action, ['missing', 'unexpected', 'gateway_mismatch', 'callback_conflict'], true)) {
            return false;
        }
        if ($action === 'duplicate') {
            return true;
        }

        try {
            OrderHandleJob::dispatchSync($tradeNo);
        } catch (\Throwable $e) {
            Log::error('OrderHandleJob dispatchSync failed', [
                'trade_no' => $tradeNo,
                'message' => $e->getMessage(),
            ]);
            PaymentMetrics::inc('order.dispatch.failed');
            return false;
        }
        return true;
    }

    /**
     * 已取消订单收到真实迟到支付后，复核下单时占用的资源并重新开通。
     *
     * cancel() 会反向释放的资源有：退还 balance_amount、恢复优惠券用量；套餐折抵
     * （surplus_order_ids）虽在 open() 才真正消耗，但取消后折抵源可能已被后续订单
     * 折抵。重开的原则是「先复核、再占用、后翻状态」，任一资源无法完整恢复到下单
     * 时的占用状态就返回 'manual' 交人工，绝不部分开通：
     *   - 折抵源订单必须仍全部处于「已完成」（行锁防并发）；
     *   - 余额抵扣需用户当前余额仍足够，重新扣回；
     *   - 优惠券配额需仍可原子占用（全局 limit_use 条件扣减 + 每人限用复核）。
     *     券的时间窗不复核：用户在券有效期内下的单、按折后价真实付了款，迟到只是
     *     网关结算延迟，重占配额即可，不没收既定折扣。
     *
     * 所有只读校验先于所有写入执行；写入阶段的意外失败一律抛异常整体回滚，落入
     * 'error' 分支（与 'manual' 一样会转人工告警），不会留下半套状态。
     *
     * 安全性说明：本方法只在回调签名已由订单绑定网关验过之后（PaymentController::handle
     * 上游）才会被调用，且调用前已强制校验回调网关与订单 payment_id 同源，因此攻击者
     * 无法为他人订单触发重开，只能重开自己真实支付过的订单。
     *
     * @param bool $revertedUnpaid 这张单是因为「没收到钱」被自动退回的（UnpaidOrderService），刚向网关查实钱到了：
     *                             它带着同一个流水号被取消，允许凭这个流水号重开。只有那里能传 true，回调一律不传
     * @return string 'reopened' | 'duplicate' | 'manual' | 'missing' | 'unexpected' | 'error'
     */
    public function reopenFromCancelled(string $callbackNo, ?int $callbackPaymentId = null, bool $revertedUnpaid = false): string
    {
        $tradeNo = $this->order->trade_no;

        if (trim($callbackNo) === '') {
            return 'manual';
        }

        try {
            $action = DB::transaction(function () use ($tradeNo, $callbackNo, $callbackPaymentId, $revertedUnpaid) {
                $locked = Order::where('trade_no', $tradeNo)->lockForUpdate()->first();
                if (!$locked) {
                    return 'missing';
                }
                // 幂等：并发回调 / 网关重投时若已被翻成开通中或已完成，视为重复通知。
                if (in_array((int) $locked->status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED], true)) {
                    return 'duplicate';
                }
                // 只对「已取消」重开；其余状态不在本方法处理范围。
                if ((int) $locked->status !== Order::STATUS_CANCELLED) {
                    return 'unexpected';
                }
                // 收过款之后才被取消的单（开通不了、已把钱退回余额的加购单，退过款的单，没收到钱被退回的单）：
                // 同一笔回调重投是重复通知；换一笔新流水是重复付款。两种都不能重开——
                // 重开会把同一笔钱再开通或再退一次。超时自动取消的单从没付过款，callback_no 为空，不受影响。
                if ((string) ($locked->callback_no ?? '') !== '') {
                    $same = hash_equals((string) $locked->callback_no, $callbackNo);
                    if (!$same || !$revertedUnpaid) {
                        return $same ? 'duplicate' : 'manual';
                    }
                }

                // 网关绑定必须在持有订单行锁时复核，避免 controller 预读后 checkout
                // 并发改写 payment_id 形成 TOCTOU。同源判定只认「插件类 + 商户凭证指纹」，
                // 仅凭插件类相同不算等价（那会放回跨商户翻单的口子）。
                if (
                    $callbackPaymentId !== null
                    && !PaymentGatewayBinding::equivalent(
                        $locked->payment_id === null ? null : (int) $locked->payment_id,
                        $callbackPaymentId
                    )
                ) {
                    return 'manual';
                }

                // 安全闸门 0：迟到窗口，超过上限的复活转人工（见常量注释）。
                if (time() - (int) $locked->created_at > self::REOPEN_MAX_LATE_SECONDS) {
                    return 'manual';
                }

                // 安全闸门 B：该订单取消后用户又已完成/开通更晚的订单，重开会覆盖其当前订阅 → 人工。
                $hasNewerActiveOrder = Order::where('user_id', $locked->user_id)
                    ->where('id', '>', $locked->id)
                    ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED])
                    ->exists();
                if ($hasNewerActiveOrder) {
                    return 'manual';
                }

                // 安全闸门 C：套餐仍存在。
                if (!Plan::find($locked->plan_id)) {
                    return 'manual';
                }

                // ── 安全闸门 A：复核并重新占用下单时的资源（先只读校验，后统一写入）──

                // A1 套餐折抵：折抵源订单必须仍全部「已完成」。若已被其他订单折抵
                // （典型：用户取消本单后重下一单引用同一批折抵源且已开通）或被撤销，
                // 创建时的折抵快照失效 → 人工。行锁串行化与并发 open() 的竞争；真正
                // 翻成 DISCOUNTED 由本单后续 open() 在同样的条件守卫下完成。
                $surplusIds = array_values(array_filter(array_map('intval', (array) ($locked->surplus_order_ids ?? []))));
                if (!empty($surplusIds)) {
                    $stillCompleted = Order::whereIn('id', $surplusIds)
                        ->where('status', Order::STATUS_COMPLETED)
                        ->lockForUpdate()
                        ->count();
                    if ($stillCompleted !== count($surplusIds)) {
                        return 'manual';
                    }
                }

                // A2 余额抵扣（只读校验）：cancel() 已退回余额，重开需重新扣除；
                // 余额可能已被花掉，先锁用户行校验充足性。
                $balanceAmount = (int) ($locked->balance_amount ?? 0);
                if ($balanceAmount < 0) {
                    return 'manual'; // 异常数据，不自动处理
                }
                $lockedUser = User::lockForUpdate()->find($locked->user_id);
                if (!$lockedUser) {
                    return 'manual';
                }
                if ($balanceAmount > 0 && (int) $lockedUser->balance < $balanceAmount) {
                    return 'manual';
                }

                // A3 优惠券：cancel() 已恢复用量，重开需重新占用。券被删除 → 人工；
                // 每人限用按当前非待付/非取消订单数复核（本单此刻仍是 CANCELLED，不计入）；
                // 全局配额用条件 UPDATE 原子扣减，抢不到 → 人工。该扣减虽是写入，但失败
                // 即 affected=0 且不产生任何变更，放在只读校验末尾是安全的。
                if ($locked->coupon_id !== null) {
                    $coupon = Coupon::lockForUpdate()->find($locked->coupon_id);
                    if (!$coupon) {
                        return 'manual';
                    }
                    if ($coupon->limit_use_with_user !== null) {
                        $usedCount = Order::where('coupon_id', $coupon->id)
                            ->where('user_id', $locked->user_id)
                            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
                            ->count();
                        if ($usedCount >= (int) $coupon->limit_use_with_user) {
                            return 'manual';
                        }
                    }
                    if ($coupon->limit_use !== null) {
                        $affected = Coupon::where('id', $coupon->id)
                            ->where('limit_use', '>', 0)
                            ->decrement('limit_use');
                        if ($affected === 0) {
                            return 'manual';
                        }
                    }
                }

                // ── 写入阶段：以下失败均抛异常，整体回滚（含上面的优惠券扣减）──

                if ($balanceAmount > 0) {
                    $lockedUser->balance = (int) $lockedUser->balance - $balanceAmount;
                    if (!$lockedUser->save()) {
                        throw new \RuntimeException('re-deduct balance failed');
                    }
                    BalanceLedger::record($lockedUser, BalanceLog::TYPE_ORDER_PAY, -$balanceAmount,
                        BalanceLedger::orderCtx($locked, '余额支付（订单重新开通，重新扣除）'));
                }

                if (
                    $callbackPaymentId !== null
                    && !$this->reservePaymentCallback($locked, $callbackPaymentId, $callbackNo)
                ) {
                    return 'manual';
                }

                $locked->status = Order::STATUS_PROCESSING;
                $locked->paid_at = time();
                $locked->callback_no = $callbackNo;
                if (!$locked->save()) {
                    throw new \RuntimeException('order save failed');
                }
                $this->order = $locked;
                return 'reopened';
            });
        } catch (\Throwable $e) {
            Log::error('OrderService::reopenFromCancelled transaction failed', [
                'trade_no' => $tradeNo,
                'message' => $e->getMessage(),
            ]);
            PaymentMetrics::inc('order.late_paid.exception');
            return 'error';
        }

        if ($action === 'reopened') {
            try {
                OrderHandleJob::dispatchSync($tradeNo); // 复用既有开通流程（PROCESSING → open()）
            } catch (\Throwable $e) {
                Log::error('OrderService::reopenFromCancelled open failed', [
                    'trade_no' => $tradeNo,
                    'message' => $e->getMessage(),
                ]);
                PaymentMetrics::inc('order.late_paid.open_failed');
                return 'error';
            }
        }

        return $action;
    }

    /**
     * 为外部网关流水号建立不可重复的 SHA-256 指纹。
     *
     * v2_order.callback_no 没有唯一约束，仅在代码里先查再写仍会被并发击穿。
     * 独立表的唯一 fingerprint 让「同一支付配置 + 同一网关流水」最多绑定一张订单。
     */
    private function reservePaymentCallback(Order $order, int $paymentId, string $callbackNo): bool
    {
        $fingerprint = hash('sha256', $paymentId . "\0" . $callbackNo);
        $existing = DB::table('v2_payment_callback')
            ->where('fingerprint', $fingerprint)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            // 去重表与余额充值单共用（subject_type 区分），order_id 撞号不代表是同一张单
            return ($existing->subject_type ?? 'order') === 'order'
                && (int) $existing->order_id === (int) $order->id;
        }

        DB::table('v2_payment_callback')->insert([
            'fingerprint' => $fingerprint,
            'payment_id' => $paymentId,
            'order_id' => (int) $order->id,
            'trade_no' => (string) $order->trade_no,
            'created_at' => time(),
        ]);

        return true;
    }

    public function cancel(): bool
    {
        $order = $this->order;
        HookManager::call('order.cancel.before', $order);
        try {
            DB::beginTransaction();
            $order = Order::where('id', $order->id)
                ->lockForUpdate()
                ->first();
            if (!$order || (int) $order->status !== Order::STATUS_PENDING) {
                DB::rollBack();
                return false;
            }
            $this->order = $order;

            $order->status = Order::STATUS_CANCELLED;
            if (!$order->save()) {
                throw new \Exception('Failed to save order status.');
            }
            if ($order->balance_amount) {
                $userService = new UserService();
                if (!$userService->addBalance($order->user_id, $order->balance_amount, BalanceLog::TYPE_ORDER_CANCEL,
                    BalanceLedger::orderCtx($order, '取消订单，退回余额抵扣'))) {
                    throw new \Exception('Failed to add balance.');
                }
            }
            $this->restoreCouponUsage($order);
            DB::commit();
            HookManager::call('order.cancel.after', $order);
            return true;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return false;
        }
    }

    private function setSpeedLimit($speedLimit)
    {
        $this->user->speed_limit = $speedLimit;
    }

    private function setDeviceLimit($deviceLimit)
    {
        $this->user->device_limit = $deviceLimit;
    }

    /**
     * 流量重置包订单的开通动作。
     *
     * 必须检查 performReset 的返回值：它内部 catch(\Exception) 后只记日志并 return false，
     * u/d 清零会随内层事务一起回滚。原实现把返回值丢在 match 分支里，导致重置失败时
     * 订单照样被置为 COMPLETED —— 用户付了钱、流量没恢复、连 TrafficResetLog 都没有，
     * 且没有任何自愈路径（订单已终态，cron 不会再碰）。任何插件 hook 抛异常都能触发。
     *
     * 抛异常让外层 open() 事务整体回滚，订单停在 PROCESSING，由 check:order 每分钟重投
     * OrderHandleJob 重试 —— 与套餐变更路径（buyByPeriod 内）保持完全一致的失败语义。
     *
     * preserveSchedule: 重置包只清零流量、不动到期日，因此也不能改动已排定的下次重置日。
     * 不传这个参数时 performReset 会按 expired_at 重新锚定 next_reset_at，一旦二者此前
     * 因故障补偿等原因被拉开（补偿只 +expired_at 不动 next_reset_at），用户花钱买的重置包
     * 反而会把本该到来的那次免费重置吞掉并往后推。详见 TrafficResetService。
     */
    private function resetTrafficForOrder(): void
    {
        if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER, preserveSchedule: true)) {
            throw new \RuntimeException('流量重置包开通失败：流量重置未成功');
        }
    }

    /**
     * 流量加购包开通：把 N GB 同时加进 transfer_enable（节点端 / 旧前端立即看到新总量）
     * 和 transfer_topup（记账）。到下一次任何清零动作时由 TrafficResetService::performReset
     * 统一扣回归零 —— 加购只活在买它的那个周期。
     *
     * 若开通前恰好到了重置日，open() 顶部的 checkAndReset 已先做过本轮重置（旧加购随之收回），
     * 这份新加购落在新周期里，对用户是有利的一侧。
     */
    private function applyTrafficTopup(Order $order): void
    {
        $gb = (int) ($order->plan_snapshot['topup_gb'] ?? 0);
        if ($gb < 1) {
            throw new OrderNeedsManualReview('流量加购包开通失败：订单快照缺少加购数量');
        }
        // open() 顶部已先判过一次并把这种单退款取消；这里只防同一事务里恰好跨过到期那一秒。
        // 不退款、只转人工：下一轮 check:order 会在 open() 顶部走退款分支。
        if (self::topupSubscriptionProblem($this->user, $order) !== null) {
            throw new OrderNeedsManualReview('流量加购的订阅状态已变化，中止自动开通转人工处理');
        }
        $customizer = app(PlanCustomizationService::class);
        $context = $order->plan_snapshot['pricing_context'] ?? null;
        if (is_array($context)) {
            if (($context['addon_group_ids'] ?? null) !== $customizer->purchaseTopupGroups($this->user)) {
                throw new OrderNeedsManualReview('流量加购的线路权限已变化，中止自动开通转人工处理');
            }
        } else {
            // Legacy pending orders have no entitlement snapshot. Do not silently
            // deliver a cheaper ordinary pack into a now-premium subscription.
            $plan = Plan::find($order->plan_id);
            if ($plan) $customizer->assertTrafficPricingAvailable($plan, $this->user->addonGroupIds(), 'topup_price_per_gb');
            $rule = $plan ? $customizer->topupRule($plan, $this->user) : null;
            if ($rule && ($rule['addon_surcharge_per_gb'] > 0 || !empty($rule['price_overridden']))) {
                $quote = $customizer->quoteTopup($plan, $this->user, ['topup_gb' => $gb]);
                if ($quote['amount'] > (int) ($order->plan_snapshot['amount'] ?? 0)) {
                    throw new OrderNeedsManualReview('旧流量加购订单与当前线路价格不匹配，中止自动开通转人工处理');
                }
            }
        }
        $bytes = $gb * self::BYTES_PER_GB;
        $this->user->transfer_enable = (int) ($this->user->transfer_enable ?? 0) + $bytes;
        $this->user->transfer_topup = (int) ($this->user->transfer_topup ?? 0) + $bytes;
    }

    /**
     * 加购包只能加进下单时那份、此刻仍然有效的订阅。null = 可以开通，否则返回失效原因（会写进流水备注和用户提示）。
     * 收银台发起支付前和 open() 开通前用的是同一个判断。
     */
    public static function topupSubscriptionProblem(?User $user, Order $order): ?string
    {
        if (!$user) {
            return '用户不存在';
        }
        if ((int) $user->plan_id !== (int) $order->plan_id) {
            return '订阅已更换套餐';
        }
        if ($user->banned) {
            return '账户已被停用';
        }
        if ($user->expired_at !== null && (int) $user->expired_at <= time()) {
            return '订阅已到期';
        }
        return null;
    }

    /**
     * 已付款的加购单开通不了（付款晚于到期、期间换了套餐、被封）：取消订单，把这单实际付出的钱
     * ——在线付款（含手续费）+ 下单时扣的余额——全部记回余额，优惠券用量恢复。
     *
     * 在 open() 的事务里、对已锁的用户行操作，且必须在 checkAndReset 等任何副作用之前调用：
     * 这条分支只改订单状态和余额，到期 / 流量 / 套餐一概不动。
     * 状态用条件更新从「开通中」翻成「已取消」：同一订单被并发或重复处理时只有一次能翻成功，钱只退一次。
     * paid_at / callback_no 保留作对账；之后同一笔回调重投由 reopenFromCancelled 认成重复通知。
     *
     * @return array{refunded: bool, amount: int, problem: string}
     */
    private function refundUndeliverableTopup(Order $order, string $problem): array
    {
        $affected = Order::where('id', $order->id)
            ->where('status', Order::STATUS_PROCESSING)
            ->update(['status' => Order::STATUS_CANCELLED, 'updated_at' => time()]);
        if ($affected !== 1) {
            return ['refunded' => false, 'amount' => 0, 'problem' => $problem];
        }
        $order->status = Order::STATUS_CANCELLED;

        $online = (int) $order->total_amount + (int) ($order->handling_amount ?? 0);
        $fromBalance = (int) ($order->balance_amount ?? 0);
        $amount = $online + $fromBalance;
        if ($amount > 0) {
            $this->user->balance = (int) ($this->user->balance ?? 0) + $amount;
            if (!$this->user->save()) {
                throw new \RuntimeException('用户信息保存失败');
            }
            BalanceLedger::record($this->user, BalanceLog::TYPE_ORDER_CANCEL, $amount, BalanceLedger::orderCtx($order,
                "流量加购付款时{$problem}，无法开通，已付款项退回余额（在线 ¥" . number_format($online / 100, 2)
                . ' + 余额 ¥' . number_format($fromBalance / 100, 2) . '）'));
        }
        $this->restoreCouponUsage($order);

        PaymentMetrics::warn('order.open.topup_refunded', [
            'trade_no' => (string) $order->trade_no,
            'user_id' => (int) $order->user_id,
            'amount' => $amount,
            'problem' => $problem,
        ]);
        return ['refunded' => true, 'amount' => $amount, 'problem' => $problem];
    }

    private function buyByPeriod(Order $order, Plan $plan)
    {
        $isPlanChange = (int) $order->type === Order::TYPE_UPGRADE;

        if ($isPlanChange) {
            $this->applyPlanChangeCycle($order, $plan);
            if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
                throw new \RuntimeException('套餐变更流量重置失败');
            }
            return;
        }

        // 续费 / 新购原有逻辑
        $oldExpiredAt = $this->user->expired_at;
        // 必须在覆盖 transfer_enable 之前取，否则量到的是新配额而不是用户实际被发放并消耗掉的那份。
        $usedTraffic = (int) ($this->user->u ?? 0) + (int) ($this->user->d ?? 0);
        $oldTransferEnable = (int) ($this->user->transfer_enable ?? 0);
        // 本周期的加购流量。下面会用套餐配额覆盖 transfer_enable，走「清零」分支时它随周期
        // 结束一并收回（先归零再 performReset，避免 performReset 从新配额里再扣一次）；
        // 普通续费只是叠时长、周期继续，加购要原样加回来。
        $topup = (int) ($this->user->transfer_topup ?? 0);

        $this->user->transfer_enable = $plan->transfer_enable * self::BYTES_PER_GB;
        // 从一次性转换到循环或者新购的时候，重置流量
        if ($oldExpiredAt === NULL || $order->type === Order::TYPE_NEW_PURCHASE) {
            $this->user->transfer_topup = 0;
            $topup = 0;
            app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
        }
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;

        // 过期后才续费：旧周期已经结束，这一单就是新周期的开始，必须重置流量。
        // 定时重置（TrafficResetService::batchCheckReset）只处理未过期用户，到期那一刻排定的
        // 重置会被跳过；若这里照「续费=叠加」处理，到期日从付款时刻起算、next_reset_at 又被
        // UserObserver 按新到期日重排到一个月后，上个周期用掉的流量就整月带进新周期。
        // 真实事故（工单 #6581 / #6616）：到期后 23 分钟、3 天才续费，已用 283G/300G、
        // 550G/550G 原样留着；前者没到「重开周期」的 95% 阈值，后者被条件③挡住。
        if ($this->isRenewalAfterExpiry($order, $oldExpiredAt)) {
            $this->user->expired_at = $this->getTime((string) $order->period, time());
            $this->user->setRelation('plan', $plan);
            $this->user->transfer_topup = 0;
            if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
                throw new \RuntimeException('过期续费开新周期失败：流量重置未成功');
            }
            return;
        }

        if ($this->shouldRestartRenewalCycle(
            $order,
            $oldExpiredAt,
            $usedTraffic,
            $oldTransferEnable,
            $this->resolveUpcomingResetAt()
        )) {
            // 周期从付款时刻重开，并发一份新配额。走到这里说明旧到期日之前不会再有流量重置，
            // 旧周期剩下的那段确实是"零流量空壳"，放弃它换取立即可用的配额。
            $this->user->expired_at = $this->getTime((string) $order->period, time());
            // performReset 内部按 user->plan + user->expired_at 推算 next_reset_at，
            // 必须先把新到期日和 plan 关系装好再重置，否则锚点会落在旧周期上。
            $this->user->setRelation('plan', $plan);
            $this->user->transfer_topup = 0;
            if (!app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER)) {
                throw new \RuntimeException('续费重开周期失败：流量重置未成功');
            }
            return;
        }

        $this->user->transfer_enable = (int) $this->user->transfer_enable + $topup;
        $this->user->expired_at = $this->getTime($order->period, $this->user->expired_at);
    }

    /**
     * 续费付款时，旧订阅是否已经过期（旧到期日不晚于现在）。
     *
     * 过期后再续不是「接着上个周期」，而是新开一个周期：时长本来就从付款时刻起算
     * （见 getTime），流量也要跟着清零。一次性订阅（expired_at 为 null）不算，
     * 新购在上面已经重置过，也不算。
     */
    private function isRenewalAfterExpiry(Order $order, ?int $oldExpiredAt): bool
    {
        return (int) $order->type === Order::TYPE_RENEWAL
            && $oldExpiredAt !== null
            && $oldExpiredAt <= time();
    }

    /**
     * 续费时是否应当「重开周期」——到期日从付款时刻重算，并立即重置流量。
     *
     * 解决的问题：月付用户第 5 天把流量跑完后再买一次同套餐，原逻辑把时间叠加到旧到期日
     * 之后（1/1 买 → 2/1 到期；1/5 续费 → 3/1 到期）却不重置流量，用户付了钱在 2/1 之前
     * 一滴流量都没有——他要的是"现在能上网"，拿到的是"3 月才到期"。
     *
     * 两个条件缺一不可：
     *   ① 流量确实已耗尽 —— 挡住"手滑提前续费"。还剩 90GB / 29 天的用户若被重开，
     *      会白丢 28 天；未达阈值就维持原叠加逻辑。
     *   ② 从今天重开不会缩短到期日 —— 挡住"长周期用户买短周期"。年付剩 11 个月的用户
     *      即使流量跑完也满足条件①，若只看条件① 就会被一张月付单把 11 个月烧成 1 个月。
     *   ③ 旧到期日之前不会再有流量重置 —— 只有这时旧周期剩下的才是"零流量空壳"。
     *      按月重置的季付 / 半年付 / 年付用户某个月流量跑完时续费，剩下的几个月每月
     *      还会照常重置、拿到新流量，并不是空壳；若只看①② 就会把这几个月整段丢掉。
     *      真实事故（user 12983 / 工单 #5810）：半年付、每月 1 号重置，旧到期 2027-04-19，
     *      11-30 当月流量用完续半年，被重开成 2027-05-30，白丢约 140 天。
     *      月付用户若下次重置（如每月 1 号）早于到期日，同理不重开：叠加后照常在那天拿到新流量。
     *      下次重置时间由调用方传入（见 resolveUpcomingResetAt），null 表示到期前不会再重置
     *      （套餐不重置 / 系统设置为不重置）。下次重置恰好落在到期日（按到期日月重置的月付）
     *      时，到期前同样拿不到新流量，仍算空壳，允许重开。
     *
     * 阈值复用 advance_cycle_used_ratio：它和 AdvanceCycleService 问的是同一个问题
     * （"流量算不算跑完了"），两处口径必须一致，不另立新配置项。
     */
    private function shouldRestartRenewalCycle(
        Order $order,
        ?int $oldExpiredAt,
        int $usedTraffic,
        int $transferEnable,
        ?int $upcomingResetAt = null
    ): bool {
        if ((int) $order->type !== Order::TYPE_RENEWAL) {
            return false;
        }
        // 一次性(永久)订阅没有周期可重开，且 expired_at 为 null 时条件② 无从比较。
        if ($oldExpiredAt === null || $transferEnable <= 0) {
            return false;
        }

        $ratio = admin_setting('advance_cycle_used_ratio', 0.95);
        $ratio = is_numeric($ratio) ? (float) $ratio : 0.95;
        $ratio = max(0.5, min(1.0, $ratio));

        // 条件①：流量已耗尽
        if ($usedTraffic < (int) ceil($transferEnable * $ratio)) {
            return false;
        }

        // 条件②：重开后的到期日不得早于原到期日（长周期买短周期时自动落回叠加）
        if ($this->getTime((string) $order->period, time()) <= $oldExpiredAt) {
            return false;
        }

        // 条件③：旧到期日之前不会再有流量重置（剩余时间确实是空壳）
        return $upcomingResetAt === null || $upcomingResetAt >= $oldExpiredAt;
    }

    /**
     * 当前（旧）周期内下一次流量重置的时间戳；套餐不会再重置时返回 null。
     *
     * 必须在改写 expired_at 之前调用：按到期日锚定的月 / 年重置要用旧到期日推算。
     * 套餐（或系统设置）为不重置时一律 null，不看库里可能残留的 next_reset_at；
     * 否则优先用库里排定的 next_reset_at —— 那是定时任务真正会执行的时间，可能被
     * 补偿等操作保留得比重算结果更早（见 TrafficResetService::keepScheduledResetIfEarlier）；
     * 库里没有时才按重算结果。已过期的 next_reset_at 原样返回：说明重置马上就会执行，
     * 必然早于旧到期日，不该重开周期。
     */
    private function resolveUpcomingResetAt(): ?int
    {
        $calculated = app(TrafficResetService::class)->calculateNextResetTime($this->user);
        if ($calculated === null) {
            return null;
        }

        $scheduled = $this->user->next_reset_at;
        if ($scheduled instanceof \DateTimeInterface) {
            return $scheduled->getTimestamp();
        }
        if ($scheduled !== null) {
            return (int) $scheduled;
        }

        return $calculated->getTimestamp();
    }

    private function applyPlanChangeCycle(Order $order, Plan $plan): void
    {
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        // 换套餐 = 旧周期终止，本周期加购随之失效；先归零再由随后的 performReset 清零流量。
        $this->user->transfer_topup = 0;
        $this->user->transfer_enable = $plan->transfer_enable * self::BYTES_PER_GB;
        $this->user->expired_at = $this->getTime((string) $order->period, time());
        $this->user->setRelation('plan', $plan);
    }

    private function getOpenEventId(Order $order): int
    {
        // 按量钱包的余额就是剩余流量：开通事件「重置流量」会把已用清零 = 白送，按量套餐一律不触发
        if ((string) $order->period === Plan::PERIOD_ONETIME && PaygConfig::fromSettings()->isPaygPlanId($order->plan_id)) {
            return 0;
        }
        return match ((int) $order->type) {
            Order::TYPE_NEW_PURCHASE => (int) admin_setting('new_order_event_id', 0),
            Order::TYPE_RENEWAL => (int) admin_setting('renew_order_event_id', 0),
            // 套餐变更已在 buyByPeriod 内重开周期并重置流量，避免事件再次清零。
            Order::TYPE_UPGRADE => 0,
            default => 0,
        };
    }

    private function buyByOneTime(Order $order, Plan $plan)
    {
        $payg = PaygConfig::fromSettings();
        if ($payg->isPaygPlanId($plan->id) && PaygConfig::unitPrice(Plan::find($plan->id) ?? $plan) !== null) {
            app(PaygService::class)->deliver($this->user, $order, $plan, $payg);
            return;
        }
        app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
        $this->user->transfer_enable = $plan->transfer_enable * self::BYTES_PER_GB;
        $this->user->plan_id = $plan->id;
        $this->user->group_id = $plan->group_id;
        $this->user->expired_at = NULL;
    }

    /**
     * 计算套餐到期时间
     * @param string $periodKey
     * @param int $timestamp
     * @return int
     * @throws ApiException
     */
    private function getTime(string $periodKey, ?int $timestamp = null): int
    {
        $timestamp = $timestamp < time() ? time() : $timestamp;
        $periodKey = PlanService::getPeriodKey($periodKey);

        if (isset(self::STR_TO_TIME[$periodKey])) {
            $months = self::STR_TO_TIME[$periodKey];
            return self::localTime($timestamp)->addMonths($months)->timestamp;
        }

        throw new ApiException('无效的套餐周期');
    }

    /**
     * 按站点时区把时间戳转成 Carbon，再做「加 N 个月」这类日历运算。
     *
     * 站点时区即 PHP 默认时区：Laravel 启动时按 app.timezone 设好，重构前的 strtotime('+1 month') 用的也是它。
     * Carbon 3 的 createFromTimestamp() 不传时区时却落在 UTC。
     * 日历月加在 UTC 日期上、用户看的却是站点时区：北京时间 0–8 点下单时两边不在同一天，
     * 月末就会差出天数——11-01 01:00 买月付到 12-02（多 1 天），03-01 03:00 买月付到 03-29（少 3 天）。
     */
    private static function localTime(int $timestamp): Carbon
    {
        return Carbon::createFromTimestamp($timestamp, date_default_timezone_get());
    }

    private function openEvent($eventId)
    {
        switch ((int) $eventId) {
            case 0:
                break;
            case 1:
                app(TrafficResetService::class)->performReset($this->user, TrafficResetLog::SOURCE_ORDER);
                break;
        }
    }

    public function restoreCouponUsage(Order $order): void
    {
        if (!$order->coupon_id) {
            return;
        }

        $coupon = Coupon::lockForUpdate()->find($order->coupon_id);
        if (!$coupon || $coupon->limit_use === null) {
            return;
        }

        $coupon->increment('limit_use');
    }

    /**
     * 被邀请人首单优惠（InviteDiscount）。只对套餐购买类订单（新购 / 续费 / 变更）生效，
     * 流量重置包、加油包不算「首单」。
     *
     * 与优惠券不叠加、取较大者：券的折扣 ≥ 邀请折扣 → 保留券、不动；否则退回券的占用、
     * 清掉 coupon_id，改用邀请折扣。这里只把金额写进 discount_amount / invite_discount_amount，
     * 真正从 total_amount 扣减仍由随后的 setVipDiscount 统一做（与券同一条路径）。
     */
    protected function applyInviteFirstOrderDiscount(User $user): void
    {
        $order = $this->order;
        if (in_array((int) $order->type, [Order::TYPE_RESET_TRAFFIC, Order::TYPE_TRAFFIC_TOPUP], true)) {
            return;
        }
        if (!InviteDiscount::eligible($user)) {
            return;
        }
        $inviteDiscount = InviteDiscount::amountFor((int) $order->total_amount);
        if ($inviteDiscount <= 0) {
            return;
        }
        $couponDiscount = (int) round((float) ($order->discount_amount ?? 0));
        if ($order->coupon_id && $couponDiscount >= $inviteDiscount) {
            return;
        }
        if ($order->coupon_id) {
            $this->restoreCouponUsage($order);
            $order->coupon_id = null;
        }
        $order->discount_amount = $inviteDiscount;
        $order->invite_discount_amount = $inviteDiscount;
    }

    protected function applyCoupon(string $couponCode): void
    {
        $couponService = new CouponService($couponCode);
        if (!$couponService->use($this->order)) {
            throw new ApiException(__('Coupon failed'));
        }
        $this->order->coupon_id = $couponService->getId();
    }

    /**
     * Summary of handleUserBalance
     * @param User $user
     * @param UserService $userService
     * @return void
     */
    protected function handleUserBalance(User $user, UserService $userService): void
    {
        $remainingBalance = $user->balance - $this->order->total_amount;

        if ($remainingBalance >= 0) {
            if (!$userService->addBalance($this->order->user_id, -$this->order->total_amount, BalanceLog::TYPE_ORDER_PAY,
                BalanceLedger::orderCtx($this->order, '余额支付'))) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $this->order->total_amount;
            $this->order->total_amount = 0;
        } else {
            if (!$userService->addBalance($this->order->user_id, -$user->balance, BalanceLog::TYPE_ORDER_PAY,
                BalanceLedger::orderCtx($this->order, '余额抵扣部分金额'))) {
                throw new ApiException(__('Insufficient balance'));
            }
            $this->order->balance_amount = $user->balance;
            $this->order->total_amount = $this->order->total_amount - $user->balance;
        }
    }
}
