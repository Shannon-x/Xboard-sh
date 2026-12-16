<?php

namespace App\Console\Commands;

use App\Services\AccessLog\AccessLogConfig;
use App\Services\AccessStat\AccessStatIncremental;
use App\Services\AccessStat\AccessStatRollup;
use App\Services\AccessStat\SiteClassifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * 访问分析的每日汇总（见 AccessStatRollup）。Kernel 每 15 分钟跑一次，按 ACCESS_STAT_MODE：
 * - full / shadow：只重算有新批次的日期；当天的数据多了、重算一遍要好几分钟以后，会隔几轮才算一次
 *   （AccessStatRollup::REFRESH_FACTOR）。shadow 时增量另由 access-log:rollup-shadow 跑。
 * - incremental：增量汇总（AccessStatIncremental），每轮只下载、只喂新批次。状态目录用不了时退回整天重算并以失败退出。
 *
 * 补算以前的日子：access-log:rollup --from=2026-12-04 --to=2026-12-09（指定日期时不管有没有新批次，
 * 都用整天重算写生产表，哪种模式都一样）。
 * 增量从头算一天：access-log:rollup --date=2026-12-15 --rebuild（删掉这天的增量状态再算；incremental 模式写生产表，
 * 其他模式只写影子结果，供 access-log:compare 对比）。
 */
class AccessLogRollup extends Command
{
    protected $signature = 'access-log:rollup
        {--date= : 只算这一天（Y-m-d）}
        {--from= : 补算的起始日期（Y-m-d）}
        {--to= : 补算的结束日期（Y-m-d，默认今天）}
        {--rebuild : 用增量汇总把指定日期从头算一遍（删掉这天的增量状态）；incremental 模式写生产表，否则只写影子结果}';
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

        $mode = AccessStatRollup::mode();
        if ($this->option('rebuild')) {
            if ($dates === null) {
                $this->error('--rebuild 要配合 --date 或 --from 指定日期');
                return self::FAILURE;
            }
            $target = $mode === 'incremental' ? AccessStatIncremental::TARGET_TABLES : AccessStatIncremental::TARGET_SHADOW;
            return self::runIncremental($this, $dates, $target, PHP_INT_MAX, true);
        }
        if ($dates === null && $mode === 'incremental') {
            $engine = app(AccessStatIncremental::class);
            if ($engine->store()->writable()) {
                return self::runIncremental($this, null, AccessStatIncremental::TARGET_TABLES, time() + AccessStatRollup::BUDGET);
            }
            // 状态目录没挂上：先用整天重算顶着，后台的数照常更新；以失败退出，连续几次巡检会提醒
            $message = '访问分析：ACCESS_STAT_MODE=incremental 但状态目录 ' . $engine->store()->base() . ' 用不了，这一轮退回整天重算';
            $this->error($message);
            Log::error($message);
            $this->runFull(null);
            return self::FAILURE;
        }

        $this->runFull($dates);
        return self::SUCCESS;
    }

    /** @param string[]|null $dates */
    private function runFull(?array $dates): void
    {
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
    }

    /**
     * 跑一轮增量汇总并打印每天的结果（定时的增量、影子、手动 --rebuild 共用）。
     *
     * @param string[]|null $dates null = 有新批次的日期
     */
    public static function runIncremental(Command $command, ?array $dates, string $target, int $deadline, bool $rebuild = false): int
    {
        $engine = app(AccessStatIncremental::class);
        $done = $engine->run($dates ?? $engine->pending($target), $target, $deadline, $rebuild);
        if ($done === null) {
            $command->line('另一轮增量汇总还在跑，跳过');
            return self::SUCCESS;
        }
        foreach ($done as $dt => $r) {
            $command->line(sprintf(
                '%s：%s新批次 %d 个（共 %d 个），%d 行，读不到 %d 段，待重试 %d 个，下载 %.1f MB，状态写入 %.1f MB，用时 %.1f 秒，内存峰值 %d MB%s',
                $dt, !empty($r['rebuilt']) ? '状态坏了、已从头重算；' : '', $r['new_files'], $r['files'], $r['records'], $r['unreadable'], $r['retry'],
                $r['downloaded_bytes'] / 1048576, $r['state_bytes'] / 1048576, $r['took_ms'] / 1000, $r['peak_mb'],
                $target === AccessStatIncremental::TARGET_SHADOW ? '（影子：' . $engine->store()->shadowPath($dt) . '）' : ''
            ));
        }
        if ($done === []) {
            $command->line('没有要算的日期');
        }
        return self::SUCCESS;
    }
}
