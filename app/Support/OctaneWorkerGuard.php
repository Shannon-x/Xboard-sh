<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 把「活着但不再执行 PHP」的 Octane worker 换掉。
 *
 * 背景（2026-12-10，docs/queue-and-scheduler.md「内存超限的进程」）：PHP 8.5 + Swoole 下，一次请求超过 memory_limit 后
 * worker 不退出，之后派给它的每个请求都由 Swoole 直接回空的 503。它自己再也跑不了任何 PHP，所以只能由别的进程发现：
 *
 * - 每个 worker 在处理请求的前后把「我的 pid、现在的时间」写进一张 Swoole 共享表（config/octane.php 的 tables）；
 * - 正常的 worker 每隔几秒顺手看一眼全表：抢占模式（dispatch_mode = 3）下请求在空闲 worker 之间轮转，
 *   有流量时每个 worker 的心跳都很新。大半 worker 的心跳在 FRESH_SECONDS 内、而某个 worker 已经
 *   STALE_SECONDS 没动静、状态又是空闲（不是在跑慢请求），它就是坏了，SIGKILL 掉让管理进程重新拉起一个。
 *
 * 不用 Octane 的 tick：tick 的定时器挂在 0 号 worker 上，0 号自己坏了就没有 tick 了。
 * 流量很小、判断不了的时候什么也不做（坏进程那时也几乎碰不到请求）。
 */
final class OctaneWorkerGuard
{
    /** config/octane.php tables 里的表名 */
    public const TABLE = 'worker_heartbeat';
    /** 表里记「上一次巡查时间」的那一行 */
    private const SWEEP_ROW = 'sweep';
    /** 全体 worker 合起来多久巡查一次（秒） */
    private const SWEEP_EVERY = 10;
    /** 心跳在这么多秒内算「新」 */
    public const FRESH_SECONDS = 20;
    /** 至少这么大比例的 worker 心跳是新的，才说明流量足够轮到每个 worker，可以下判断 */
    private const QUORUM = 0.5;
    /** 心跳停了这么多秒算「没动静」：远大于轮转一圈的时间（过半 worker 20 秒内有心跳，一圈不超过 40 秒） */
    public const STALE_SECONDS = 120;
    /** 一次巡查最多换掉几个，免得判断出错时一口气杀掉一片 */
    private const MAX_PER_SWEEP = 4;
    /** Swoole\Server::getWorkerStatus 的「空闲」（SWOOLE_WORKER_IDLE） */
    private const STATUS_IDLE = 2;
    private const ALERT_KEY = 'octane:worker_guard:alerted';
    private const WORKER_STATE = 'Laravel\Octane\Swoole\WorkerState';

    /**
     * 请求开始、结束和 worker 启动时调用（config/octane.php 的 listeners）。不在 Swoole 下时什么也不做。
     * 这里出任何错都不能影响请求本身。
     */
    public static function beat(): void
    {
        try {
            $app = app();
            if (!$app->bound(self::WORKER_STATE)) {
                return;
            }
            $state = $app->make(self::WORKER_STATE);
            $server = $state->server ?? null;
            $table = $state->tables[self::TABLE] ?? null;
            if (!is_object($server) || !is_object($table) || !empty($server->taskworker)) {
                return;
            }
            $now = time();
            $self = (int) $state->workerId;
            $table->set((string) $self, ['pid' => (int) $state->workerPid, 'at' => $now]);

            $swept = $table->get(self::SWEEP_ROW, 'at');
            if ($swept !== false && $now - (int) $swept < self::SWEEP_EVERY) {
                return;
            }
            $table->set(self::SWEEP_ROW, ['pid' => (int) $state->workerPid, 'at' => $now]);
            $replaced = self::sweep($server, $table, $self, $now);
            if ($replaced !== []) {
                self::report($replaced);
            }
        } catch (\Throwable $e) {
            try {
                Log::warning('[octane-worker-guard] 巡查出错', ['error' => $e->getMessage()]);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * 看一遍心跳表，换掉坏了的 worker。
     *
     * @param object $server Swoole\Server（测试里是替身）
     * @param object $table Swoole\Table，行 = worker 编号 → [pid, at]
     * @param int $self 当前 worker 的编号（不会动自己）
     * @param (callable(int): bool)|null $kill 结束某个 pid；默认 SIGKILL
     * @return array<int, int> 被换掉的 worker 编号 → 原来的 pid
     */
    public static function sweep(object $server, object $table, int $self, int $now, ?callable $kill = null): array
    {
        $kill ??= static fn (int $pid): bool => \function_exists('posix_kill') && posix_kill($pid, 9);
        $workerNum = (int) ($server->setting['worker_num'] ?? 0);
        $beats = [];
        for ($id = 0; $id < $workerNum; $id++) {
            $row = $table->get((string) $id);
            $beats[$id] = is_array($row) ? ['pid' => (int) $row['pid'], 'at' => (int) $row['at']] : null;
        }

        $replaced = [];
        foreach (self::stuck($beats, $now) as $id) {
            if ($id === $self || count($replaced) >= self::MAX_PER_SWEEP) {
                continue;
            }
            $pid = $server->getWorkerPid($id);
            // pid 对不上：这个位置已经换过新进程，只是还没启动完、没写心跳
            if (!is_int($pid) || $pid <= 1 || $pid !== $beats[$id]['pid']) {
                continue;
            }
            // 不是空闲：它真的在处理请求（慢请求归 Octane 的 max_execution_time 管）
            if ($server->getWorkerStatus($id) !== self::STATUS_IDLE) {
                continue;
            }
            if (!$kill($pid)) {
                continue;
            }
            // 新进程启动要一点时间：先把这一行记成「刚处理过」，别的 worker 就不会接着再杀
            $table->set((string) $id, ['pid' => 0, 'at' => $now]);
            $replaced[$id] = $pid;
        }
        return $replaced;
    }

    /**
     * 哪些 worker 看起来坏了（只看心跳，不看进程状态）。
     *
     * @param array<int, array{pid: int, at: int}|null> $beats worker 编号 → 最近一次心跳；null = 还没写过
     * @return list<int>
     */
    public static function stuck(array $beats, int $now): array
    {
        $fresh = 0;
        foreach ($beats as $beat) {
            if ($beat !== null && $now - $beat['at'] <= self::FRESH_SECONDS) {
                $fresh++;
            }
        }
        if (count($beats) < 2 || $fresh < (int) ceil(count($beats) * self::QUORUM)) {
            return [];
        }
        $stuck = [];
        foreach ($beats as $id => $beat) {
            if ($beat !== null && $beat['pid'] > 0 && $now - $beat['at'] >= self::STALE_SECONDS) {
                $stuck[] = $id;
            }
        }
        return $stuck;
    }

    /** @param array<int, int> $replaced */
    private static function report(array $replaced): void
    {
        Log::warning('[octane-worker-guard] 换掉了不再执行 PHP 的 worker（多半是之前某个请求内存超限）', [
            'workers' => array_keys($replaced),
            'pids' => array_values($replaced),
        ]);
        if (Cache::add(self::ALERT_KEY, 1, 1800)) {
            AdminAlert::send('⚠️ 后端有 ' . count($replaced) . " 个进程不再处理请求，已自动换掉\n"
                . "多半是某个请求内存超限：超限后进程不退出，派给它的请求都回 503，直到被换掉（最长约两分钟）。\n"
                . "要查是哪个接口吃内存，见 docs/queue-and-scheduler.md「内存超限的进程」。30 分钟内不再重复提醒。");
        }
    }
}
