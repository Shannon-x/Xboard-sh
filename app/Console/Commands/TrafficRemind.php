<?php

namespace App\Console\Commands;

use App\Services\Traffic\TrafficReminderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * 流量提醒（快用完 / 仅剩一点 / 已用完 / 单日用量异常），每 5 分钟一次。
 * 只看最近上报过流量的用户；每天 11:00 以后第一次运行时顺带把最近一天有过流量的人整体判一遍。
 */
class TrafficRemind extends Command
{
    protected $signature = 'traffic:remind
                            {--sweep : 立即把最近一天有过流量的人整体判一遍（忽略今天是否已扫过）}';

    protected $description = '流量提醒：快用完 / 仅剩一点 / 已用完 / 单日用量异常';

    public function handle(): int
    {
        if (!TrafficReminderService::enabled()) {
            // 提醒邮件关着：待检集合清掉，免得一直涨，打开以后从新上报的流量开始算
            try {
                Redis::del(TrafficReminderService::PENDING_KEY);
            } catch (\Throwable) {
            }
            $this->line('邮件提醒功能未启用');
            return self::SUCCESS;
        }

        $service = new TrafficReminderService();
        $stats = $service->runPending();

        $now = time();
        $sweep = null;
        if ($this->option('sweep') || (int) date('G', $now) >= 11) {
            $sweep = $service->sweep($now, (bool) $this->option('sweep'));
        }

        foreach (array_filter([$stats, $sweep]) as $i => $s) {
            $this->line(($i === 0 ? '新上报' : '每日兜底') . '：判定 ' . $s['checked'] . ' 人，快用完 ' . $s['warn']
                . '，仅剩一点 ' . $s['low'] . '，已用完 ' . $s['exhausted'] . '，异常 ' . $s['anomaly'] . '，重新武装 ' . $s['rearmed']);
            if ($s['warn'] + $s['low'] + $s['exhausted'] + $s['anomaly'] > 0) {
                Log::info('[traffic-remind] ' . ($i === 0 ? 'pending' : 'sweep'), $s);
            }
        }
        return self::SUCCESS;
    }
}
