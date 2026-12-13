<?php

namespace App\Console\Commands;

use App\Jobs\SendBillingMailJob;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Refund\RefundEligibility;
use App\Services\Refund\RefundSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 给单张订单放宽自助退款的申请截止时间（docs/self-service-refund.md「给单张订单延期」）。
 *
 * 典型用法：用户在时间窗内申请过、被支付商在群里退回（比如传了微信码），等能重新提交时已经过了时间窗。
 * 延期后用户在「我的订单」里照常重新提交（换收款码），走正式的退款流程，退款完成不会被退款回查当成
 * 绕过系统的退款。其他条件（流量上限、次数、之后没有新订单……）照常检查，延期只放宽时间。
 *
 *   php artisan refund:extend <订单号> --hours=24          从现在起再给 24 小时
 *   php artisan refund:extend <订单号> --hours=24 --mail   同时给用户发「请重新上传收款码」邮件
 *   php artisan refund:extend <订单号> --clear             撤掉延期，回到付款时间 + 时间窗
 */
class ExtendRefundDeadline extends Command
{
    protected $signature = 'refund:extend
        {trade_no : 订单号（v2_order.trade_no）}
        {--hours= : 从现在起延长多少小时（1–720）}
        {--clear : 撤掉这张订单的延期}
        {--mail : 延期后，若上一张退款单是可重新申请的拒绝（收款码无效 / 支付商退回），给用户发「请重新上传收款码」邮件}';

    protected $description = '给单张订单延长自助退款的申请截止时间（或撤掉延期）';

    public function handle(): int
    {
        $order = Order::where('trade_no', (string) $this->argument('trade_no'))->first();
        if (!$order) {
            $this->error('没有这个订单号');
            return self::FAILURE;
        }
        if ((int) ($order->paid_at ?? 0) <= 0) {
            $this->error('这张订单没有付款时间，不能延期');
            return self::FAILURE;
        }

        $clear = (bool) $this->option('clear');
        $hours = $this->option('hours');
        if ($clear === ($hours !== null)) {
            $this->error('--hours 和 --clear 要给且只给一个');
            return self::FAILURE;
        }

        $before = $order->refund_extended_until;
        if ($clear) {
            $until = null;
        } else {
            if (!ctype_digit((string) $hours) || (int) $hours < 1 || (int) $hours > 720) {
                $this->error('--hours 要是 1 到 720 的整数');
                return self::FAILURE;
            }
            $until = time() + (int) $hours * 3600;
        }
        Order::whereKey($order->id)->update(['refund_extended_until' => $until]);
        $order->refresh();

        Log::info('[refund] 订单退款延期', [
            'trade_no' => $order->trade_no,
            'user_id' => $order->user_id,
            'before' => $before,
            'after' => $until,
        ]);

        $settings = RefundSettings::fromSettings();
        $deadline = RefundEligibility::deadlineFor($order, $settings);
        $this->info(sprintf(
            '%s：申请截止时间现在是 %s%s',
            $order->trade_no,
            $deadline ? date('Y-m-d H:i:s', $deadline) : '-',
            $until === null ? '（付款时间 + 时间窗，没有延期）' : ''
        ));

        $user = User::find($order->user_id);
        if ($user) {
            $check = RefundEligibility::check($user, $order, $settings);
            $this->line($check['eligible']
                ? '现在可以申请退款'
                : '现在仍不能申请退款，原因：' . $check['reason']);
        }

        if ($this->option('mail')) {
            if ($clear) {
                $this->warn('撤掉延期时不发邮件');
                return self::SUCCESS;
            }
            $last = RefundRequest::where('order_id', $order->id)->orderByDesc('id')->first();
            if (!$last || !$last->allowsResubmit()) {
                $this->warn('这张订单没有可重新申请的退款单（收款码无效 / 支付商退回），没发邮件');
                return self::SUCCESS;
            }
            SendBillingMailJob::dispatchRefund($last, SendBillingMailJob::REFUND_REJECTED);
            $this->info('已发「请重新上传收款码」邮件（' . $last->refund_no . '）');
        }

        return self::SUCCESS;
    }
}
