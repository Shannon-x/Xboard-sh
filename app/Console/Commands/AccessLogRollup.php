<?php

namespace App\Console\Commands;

use App\Services\AccessLog\AccessLogConfig;
use App\Services\AccessStat\AccessStatRollup;
use App\Services\AccessStat\SiteClassifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 访问分析的每日汇总（见 AccessStatRollup）。Kernel 每 15 分钟跑一次，只重算有新批次的日期；
 * 当天的数据多了、重算一遍要好几分钟以后，会隔几轮才算一次（AccessStatRollup::REFRESH_FACTOR）。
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

        if (app(SiteClassifier::class)->knownServices() === 0) {
            // 不中断：站点、节点、用户的排行不靠它。但要说出来，不然「服务」那一栏会悄悄地全是未归类
            $message = '访问分析：服务对照表 ' . SiteClassifier::servicesPath() . ' 没有读到，「服务」排行会全部是未归类';
            $this->warn($message);
            Log::warning($message);
        }

        $rollup = app(AccessStatRollup::class);
        // 手动补算不限时；定时任务每轮最多跑 BUDGET 秒，没算完的下一轮接着算
        $deadline = $dates === null ? time() + AccessStatRollup::BUDGET : PHP_INT_MAX;
        $done = $rollup->run($dates, $deadline);
        foreach ($done as $dt => $r) {
            $this->line(sprintf(
                '%s：%d 个批次，%d 行，读不到 %d 段，用时 %.1f 秒，内存峰值 %d MB',
                $dt, $r['files'], $r['records'], $r['unreadable'], $r['took_ms'] / 1000, $r['peak_mb']
            ));
        }
        if ($done === []) {
            $this->line('没有要重算的日期');
        }
        return self::SUCCESS;
    }
}
