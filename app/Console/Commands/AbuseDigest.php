<?php

namespace App\Console\Commands;

use App\Services\Abuse\AbuseConfig;
use App\Services\Abuse\AbuseNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * 滥用预警每日邮件（见 AbuseNotifier::digest）。
 *
 * 做法照支付异常日报：Kernel 从 9:00 起每 15 分钟带 --once-per-day 跑一次，当天发过就跳过，
 * 没发过就从上一封起汇总（最多 72 小时）。这段时间没有新预警就不发，但同样记为今天已处理。
 */
class AbuseDigest extends Command
{
    protected $signature = 'abuse:digest
        {--hours=24 : 汇总最近多少小时}
        {--dry-run : 只输出，不发邮件}
        {--once-per-day : 当天已发过就跳过；没发过则从上一封起汇总（最多 72 小时）}';

    protected $description = '滥用预警每日邮件：这段时间新增的预警，按规则分组';

    public const LAST_SENT_KEY = 'abuse_digest:last_sent_at';

    public function handle(AbuseNotifier $notifier): int
    {
        $config = AbuseConfig::fromSettings();
        $dryRun = (bool) $this->option('dry-run');
        if (!$dryRun && (!$config->enable || !$config->notifyEmail)) {
            $this->line('滥用预警或它的邮件通知没有打开');
            return self::SUCCESS;
        }
        $until = now()->getTimestamp();
        $since = $until - max(1, (int) $this->option('hours')) * 3600;
        if ($this->option('once-per-day')) {
            $last = (int) Cache::get(self::LAST_SENT_KEY, 0);
            if ($last > 0 && date('Y-m-d', $last) === date('Y-m-d', $until)) {
                $this->line('今天已经发过，跳过');
                return self::SUCCESS;
            }
            if ($last > 0) {
                $since = max($until - 72 * 3600, min($since, $last));
            }
        }
        if ($dryRun) {
            $built = $notifier->digest($since, $until);
            $this->line($built['subject']);
            $this->line($built['content']);
            $this->line('收件人：' . implode(', ', $notifier->recipients($config)));
            return self::SUCCESS;
        }
        $sent = $notifier->sendDigest($config, $since, $until);
        Cache::forever(self::LAST_SENT_KEY, $until);
        $this->info($sent > 0 ? "已发给 {$sent} 个收件人" : '这段时间没有新预警，不发');
        return self::SUCCESS;
    }
}
