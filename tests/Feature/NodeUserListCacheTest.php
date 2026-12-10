<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Services\NodeSyncService;
use App\Services\ServerService;
use App\Support\NodeUserListCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 同组合的节点共用几秒内的同一份名单；影响名单的改动立刻让缓存失效。
 */
class NodeUserListCacheTest extends TestCase
{
    use RefreshDatabase;

    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        config(['cache.stores.node_users' => ['driver' => 'array']]);
        Cache::forgetDriver(NodeUserListCache::LOCAL_STORE);
        app()->forgetScopedInstances();
        Cache::flush();
        DB::listen(function ($query) {
            // sqlite 用双引号、MySQL 用反引号括表名
            if (preg_match('/\bfrom\s+[`"]?v2_user[`"]?(\s|$)/i', $query->sql)) {
                $this->queries++;
            }
        });
    }

    private function node(string $name, array $groupIds): Server
    {
        return Server::create([
            'type' => 'vless', 'name' => $name, 'group_ids' => array_map('strval', $groupIds), 'route_ids' => [],
            'host' => 'n.example.test', 'port' => '443', 'server_port' => 443, 'rate' => '1', 'show' => 1,
            'protocol_settings' => [],
        ]);
    }

    private function user(int $groupId, array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(8) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(),
            'token' => Str::random(32), 'group_id' => $groupId, 'transfer_enable' => 1 << 30,
            'expired_at' => time() + 30 * 86400,
        ]);
    }

    private function ids(Server $node): array
    {
        return ServerService::getAvailableUsers($node)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    public function test_nodes_with_the_same_groups_share_one_query(): void
    {
        $a = $this->user(1);
        $b = $this->user(2);
        $tokyo = $this->node('Tokyo', [1, 2]);
        $osaka = $this->node('Osaka', [2, 1]);   // 顺序不同，组合相同
        $other = $this->node('Other', [2]);

        $this->queries = 0;
        $this->assertSame([$a->id, $b->id], $this->ids($tokyo));
        $first = $this->queries;
        $this->assertGreaterThan(0, $first);
        $this->assertSame([$a->id, $b->id], $this->ids($osaka));
        $this->assertSame($first, $this->queries, '同组合的第二个节点不再查库');
        $this->assertSame([$b->id], $this->ids($other));
        $this->assertGreaterThan($first, $this->queries, '不同组合各查各的');
    }

    public function test_changes_through_models_and_sync_pushes_show_up_immediately(): void
    {
        $node = $this->node('Tokyo', [1]);
        $a = $this->user(1);
        $this->assertSame([$a->id], $this->ids($node));

        $b = $this->user(1);
        $this->assertSame([$a->id, $b->id], $this->ids($node), '新用户');

        $a->update(['banned' => 1]);
        $this->assertSame([$b->id], $this->ids($node), '封禁');

        // 流量用完是批量 update，不走模型事件；CheckTrafficExceeded 推 remove 时一并失效
        User::whereKey($b->id)->update(['u' => 1 << 30]);
        $this->assertSame([$b->id], $this->ids($node), '没经过失效路径的改动先用缓存');
        NodeSyncService::notifyUsersUnavailable([$b->fresh()]);
        $this->assertSame([], $this->ids($node));
    }

    public function test_cached_list_expires_after_ttl(): void
    {
        $node = $this->node('Tokyo', [1]);
        $a = $this->user(1);
        $this->assertSame([$a->id], $this->ids($node));
        User::whereKey($a->id)->update(['banned' => 1]);   // 不走模型事件
        $this->assertSame([$a->id], $this->ids($node));

        $this->travel(NodeUserListCache::DEFAULT_TTL + 1)->seconds();
        $this->assertSame([], $this->ids($node));
    }

    public function test_plan_included_group_change_invalidates(): void
    {
        $node = $this->node('VIP', [7]);
        $plan = Plan::create(['name' => '月付', 'group_id' => 1, 'show' => true, 'sell' => true, 'renew' => true, 'transfer_enable' => 100, 'prices' => ['monthly' => 10]]);
        $user = $this->user(1, ['plan_id' => $plan->id]);
        $this->assertSame([], $this->ids($node));

        $plan->update(['customization' => ['addon_groups' => [7 => ['mode' => 'included']]]]);
        $this->assertSame([$user->id], $this->ids($node));
    }

    public function test_lists_stay_out_of_the_shared_store(): void
    {
        $node = $this->node('Tokyo', [2, 1]);
        $a = $this->user(1);
        $this->assertSame([$a->id], $this->ids($node));

        $generation = (int) Cache::get(NodeUserListCache::GENERATION_KEY);
        $this->assertNull(Cache::get("node_user_list:{$generation}:1,2"), '名单不该写进默认 store（Redis）');
        $local = Cache::store(NodeUserListCache::LOCAL_STORE)->get('node_user_list:1,2');
        $this->assertSame($generation, $local['g']);
        $this->assertSame(['id', 'uuid', 'speed_limit', 'device_limit'], $local['v']['c']);
        $this->assertCount(1, $local['v']['r']);
    }

    public function test_cached_rows_come_back_in_the_same_shape(): void
    {
        $node = $this->node('Tokyo', [1]);
        $a = $this->user(1, ['speed_limit' => 50, 'device_limit' => 3]);
        $this->user(1);

        $fresh = ServerService::getAvailableUsers($node);
        $this->queries = 0;
        $cached = ServerService::getAvailableUsers($node);
        $this->assertSame(0, $this->queries);
        $this->assertEquals($fresh->all(), $cached->all());
        $row = $cached->firstWhere('id', $a->id);
        $this->assertInstanceOf(\stdClass::class, $row);
        $this->assertSame($a->uuid, $row->uuid);
        $this->assertEquals(50, $row->speed_limit);
        $this->assertEquals(3, $row->device_limit);
    }

    public function test_file_store_keeps_one_file_per_combination(): void
    {
        $dir = sys_get_temp_dir() . '/xboard-node-users-' . Str::random(8);
        config(['cache.stores.node_users' => ['driver' => 'file', 'path' => $dir]]);
        Cache::forgetDriver(NodeUserListCache::LOCAL_STORE);
        try {
            $node = $this->node('Tokyo', [1]);
            $a = $this->user(1);
            $this->assertSame([$a->id], $this->ids($node));
            $this->queries = 0;
            $this->assertSame([$a->id], $this->ids($node));
            $this->assertSame(0, $this->queries, '第二次从本机文件读');

            // 代数一变，同一个文件原地覆盖：旧一代的名单不会留在内存盘里占地方
            $b = $this->user(1);
            $this->assertSame([$a->id, $b->id], $this->ids($node));
            $c = $this->user(1);
            $this->assertSame([$a->id, $b->id, $c->id], $this->ids($node));
            $files = iterator_to_array(new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            ));
            $this->assertCount(1, $files);
        } finally {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($dir);
        }
    }

    public function test_falls_back_to_the_shared_store_when_the_local_one_is_unusable(): void
    {
        // 目录建不出来（父路径是个文件）：相当于没有 /dev/shm 或内存盘写满
        $blocker = tempnam(sys_get_temp_dir(), 'xb');
        config(['cache.stores.node_users' => ['driver' => 'file', 'path' => $blocker . '/sub']]);
        Cache::forgetDriver(NodeUserListCache::LOCAL_STORE);
        Log::spy();
        try {
            $node = $this->node('Tokyo', [1]);
            $a = $this->user(1);
            $this->assertSame([$a->id], $this->ids($node));
            $this->queries = 0;
            $this->assertSame([$a->id], $this->ids($node));
            $this->assertSame(0, $this->queries, '退回默认 store 后仍然只查一次库');

            $b = $this->user(1);
            $this->assertSame([$a->id, $b->id], $this->ids($node), '失效照常生效');
            Log::shouldHaveReceived('warning')->atLeast()->once();
        } finally {
            @unlink($blocker);
        }
    }

    public function test_an_entry_from_before_the_upgrade_is_ignored(): void
    {
        // 升级前的版本把整个 Collection 存在「带代数的键」里；新版本读到它当作没命中，重新查
        $node = $this->node('Tokyo', [1]);
        $a = $this->user(1);
        $generation = (int) Cache::get(NodeUserListCache::GENERATION_KEY);
        Cache::put("node_user_list:{$generation}:1", collect([(object) ['id' => 999999]]), 10);

        $this->assertSame([$a->id], $this->ids($node));
    }

    public function test_zero_ttl_turns_the_cache_off(): void
    {
        admin_setting(['server_user_list_cache_ttl' => 0]);
        $node = $this->node('Tokyo', [1]);
        $a = $this->user(1);
        $this->assertSame([$a->id], $this->ids($node));
        User::whereKey($a->id)->update(['banned' => 1]);
        $this->assertSame([], $this->ids($node));
    }
}
