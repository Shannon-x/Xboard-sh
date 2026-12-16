<?php

namespace App\Services\AccessStat;

use App\Models\AccessLogFile;
use App\Services\AccessLog\AccessLogStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 访问分析的增量汇总（ACCESS_STAT_MODE = shadow / incremental 时用，设计见 docs/access-stat.md「增量汇总」）。
 *
 * 整天重算（AccessStatRollup）每一轮都把当天全部批次从 S3 重新下载、从头算一遍，到深夜一轮要一个多小时。
 * 这里把「这一天算到一半的中间状态」存盘（AccessStatStateStore），每一轮只下载、只喂新来的批次：
 * 全站的累计接着加，每个节点的累计从它自己的状态文件续上。去重人数仍然精确（用户集合跟着状态存），
 * 5 张结果表和后台页面都不用改。
 *
 * 哪些批次算「新」：不能只记一个最大 ID —— 节点并发上传，ID 小的那一行可能比 ID 大的晚一点才提交，
 * 只按最大 ID 往后取会漏批次。manifest 里记一个低水位 low（所有 ≤ low 的批次都已处理），外加「> low 且已处理」的
 * ID 集合 done。每轮取这一天 id > low 的批次、跳过 done 里的，其余就是新批次。处理完把低水位推进到
 * 「它以下都处理过、而且入库已经超过 SETTLE_SECONDS」的最大 ID，done 只剩最近几分钟的少量 ID。
 *
 * 下载失败的批次记进 retry，下一轮再试；连着 MAX_ATTEMPTS 轮都失败才计入 unreadable（和整天重算一样的口径）。
 */
final class AccessStatIncremental
{
    /** 写生产的 5 张表 */
    public const TARGET_TABLES = 'tables';
    /** 只写影子结果（JSON），供 access-log:compare 和生产表对比 */
    public const TARGET_SHADOW = 'shadow';
    /** 入库超过这么多秒的批次，比它 ID 小的行不会再冒出来（插入到提交只要几秒） */
    public const SETTLE_SECONDS = 600;
    /** 一个批次连着几轮下载失败才算「读不到」（每 15 分钟一轮，约 2 小时） */
    public const MAX_ATTEMPTS = 8;
    /** 一次从库里取多少个批次、一起并发下载（跨节点，按节点、ID 的顺序） */
    private const WINDOW = 128;

    public function __construct(
        private readonly AccessLogStorage $storage,
        private readonly SiteClassifier $classifier,
        private readonly AccessStatStateStore $store,
    ) {
    }

    public function store(): AccessStatStateStore
    {
        return $this->store;
    }

    /**
     * 要算的日期，旧的在前：有状态的，来了新批次、还有要重试的、或者结果没写出去（生产表不是最新 / 影子文件没有）；
     * 还没有状态的，生产模式下结果表不是最新的才从头算一遍（之后就是增量），影子模式只从今天开始跟。
     *
     * @return string[]
     */
    public function pending(string $target, ?int $now = null, int $lookback = AccessStatRollup::LOOKBACK_DAYS): array
    {
        $now ??= now()->getTimestamp();
        $day = Carbon::createFromTimestamp($now, config('app.timezone'))->startOfDay();
        $today = $day->format('Y-m-d');
        $since = $day->copy()->subDays(max(1, $lookback) - 1)->format('Y-m-d');
        $files = AccessLogFile::query()
            ->where('dt', '>=', $since)
            ->groupBy('dt')
            ->toBase()
            ->get(['dt', DB::raw('COUNT(*) as files'), DB::raw('MAX(id) as max_id')]);

        $out = [];
        foreach ($files as $row) {
            $dt = substr((string) $row->dt, 0, 10);
            $manifest = $this->usable($this->store->current($dt));
            if ($manifest === null) {
                if ($target === self::TARGET_TABLES ? !AccessStatRollup::isCurrent($dt) : $dt === $today) {
                    $out[] = $dt;
                }
                continue;
            }
            $behind = (int) $manifest['files'] !== (int) $row->files
                || (int) $manifest['max_file_id'] !== (int) $row->max_id
                || ($manifest['retry'] ?? []) !== [];
            $unwritten = $target === self::TARGET_TABLES
                ? !AccessStatRollup::isCurrent($dt)
                : !is_file($this->store->shadowPath($dt));
            if ($behind || $unwritten) {
                $out[] = $dt;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * 算这些日期。同一时间只有一个进程能改状态，拿不到锁返回 null（另一轮还在跑）。
     *
     * @param string[] $dates
     * @param bool $rebuild 先删掉这几天的状态、从头算（--rebuild）
     * @return array<string,array<string,int|bool>>|null
     */
    public function run(array $dates, string $target, ?int $deadline = null, bool $rebuild = false): ?array
    {
        if (!$this->store->lock()) {
            return null;
        }
        try {
            // 过了回看窗口的状态和影子结果删掉（结果表不受影响）；手动重算更早的日期时先不删，留给对比
            if (!$rebuild) {
                $cutoff = Carbon::now(config('app.timezone'))->startOfDay()->subDays(AccessStatRollup::LOOKBACK_DAYS - 1)->format('Y-m-d');
                $this->store->pruneBefore($cutoff);
            }
            $deadline ??= time() + AccessStatRollup::BUDGET;
            $done = [];
            foreach ($dates as $dt) {
                if (time() >= $deadline) {
                    break;
                }
                $done[$dt] = $this->rollDay($dt, $target, $rebuild);
            }
            return $done;
        } finally {
            $this->store->unlock();
        }
    }

    /** @return array<string,int|bool> */
    public function rollDay(string $dt, string $target, bool $rebuild = false): array
    {
        if ($rebuild) {
            $this->store->drop($dt);
        }
        $manifest = $this->usable($this->store->current($dt));
        try {
            return $this->roll($dt, $manifest, $target);
        } catch (AccessStatStateCorrupt | \UnexpectedValueException $e) {
            if ($manifest === null) {
                throw $e;
            }
            // 状态文件丢了、坏了：这一天从头算一次（约等于整天重算一轮的时间），之后恢复增量
            Log::warning('[access-stat] 增量状态读不了，这一天整天重算', ['dt' => $dt, 'error' => $e->getMessage()]);
            return ['rebuilt' => true] + $this->roll($dt, null, $target);
        }
    }

    /**
     * @param array<string,mixed>|null $manifest 上一轮存下的状态；null = 从头算
     * @return array<string,int|bool>
     */
    private function roll(string $dt, ?array $manifest, string $target): array
    {
        $started = microtime(true);
        $writtenBefore = $this->store->bytesWritten();
        $acc = $manifest !== null
            ? AccessStatAccumulator::fromState($this->classifier, $this->store->readGlobal($dt, $manifest))
            : new AccessStatAccumulator($this->classifier);
        $low = (int) ($manifest['low'] ?? 0);
        $done = array_fill_keys(array_map('intval', $manifest['done'] ?? []), true);
        /** @var array<int,int> $retry 批次 ID => 已经失败了几轮 */
        $retry = array_map('intval', $manifest['retry'] ?? []);
        $oldRetry = $retry;
        $files = (int) ($manifest['files'] ?? 0);
        $maxId = (int) ($manifest['max_file_id'] ?? 0);
        $unreadable = (int) ($manifest['unreadable'] ?? 0);
        $nodeMeta = $manifest['nodes'] ?? [];

        // 先定下这一轮算到哪个批次为止，算的过程中新到的批次留给下一轮
        $lastId = (int) AccessLogFile::query()->where('dt', $dt)->max('id');
        /** @var array<int,int> $createdAt 低水位以上的批次 => 入库时间（推进低水位用） */
        $createdAt = [];
        /** @var list<array{0:string,1:int}> $todo [节点, 批次 ID]，按节点、ID 排好（和整天重算喂的顺序一样） */
        $todo = [];
        $rows = AccessLogFile::query()
            ->where('dt', $dt)
            ->where('id', '>', $low)
            ->where('id', '<=', $lastId)
            ->orderBy('node_type')
            ->orderBy('node_id')
            ->orderBy('id')
            ->toBase()
            ->select(['id', 'node_type', 'node_id', 'created_at'])
            ->cursor();
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $createdAt[$id] = (int) $row->created_at;
            if (!isset($done[$id])) {
                $todo[] = ["{$row->node_type}-{$row->node_id}", $id];
            }
        }

        $gen = $this->store->begin($dt);
        $written = [];
        /** @var array<int,true> $processed 这一轮处理完的批次（含读不到、已计入 unreadable 的） */
        $processed = [];
        $downloaded = 0;
        try {
            $current = null;
            $concurrency = max(1, (int) config('access_stat.concurrency', 32));
            foreach (array_chunk($todo, self::WINDOW) as $window) {
                $models = AccessLogFile::query()->whereIn('id', array_column($window, 1))->get()->keyBy('id');
                $ranges = [];
                foreach ($window as $i => [, $id]) {
                    $file = $models[$id] ?? null;
                    if ($file !== null && $file->bytes > 0) {
                        $ranges[$i] = [$file->object_key, 0, $file->bytes];
                    }
                }
                $bodies = $ranges === [] ? [] : $this->storage->getRanges($ranges, $concurrency);
                foreach ($window as $i => [$node, $id]) {
                    $file = $models[$id] ?? null;
                    if ($file === null || $file->bytes <= 0) {
                        // 行已经被清理掉、或者是个空批次：算处理过
                        $processed[$id] = true;
                        continue;
                    }
                    $body = $bodies[$i] ?? null;
                    if ($body === null) {
                        $attempts = ($retry[$id] ?? 0) + 1;
                        if ($attempts >= self::MAX_ATTEMPTS) {
                            unset($retry[$id]);
                            $unreadable++;
                            $processed[$id] = true;
                        } else {
                            $retry[$id] = $attempts;
                        }
                        continue;
                    }
                    unset($retry[$id], $bodies[$i]);
                    $downloaded += strlen($body);
                    if ($node !== $current) {
                        if ($current !== null) {
                            $written[$current] = $this->store->writeNode($dt, $gen, $current, (array) $acc->closeNode());
                        }
                        $state = $manifest !== null ? $this->store->readNode($dt, $manifest, $node) : null;
                        if ($state === null && $acc->hasNode($node)) {
                            throw new AccessStatStateCorrupt("访问分析：节点 {$node} 结过行，却没有它的状态文件");
                        }
                        $acc->openNode($node, $state);
                        $current = $node;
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
                    $processed[$id] = true;
                }
            }
            if ($current !== null) {
                $written[$current] = $this->store->writeNode($dt, $gen, $current, (array) $acc->closeNode());
            }

            // 推进低水位：从小到大，已处理、并且入库超过 SETTLE_SECONDS 的连成一段
            $settled = now()->getTimestamp() - self::SETTLE_SECONDS;
            ksort($createdAt);
            $newLow = $low;
            foreach ($createdAt as $id => $at) {
                if ((!isset($done[$id]) && !isset($processed[$id])) || $at > $settled) {
                    break;
                }
                $newLow = $id;
            }
            $newDone = [];
            foreach ([...array_keys($done), ...array_keys($processed)] as $id) {
                if ($id > $newLow) {
                    $newDone[$id] = $id;
                }
            }
            sort($newDone);
            $files += count($processed);
            if ($processed !== []) {
                $maxId = max($maxId, max(array_keys($processed)));
            }

            $changed = $manifest === null || $processed !== [] || $retry !== $oldRetry || $newLow !== $low;
            if ($changed) {
                foreach ($nodeMeta as $node => $meta) {
                    if (!isset($written[$node])) {
                        $this->store->carryNode($dt, (int) $manifest['gen'], $gen, $meta);
                        $written[$node] = $meta;
                    }
                }
                $global = $this->store->writeGlobal($dt, $gen, $acc->exportState());
                ksort($retry);
                $this->store->commit($dt, $gen, [
                    'version' => AccessStatRollup::VERSION,
                    'state_format' => AccessStatAccumulator::STATE_FORMAT,
                    'low' => $newLow,
                    'done' => $newDone,
                    'retry' => (object) $retry,
                    'files' => $files,
                    'max_file_id' => $maxId,
                    'unreadable' => $unreadable,
                    'records' => $acc->records(),
                    'rounds' => (int) ($manifest['rounds'] ?? 0) + 1,
                    'downloaded_bytes' => (int) ($manifest['downloaded_bytes'] ?? 0) + $downloaded,
                    'written_at' => now()->getTimestamp(),
                    'global' => $global,
                    'nodes' => $written,
                ]);
            } else {
                // 没有新东西（只是结果还没写出去）：状态不用重写
                $this->store->abort($dt, $gen);
            }
        } catch (\Throwable $e) {
            $this->store->abort($dt, $gen);
            throw $e;
        }

        $result = $acc->rows();
        $records = $acc->records();
        unset($acc);
        $tookMs = (int) round((microtime(true) - $started) * 1000);
        $meta = ['files' => $files, 'max_file_id' => $maxId, 'records' => $records, 'unreadable' => $unreadable, 'took_ms' => $tookMs];
        if ($target === self::TARGET_TABLES) {
            AccessStatRollup::writeTables($dt, $result, $meta);
        } else {
            $this->store->writeShadow($dt, ['dt' => $dt, 'version' => AccessStatRollup::VERSION, 'generated_at' => now()->getTimestamp()] + $meta + ['tables' => $result]);
        }

        return [
            'new_files' => count($processed),
            'files' => $files,
            'records' => $records,
            'unreadable' => $unreadable,
            'retry' => count($retry),
            'downloaded_bytes' => $downloaded,
            'state_bytes' => $this->store->bytesWritten() - $writtenBefore,
            'took_ms' => (int) round((microtime(true) - $started) * 1000),
            'peak_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
        ];
    }

    /**
     * 口径版本、状态格式都对得上的 manifest；对不上的当作没有状态（这一天从头算）。
     *
     * @param array<string,mixed>|null $manifest
     * @return array<string,mixed>|null
     */
    private function usable(?array $manifest): ?array
    {
        if ($manifest === null
            || (int) ($manifest['version'] ?? 0) !== AccessStatRollup::VERSION
            || (int) ($manifest['state_format'] ?? 0) !== AccessStatAccumulator::STATE_FORMAT
            || !isset($manifest['global'], $manifest['files'], $manifest['max_file_id'], $manifest['gen'])) {
            return null;
        }
        $manifest['retry'] = is_array($manifest['retry'] ?? null) ? $manifest['retry'] : [];
        $manifest['nodes'] = is_array($manifest['nodes'] ?? null) ? $manifest['nodes'] : [];
        $manifest['done'] = is_array($manifest['done'] ?? null) ? $manifest['done'] : [];
        return $manifest;
    }
}
