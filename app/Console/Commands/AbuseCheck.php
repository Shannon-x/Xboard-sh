<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Abuse\AbuseAlertPresenter;
use App\Services\Abuse\AbuseHit;
use App\Services\Abuse\AbuseMonitor;
use App\Services\Abuse\AbuseRule;
use Illuminate\Console\Command;

/**
 * 滥用预警的一轮检查（见 AbuseMonitor）。Kernel 每 5 分钟跑一次；后台没开预警时直接返回。
 *
 * --dry-run：照常扫描和判定，把会命中的列出来，但不写预警、不发通知；预警没开时也能跑。
 */
class AbuseCheck extends Command
{
    protected $signature = 'abuse:check {--dry-run : 只列出会命中的，不写预警、不通知}';
    protected $description = '滥用预警：扫描新到的访问记录，判定账号共享、流量异常、扫描、垃圾邮件、P2P 和高频连接';

    public function handle(AbuseMonitor $monitor): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $monitor->run($dryRun);
        if (!$result['enabled'] && !$dryRun) {
            $this->line('滥用预警没有打开（后台设置 abuse_enable）');
            return self::SUCCESS;
        }
        $this->line(sprintf(
            '扫了 %d 个批次（读不到 %d 个，还剩 %d 个没扫），命中 %d 条，新建预警 %d 条，推送 %d 条',
            $result['files'], $result['unreadable'], $result['backlog'], count($result['hits']), $result['created'], $result['notified']
        ));
        if ($dryRun && $result['hits'] !== []) {
            $emails = User::query()->whereIn('id', array_unique(array_map(static fn(AbuseHit $h) => $h->userId, $result['hits'])))->pluck('email', 'id');
            $this->table(['用户', '规则', '判定'], array_map(static fn(AbuseHit $h) => [
                "#{$h->userId} " . ($emails[$h->userId] ?? ''),
                AbuseRule::label($h->rule()),
                AbuseAlertPresenter::metricLine($h->metric, $h->value, $h->threshold),
            ], $result['hits']));
        }
        return self::SUCCESS;
    }
}
