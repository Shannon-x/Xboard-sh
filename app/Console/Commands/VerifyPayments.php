<?php

namespace App\Console\Commands;

use App\Services\PaymentVerificationService;
use App\Services\Unpaid\UnpaidOrderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 付款事后核验：向支付网关复核已付订单 / 充值单（见 PaymentVerificationService）。
 * 网关两次都说没付过款的，退回开通前；退回之后钱到了的，重新开通（UnpaidOrderService）。
 * Kernel 每 5 分钟跑一次，不碰回调与开通路径。
 * 首次上线可加 --backfill-days 回填最近若干天（网关约保留 60 天）。
 */
class VerifyPayments extends Command
{
    protected $signature = 'payment:verify
        {--limit=100 : 单次最多核验多少笔}
        {--backfill-days= : 回填：核验最近 N 天已付的单（默认只看 7 天）}
        {--sleep-ms=200 : 两次网关查询之间的间隔（毫秒）}
        {--max-seconds=0 : 单次最多跑多少秒，0 为不限（积压时按时收尾，剩下的下一轮接着查）}';

    protected $description = '付款事后核验：向支付网关复核已付订单与充值单';

    public function handle(PaymentVerificationService $service, UnpaidOrderService $unpaid): int
    {
        $days = $this->option('backfill-days');
        $window = $days !== null && $days !== '' ? max(1, (int) $days) : PaymentVerificationService::DEFAULT_WINDOW_DAYS;
        $result = $service->run(
            max(1, (int) $this->option('limit')),
            $window,
            max(0, (int) $this->option('sleep-ms')),
            max(0, (int) $this->option('max-seconds'))
        );

        if ($result['checked'] > 0) {
            Log::info('[payment-verification] run', $result);
        }
        $summary = collect($result['verdicts'])->map(fn ($n, $v) => "{$v}={$n}")->implode(' ');
        $this->info("核验 {$result['checked']} 笔" . ($summary !== '' ? "：{$summary}" : ''));

        // 只跟每 5 分钟那一轮走，手动回填（--backfill-days）不带
        if ($days === null || $days === '') {
            $late = $unpaid->recheckReverted(50, max(0, (int) $this->option('sleep-ms')));
            if ($late['checked'] > 0) {
                Log::info('[unpaid] recheck', $late);
                $this->info("已退回的单复查 {$late['checked']} 笔，到账重新开通 {$late['reopened']} 笔");
            }
        }
        return self::SUCCESS;
    }
}
