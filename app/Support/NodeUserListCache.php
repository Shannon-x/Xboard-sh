<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
 */
final class NodeUserListCache
{
    public const GENERATION_KEY = 'node_user_list:generation';
    public const DEFAULT_TTL = 10;
    /** 等别人查库最多等几秒；等不到就自己查，不让节点拉名单失败 */
    private const LOCK_WAIT = 5;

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
        $key = 'node_user_list:' . self::generation() . ':' . implode(',', $groupIds);

        $hit = Cache::get($key);
        if ($hit instanceof Collection) {
            return $hit;
        }
        try {
            return Cache::lock($key . ':lock', 30)->block(self::LOCK_WAIT, function () use ($key, $ttl, $load) {
                $hit = Cache::get($key);
                if ($hit instanceof Collection) {
                    return $hit;
                }
                $users = $load();
                Cache::put($key, $users, $ttl);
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
}
