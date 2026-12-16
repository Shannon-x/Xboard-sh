<?php

namespace App\Console\Commands;

use App\Services\AccessLog\AccessLogConfig;
use App\Services\AccessStat\AccessStatIncremental;
use App\Services\AccessStat\AccessStatRollup;
use Illuminate\Console\Command;

/**
 * 增量汇总的影子运行（ACCESS_STAT_MODE=shadow 时 Kernel 每 15 分钟排一次）：整天重算照常写生产表，
 * 这里另跑增量，结果只写成 <状态目录>/shadow/<日期>.json.gz，用 access-log:compare 和生产表逐表对比。
 * 单独一条命令（不是 access-log:rollup 的选项），这样它有自己的锁和巡检记录，也能单独看出每轮耗时。
 */
class AccessLogRollupShadow extends Command
{
    protected $signature = 'access-log:rollup-shadow';
    protected $description = '访问分析：增量汇总的影子运行，只写对比用的 JSON，不碰生产表（ACCESS_STAT_MODE=shadow 时才做事）';

    public function handle(): int
    {
        if (AccessStatRollup::mode() !== 'shadow') {
            $this->line('ACCESS_STAT_MODE 不是 shadow，跳过');
            return self::SUCCESS;
        }
        if (!AccessLogConfig::fromSettings()->storageConfigured()) {
            $this->line('访问记录的存储没有配置，跳过');
            return self::SUCCESS;
        }
        @ini_set('memory_limit', '1024M');
        return AccessLogRollup::runIncremental($this, null, AccessStatIncremental::TARGET_SHADOW, time() + AccessStatRollup::BUDGET);
    }
}
