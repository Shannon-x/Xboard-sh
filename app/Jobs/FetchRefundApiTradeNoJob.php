<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Models\RefundRequest;
use App\Services\PaymentVerificationService;
use App\Support\EpayOrderQuery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 退款单的「接口单号」（支付宝 / 微信侧的交易号）：回调里没有，申请后向易支付网关查单拿，
 * 写进 v2_refund_request.api_trade_no 并让群里的卡片刷新一次。
 *
 * 只是给支付商对账方便，拿不到不影响退款：网关明确说没有这笔、网关不回这个字段、支付方式不是网关，都直接放弃；
 * 网络或网关临时出错才按 backoff 重试。
 */
class FetchRefundApiTradeNoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;
    public $timeout = 30;

    /** @var array<int, int> */
    public $backoff = [20, 60, 300, 1800];

    public function __construct(public readonly int $refundId)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $refund = RefundRequest::find($this->refundId);
        if (!$refund || $refund->api_trade_no || !$refund->callback_no || !$refund->payment_id) {
            return;
        }
        $payment = Payment::find($refund->payment_id);
        if (!$payment || !in_array((string) $payment->payment, PaymentVerificationService::GATEWAY_METHODS, true)) {
            return;
        }

        $result = EpayOrderQuery::query((array) $payment->config, (string) $refund->callback_no);
        if ($result['outcome'] === EpayOrderQuery::ERROR) {
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)] ?? 60);
            } else {
                Log::warning('[refund] 查不到接口单号，放弃', ['refund_no' => $refund->refund_no, 'msg' => $result['msg']]);
            }
            return;
        }
        $apiTradeNo = $result['outcome'] === EpayOrderQuery::FOUND ? $result['api_trade_no'] : null;
        if ($apiTradeNo === null) {
            Log::info('[refund] 网关没有给出接口单号', ['refund_no' => $refund->refund_no, 'outcome' => $result['outcome'], 'msg' => $result['msg']]);
            return;
        }

        DB::transaction(function () use ($apiTradeNo) {
            $locked = RefundRequest::lockForUpdate()->find($this->refundId);
            if (!$locked || $locked->api_trade_no) {
                return;
            }
            $locked->api_trade_no = $apiTradeNo;
            // 卡片已经发到群里的话，机器人下一轮会把接口单号补上
            $locked->touchCard();
            $locked->save();
        });
    }
}
