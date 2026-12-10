<?php

namespace Tests\Unit;

use App\Listeners\Octane\BeatWorkerHeartbeat;
use App\Support\OctaneWorkerGuard;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\WorkerStarting;
use Tests\TestCase;

/**
 * 内存超限后只回 503 的 worker 由别的 worker 发现并换掉（2026-12-10）。
 * 真实的 Swoole 进程表现在临时容器里验证（docs/queue-and-scheduler.md）；这里钉住判断规则。
 */
class OctaneWorkerGuardTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function test_a_silent_worker_is_stuck_only_while_most_workers_are_busy_taking_requests(): void
    {
        // 48 个 worker 轮转接请求，3 号两分多钟没动静：坏了
        $beats = $this->beats(48, fresh: range(0, 47), overrides: [3 => self::NOW - 130]);
        $this->assertSame([3], OctaneWorkerGuard::stuck($beats, self::NOW));

        // 还没到两分钟：再等等（刚跑完一个慢请求的 worker 不该被误杀）
        $beats = $this->beats(48, fresh: range(0, 47), overrides: [3 => self::NOW - 90]);
        $this->assertSame([], OctaneWorkerGuard::stuck($beats, self::NOW));

        // 半夜没什么流量，只有少数 worker 最近接过请求：轮不到不等于坏了，不判断
        $beats = $this->beats(48, fresh: range(0, 9), overrides: []);
        $this->assertSame([], OctaneWorkerGuard::stuck($beats, self::NOW));

        // 刚被换掉、新进程还没写心跳的位置（pid 0）和从没写过的位置不算
        $beats = $this->beats(8, fresh: range(0, 7), overrides: []);
        $beats[5] = ['pid' => 0, 'at' => self::NOW - 500];
        $beats[6] = null;
        $this->assertSame([], OctaneWorkerGuard::stuck($beats, self::NOW));
    }

    public function test_sweep_replaces_idle_stuck_workers_and_leaves_everything_else_alone(): void
    {
        $beats = $this->beats(8, fresh: range(0, 7), overrides: [
            1 => self::NOW - 300,   // 坏了，空闲 → 换掉
            2 => self::NOW - 300,   // 在跑慢请求（忙）→ 不动，归 Octane 的超时管
            3 => self::NOW - 300,   // 这个位置已经是新进程（pid 变了）→ 不动
            4 => self::NOW - 300,   // 巡查的就是它自己 → 不动
        ]);
        $table = $this->table($beats);
        $server = $this->server(8, pids: [3 => 9999], busy: [2]);
        $killed = [];

        $replaced = OctaneWorkerGuard::sweep($server, $table, 4, self::NOW, function (int $pid) use (&$killed): bool {
            $killed[] = $pid;
            return true;
        });

        $this->assertSame([1 => 1001], $replaced);
        $this->assertSame([1001], $killed);
        // 被换掉的位置记成刚处理过：新进程启动前，别的 worker 再巡查也不会重复杀
        $this->assertSame(['pid' => 0, 'at' => self::NOW], $table->get('1'));
        $table->set('4', ['pid' => 1004, 'at' => self::NOW]);   // 4 号自己的心跳（beat() 在巡查前写）
        $this->assertSame([], OctaneWorkerGuard::sweep($server, $table, 0, self::NOW + 5, fn () => $this->fail('不该再杀')));
    }

    public function test_sweep_replaces_a_few_at_a_time(): void
    {
        // 一口气坏了很多个（2026-12-10 是 7 个）：一次最多换 4 个，下一轮再换剩下的
        $stale = array_fill_keys(range(0, 6), self::NOW - 300);
        $table = $this->table($this->beats(48, fresh: range(0, 47), overrides: $stale));
        $server = $this->server(48);

        $first = OctaneWorkerGuard::sweep($server, $table, 47, self::NOW, fn () => true);
        $second = OctaneWorkerGuard::sweep($server, $table, 47, self::NOW + 10, fn () => true);

        $this->assertSame([0, 1, 2, 3], array_keys($first));
        $this->assertSame([4, 5, 6], array_keys($second));
    }

    public function test_octane_is_wired_to_record_heartbeats(): void
    {
        $tables = config('octane.tables');
        $name = OctaneWorkerGuard::TABLE . ':512';
        $this->assertSame(['pid' => 'int', 'at' => 'int'], $tables[$name] ?? null);
        // 生产 48 个 worker；Swoole 表的行数要留足余量
        $this->assertGreaterThanOrEqual(256, (int) explode(':', $name)[1]);

        foreach ([WorkerStarting::class, RequestReceived::class, RequestTerminated::class] as $event) {
            $this->assertContains(BeatWorkerHeartbeat::class, config('octane.listeners')[$event], $event);
        }
        // 不在 Swoole 下（测试、队列、命令行）调用什么也不做
        OctaneWorkerGuard::beat();
    }

    /**
     * @param list<int> $fresh 最近 5 秒内有心跳的 worker
     * @param array<int, int> $overrides worker 编号 → 心跳时间
     * @return array<int, array{pid: int, at: int}|null>
     */
    private function beats(int $workers, array $fresh, array $overrides): array
    {
        $beats = [];
        for ($id = 0; $id < $workers; $id++) {
            $at = $overrides[$id] ?? (in_array($id, $fresh, true) ? self::NOW - 5 : self::NOW - 60);
            $beats[$id] = ['pid' => 1000 + $id, 'at' => $at];
        }
        return $beats;
    }

    /** @param array<int, array{pid: int, at: int}|null> $beats */
    private function table(array $beats): object
    {
        return new class ($beats) {
            /** @var array<string, array{pid: int, at: int}> */
            private array $rows = [];

            public function __construct(array $beats)
            {
                foreach ($beats as $id => $beat) {
                    if ($beat !== null) {
                        $this->rows[(string) $id] = $beat;
                    }
                }
            }

            public function get(string $key, ?string $field = null): mixed
            {
                $row = $this->rows[$key] ?? false;
                return $field === null || $row === false ? $row : $row[$field];
            }

            public function set(string $key, array $value): bool
            {
                $this->rows[$key] = $value;
                return true;
            }
        };
    }

    /**
     * @param array<int, int> $pids 管理进程眼里的 pid（默认和心跳里的一致）
     * @param list<int> $busy 正在处理请求的 worker
     */
    private function server(int $workers, array $pids = [], array $busy = []): object
    {
        return new class ($workers, $pids, $busy) {
            public array $setting;

            public function __construct(int $workers, private array $pids, private array $busy)
            {
                $this->setting = ['worker_num' => $workers];
            }

            public function getWorkerPid(int $id): int
            {
                return $this->pids[$id] ?? 1000 + $id;
            }

            public function getWorkerStatus(int $id): int
            {
                return in_array($id, $this->busy, true) ? 1 : 2;
            }
        };
    }
}
