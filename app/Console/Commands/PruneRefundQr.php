<?php

namespace App\Console\Commands;

use App\Services\Refund\RefundQrRetention;
use Illuminate\Console\Command;

/**
 * 删掉用不着的退款收款码（规则见 RefundQrRetention）。每天 03:45 跑。
 */
class PruneRefundQr extends Command
{
    protected $signature = 'refund:prune-qr {--dry-run : 只统计不删除}';

    protected $description = '删除退款已结束（过了保留期）、用户撤销、账号已注销的退款收款码';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = RefundQrRetention::prune(time(), $dryRun);
        $this->info(sprintf(
            '%s删除收款码 %d 张（已退款 / 已拒绝的保留 %d 天）%s',
            $dryRun ? '[dry-run] ' : '',
            $result['purged'],
            RefundQrRetention::retentionDays(),
            $result['failed'] > 0 ? "，{$result['failed']} 张没删掉，明天再试" : ''
        ));
        // 删不掉的（桶连不上）明天自动再删，不算任务失败；一直删不掉会在日志里每天留警告
        return self::SUCCESS;
    }
}
