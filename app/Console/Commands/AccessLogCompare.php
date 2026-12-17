<?php

namespace App\Console\Commands;

use App\Services\AccessStat\AccessStatCompare;
use App\Services\AccessStat\AccessStatRollup;
use App\Services\AccessStat\AccessStatStateStore;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 把生产表里某一天的汇总（整天重算的结果）和影子结果（增量汇总写的 JSON）逐表逐行对比，打印每张表的行数差、
 * 各数值列合计的差额、前几十条差异行。day / hour / user 完全一致、rank / site_user 头部一致算通过（退出码 0），
 * 标准见 AccessStatCompare。--base 给另一份影子结果时，两份文件互相比（Rust 试验版 vs 面板的增量汇总）。
 *
 *   php artisan access-log:compare --date=2026-12-15
 *   php artisan access-log:compare --date=2026-12-15 --file=/storage/access-stat-rs/shadow/2026-12-15.json.gz
 *   php artisan access-log:compare --date=2026-12-15 --base=/storage/access-stat/shadow/2026-12-15.json.gz \
 *       --file=/storage/access-stat-rs/shadow/2026-12-15.json.gz
 */
class AccessLogCompare extends Command
{
    protected $signature = 'access-log:compare
        {--date= : 对比哪一天（Y-m-d）}
        {--file= : 影子结果文件，默认是状态目录下 shadow/<日期>.json.gz}
        {--base= : 拿这份影子结果当基准（不读生产表），例如面板增量汇总的结果，用来和 Rust 试验版的对比}
        {--json : 输出完整的对比结果（JSON）}';
    protected $description = '访问分析：生产表和增量汇总的影子结果逐表对比';

    public function handle(AccessStatStateStore $store): int
    {
        // 生产表和影子结果两份都要读进内存（12-15 那天：排行 5.9 万行、站点×用户 6.7 万行），
        // 命令行默认 128 MB 不够，线上第一次比对就超了。和 access-log:rollup 一样放宽到 1 GB
        @ini_set('memory_limit', '1024M');
        if (!$this->option('date')) {
            $this->error('要用 --date 指定日期');
            return self::FAILURE;
        }
        $dt = Carbon::parse((string) $this->option('date'))->format('Y-m-d');
        $path = (string) ($this->option('file') ?: $store->shadowPath($dt));
        $shadow = AccessStatStateStore::readShadowFile($path);
        if ($shadow === null || !is_array($shadow['tables'] ?? null)) {
            $this->error("读不到影子结果 {$path}（先在 shadow 模式下跑一轮，或 access-log:rollup --date={$dt} --rebuild）");
            return self::FAILURE;
        }
        if (($shadow['dt'] ?? $dt) !== $dt) {
            $this->error("影子结果是 {$shadow['dt']} 的，不是 {$dt}");
            return self::FAILURE;
        }

        $basePath = (string) $this->option('base');
        if ($basePath !== '') {
            $base = AccessStatStateStore::readShadowFile($basePath);
            if ($base === null || !is_array($base['tables'] ?? null) || ($base['dt'] ?? $dt) !== $dt) {
                $this->error("读不到 {$dt} 的基准结果 {$basePath}");
                return self::FAILURE;
            }
            $production = $base['tables'];
            $state = (object) [
                'files' => $base['files'] ?? null,
                'records' => $base['records'] ?? null,
                'took_ms' => $base['took_ms'] ?? null,
                'max_file_id' => $base['max_file_id'] ?? null,
            ];
            $a = '基准';
        } else {
            $production = [];
            foreach (AccessStatRollup::TABLES as $key => $table) {
                $production[$key] = DB::table($table)->where('dt', $dt)->get()->map(fn($row) => (array) $row)->all();
            }
            $state = DB::table('v2_access_stat_rollup')->where('dt', $dt)->first();
            $a = '生产';
        }
        $result = AccessStatCompare::compare($production, $shadow['tables']);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            return $result['pass'] ? self::SUCCESS : self::FAILURE;
        }

        $this->line(sprintf(
            '%s　%s：%s 个批次、%s 行，%s 秒算完　影子：%s 个批次、%s 行（%s）',
            $dt, $a,
            $state->files ?? '—', $state->records ?? '—', isset($state->took_ms) ? round($state->took_ms / 1000, 1) : '—',
            $shadow['files'] ?? '—', $shadow['records'] ?? '—', $path
        ));
        if (isset($state->max_file_id) && (int) $state->max_file_id !== (int) ($shadow['max_file_id'] ?? 0)) {
            $this->warn('两边算到的批次不一样（最大批次号 ' . $state->max_file_id . ' / ' . ($shadow['max_file_id'] ?? '—') . '）：当天还在进数时差一点是正常的，定稿的日子才该完全一致');
        }
        foreach ($result['tables'] as $table => $r) {
            $this->line('');
            $this->line(sprintf(
                '%s %s：%s %d 行 / 影子 %d 行；只在%s %d、只在影子 %d、数值不同 %d%s',
                $r['pass'] ? '✓' : '✗', $table, $a, $r['rows_a'], $r['rows_b'], $a, $r['only_a'], $r['only_b'], $r['differ'],
                $r['rounding'] > 0 ? "（另有 {$r['rounding']} 行只是 seconds 差 1 秒的舍入）" : ''
            ));
            if (isset($r['top'])) {
                $this->line(sprintf('  头部：%d 组里 %d 组的前几名不是同一批', $r['top']['groups'], $r['top']['groups_differ']));
                foreach ($r['top']['samples'] as $s) {
                    $this->line('    ' . $s['group'] . "：只在{$a} [" . implode(', ', $s['only_a']) . ']，只在影子 [' . implode(', ', $s['only_b']) . ']');
                }
            }
            foreach ($r['sums'] as $column => $s) {
                $this->line(sprintf('  合计 %s：%s → %s（差 %s）', $column, number_format($s['a']), number_format($s['b']), number_format($s['diff'])));
            }
            foreach ($r['samples'] as $s) {
                if (isset($s['only'])) {
                    $this->line('  · ' . $s['key'] . '：只在' . ($s['only'] === 'a' ? $a : '影子'));
                    continue;
                }
                $parts = [];
                foreach ($s['columns'] as $column => [$x, $y]) {
                    $parts[] = $column . ' ' . self::show($x) . ' → ' . self::show($y);
                }
                $this->line('  · ' . $s['key'] . '：' . implode('，', $parts));
            }
        }
        $this->line('');
        $this->line($result['pass'] ? '结论：通过' : '结论：没通过（day / hour / user 要完全一致，rank / site_user 头部要一致）');
        return $result['pass'] ? self::SUCCESS : self::FAILURE;
    }

    private static function show(mixed $value): string
    {
        $text = is_scalar($value) || $value === null ? var_export($value, true) : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        return mb_strlen($text) > 80 ? mb_substr($text, 0, 77) . '…' : $text;
    }
}
