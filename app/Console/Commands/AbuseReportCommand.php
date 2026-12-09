<?php

namespace App\Console\Commands;

use App\Services\Abuse\AbuseReport;
use App\Services\Abuse\AbuseRule;
use Illuminate\Console\Command;

/** 试算：各条判定在阈值的几个倍数上各会命中多少用户（见 AbuseReport），调阈值前先看这张表。 */
class AbuseReportCommand extends Command
{
    protected $signature = 'abuse:report {--days=7 : 看最近几天，最多 7 天}';
    protected $description = '滥用预警试算：按当前阈值的 1/4、1/2、1、2、4 倍各会命中多少用户';

    public function handle(AbuseReport $report): int
    {
        $rows = [];
        foreach ($report->distribution((int) $this->option('days')) as $row) {
            $rows[] = [
                AbuseRule::label($row['rule']),
                $row['label'],
                $row['threshold_text'],
                ...array_values($row['users']),
            ];
        }
        $this->table(
            ['规则', '判定', '当前阈值', ...array_map(static fn($m) => "≥ {$m} 倍", AbuseReport::MULTIPLES)],
            $rows
        );
        $this->line('各列是最近几天里峰值到过该线的用户数。只记录了到过当时阈值 1/4 的用户。');
        return self::SUCCESS;
    }
}
