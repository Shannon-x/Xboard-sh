<?php

namespace App\Console\Commands;

use App\Services\AccountDeletion\AccountDeletionService;
use Illuminate\Console\Command;

/**
 * 自助注销：冷静期满的申请自动执行（匿名化 + 存档），存档保留期满的自动清除（见 AccountDeletionService）。
 * Kernel 每小时跑一次，不需要管理员确认。
 */
class ProcessAccountDeletions extends Command
{
    protected $signature = 'account:process-deletions
        {--limit=100 : 这一次最多执行 / 清除多少笔}
        {--dry-run : 只列出到期的，不动数据}';

    protected $description = '自助注销：冷静期满自动执行注销，存档保留期满自动清除';

    public function handle(AccountDeletionService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->run(time(), (int) $this->option('limit'), $dryRun);

        foreach ($result['skipped'] as $id => $reason) {
            $this->line("跳过注销申请 #{$id}：{$reason}");
        }
        $prefix = $dryRun ? '到期该执行 ' : '已注销 ';
        $this->info($prefix . count($result['completed']) . ' 个账号' . ($result['completed'] ? '：申请 #' . implode(', #', $result['completed']) : ''));
        $prefix = $dryRun ? '到期该清除 ' : '已清除 ';
        $this->info($prefix . count($result['purged']) . ' 份存档' . ($result['purged'] ? '：#' . implode(', #', $result['purged']) : ''));
        return self::SUCCESS;
    }
}
