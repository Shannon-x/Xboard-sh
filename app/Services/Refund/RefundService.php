<?php

namespace App\Services\Refund;

use App\Jobs\FetchRefundApiTradeNoJob;
use App\Jobs\SendBillingMailJob;
use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\OrderOpenState;
use App\Models\PaymentVerification;
use App\Models\RefundQr;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\BalanceLedger;
use App\Services\Billing\BillingDocumentService;
use App\Services\PaymentEnforcement;
use App\Services\RefundWatchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 自助退款的状态流转。所有改动都在事务里先锁行再判断状态：两个人同时点、同一个按钮点两次，
 * 只有第一次生效，后来的拿到 state_conflict。
 *
 *   申请   pending      账户恢复到这张订单开通前（套餐停用、用量冻结），申请前的状态存进 freeze_snapshot；
 *                       按量钱包的续充只从钱包里减掉这一笔（meta.payg_granted），钱包照常能用

 *   交群   pending      冷静期（refund_cancel_minutes）过后卡片发到支付商所在的群；从这一刻起用户不能再撤销
 *   认领   processing   记处理人；冷静期内认领同样立刻关闭用户的撤销
 *   释放   pending      认领人放弃，交给别人（撤销通道不会重新打开）
 *   完成   refunded     只能在撤销通道关闭之后：订单改为已取消、余额抵扣部分退回余额、佣金作废或扣回；
 *                       套餐变更单折抵掉的旧订单改回已完成
 *   拒绝   rejected     账户照 freeze_snapshot 恢复。只限还没交给群的单（冷静期里的、纯余额支付的）
 *   撤回   withdrawing  已经交给群的单在后台点拒绝：套餐仍冻结，群里的卡片改成「先别退」
 *   确认撤回 rejected   支付商在群里点「没退，确认撤回」，这时才算拒绝、照 freeze_snapshot 恢复；
 *                       支付商其实已经退了的点「已退款」，走完成
 *   群里退回 rejected   支付商在群里点「退回」：这笔钱打不出去（收款码不能用等），写明理由直接驳回、
 *                       照 freeze_snapshot 恢复；用户在付款后的时间窗内可以重新申请
 *   撤销   cancelled    用户自己撤销（只能在冷静期内、且还没被认领），账户照 freeze_snapshot 恢复
 *   撤回拒绝 pending    管理员纠正误拒：账户重新冻结，退款单回到拒绝前所在的那一步
 *
 * 「撤销」和「退款」互斥是这里最要紧的一条：支付商看到订单号就可能去退款，所以订单号只在撤销通道
 * 关闭之后才给出去，「确认已退款」也只在关闭之后才接受。否则钱退了、用户撤销又把套餐拿回去，是纯损失。
 * 「拒绝」和「退款」同理：单子交给群以后支付商随时可能照卡片退钱，后台不知道，所以拒绝要支付商确认没退过。
 * 群里退回不用再问一遍：点的人就是负责打款的人，点的时候就是在说「这笔没退、也不退了」。
 * 这几条由 specs/tla/Refund.tla 穷举检查，改状态迁移先改那里。
 *
 * 加锁顺序固定为：退款单 → 用户 → 订单 → 邀请人，与 OrderService::open（用户 → 订单）一致。
 *
 * 网关实付的钱由工作人员在网关后台原路退回，这里不调网关接口；「完成」就是工作人员确认钱已经退了。
 */
final class RefundService
{
    /**
     * 用户申请退款。不符合条件抛 RefundException（reason = not_eligible:<原因>）。
     *
     * 有网关实付要原路退回（amount_cash > 0）的申请必须附收款码（$qr，见 RefundQrImage）：卡片发给支付商，
     * 有些单子原路退不回去，支付商按收款码转账。纯余额支付的不进群，传了也不存。
     */
    public function request(User $user, Order $order, ?string $reason = null, ?string $reasonText = null, ?RefundQrImage $qr = null): RefundRequest
    {
        $settings = RefundSettings::fromSettings();
        $reason = in_array($reason, RefundRequest::REASONS, true) ? $reason : null;
        $reasonText = $reasonText !== null ? mb_substr(trim($reasonText), 0, 500) : null;

        // 收款码进私有桶：在事务外先传（网络请求不占着用户和订单的行锁），事务里只记 key。
        // 申请没成（不符合条件、不需要收款码、事务出错）就把刚传的对象删掉
        $qrStorage = RefundQrStorage::make();
        $qrKey = null;
        if ($qr !== null && $qrStorage->usesS3()) {
            try {
                $qrKey = $qrStorage->put($qr->bytes, $qr->mime);
            } catch (\Throwable $e) {
                Log::error('[refund] 收款码写入 S3 失败', ['user_id' => $user->id, 'trade_no' => $order->trade_no, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                throw new RefundException('qr_upload_failed', '收款码暂时没能保存，请稍后再试');
            }
        }
        $qrKeyUsed = false;
        $committed = false;

        try {
            $refund = DB::transaction(function () use ($user, $order, $settings, $reason, $reasonText, $qr, $qrKey, &$qrKeyUsed) {
                $lockedUser = User::lockForUpdate()->find($user->id);
                $lockedOrder = Order::lockForUpdate()->find($order->id);
                if (!$lockedUser || !$lockedOrder || (int) $lockedOrder->user_id !== (int) $lockedUser->id) {
                    throw new RefundException('not_found', '订单不存在');
                }
                $check = RefundEligibility::check($lockedUser, $lockedOrder, $settings);
                if (!$check['eligible']) {
                    throw RefundException::notEligible((string) $check['reason']);
                }
                if ($check['amount_cash'] > 0 && $qr === null) {
                    throw new RefundException('qr_required', '请上传您的支付宝或微信收款码');
                }
                // 上一张因收款码无效被拒绝（或被支付商在群里退回）、这是重新提交的：在时间线上注明，后台一眼看得出来
                $previous = RefundRequest::where('order_id', $lockedOrder->id)->orderByDesc('id')->first(['id', 'refund_no', 'status', 'reject_code', 'meta']);
                $resubmitOf = $previous !== null && $previous->allowsResubmit() ? (string) $previous->refund_no : null;
                $resubmitWhy = $previous !== null && $previous->bouncedInGroup() ? ' 被支付商在群里退回' : ' 因收款码无效被拒绝';
                $state = OrderOpenState::find($lockedOrder->id);
                $meta = [];
                if ($resubmitOf !== null) {
                    // 群里的卡片会注明这是重新申请的（同一个系统单号支付商刚退回过，免得以为是重复的单）
                    $meta['resubmit_of'] = $resubmitOf;
                }
                $frozen = $this->freeze($lockedUser, $lockedOrder, $state, (int) $check['traffic_used'], $meta);

                $now = time();
                $refund = new RefundRequest([
                    'refund_no' => BillingDocumentService::documentNumber('RF', $now, 'refund:' . $lockedOrder->id . ':' . $now . ':' . bin2hex(random_bytes(4))),
                    'user_id' => (int) $lockedUser->id,
                    'order_id' => (int) $lockedOrder->id,
                    'trade_no' => (string) $lockedOrder->trade_no,
                    'status' => RefundRequest::STATUS_PENDING,
                    'amount_total' => $check['amount_total'],
                    'amount_cash' => $check['amount_cash'],
                    'amount_handling' => $check['amount_handling'],
                    'amount_balance' => $check['amount_balance'],
                    'payment_id' => $lockedOrder->payment_id,
                    'payment_name' => $check['amount_cash'] > 0 ? mb_substr((string) ($lockedOrder->payment?->name ?? ''), 0, 64) : null,
                    'callback_no' => $check['amount_cash'] > 0 ? (string) $lockedOrder->callback_no : null,
                    'order_type' => (int) $lockedOrder->type,
                    'period' => (string) $lockedOrder->period,
                    'plan_id' => $lockedOrder->plan_id,
                    'plan_name' => mb_substr((string) (((array) ($lockedOrder->plan_snapshot ?? []))['name'] ?? $lockedOrder->plan?->name ?? ('#' . $lockedOrder->plan_id)), 0, 128),
                    'paid_at' => (int) $lockedOrder->paid_at,
                    'traffic_used' => (int) $check['traffic_used'],
                    'traffic_limit' => (int) $check['traffic_limit'],
                    'window_hours' => (int) $check['window_hours'],
                    'reason' => $reason,
                    'reason_text' => $reasonText !== '' ? $reasonText : null,
                    'freeze_snapshot' => $frozen,
                    'meta' => $meta !== [] ? $meta : null,
                    // 冷静期：到点前不发群、用户可撤销。设为 0 分钟就是提交即发、不能撤销
                    'cancel_until' => $now + $settings->cancelMinutes * 60,
                    'locked_at' => $settings->cancelMinutes === 0 ? $now : null,
                    'card_version' => 1,
                    'card_synced_version' => 0,
                ]);
                $refund->log('requested', (string) $lockedUser->email, $resubmitOf !== null ? '重新提交（' . $resubmitOf . $resubmitWhy . '）' : null);
                $refund->save();
                if ($check['amount_cash'] > 0 && $qr !== null) {
                    RefundQr::store((int) $refund->id, $qr, $qrKey);
                    $qrKeyUsed = $qrKey !== null;
                }
                return $refund;
            });
            $committed = true;
        } finally {
            if ($qrKey !== null && !($committed && $qrKeyUsed)) {
                try {
                    $qrStorage->delete($qrKey);
                } catch (\Throwable $e) {
                    Log::warning('[refund] 申请没成，桶里刚传的收款码没删掉', ['key' => $qrKey, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                }
            }
        }

        Log::info('[refund] 用户申请退款', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'user_id' => $refund->user_id]);
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_REQUESTED);
        if ($refund->callback_no) {
            // 接口单号（支付宝 / 微信侧的交易号）给支付商对账用，向网关查到后卡片会刷新一次
            FetchRefundApiTradeNoJob::dispatch((int) $refund->id);
        }
        return $refund;
    }

    /** 用户撤销：只能在冷静期内、且还没被认领。账户恢复到申请前。 */
    public function cancel(User $user, RefundRequest $refund): RefundRequest
    {
        $refund = DB::transaction(function () use ($user, $refund) {
            $locked = $this->lock($refund);
            if ((int) $locked->user_id !== (int) $user->id) {
                throw new RefundException('not_found', '退款单不存在');
            }
            if ($locked->status !== RefundRequest::STATUS_PENDING) {
                throw RefundException::conflict(in_array($locked->status, [RefundRequest::STATUS_PROCESSING, RefundRequest::STATUS_WITHDRAWING], true)
                    ? '工作人员已经开始处理这笔退款，不能撤销了'
                    : '这笔退款已经处理完了');
            }
            if ($locked->isLocked()) {
                throw new RefundException('cancel_locked', '这笔退款已经提交给支付渠道处理，不能撤销了');
            }
            $this->unfreeze($locked);
            $locked->status = RefundRequest::STATUS_CANCELLED;
            $locked->resolved_at = time();
            $locked->log('cancelled', (string) $user->email);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_CANCELLED);
        return $refund;
    }

    /** 认领：我来处理 */
    public function claim(RefundRequest $refund, RefundOperator $operator): RefundRequest
    {
        return DB::transaction(function () use ($refund, $operator) {
            $locked = $this->lock($refund);
            if ($locked->status !== RefundRequest::STATUS_PENDING) {
                throw RefundException::conflict($this->describeState($locked));
            }
            $locked->status = RefundRequest::STATUS_PROCESSING;
            $this->setHandler($locked, $operator);
            $locked->claimed_at = time();
            // 认领即关闭用户的撤销（冷静期内也是）；之后即使释放也不会重新打开
            $locked->locked_at ??= $locked->claimed_at;
            $locked->log('claimed', $operator->name);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });
    }

    /** 释放：认领人自己或管理员把单子退回待处理 */
    public function release(RefundRequest $refund, RefundOperator $operator): RefundRequest
    {
        return DB::transaction(function () use ($refund, $operator) {
            $locked = $this->lock($refund);
            if ($locked->status !== RefundRequest::STATUS_PROCESSING) {
                throw RefundException::conflict($this->describeState($locked));
            }
            if (!$operator->isAdmin && !$operator->is($locked->handler_user_id, $locked->handler_tg_id)) {
                throw new RefundException('forbidden', '这笔退款由 ' . $locked->handler_name . ' 处理，只有本人或管理员可以释放');
            }
            $locked->status = RefundRequest::STATUS_PENDING;
            $locked->handler_user_id = null;
            $locked->handler_tg_id = null;
            $locked->handler_name = null;
            $locked->claimed_at = null;
            $locked->log('released', $operator->name);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });
    }

    /**
     * 完成：确认钱已原路退回（纯余额支付的订单没有网关那一步，直接点完成即可）。
     *
     * 只在撤销通道关闭之后接受。冷静期内用户随时可以撤销（撤销后套餐恢复）：这时候如果有人去退款，
     * 退到一半用户撤销了，钱退了、套餐也还在，就是纯损失。冷静期内想提前处理的先认领，认领会立刻
     * 关掉用户的撤销；认领时发现用户已经撤销的，会在动钱之前就被告知。
     */
    public function complete(RefundRequest $refund, RefundOperator $operator, ?string $gatewayRefundNo = null): RefundRequest
    {
        $refund = DB::transaction(function () use ($refund, $operator, $gatewayRefundNo) {
            $locked = $this->lock($refund);
            if (!$locked->isOpen()) {
                throw RefundException::conflict($this->describeState($locked));
            }
            if (!$locked->isLocked()) {
                throw new RefundException('claim_first', '用户现在还可以撤销这笔申请。请先认领（认领后用户就不能撤销了）再去退款，这笔钱才不会白退');
            }
            // 撤回待确认的单也能确认已退款：支付商在商户撤回之前就已经照卡片退了
            $wasWithdrawing = $locked->status === RefundRequest::STATUS_WITHDRAWING;
            $user = User::lockForUpdate()->find($locked->user_id);
            $order = Order::lockForUpdate()->find($locked->order_id);
            $meta = (array) ($locked->meta ?? []);

            if ($order) {
                // 先处理佣金（它按订单现在的佣金状态判断），再把订单翻成已取消
                $commission = (new PaymentEnforcement())->revokeOrderCommission((int) $order->id);
                if ($commission !== null) {
                    $meta['commission'] = $commission;
                }
                // 已取消且保留网关交易号：不参与套餐变更折抵、不计收入与佣金，迟到的回调重投也不会把它重新开通
                // （见 OrderService::reopenFromCancelled 对「收过款之后才取消」的处理）
                $order->status = Order::STATUS_CANCELLED;
                $order->save();
                // 套餐变更：账户在申请时已经换回旧套餐，旧套餐那几张被折抵掉的订单也改回「已完成」——
                // 它们的钱没有退，以后再换套餐还要照常折抵；不改回去的话旧套餐剩下的价值就白白没了
                if ((int) $order->type === Order::TYPE_UPGRADE) {
                    $sources = RefundEligibility::surplusSourceIds($order);
                    if ($sources !== []) {
                        $restored = Order::whereIn('id', $sources)->where('user_id', $order->user_id)
                            ->where('status', Order::STATUS_DISCOUNTED)
                            ->update(['status' => Order::STATUS_COMPLETED]);
                        $meta['restored_orders'] = $sources;
                        if ($restored !== count($sources)) {
                            $meta['warnings'][] = 'surplus_restore_partial';
                        }
                    }
                }
                // 网关上这笔即将（或已经）显示为已退款：结束退款回查，免得把官方退款当成用户绕过我们退款
                PaymentVerification::where('subject_type', PaymentVerification::SUBJECT_ORDER)
                    ->where('subject_id', $order->id)
                    ->whereNull('refunded_at')
                    ->update([
                        'refunded_at' => time(),
                        'recheck_at' => null,
                        'recheck_stage' => count(RefundWatchService::RECHECK_OFFSETS),
                        'last_error' => '自助退款（官方流程），不处置',
                    ]);
            } else {
                $meta['warnings'][] = 'order_missing';
            }

            if ($locked->amount_balance > 0) {
                if ($user) {
                    $user->balance = (int) ($user->balance ?? 0) + (int) $locked->amount_balance;
                    $user->save();
                    BalanceLedger::record($user, BalanceLog::TYPE_ORDER_CANCEL, (int) $locked->amount_balance, [
                        'order_id' => $locked->order_id,
                        'ref_type' => 'order',
                        'ref_id' => (string) $locked->trade_no,
                        'remark' => '订单退款（' . $locked->refund_no . '）：余额支付的部分退回',
                        'operator_id' => $operator->userId,
                    ]);
                } else {
                    $meta['warnings'][] = 'user_missing';
                }
            }

            if ($wasWithdrawing) {
                // 撤回没成：拒绝理由作废，免得订单页、邮件把它当成拒绝原因
                $meta['withdraw'] = array_merge((array) ($meta['withdraw'] ?? []), ['outcome' => 'refunded', 'reject_reason' => $locked->reject_reason]);
                $locked->reject_code = null;
                $locked->reject_reason = null;
            }
            $locked->status = RefundRequest::STATUS_REFUNDED;
            $locked->resolved_at = time();
            $this->setHandler($locked, $operator);
            $gatewayRefundNo = $gatewayRefundNo !== null ? mb_substr(trim($gatewayRefundNo), 0, 128) : '';
            if ($gatewayRefundNo !== '') {
                $locked->gateway_refund_no = $gatewayRefundNo;
            }
            $locked->meta = $meta ?: null;
            $locked->log('refunded', $operator->name);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });

        Log::info('[refund] 退款完成', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'operator' => $operator->name]);
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_REFUNDED);
        return $refund;
    }

    /**
     * 拒绝：账户恢复到申请前。$code 是 RefundRequest::REJECT_CODES 的键；custom 时 $text 必填，
     * 收款码无效（EDITABLE_REJECT_CODES）时 $text 选填，填了就代替预设文案（比如写明传的是账单截图）。
     * 收款码无效拒绝的单，用户可以在订单页就同一张订单重新申请（RefundEligibility）。
     *
     * 已经交给群的单在这里不能直接拒绝：支付商可能已经照卡片退了钱（还没点「已退款」，或者卡片还没同步成
     * 「不用退款」），群外的转账这边拦不住，直接恢复套餐就是钱退了、套餐也回来了。这种单只发起撤回：
     * 状态改成撤回待确认（套餐仍冻结，拒绝理由先记下），群里的卡片改成「先别退」，等支付商点
     * 「没退，确认撤回」（confirmWithdraw）才算拒绝；支付商已经退了的点「已退款」（complete）。
     * 调用方看返回的 status 区分是拒绝了还是在等确认。
     */
    public function reject(RefundRequest $refund, RefundOperator $operator, string $code, ?string $text = null): RefundRequest
    {
        $text = mb_substr(trim((string) $text), 0, 500);
        if (!array_key_exists($code, RefundRequest::REJECT_CODES)) {
            throw new RefundException('invalid', '拒绝理由不在可选范围内');
        }
        $editable = $code === 'custom' || (in_array($code, RefundRequest::EDITABLE_REJECT_CODES, true) && $text !== '');
        $reasonText = $editable ? $text : RefundRequest::REJECT_CODES[$code];
        if ($reasonText === '') {
            throw new RefundException('invalid', '请填写拒绝理由');
        }

        $refund = DB::transaction(function () use ($refund, $operator, $code, $reasonText) {
            $locked = $this->lock($refund);
            if (!$locked->isOpen() || $locked->status === RefundRequest::STATUS_WITHDRAWING) {
                throw RefundException::conflict($this->describeState($locked));
            }
            $locked->reject_code = $code;
            $locked->reject_reason = $reasonText;
            if ($locked->visibleToGroup()) {
                // 处理人不动（认领过的仍是认领人）：卡片会下发给机器人，后台账号不该跟着进群；发起人记在 meta 里
                $meta = (array) ($locked->meta ?? []);
                $meta['withdraw'] = ['from' => $locked->status, 'by' => $operator->name, 'at' => time()];
                $locked->meta = $meta;
                $locked->status = RefundRequest::STATUS_WITHDRAWING;
                // 催办从现在算：撤回期间用户的套餐一直停着，支付商不点就隔 remind_hours 在群里提醒
                $locked->reminded_at = time();
                $locked->remind_count = 0;
                $locked->log('withdraw_requested', $operator->name, $reasonText);
                $locked->touchCard();
                $locked->save();
                return $locked;
            }
            $this->unfreeze($locked);
            $locked->status = RefundRequest::STATUS_REJECTED;
            $locked->resolved_at = time();
            $this->setHandler($locked, $operator);
            $locked->log('rejected', $operator->name, $reasonText);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });

        if ($refund->status === RefundRequest::STATUS_WITHDRAWING) {
            Log::info('[refund] 已交给群的退款单发起撤回，等支付商确认没退过', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'operator' => $operator->name, 'code' => $code]);
            return $refund;
        }
        Log::info('[refund] 退款被拒绝', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'operator' => $operator->name, 'code' => $code]);
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_REJECTED);
        return $refund;
    }

    /**
     * 确认撤回：支付商在群里点「没退，确认撤回」，后台发起的拒绝这时才生效，账户恢复到申请前、给用户发拒绝邮件。
     * 只有撤回待确认的单能点（按钮也只在已经改成「先别退」的卡片上）；拒绝理由和处理人是后台发起撤回时记下的。
     * 只从机器人进来：后台自己点等于没问支付商。
     */
    public function confirmWithdraw(RefundRequest $refund, RefundOperator $operator): RefundRequest
    {
        $refund = DB::transaction(function () use ($refund, $operator) {
            $locked = $this->lock($refund);
            if ($locked->status !== RefundRequest::STATUS_WITHDRAWING) {
                throw RefundException::conflict($this->describeState($locked));
            }
            $this->unfreeze($locked);
            $now = time();
            $meta = (array) ($locked->meta ?? []);
            $meta['withdraw'] = array_merge((array) ($meta['withdraw'] ?? []), [
                'outcome' => 'rejected',
                'confirmed_by' => $operator->name,
                'confirmed_at' => $now,
            ]);
            $locked->meta = $meta;
            $locked->status = RefundRequest::STATUS_REJECTED;
            $locked->resolved_at = $now;
            $locked->log('withdraw_confirmed', $operator->name);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });

        Log::info('[refund] 支付商确认没退过，退款被拒绝', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'operator' => $operator->name, 'code' => $refund->reject_code]);
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_REJECTED);
        return $refund;
    }

    /**
     * 群里退回：支付商（或群里别的处理人员）这笔退不了，在卡片上点「退回」写明理由，直接驳回、账户恢复到申请前、
     * 给用户发拒绝邮件。$code 是 RefundRequest::BOUNCE_CODES 的键；bounced 时 $text 必填，是群里的人自己写的理由，
     * 原样给用户看。这几个理由都允许用户就同一张订单重新申请（仍在付款后的时间窗内，不另外放宽）。
     *
     * 和后台的拒绝不一样，这里不用先撤回再等确认：点的人就是负责打款的人，退回本身就是在说「这笔没退、也不退了」
     * （机器人那边有一步「确认：没有退过这笔」）。只有还显示着待退款的单能退回：
     *   - 待处理的，处理人员都能点；
     *   - 已经被认领的，只有认领人自己或管理员能点 —— 认领人可能正在转账，别人替他退回就是钱退了、套餐也回来了；
     *   - 商户已经发起撤回的（撤回待确认）不能退回：没退过就点「没退，确认撤回」，理由用商户写的那一条。
     * 只从机器人进来，只对已经交给群的单：没进群的单支付商看不到，后台要拒绝直接拒绝。
     */
    public function bounce(RefundRequest $refund, RefundOperator $operator, string $code, ?string $text = null): RefundRequest
    {
        $text = mb_substr(trim((string) $text), 0, 500);
        if (!array_key_exists($code, RefundRequest::BOUNCE_CODES)) {
            throw new RefundException('invalid', '退回理由不在可选范围内');
        }
        $reasonText = $code === RefundRequest::REJECT_BOUNCED ? $text : RefundRequest::BOUNCE_CODES[$code];
        if ($reasonText === '') {
            throw new RefundException('invalid', '请写明退回的理由');
        }

        $refund = DB::transaction(function () use ($refund, $operator, $code, $reasonText) {
            $locked = $this->lock($refund);
            if (!$locked->visibleToGroup()) {
                throw new RefundException('not_found', '退款单不存在');
            }
            if (!in_array($locked->status, [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_PROCESSING], true)) {
                throw RefundException::conflict($this->describeState($locked));
            }
            if ($locked->status === RefundRequest::STATUS_PROCESSING
                && !$operator->isAdmin && !$operator->is($locked->handler_user_id, $locked->handler_tg_id)) {
                throw new RefundException('forbidden', '这笔退款由 ' . $locked->handler_name . ' 处理，只有本人或管理员可以退回');
            }
            $this->unfreeze($locked);
            $now = time();
            $meta = (array) ($locked->meta ?? []);
            $meta['bounce'] = array_filter([
                'from' => $locked->status,
                'by' => $operator->name,
                'tg_id' => $operator->tgId,
                'at' => $now,
            ], fn ($v) => $v !== null);
            $locked->meta = $meta;
            $locked->reject_code = $code;
            $locked->reject_reason = $reasonText;
            $locked->status = RefundRequest::STATUS_REJECTED;
            $locked->resolved_at = $now;
            $this->setHandler($locked, $operator);
            $locked->log('bounced', $operator->name, $reasonText);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });

        Log::info('[refund] 支付商在群里退回，退款被拒绝', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'operator' => $operator->name, 'code' => $code]);
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_REJECTED);
        return $refund;
    }

    /**
     * 冷静期到点的申请正式交给群：写入 locked_at，之后 RefundQueue::outOfSync 才会把卡片下发给机器人。
     *
     * 逐张锁行再判断，和用户的撤销抢同一把锁：卡在最后一秒的撤销先拿到锁，这张单就已经是 cancelled，
     * 不会交出去；这边先拿到锁，撤销那边看到的就是「已提交，不能撤销」。只处理有网关实付的单，
     * 纯余额支付的不进群。返回这一轮交出去几张。
     */
    public function lockDue(int $limit = 50): int
    {
        $ids = RefundRequest::where('status', RefundRequest::STATUS_PENDING)
            ->whereNull('locked_at')
            ->where('amount_cash', '>', 0)
            ->where('cancel_until', '<=', time())
            ->orderBy('id')->limit($limit)->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += (int) DB::transaction(function () use ($id) {
                $locked = RefundRequest::lockForUpdate()->find($id);
                if (!$locked || $locked->status !== RefundRequest::STATUS_PENDING || $locked->locked_at !== null) {
                    return false;
                }
                $locked->locked_at = time();
                $locked->log('submitted');
                $locked->save();
                return true;
            });
        }
        return $count;
    }

    /**
     * 撤回拒绝：纠正误拒，只有管理员能做，只有后台有入口。账户像申请时那样重新冻结，
     * 退款单回到拒绝前所在的那一步：
     *
     *   - 拒绝前已经交给群（订单号支付商已经拿到，甚至可能已经退了）：回来仍是锁定的，用户不能撤销。
     *     这一条不能松：否则支付商退了钱、用户再撤销把套餐拿回去，正是要堵的那种纯损失。
     *   - 拒绝时还在冷静期：locked_at / cancel_until 原样不动。冷静期还没过完的，用户在原来的截止时间前
     *     照旧可以撤销；已经过完的，下一轮 sync 的 lockDue 会把它交给群。
     *
     * 群里那张卡片如果已经改成了「已撤回 · 不用退款」，就让它停在那儿，另发一张新的：
     * 悄悄把一条旧消息改回「待处理」群里没人会注意到。新卡片带 reissued 标记，机器人会注明以它为准。
     * 拒绝还没来得及同步到群里就撤回的（卡片一直是待处理的样子），接着用原来那张。
     *
     * 没有这一步的话误拒是死路：这张订单不能再申请，直接去支付后台手动退款又会被退款回查
     * 当成绕过系统的退款而封号（被拒绝的退款单不算官方退款）。
     *
     * 拒绝之后账户或订单又变过（订单不再是已完成、之后又下了单、账户被封、有另一笔退款在处理，
     * 或者拒绝时套餐本来就没能恢复）就不能撤回：这时原来的金额和快照已经对不上，只能人工处理。
     * 不看申请时间窗和流量上限：那是给用户申请设的，纠错不该被它卡住。
     */
    public function reopen(RefundRequest $refund, RefundOperator $operator): RefundRequest
    {
        if (!$operator->isAdmin) {
            throw new RefundException('forbidden', '只有管理员可以撤回拒绝');
        }

        $refund = DB::transaction(function () use ($refund, $operator) {
            $locked = $this->lock($refund);
            if ($locked->status !== RefundRequest::STATUS_REJECTED) {
                throw RefundException::conflict($locked->isOpen() ? '这笔退款已经回到处理中了' : '只有被拒绝的退款单可以撤回');
            }
            $meta = (array) ($locked->meta ?? []);
            if (in_array('restore_skipped', (array) ($meta['warnings'] ?? []), true)) {
                throw new RefundException('invalid', '拒绝时套餐没有自动恢复，这张退款单不能撤回，请人工处理');
            }
            $user = User::lockForUpdate()->find($locked->user_id);
            $order = Order::lockForUpdate()->find($locked->order_id);
            $state = $order ? OrderOpenState::find($order->id) : null;
            if (!$user || !$order || !$state || !is_array($state->before)) {
                throw new RefundException('invalid', '订单或它的开通记录已经不在了，不能撤回');
            }
            if ((int) $order->status !== Order::STATUS_COMPLETED) {
                throw new RefundException('invalid', '这张订单已经不是「已完成」状态，不能撤回');
            }
            if ($user->banned) {
                throw new RefundException('invalid', '这个账户已被封禁，不能撤回');
            }
            if (RefundRequest::hasOpenFor((int) $user->id)) {
                throw new RefundException('invalid', '这个用户有另一笔退款正在处理，不能撤回');
            }
            // 收款码无效拒绝之后，用户就这张订单重新申请过：以新的那张为准，旧的不能再拉回来
            if (RefundRequest::where('order_id', $order->id)->where('id', '>', $locked->id)->exists()) {
                throw new RefundException('invalid', '这张订单之后又提交过新的退款申请，不能撤回这一笔');
            }
            // 和申请时同一条规则：之后已生效的订单说明账户不再是这张订单开通后的样子；还没付的要先取消
            $later = Order::where('user_id', $user->id)->where('id', '>', $order->id)
                ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
                ->pluck('status')->map(fn ($s) => (int) $s)->all();
            if (array_diff($later, [Order::STATUS_PENDING]) !== []) {
                throw new RefundException('invalid', '拒绝之后用户又有新订单生效，不能撤回');
            }
            if ($later !== []) {
                throw new RefundException('invalid', '用户有一张还没付款的新订单，先取消它再撤回');
            }

            // 重新冻结：做法和申请时一样。拒绝后用户又用了一段时间，用量按现在的重新算
            $used = RefundTraffic::usedSince($user, $state);
            $frozen = $this->freeze($user, $order, $state, $used, $meta);

            $previous = (string) $locked->reject_reason;
            $now = time();
            $meta['reopened_at'] = $now;
            // 上一轮撤回的经过留在时间线里；meta 里的只描述眼下这一轮
            unset($meta['reissued_at'], $meta['withdraw'], $meta['bounce']);
            if ($locked->locked_at !== null) {
                // 已经交给过群：保持锁定，交接时间从现在重新算（卡片上的等待时长、催办都按这个时间）
                $locked->locked_at = $now;
                $shown = $locked->tg_message_id !== null && (int) $locked->card_synced_version >= (int) $locked->card_version;
                if ($shown) {
                    $locked->tg_chat_id = null;
                    $locked->tg_message_id = null;
                    $meta['reissued_at'] = $now;
                }
            }
            $locked->meta = $meta;
            $locked->status = RefundRequest::STATUS_PENDING;
            $locked->freeze_snapshot = $frozen;
            $locked->traffic_used = $used;
            $locked->handler_user_id = null;
            $locked->handler_tg_id = null;
            $locked->handler_name = null;
            $locked->claimed_at = null;
            $locked->resolved_at = null;
            $locked->reject_code = null;
            $locked->reject_reason = null;
            // 催办从头计：不然一张几天前的单一回到待处理就立刻在群里催
            $locked->reminded_at = null;
            $locked->remind_count = 0;
            $locked->log('reopened', $operator->name, $previous !== '' ? '原拒绝理由：' . $previous : null);
            $locked->touchCard();
            $locked->save();
            return $locked;
        });

        Log::info('[refund] 撤回拒绝', ['refund_no' => $refund->refund_no, 'trade_no' => $refund->trade_no, 'operator' => $operator->name]);
        SendBillingMailJob::dispatchRefund($refund, SendBillingMailJob::REFUND_REQUESTED);
        return $refund;
    }

    /** 机器人回报：这张卡片已经发到 / 更新到群里了 */
    public function ackCard(int $id, int $version, ?int $chatId, ?int $messageId): void
    {
        DB::transaction(function () use ($id, $version, $chatId, $messageId) {
            $locked = RefundRequest::lockForUpdate()->find($id);
            if (!$locked) {
                return;
            }
            // 回报的版本可能比现在旧（发送途中状态又变了）：只前进不后退，下一轮同步会再编辑一次
            $locked->card_synced_version = max((int) $locked->card_synced_version, min($version, (int) $locked->card_version));
            if ($chatId !== null && $messageId !== null) {
                $locked->tg_chat_id = $chatId;
                $locked->tg_message_id = $messageId;
            }
            $locked->save();
        });
    }

    // ───────────────────────── 内部 ─────────────────────────

    private function lock(RefundRequest $refund): RefundRequest
    {
        $locked = RefundRequest::lockForUpdate()->find($refund->id);
        if (!$locked) {
            throw new RefundException('not_found', '退款单不存在');
        }
        return $locked;
    }

    private function setHandler(RefundRequest $refund, RefundOperator $operator): void
    {
        $refund->handler_user_id = $operator->userId;
        $refund->handler_tg_id = $operator->tgId;
        $refund->handler_name = $operator->name;
    }

    /**
     * 冻结账户，返回冻结前的状态（存进 freeze_snapshot，拒绝 / 撤销时照它恢复）。
     *
     * 一般的订单：账户回到这张订单开通前；开通之后用掉的流量记到恢复后的已用里（旧周期还在的话照常计）。
     * 按量钱包的续充：只从钱包里减掉这一笔叠加进去的流量，已用量不动（期间用掉的从原余额扣），
     * 减了多少记在 meta.payg_granted，恢复时原数加回。
     */
    private function freeze(User $user, Order $order, OrderOpenState $state, int $used, array &$meta): array
    {
        $frozen = OrderOpenRecorder::stateOf($user);
        $granted = RefundTraffic::stackedGrant($order);
        if ($granted !== null) {
            $user->transfer_enable = (int) $user->transfer_enable - $granted;
            $user->save();
            $meta['payg_granted'] = $granted;
            return $frozen;
        }
        unset($meta['payg_granted']);
        $restored = (array) $state->before;
        $restored['d'] = (int) ($restored['d'] ?? 0) + $used;
        $this->applyState($user, $restored);
        return $frozen;
    }

    /**
     * 解冻：把账户恢复到申请前。申请之后用户又有新订单生效（处理期间本不该发生，后台手工开单除外）时
     * 不能恢复，否则会冲掉那一单；记进 meta 让工作人员在卡片上看到。
     */
    private function unfreeze(RefundRequest $refund): void
    {
        $user = User::lockForUpdate()->find($refund->user_id);
        $snapshot = $refund->freeze_snapshot;
        $meta = (array) ($refund->meta ?? []);
        if ($user && isset($meta['payg_granted'])) {
            // 按量钱包续充：冻结时只减了这一笔，加回来就是原样；冻结期间的用量照常留着。
            // 加减可以交换，之后又有新订单（比如自动补充）也不影响
            $user->transfer_enable = (int) $user->transfer_enable + (int) $meta['payg_granted'];
            $user->save();
            return;
        }
        if (!$user || !is_array($snapshot)) {
            $meta['warnings'][] = 'restore_skipped';
            $refund->meta = $meta;
            return;
        }
        $newer = Order::where('user_id', $user->id)->where('id', '>', $refund->order_id)
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
            ->exists();
        if ($newer) {
            $meta['warnings'][] = 'restore_skipped';
            $refund->meta = $meta;
            Log::warning('[refund] 申请后已有新订单生效，未自动恢复套餐', ['refund_no' => $refund->refund_no, 'user_id' => $user->id]);
            return;
        }
        // 冻结期间流量不会再涨（套餐停用），已用量照申请前的原样放回
        $this->applyState($user, $snapshot);
    }

    /**
     * 把一份状态写回用户。UserObserver 在 plan_id / expired_at 变了而 next_reset_at 没变时会按月度规则
     * 重算重置日：这里是照快照原样恢复，重置相关的三个字段保存后再直接写一遍，不让它被重算覆盖。
     */
    private function applyState(User $user, array $state): void
    {
        OrderOpenRecorder::apply($user, $state);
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

    private function describeState(RefundRequest $refund): string
    {
        return match ($refund->status) {
            RefundRequest::STATUS_PENDING => '这笔退款还没有人认领',
            RefundRequest::STATUS_PROCESSING => '这笔退款正由 ' . ($refund->handler_name ?: '其他人') . ' 处理',
            RefundRequest::STATUS_WITHDRAWING => '商户正在撤回这笔退款，等支付商在群里确认没退过',
            RefundRequest::STATUS_REFUNDED => '这笔退款已由 ' . ($refund->handler_name ?: '其他人') . ' 完成',
            RefundRequest::STATUS_REJECTED => match (true) {
                $refund->bouncedInGroup() => '这笔退款已被 ' . ($refund->handler_name ?: '其他人') . ' 退回',
                isset(((array) ($refund->meta ?? []))['withdraw']['confirmed_by']) => '这笔退款已撤回（支付商确认没退过）',
                default => '这笔退款已被 ' . ($refund->handler_name ?: '其他人') . ' 拒绝',
            },
            default => '用户已撤销这笔退款申请',
        };
    }
}
