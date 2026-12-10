<?php

namespace App\Services\AccessStat;

use App\Models\AccessLogFile;
use App\Services\AccessLog\AccessLogStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 访问分析的每日汇总（access-log:rollup，每 15 分钟）。
 *
 * 找出「有新批次」的日期，把那一天的批次从 S3 整个读回来，在内存里汇总（AccessStatAccumulator），
 * 再在一个事务里把这一天的几张汇总表整体替换掉。重算是幂等的：同一天算几遍结果都一样，
 * 迟到的批次（节点断线后补传，面板最多收 8 天前的）只会让那一天再算一遍。
 *
 * 当天会被反复重算（每轮读回当天到目前为止的全部批次）。按现在的量（一天十几 MB 压缩数据）这很便宜，
 * 换来的是每张表都是某一天的完整、准确的结果，去重的用户数、站点数不用估。
 */
final class AccessStatRollup
{
    /** 改了汇总口径就加一，回看窗口里的日期会被重算 */
    public const VERSION = 1;
    /** 每轮看最近几天有没有新批次（面板最多收 8 天前的批次） */
    public const LOOKBACK_DAYS = 9;
    /** 一轮最多跑多久（秒），命令每 15 分钟一次 */
    public const BUDGET = 600;
    private const CHUNK = 16;
    private const INSERT_CHUNK = 500;

    public const TABLES = [
        'day' => 'v2_access_stat_day',
        'rank' => 'v2_access_stat_rank',
        'hour' => 'v2_access_stat_hour',
        'user' => 'v2_access_stat_user',
        'site_user' => 'v2_access_stat_site_user',
    ];

    public function __construct(
        private readonly AccessLogStorage $storage,
        private readonly SiteClassifier $classifier,
    ) {
    }

    /**
     * 要重算的日期，旧的在前（先把定型的日子算完，再算还在变的今天）。
     *
     * @return string[]
     */
    public function pending(?int $now = null, int $lookback = self::LOOKBACK_DAYS): array
    {
        $since = Carbon::createFromTimestamp($now ?? now()->getTimestamp(), config('app.timezone'))
            ->startOfDay()->subDays(max(1, $lookback) - 1)->format('Y-m-d');
        $files = AccessLogFile::query()
            ->where('dt', '>=', $since)
            ->groupBy('dt')
            ->toBase()
            ->get(['dt', DB::raw('COUNT(*) as files'), DB::raw('MAX(id) as max_id')]);
        $state = DB::table('v2_access_stat_rollup')->where('dt', '>=', $since)->get()->keyBy(fn($r) => (string) $r->dt);

        $out = [];
        foreach ($files as $row) {
            $dt = substr((string) $row->dt, 0, 10);
            $done = $state[$dt] ?? null;
            if ($done === null
                || (int) $done->files !== (int) $row->files
                || (int) $done->max_file_id !== (int) $row->max_id
                || (int) $done->version !== self::VERSION) {
                $out[] = $dt;
            }
        }
        sort($out);
        return $out;
    }

    /** 这一天是不是已经汇总到最新的批次（没有还没算进去的批次，口径版本也对） */
    public static function isCurrent(string $dt): bool
    {
        $done = DB::table('v2_access_stat_rollup')->where('dt', $dt)->first();
        if ($done === null || (int) $done->version !== self::VERSION) {
            return false;
        }
        $files = AccessLogFile::query()->where('dt', $dt)->toBase()->selectRaw('COUNT(*) as files, MAX(id) as max_id')->first();
        return (int) $done->files === (int) ($files->files ?? 0) && (int) $done->max_file_id === (int) ($files->max_id ?? 0);
    }

    /**
     * 重算有新批次的日期。
     *
     * @param string[]|null $dates 指定日期（补算用），不给就是 pending()
     * @return array<string,array{files:int,records:int,unreadable:int,took_ms:int}>
     */
    public function run(?array $dates = null, ?int $deadline = null): array
    {
        $deadline ??= time() + self::BUDGET;
        $done = [];
        foreach ($dates ?? $this->pending() as $dt) {
            if (time() >= $deadline) {
                break;
            }
            $done[$dt] = $this->rollDay($dt);
        }
        return $done;
    }

    /** @return array{files:int,records:int,unreadable:int,took_ms:int} */
    public function rollDay(string $dt): array
    {
        $started = microtime(true);
        $acc = new AccessStatAccumulator($this->classifier);
        $files = 0;
        $maxId = 0;
        $unreadable = 0;

        // 先定下这一轮算到哪个批次为止，算的过程中新到的批次留给下一轮。
        // 一个节点一个节点地喂：每个节点自己的排行只在喂它的时候占内存（见 AccessStatAccumulator::feed）
        $lastId = (int) AccessLogFile::query()->where('dt', $dt)->max('id');
        $nodes = AccessLogFile::query()
            ->where('dt', $dt)
            ->where('id', '<=', $lastId)
            ->toBase()
            ->distinct()
            ->orderBy('node_type')
            ->orderBy('node_id')
            ->get(['node_type', 'node_id']);
        foreach ($nodes as $one) {
            $node = "{$one->node_type}-{$one->node_id}";
            $cursor = 0;
            while ($cursor < $lastId) {
                $chunk = AccessLogFile::query()
                    ->where('dt', $dt)
                    ->where('node_type', $one->node_type)
                    ->where('node_id', $one->node_id)
                    ->where('id', '>', $cursor)
                    ->where('id', '<=', $lastId)
                    ->orderBy('id')
                    ->limit(self::CHUNK)
                    ->get();
                if ($chunk->isEmpty()) {
                    break;
                }
                $cursor = (int) $chunk->last()->id;
                $bodies = $this->storage->getRanges($chunk->map(fn(AccessLogFile $f) => [$f->object_key, 0, $f->bytes])->all());
                foreach ($chunk->values() as $i => $file) {
                    $files++;
                    $maxId = max($maxId, (int) $file->id);
                    if ($file->bytes <= 0) {
                        continue;
                    }
                    $body = $bodies[$i] ?? null;
                    if ($body === null) {
                        // 读不到的（对象已过期，或存储一时出错）：这一天照算，记下缺了几个
                        $unreadable++;
                        continue;
                    }
                    for ($group = 0; $group < count((array) $file->offsets); $group++) {
                        [$start, $length] = $file->range($group);
                        if ($length === 0) {
                            continue;
                        }
                        $text = @gzdecode(substr($body, $start, $length));
                        if ($text === false) {
                            $unreadable++;
                            continue;
                        }
                        $acc->feed($text, $node, (int) $file->hour);
                    }
                    unset($bodies[$i]);
                }
            }
        }

        $rows = $acc->rows();
        $tookMs = (int) round((microtime(true) - $started) * 1000);
        DB::transaction(function () use ($dt, $rows, $files, $maxId, $unreadable, $acc, $tookMs) {
            foreach (self::TABLES as $key => $table) {
                DB::table($table)->where('dt', $dt)->delete();
                foreach (array_chunk($rows[$key], self::INSERT_CHUNK) as $chunk) {
                    DB::table($table)->insert(array_map(static fn(array $row) => ['dt' => $dt] + $row, $chunk));
                }
            }
            DB::table('v2_access_stat_rollup')->updateOrInsert(['dt' => $dt], [
                'files' => $files,
                'max_file_id' => $maxId,
                'records' => $acc->records(),
                'unreadable' => $unreadable,
                'version' => self::VERSION,
                'took_ms' => $tookMs,
                'rolled_at' => now()->getTimestamp(),
            ]);
        });

        return ['files' => $files, 'records' => $acc->records(), 'unreadable' => $unreadable, 'took_ms' => $tookMs];
    }

    /** 过了保留期的汇总（和明细一样久） */
    public static function prune(string $cutoff, bool $dryRun = false): int
    {
        $n = 0;
        foreach ([...array_values(self::TABLES), 'v2_access_stat_rollup'] as $table) {
            $query = DB::table($table)->where('dt', '<', $cutoff);
            $n += $dryRun ? $query->count() : $query->delete();
        }
        return $n;
    }
}
