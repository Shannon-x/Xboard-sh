<?php

namespace App\Console\Commands;

use App\Services\AccessLog\AccessLogConfig;
use App\Services\AccessStat\AccessStatRollup;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * 访问分析的每日汇总（见 AccessStatRollup）。Kernel 每 15 分钟跑一次，只重算有新批次的日期。
 *
 * 补算以前的日子：access-log:rollup --from=2026-12-04 --to=2026-12-09（指定日期时不管有没有新批次，都重算）。
 */
class AccessLogRollup extends Command
{
    protected $signature = 'access-log:rollup
        {--date= : 只算这一天（Y-m-d）}
        {--from= : 补算的起始日期（Y-m-d）}
        {--to= : 补算的结束日期（Y-m-d，默认今天）}';
    protected $description = '访问分析：把有新批次的日期按天汇总（站点、服务、节点、出站、端口、时段、用户、来源网段）';

    public function handle(): int
    {
        $config = AccessLogConfig::fromSettings();
        if (!$config->storageConfigured()) {
            $this->line('访问记录的存储没有配置，跳过');
            return self::SUCCESS;
        }
        // 一天的去重集合都在内存里，几十万行要几百 MB；放宽到 1 GB，不影响 web 进程
        @ini_set('memory_limit', '1024M');

        $dates = null;
        if ($this->option('date')) {
            $dates = [Carbon::parse((string) $this->option('date'))->format('Y-m-d')];
        } elseif ($this->option('from')) {
            $from = Carbon::parse((string) $this->option('from'))->startOfDay();
            $to = $this->option('to') ? Carbon::parse((string) $this->option('to'))->startOfDay() : today();
            if ($from->gt($to) || $from->diffInDays($to) > 400) {
                $this->error('日期范围不对（最多 400 天）');
                return self::FAILURE;
            }
            $dates = [];
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $dates[] = $day->format('Y-m-d');
            }
        }

        $rollup = app(AccessStatRollup::class);
        // 手动补算不限时；定时任务每轮最多跑 BUDGET 秒，没算完的下一轮接着算
        $deadline = $dates === null ? time() + AccessStatRollup::BUDGET : PHP_INT_MAX;
        $done = $rollup->run($dates, $deadline);
        foreach ($done as $dt => $r) {
            $this->line(sprintf('%s：%d 个批次，%d 行，读不到 %d 段，用时 %.1f 秒', $dt, $r['files'], $r['records'], $r['unreadable'], $r['took_ms'] / 1000));
        }
        if ($done === []) {
            $this->line('没有要重算的日期');
        }
        return self::SUCCESS;
    }
}
