<?php

namespace App\Services\Abuse;

use App\Models\AbuseAlert;
use App\Models\AccessLogFile;
use App\Services\AccessLog\AccessLogConfig;
use App\Services\AccessLog\AccessLogStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * 滥用预警的一轮检查（abuse:check，每 5 分钟）：
 *
 *   1. 把还没扫过的访问记录批次从 S3 读回来，按用户归纳并累计（AbuseBatchScan、AbuseFeatures）；
 *   2. 对照阈值判定这一轮碰过的小时，以及当前和上一个小时；
 *   3. 看同时在线的来源网段（AbuseOnlineCheck）和今天的流量（AbuseTrafficCheck），这两项不依赖访问记录；
 *   4. 从访问分析的按天汇总里看多账号同源和挂机（AbuseRollupCheck）；
 *   5. 看有没有被封的人换号回来（AbuseReturnCheck）；
 *   6. 命中的写成预警，新预警推 Telegram。
 *
 * 只预警，不封禁、不限速。访问记录没开或存储没配时第 1、2 步跳过，其余照常。
 * 节点和上报接口都不碰：批次已经在 S3 里，这里只是多读一遍。
 */
final class AbuseMonitor
{
    /** 一轮最多跑多久（秒）。命令每 5 分钟一次，留出余量 */
    public const BUDGET = 200;
    /** 入库超过这么久还没扫的批次不再扫：刚打开预警时不去翻几十天的旧账 */
    private const MAX_AGE = 6 * 3600;
    /** 批次记的小时比现在早这么多就不看了（节点离线几天后补传的） */
    private const MAX_LATE = 48 * 3600;
    /** 预警留多少天 */
    public const KEEP_DAYS = 180;
    private const CHUNK = 16;
    private const STALE_CHUNK = 5000;

    public function __construct(
        private readonly AbuseState $state,
        private readonly AbuseAlertRecorder $recorder,
        private readonly AbuseNotifier $notifier,
    ) {
    }

    /**
     * @param bool $dryRun 照常扫描和判定，但不写预警、不通知；预警没开时也能跑，用来试阈值
     * @return array{enabled:bool,files:int,users:int,unreadable:int,backlog:int,hits:AbuseHit[],created:int,notified:int}
     */
    public function run(bool $dryRun = false, ?int $now = null, ?int $deadline = null): array
    {
        $now ??= now()->getTimestamp();
        $deadline ??= time() + self::BUDGET;
        $config = AbuseConfig::fromSettings();
        $result = ['enabled' => $config->enable, 'files' => 0, 'users' => 0, 'unreadable' => 0, 'backlog' => 0, 'hits' => [], 'created' => 0, 'notified' => 0];
        if (!$config->enable && !$dryRun) {
            return $result;
        }
        $features = new AbuseFeatures($this->state, $config);
        $hits = [];

        if ($config->needsAccessLog() && AccessLogConfig::fromSettings()->storageConfigured()) {
            $hours = $this->scanFiles($features, $config, $now, $deadline, $result, $hits);
            // 当前和上一个小时每轮都判：试算跑过一遍之后，正式的一轮照样能把命中写成预警
            $current = $now - $now % 3600;
            $hours[$current] = true;
            $hours[$current - 3600] = true;
            foreach (array_keys($hours) as $hour) {
                array_push($hits, ...$features->evaluateHour($hour, $this->dateOf($hour)));
            }
        }
        try {
            array_push($hits, ...(new AbuseOnlineCheck(app(\App\Services\DeviceStateService::class), $this->state, $config, $features))->run($now));
        } catch (\Throwable $e) {
            // 在线状态在 Redis 里，读不到时其余几项照常
            Log::warning('abuse check: online devices unavailable: ' . $e->getMessage());
        }
        array_push($hits, ...(new AbuseTrafficCheck($config, $features))->run($now));
        try {
            array_push($hits, ...(new AbuseRollupCheck($this->state, $config, $features))->run($now, $dryRun));
        } catch (\Throwable $e) {
            // 访问分析的汇总表读不到（比如还没迁移）时，其余几项照常
            Log::warning('abuse check: access stat rollup unavailable: ' . $e->getMessage());
        }
        try {
            array_push($hits, ...(new AbuseReturnCheck($this->state, $config, $features))->run($now, $dryRun));
        } catch (\Throwable $e) {
            Log::warning('abuse check: returning banned users unavailable: ' . $e->getMessage());
        }
        $features->savePeaks();

        $result['hits'] = $hits;
        if (!$dryRun) {
            $created = $this->recorder->record($hits, $now);
            $result['created'] = count($created);
            $result['notified'] = $this->notifier->telegram($created, $config, $now);
            // 旧预警每天清一次，搭在这条命令上，不另占一条定时任务
            if ($this->state->claim('prune:' . $this->dateOf($now), 86400)) {
                AbuseAlert::query()->where('last_at', '<', $now - self::KEEP_DAYS * 86400)->delete();
            }
        }
        return $result;
    }

    /**
     * @param AbuseHit[] $hits
     * @return array<int,true> 这一轮碰过的小时
     */
    private function scanFiles(AbuseFeatures $features, AbuseConfig $config, int $now, int $deadline, array &$result, array &$hits): array
    {
        $this->skipStale($now);
        $storage = app(AccessLogStorage::class);
        $scan = AbuseBatchScan::fromConfig($config);
        $hours = [];
        $lastId = 0;
        while (time() < $deadline) {
            $files = AccessLogFile::query()
                ->whereNull('abuse_scanned_at')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get();
            if ($files->isEmpty()) {
                break;
            }
            $lastId = (int) $files->last()->id;
            $bodies = $storage->getRanges($files->map(fn(AccessLogFile $f) => [$f->object_key, 0, $f->bytes])->all());
            foreach ($files->values() as $i => $file) {
                if ($file->bytes > 0 && ($bodies[$i] ?? null) === null) {
                    // 存储一时读不到：留着下一轮再试，过了 MAX_AGE 由 skipStale 收走
                    $result['unreadable']++;
                    continue;
                }
                if ($features->claimFile((int) $file->id)) {
                    $dt = (string) $file->dt;
                    $dayAt = Carbon::parse($dt, config('app.timezone'))->getTimestamp();
                    $node = "{$file->node_type}-{$file->node_id}";
                    for ($group = 0; $group < count((array) $file->offsets); $group++) {
                        [$start, $length] = $file->range($group);
                        if ($length === 0) {
                            continue;
                        }
                        $text = @gzdecode(substr((string) $bodies[$i], $start, $length));
                        if ($text === false) {
                            $result['unreadable']++;
                            continue;
                        }
                        $users = $scan->group($text);
                        unset($text);
                        $result['users'] += count($users);
                        array_push($hits, ...$features->absorb($file->hour_at, $dt, $dayAt, $node, $users));
                    }
                    $hours[$file->hour_at] = true;
                }
                AccessLogFile::query()->whereKey($file->id)->update(['abuse_scanned_at' => $now]);
                $result['files']++;
            }
        }
        $result['backlog'] = AccessLogFile::query()->whereNull('abuse_scanned_at')->count();
        return $hours;
    }

    /** 太旧的批次标成「不扫」（abuse_scanned_at = 0），之后找没扫的批次时不用一遍遍跳过它们 */
    private function skipStale(int $now): void
    {
        do {
            $ids = AccessLogFile::query()
                ->whereNull('abuse_scanned_at')
                ->where(fn($q) => $q->where('created_at', '<', $now - self::MAX_AGE)->orWhere('hour_at', '<', $now - self::MAX_LATE))
                ->orderBy('id')
                ->limit(self::STALE_CHUNK)
                ->pluck('id');
            if ($ids->isNotEmpty()) {
                AccessLogFile::query()->whereIn('id', $ids)->update(['abuse_scanned_at' => 0]);
            }
        } while ($ids->count() === self::STALE_CHUNK);
    }

    private function dateOf(int $hour): string
    {
        return Carbon::createFromTimestamp($hour, config('app.timezone'))->format('Y-m-d');
    }
}
