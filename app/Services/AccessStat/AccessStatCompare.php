<?php

namespace App\Services\AccessStat;

/**
 * 两份同一天的汇总结果逐表逐行对比（access-log:compare：生产表 vs 增量的影子结果；以后 Rust 版的输出也用它）。
 *
 * 通过标准（docs/access-stat.md「增量汇总」）：
 * - day / hour / user 三张表必须完全一致：连接数、上下行、记录数、去重人数都一样。唯一放过的是 seconds
 *   （连接总时长）差 1 秒：它是浮点数累加后取整，喂的顺序不同时可能差这一点。
 * - rank、site_user 只要求头部一致：每个排行（类型 × 节点）流量前 TOP_N 名是同一批，每个站点的前 TOP_USERS 名用户
 *   是同一批。长尾（「(other)」那一行和它附近）允许有差别：站点 × 用户组合超过 150 万时提前把小站点并进「其他」，
 *   这一步和喂的顺序有关；差多少照样列出来给人看。
 */
final class AccessStatCompare
{
    public const TOP_N = 20;
    public const TOP_USERS = 5;
    public const STRICT = ['day', 'hour', 'user'];
    private const SAMPLES = 30;

    private const KEYS = [
        'day' => ['node_type', 'node_id'],
        'hour' => ['hour', 'node_type', 'node_id'],
        'user' => ['user_id'],
        'rank' => ['kind', 'node_type', 'node_id', 'name'],
        'site_user' => ['site', 'user_id'],
    ];
    private const JSON = ['durations', 'extra', 'hour_bytes'];
    private const TEXT = ['label'];
    /** 浮点累加后取整的列，差 1 算舍入 */
    private const ROUNDED = ['seconds'];

    /**
     * @param array<string,iterable<array<string,mixed>|object>> $a 基准（生产表）
     * @param array<string,iterable<array<string,mixed>|object>> $b 对比（影子）
     * @return array{pass:bool,tables:array<string,array<string,mixed>>}
     */
    public static function compare(array $a, array $b): array
    {
        $tables = [];
        $pass = true;
        foreach (self::KEYS as $table => $keyColumns) {
            $left = self::index($a[$table] ?? [], $keyColumns);
            $right = self::index($b[$table] ?? [], $keyColumns);
            $report = self::diffTable($table, $left, $right);
            if ($table === 'rank') {
                $report['top'] = self::topDiff($left, $right, ['kind', 'node_type', 'node_id'], 'name', self::TOP_N);
            } elseif ($table === 'site_user') {
                $report['top'] = self::topDiff($left, $right, ['site'], 'user_id', self::TOP_USERS);
            }
            $report['pass'] = in_array($table, self::STRICT, true)
                ? $report['only_a'] === 0 && $report['only_b'] === 0 && $report['differ'] === 0
                : $report['top']['groups_differ'] === 0;
            $pass = $pass && $report['pass'];
            $tables[$table] = $report;
        }
        return ['pass' => $pass, 'tables' => $tables];
    }

    /**
     * @param iterable<array<string,mixed>|object> $rows
     * @param string[] $keyColumns
     * @return array<string,array<string,mixed>>
     */
    private static function index(iterable $rows, array $keyColumns): array
    {
        $out = [];
        foreach ($rows as $row) {
            $row = self::normalize((array) $row);
            $key = implode("\x1f", array_map(static fn(string $c) => (string) ($row[$c] ?? ''), $keyColumns));
            $out[$key] = $row;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function normalize(array $row): array
    {
        unset($row['id'], $row['dt']);
        foreach ($row as $column => $value) {
            if (in_array($column, self::JSON, true)) {
                $decoded = is_string($value) ? json_decode($value, true) : $value;
                $row[$column] = self::canonical($decoded);
            } elseif (in_array($column, self::TEXT, true)) {
                $row[$column] = $value === null || $value === '' ? null : (string) $value;
            } elseif (is_string($value) && preg_match('/^-?\d+$/', $value)) {
                $row[$column] = (int) $value;
            }
        }
        return $row;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        return array_map([self::class, 'canonical'], $value);
    }

    /**
     * @param array<string,array<string,mixed>> $left
     * @param array<string,array<string,mixed>> $right
     * @return array<string,mixed>
     */
    private static function diffTable(string $table, array $left, array $right): array
    {
        $onlyA = array_diff_key($left, $right);
        $onlyB = array_diff_key($right, $left);
        $differ = 0;
        $rounding = 0;
        $samples = [];
        $sums = [];
        foreach ([[$left, 'a'], [$right, 'b']] as [$rows, $side]) {
            foreach ($rows as $row) {
                foreach ($row as $column => $value) {
                    if (is_int($value) && !in_array($column, self::KEYS[$table], true)) {
                        $sums[$column][$side] = ($sums[$column][$side] ?? 0) + $value;
                    }
                }
            }
        }
        foreach (array_intersect_key($left, $right) as $key => $row) {
            $other = $right[$key];
            $columns = [];
            $rounded = false;
            foreach (array_unique([...array_keys($row), ...array_keys($other)]) as $column) {
                $x = $row[$column] ?? null;
                $y = $other[$column] ?? null;
                if ($x === $y) {
                    continue;
                }
                if (in_array($column, self::ROUNDED, true) && is_int($x) && is_int($y) && abs($x - $y) <= 1) {
                    $rounded = true;
                    continue;
                }
                $columns[$column] = [$x, $y];
            }
            if ($columns !== []) {
                $differ++;
                if (count($samples) < self::SAMPLES) {
                    $samples[] = ['key' => str_replace("\x1f", ' / ', (string) $key), 'columns' => $columns];
                }
            } elseif ($rounded) {
                $rounding++;
            }
        }
        $sumDiff = [];
        foreach ($sums as $column => $v) {
            $d = ($v['b'] ?? 0) - ($v['a'] ?? 0);
            if ($d !== 0) {
                $sumDiff[$column] = ['a' => $v['a'] ?? 0, 'b' => $v['b'] ?? 0, 'diff' => $d];
            }
        }
        foreach (array_slice($onlyA, 0, self::SAMPLES - min(self::SAMPLES, count($samples)), true) as $key => $ignored) {
            $samples[] = ['key' => str_replace("\x1f", ' / ', (string) $key), 'only' => 'a'];
        }
        foreach (array_slice($onlyB, 0, max(0, self::SAMPLES - count($samples)), true) as $key => $ignored) {
            $samples[] = ['key' => str_replace("\x1f", ' / ', (string) $key), 'only' => 'b'];
        }
        return [
            'rows_a' => count($left),
            'rows_b' => count($right),
            'only_a' => count($onlyA),
            'only_b' => count($onlyB),
            'differ' => $differ,
            'rounding' => $rounding,
            'sums' => $sumDiff,
            'samples' => $samples,
        ];
    }

    /**
     * 每组（排行 / 站点）按流量取前 $n 名，两边是不是同一批。
     *
     * @param array<string,array<string,mixed>> $left
     * @param array<string,array<string,mixed>> $right
     * @param string[] $groupColumns
     * @return array{groups:int,groups_differ:int,samples:list<array<string,mixed>>}
     */
    private static function topDiff(array $left, array $right, array $groupColumns, string $member, int $n): array
    {
        $tops = [];
        foreach ([[$left, 'a'], [$right, 'b']] as [$rows, $side]) {
            $groups = [];
            foreach ($rows as $row) {
                if (($row['name'] ?? null) === AccessStatAccumulator::OTHER) {
                    continue;
                }
                $group = implode(' / ', array_map(static fn(string $c) => (string) ($row[$c] ?? ''), $groupColumns));
                $score = isset($row['bytes']) ? (int) $row['bytes'] : (int) ($row['up'] ?? 0) + (int) ($row['down'] ?? 0);
                $groups[$group][] = [$score, (int) ($row['users'] ?? 0), (string) $row[$member]];
            }
            foreach ($groups as $group => $members) {
                usort($members, static fn(array $x, array $y) => [$y[0], $y[1], $x[2]] <=> [$x[0], $x[1], $y[2]]);
                $tops[$group][$side] = array_column(array_slice($members, 0, $n), 2);
            }
        }
        $differ = 0;
        $samples = [];
        foreach ($tops as $group => $sides) {
            $a = $sides['a'] ?? [];
            $b = $sides['b'] ?? [];
            $missing = array_values(array_diff($a, $b));
            $extra = array_values(array_diff($b, $a));
            if ($missing !== [] || $extra !== []) {
                $differ++;
                if (count($samples) < self::SAMPLES) {
                    $samples[] = ['group' => $group, 'only_a' => $missing, 'only_b' => $extra];
                }
            }
        }
        return ['groups' => count($tops), 'groups_differ' => $differ, 'samples' => $samples];
    }
}
