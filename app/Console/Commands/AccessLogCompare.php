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
 * 标准见 AccessStatCompare。
 *
 *   php artisan access-log:compare --date=2026-12-15
 *   php artisan access-log:compare --date=2026-12-15 --file=/storage/access-stat-rs/2026-12-15.json.gz
 */
class AccessLogCompare extends Command
{
    protected $signature = 'access-log:compare
        {--date= : 对比哪一天（Y-m-d）}
        {--file= : 影子结果文件，默认是状态目录下 shadow/<日期>.json.gz}
        {--json : 输出完整的对比结果（JSON）}';
    protected $description = '访问分析：生产表和增量汇总的影子结果逐表对比';

    public function handle(AccessStatStateStore $store): int
    {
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

        $production = [];
        foreach (AccessStatRollup::TABLES as $key => $table) {
            $production[$key] = DB::table($table)->where('dt', $dt)->get()->map(fn($row) => (array) $row)->all();
        }
        $state = DB::table('v2_access_stat_rollup')->where('dt', $dt)->first();
        $result = AccessStatCompare::compare($production, $shadow['tables']);

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            return $result['pass'] ? self::SUCCESS : self::FAILURE;
        }

        $this->line(sprintf(
            '%s　生产：%s 个批次、%s 行，%s 秒算完　影子：%s 个批次、%s 行（%s）',
            $dt,
            $state->files ?? '—', $state->records ?? '—', isset($state->took_ms) ? round($state->took_ms / 1000, 1) : '—',
            $shadow['files'] ?? '—', $shadow['records'] ?? '—', $path
        ));
        if ($state !== null && (int) $state->max_file_id !== (int) ($shadow['max_file_id'] ?? 0)) {
            $this->warn('两边算到的批次不一样（最大批次号 ' . $state->max_file_id . ' / ' . ($shadow['max_file_id'] ?? '—') . '）：当天还在进数时差一点是正常的，定稿的日子才该完全一致');
        }
        foreach ($result['tables'] as $table => $r) {
            $this->line('');
            $this->line(sprintf(
                '%s %s：生产 %d 行 / 影子 %d 行；只在生产 %d、只在影子 %d、数值不同 %d%s',
                $r['pass'] ? '✓' : '✗', $table, $r['rows_a'], $r['rows_b'], $r['only_a'], $r['only_b'], $r['differ'],
                $r['rounding'] > 0 ? "（另有 {$r['rounding']} 行只是 seconds 差 1 秒的舍入）" : ''
            ));
            if (isset($r['top'])) {
                $this->line(sprintf('  头部：%d 组里 %d 组的前几名不是同一批', $r['top']['groups'], $r['top']['groups_differ']));
                foreach ($r['top']['samples'] as $s) {
                    $this->line('    ' . $s['group'] . '：只在生产 [' . implode(', ', $s['only_a']) . ']，只在影子 [' . implode(', ', $s['only_b']) . ']');
                }
            }
            foreach ($r['sums'] as $column => $s) {
                $this->line(sprintf('  合计 %s：%s → %s（差 %s）', $column, number_format($s['a']), number_format($s['b']), number_format($s['diff'])));
            }
            foreach ($r['samples'] as $s) {
                if (isset($s['only'])) {
                    $this->line('  · ' . $s['key'] . '：只在' . ($s['only'] === 'a' ? '生产' : '影子'));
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
