<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 节点用户名单的短缓存：同一组合的节点共用一次查询。
 *
 * 几百个节点每分钟各拉一次名单，大多数节点属于同几个权限组组合，查出来的名单完全相同。
 * 按「排好序的组 id + 代数」缓存几秒，同组合的节点在这几秒里只查一次库；
 * 同一时刻几个节点一起来时用锁排队，只有第一个查库，其余等它的结果（single-flight）。
 *
 * 不会更陈旧：用户上会影响名单的字段一改（UserObserver，与派发 NodeUserSyncJob 是同一组字段）、
 * 套餐的增值 / 包含组一改（PlanCustomizationService::forgetAddonCaches），以及 NodeSyncService
 * 每次推送用户变动（流量用完、到期这类批量 update 不走模型事件的）前，都把代数加一，
 * 之后的拉取一律重新查。其余没经过这些路径的改动最多晚 ttl() 秒被节点看到。
 *
 * 缓存时长读后台设置 server_user_list_cache_ttl（秒，默认 10，填 0 关闭）。
 *
 * 名单本身放本机内存盘（cache.stores.node_users，默认 /dev/shm），不进 Redis。一份名单 0.6～2.2MB，
 * 四十多个组合每 10 秒各重写一次；Redis 开着 AOF，这些 SET 原样进追加日志，生产实测占 AOF 字节数的 75%
 * （约 2 MB/s，一天 170 GB 落盘），而它只是几秒就过期的缓存。代数和排队用的锁很小，仍在 Redis 里，
 * 所以各容器（web、ws-server、horizon）各存各的名单、认同一个代数，失效照旧立刻生效。
 * 内存盘不可用（没有 /dev/shm、写满）时退回 Redis，行为与原来一样。
 */
final class NodeUserListCache
{
    public const GENERATION_KEY = 'node_user_list:generation';
    public const DEFAULT_TTL = 10;
    /** 本机名单用的缓存 store（config/cache.php） */
    public const LOCAL_STORE = 'node_users';
    /** 等别人查库最多等几秒；等不到就自己查，不让节点拉名单失败 */
    private const LOCK_WAIT = 5;

    /** 上一次记「内存盘不可用」日志的时间：每个进程每分钟最多记一条 */
    private static int $lastLocalFailureLog = 0;

    public static function ttl(): int
    {
        return max(0, (int) admin_setting('server_user_list_cache_ttl', self::DEFAULT_TTL));
    }

    /**
     * @param list<int> $groupIds
     * @param Closure(): Collection $load
     */
    public static function remember(array $groupIds, Closure $load): Collection
    {
        $ttl = self::ttl();
        if ($ttl === 0) {
            return $load();
        }
        $groupIds = array_values(array_unique($groupIds));
        sort($groupIds);
        $generation = self::generation();
        $combo = implode(',', $groupIds);

        $hit = self::read($combo, $generation);
        if ($hit !== null) {
            return $hit;
        }
        try {
            return Cache::lock("node_user_list:{$generation}:{$combo}:lock", 30)
                ->block(self::LOCK_WAIT, function () use ($combo, $generation, $ttl, $load) {
                    $hit = self::read($combo, $generation);
                    if ($hit !== null) {
                        return $hit;
                    }
                    $users = $load();
                    self::write($combo, $generation, $users, $ttl);
                    return $users;
                });
        } catch (LockTimeoutException) {
            return $load();
        }
    }

    /** 用户可用性或归属变了：之后的拉取都重新查库 */
    public static function invalidate(): void
    {
        Cache::add(self::GENERATION_KEY, 0);
        Cache::increment(self::GENERATION_KEY);
    }

    /**
     * 在事务里改了用户 / 套餐时用：现在失效一次，提交后再失效一次。只在提交后失效的话，
     * 提交前这段时间有节点来拉会把旧名单按新代数缓存下来；只在现在失效则相反。
     */
    public static function invalidateAfterCommit(): void
    {
        self::invalidate();
        DB::afterCommit(static fn () => self::invalidate());
    }

    private static function generation(): int
    {
        return (int) Cache::get(self::GENERATION_KEY, 0);
    }

    /**
     * 本机键不带代数：每个组合只占一个文件，新一代的名单原地覆盖旧的，不会攒下没人再读的旧文件。
     * 代数存在值里，读的时候核对。
     */
    private static function localKey(string $combo): string
    {
        return 'node_user_list:' . $combo;
    }

    /** 退回 Redis 时用的键，与原来的格式相同（带代数，靠 TTL 过期） */
    private static function sharedKey(string $combo, int $generation): string
    {
        return "node_user_list:{$generation}:{$combo}";
    }

    private static function read(string $combo, int $generation): ?Collection
    {
        $local = self::local();
        if ($local !== null) {
            try {
                $hit = $local->get(self::localKey($combo));
                if (is_array($hit) && ($hit['g'] ?? null) === $generation) {
                    $users = self::unpack($hit['v'] ?? null);
                    if ($users !== null) {
                        return $users;
                    }
                }
            } catch (\Throwable $e) {
                self::reportLocalFailure($e);
            }
        }
        // 内存盘写不进去时名单在 Redis 里（见 write）；平时这里是一次很小的未命中
        $hit = self::unpack(Cache::get(self::sharedKey($combo, $generation)));
        return $hit;
    }

    private static function write(string $combo, int $generation, Collection $users, int $ttl): void
    {
        $packed = self::pack($users);
        $local = self::local();
        if ($local !== null) {
            try {
                if ($local->put(self::localKey($combo), ['g' => $generation, 'v' => $packed], $ttl)) {
                    return;
                }
            } catch (\Throwable $e) {
                self::reportLocalFailure($e);
            }
        }
        Cache::put(self::sharedKey($combo, $generation), $packed, $ttl);
    }

    private static function local(): ?Repository
    {
        if (config('cache.stores.' . self::LOCAL_STORE) === null) {
            return null;
        }
        try {
            return Cache::store(self::LOCAL_STORE);
        } catch (\Throwable $e) {
            self::reportLocalFailure($e);
            return null;
        }
    }

    private static function reportLocalFailure(\Throwable $e): void
    {
        $now = time();
        if ($now - self::$lastLocalFailureLog < 60) {
            return;
        }
        self::$lastLocalFailureLog = $now;
        Log::warning('[node-user-list] 本机缓存不可用，名单退回 Redis（会增加 Redis 落盘量）', ['error' => $e->getMessage()]);
    }

    /**
     * 名单是几千到一万多行、列完全相同的 stdClass。按「列名一份 + 每行只存值」打包，
     * 比逐个序列化对象小一半，也不依赖反序列化时允许哪些类。行不是这种形状时原样存。
     *
     * @return array{c: list<string>, r: list<list<mixed>>}|array{raw: Collection}
     */
    private static function pack(Collection $users): array
    {
        $columns = null;
        $rows = [];
        foreach ($users as $user) {
            if (!$user instanceof \stdClass) {
                return ['raw' => $users];
            }
            $fields = get_object_vars($user);
            $columns ??= array_keys($fields);
            if (array_keys($fields) !== $columns) {
                return ['raw' => $users];
            }
            $rows[] = array_values($fields);
        }
        return ['c' => $columns ?? [], 'r' => $rows];
    }

    private static function unpack(mixed $packed): ?Collection
    {
        if (!is_array($packed)) {
            return null;
        }
        if (isset($packed['raw'])) {
            return $packed['raw'] instanceof Collection ? $packed['raw'] : null;
        }
        if (!isset($packed['c'], $packed['r']) || !is_array($packed['c']) || !is_array($packed['r'])) {
            return null;
        }
        $columns = $packed['c'];
        $users = [];
        foreach ($packed['r'] as $row) {
            $users[] = (object) array_combine($columns, $row);
        }
        return new Collection($users);
    }
}
