<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Protocols\ClashMeta;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Services\SubscribeSelection;
use App\Support\SurgePolicyGroups;
use App\Support\UserProxyGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 用户自选订阅节点：取消勾选的节点不进订阅、以后新加的节点默认进；自建分组在 Clash 系 / Surge / sing-box 里成为策略组。
 */
class SubscribeSelectionTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private ServerGroup $group;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        config(['v2board.app_name' => '苏菲家宽']);
        $this->group = new ServerGroup();
        $this->group->name = '基础';
        $this->group->save();
        $this->plan = Plan::create([
            'name' => '家宽', 'group_id' => $this->group->id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => null, 'reset_traffic_method' => 1,
            'prices' => ['monthly' => 20],
        ]);
    }

    private function server(string $name, ?int $groupId = null, int $sort = 0): Server
    {
        $server = new Server();
        $server->type = 'trojan';
        $server->name = $name;
        $server->rate = 1;
        $server->host = 'example.test';
        $server->port = '443';
        $server->server_port = 443;
        $server->group_ids = [(string) ($groupId ?? $this->group->id)];
        $server->show = true;
        $server->sort = $sort;
        $server->save();
        return $server;
    }

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(16)),
            'plan_id' => $this->plan->id, 'group_id' => $this->group->id, 'balance' => 0,
            'transfer_enable' => 100 * self::GB, 'u' => 0, 'd' => 0, 'expired_at' => time() + 30 * 86400,
        ]);
    }

    /** General（v2rayN 等）订阅里出现的节点名 */
    private function subscribedNames(User $user): array
    {
        $response = $this->get('/api/v1/client/subscribe?token=' . $user->token);
        $response->assertOk();
        preg_match_all('/#([^\r\n]+)/', base64_decode((string) $response->getContent()), $m);
        return array_map('rawurldecode', $m[1]);
    }

    // ---------------------------------------------------------------- 用户端接口

    public function test_defaults_to_everything_and_saves_only_the_users_own_nodes(): void
    {
        $hk = $this->server('香港一');
        $jp = $this->server('日本一');
        $us = $this->server('美国一');
        $otherGroup = new ServerGroup();
        $otherGroup->name = '别的组';
        $otherGroup->save();
        $foreign = $this->server('别人的', $otherGroup->id);
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/user/server/selection')->assertOk()
            ->assertJsonPath('data.excluded', [])
            ->assertJsonPath('data.groups', [])
            ->assertJsonPath('data.limits.groups', SubscribeSelection::MAX_GROUPS);

        $this->postJson('/api/v1/user/server/selection/save', [
            'excluded' => [$us->id, $foreign->id, 999999],
            'groups' => [['name' => '  常用   线路 ', 'servers' => [$jp->id, $hk->id, $foreign->id, $jp->id]]],
        ])->assertOk()
            ->assertJsonPath('data.excluded', [$us->id])
            ->assertJsonPath('data.groups.0.name', '常用 线路')
            ->assertJsonPath('data.groups.0.auto', false)
            ->assertJsonPath('data.groups.0.servers', [$jp->id, $hk->id]);

        $prefs = $user->fresh()->subscribe_prefs;
        $this->assertSame([$us->id], $prefs['excluded']);
        $this->assertIsInt($prefs['updated_at']);

        // 全选、没有分组 = 回到没动过
        $this->postJson('/api/v1/user/server/selection/save', ['excluded' => [], 'groups' => []])->assertOk();
        $this->assertNull($user->fresh()->subscribe_prefs);
    }

    public function test_rejects_dropping_every_node_and_bad_group_names(): void
    {
        $a = $this->server('a');
        $b = $this->server('b');
        $user = $this->user();
        Sanctum::actingAs($user);
        $save = fn (array $body) => $this->postJson('/api/v1/user/server/selection/save', $body + ['excluded' => [], 'groups' => []]);

        $save(['excluded' => [$a->id, $b->id]])->assertStatus(422);
        foreach (['', '   ', 'a,b', 'x=y', '/香港/', 'DIRECT', 'proxy', str_repeat('长', SubscribeSelection::MAX_NAME_LENGTH + 1), "换\u{7}行"] as $bad) {
            $this->assertSame(422, $save(['groups' => [['name' => $bad, 'servers' => []]]])->status(), "name: " . json_encode($bad));
        }
        $save(['groups' => [['name' => '常用', 'servers' => []], ['name' => '常用 ', 'servers' => []]]])->assertStatus(422);
        $save(['groups' => array_fill(0, SubscribeSelection::MAX_GROUPS + 1, ['name' => 'x', 'servers' => []])])->assertStatus(422);
        $save(['excluded' => ['abc']])->assertStatus(422);
        $this->assertNull($user->fresh()->subscribe_prefs);

        // 表情、空格、中文、括号都可以
        $save(['groups' => [['name' => '🇯🇵 日本 (AI) · 游戏-1', 'servers' => [$a->id]]]])->assertOk();
    }

    // ---------------------------------------------------------------- 订阅

    public function test_unchecked_nodes_leave_the_subscription_and_new_nodes_join_by_default(): void
    {
        $hk = $this->server('香港一', sort: 1);
        $jp = $this->server('日本一', sort: 2);
        $user = $this->user();
        $this->assertSame(['香港一', '日本一'], $this->subscribedNames($user));

        SubscribeSelection::save($user, [$jp->id], []);
        $this->assertSame(['香港一'], $this->subscribedNames($user->fresh()));

        // 后来加的节点自动进订阅
        $this->server('美国一', sort: 3);
        $this->assertSame(['香港一', '美国一'], $this->subscribedNames($user->fresh()));

        // 留下的节点都没了（删了 / 隐藏了）：给全部，不让客户端一个节点都没有
        Server::whereIn('name', ['香港一', '美国一'])->update(['show' => false]);
        $this->assertSame(['日本一'], $this->subscribedNames($user->fresh()));

        // 节点页列表照旧给全部节点（勾选状态由 selection 接口给）
        Server::query()->update(['show' => true]);
        Sanctum::actingAs($user->fresh());
        $this->assertCount(3, $this->getJson('/api/v1/user/server/fetch')->assertOk()->json('data'));
    }

    public function test_clash_meta_gets_user_groups_after_the_template_groups(): void
    {
        $this->app['request']->headers->set('Host', 'sub.example.com');
        $base = ['port' => 443, 'type' => Server::TYPE_SHADOWSOCKS, 'password' => 'pw', 'protocol_settings' => ['cipher' => 'aes-128-gcm']];
        $servers = [
            $base + ['id' => 1, 'host' => 'hk.example.com', 'name' => '香港一'],
            $base + ['id' => 2, 'host' => 'jp.example.com', 'name' => '日本一'],
            $base + ['id' => 3, 'host' => 'us.example.com', 'name' => '美国一'],
        ];
        $user = ['uuid' => 'u', 'u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => null, 'subscribe_prefs' => [
            'excluded' => [],
            'groups' => [
                ['name' => '常用', 'auto' => false, 'servers' => [2, 1]],
                ['name' => '自动选择', 'auto' => true, 'servers' => [1, 3, 99]],   // 和模板组同名 → 「自动选择 2」
                ['name' => '空组', 'auto' => false, 'servers' => [99]],               // 一个成员都没有，不出
            ],
        ]];

        foreach ([
            new ClashMeta($user, $servers, 'mihomo', '1.19.32', 'clash-verge/v2.4.2'),
            new Stash($user, $servers, 'stash', '3.6.1', 'Stash/3.6.1 Clash/1.13.0'),
        ] as $protocol) {
            $config = Yaml::parse($protocol->handle()->getContent());
            $groups = array_column($config['proxy-groups'], null, 'name');
            $names = array_column($config['proxy-groups'], 'name');

            $this->assertSame(['日本一', '香港一'], $groups['常用']['proxies']);
            $this->assertSame('select', $groups['常用']['type']);
            $this->assertSame('url-test', $groups['自动选择 2']['type']);
            $this->assertSame(['香港一', '美国一'], $groups['自动选择 2']['proxies']);
            $this->assertArrayNotHasKey('空组', $groups);

            // 组定义紧跟主选择组
            $main = $names[0];
            $this->assertSame(['常用', '自动选择 2'], array_slice($names, 1, 2), get_class($protocol));
            // 主选择组：默认项不变，自建分组在模板的组后面
            $mainMembers = $groups[$main]['proxies'];
            $this->assertNotSame('常用', $mainMembers[0]);
            $at = array_search('常用', $mainMembers, true);
            $this->assertNotFalse($at);
            $this->assertSame('自动选择 2', $mainMembers[$at + 1]);
            foreach (array_slice($mainMembers, 0, $at) as $before) {
                $this->assertArrayHasKey($before, $groups, "主选择组里自建分组前面应该只有组：{$before}");
            }
        }
    }

    public function test_info_rows_never_stand_in_for_real_nodes(): void
    {
        $groups = SubscribeSelection::clientGroups(
            ['subscribe_prefs' => ['groups' => [['name' => '常用', 'servers' => [1]]]]],
            [
                ['id' => 1, 'name' => '剩余流量：10 GB', '_info' => true],
                ['id' => 1, 'name' => '香港一'],
            ],
            ['剩余流量：10 GB', '香港一'],
        );
        $this->assertSame([['name' => '常用', 'auto' => false, 'members' => ['香港一']]], $groups);

        // 客户端不支持、没写进配置的节点不算
        $this->assertSame([], SubscribeSelection::clientGroups(
            ['subscribe_prefs' => ['groups' => [['name' => '常用', 'servers' => [1]]]]],
            [['id' => 1, 'name' => '香港一']],
            [],
        ));
    }

    public function test_surge_policy_groups_take_user_groups_without_changing_defaults(): void
    {
        $names = ['【1x】香港一🇭🇰', '【1x】日本一🇯🇵', '【1.5x】中转|美国一🇺🇸'];
        $plain = (new SurgePolicyGroups($names))->toArray();
        $groups = (new SurgePolicyGroups($names, false, [
            ['name' => '游戏', 'auto' => false, 'members' => ['【1x】日本一🇯🇵']],
            ['name' => 'Proxy', 'auto' => true, 'members' => ['【1x】香港一🇭🇰', '【1x】日本一🇯🇵']],
        ]))->toArray();

        $keys = array_keys($groups);
        $this->assertSame([SurgePolicyGroups::MAIN, '游戏', 'Proxy 2'], array_slice($keys, 0, 3));
        $this->assertSame('url-test', $groups['Proxy 2']['type']);
        $main = $groups[SurgePolicyGroups::MAIN]['members'];
        $this->assertSame($plain[SurgePolicyGroups::MAIN]['members'][0], $main[0]);
        $this->assertSame(['游戏', 'Proxy 2', 'DIRECT'], array_slice($main, -3));
        foreach ([SurgePolicyGroups::AI, SurgePolicyGroups::TELEGRAM, SurgePolicyGroups::STREAM, SurgePolicyGroups::FINAL] as $service) {
            $members = $groups[$service]['members'];
            $this->assertSame($plain[$service]['members'][0], $members[0], $service);
            $at = array_search(SurgePolicyGroups::MAIN, $members, true);
            $this->assertSame(['游戏', 'Proxy 2'], array_slice($members, $at + 1, 2), $service);
        }
        // 渲染出来是合法的组定义行
        $this->assertStringContainsString("\r\n游戏 = select, 【1x】日本一🇯🇵\r\n", "\r\n" . (new SurgePolicyGroups($names, false, [
            ['name' => '游戏', 'auto' => false, 'members' => ['【1x】日本一🇯🇵']],
        ]))->render() . "\r\n");
    }

    public function test_sing_box_gets_selector_and_urltest(): void
    {
        $outbounds = UserProxyGroups::applyToSingBox([
            ['type' => 'selector', 'tag' => '节点选择', 'outbounds' => ['自动选择', '香港一', '日本一']],
            ['type' => 'direct', 'tag' => 'direct'],
            ['type' => 'urltest', 'tag' => '自动选择', 'outbounds' => ['香港一', '日本一']],
            ['type' => 'selector', 'tag' => '🤖 AI', 'outbounds' => ['日本一', '节点选择', 'direct']],
            ['type' => 'trojan', 'tag' => '香港一'],
            ['type' => 'trojan', 'tag' => '日本一'],
        ], [
            ['name' => '常用', 'auto' => false, 'members' => ['日本一']],
            ['name' => '香港一', 'auto' => true, 'members' => ['香港一', '日本一']],
        ]);
        $byTag = array_column($outbounds, null, 'tag');
        $this->assertSame(['节点选择', '常用', '香港一 2', 'direct'], array_slice(array_column($outbounds, 'tag'), 0, 4));
        $this->assertSame(['自动选择', '常用', '香港一 2', '香港一', '日本一'], $byTag['节点选择']['outbounds']);
        $this->assertSame(['日本一', '节点选择', '常用', '香港一 2', 'direct'], $byTag['🤖 AI']['outbounds']);
        $this->assertSame('urltest', $byTag['香港一 2']['type']);
        $this->assertSame('selector', $byTag['常用']['type']);

        // 真实模板走一遍：JSON 里有组、成员是节点 tag
        $base = ['port' => 443, 'type' => Server::TYPE_TROJAN, 'password' => 'pw', 'host' => 'example.test', 'protocol_settings' => []];
        $user = ['uuid' => 'u', 'u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => null,
            'subscribe_prefs' => ['groups' => [['name' => '常用', 'servers' => [2]]]]];
        $config = json_decode((new SingBox($user, [$base + ['id' => 1, 'name' => '香港一'], $base + ['id' => 2, 'name' => '日本一']], 'sing-box', '1.12.0', 'sing-box 1.12.0'))
            ->handle()->getContent(), true);
        $byTag = array_column($config['outbounds'], null, 'tag');
        $this->assertSame(['日本一'], $byTag['常用']['outbounds']);
    }

    public function test_assistant_node_list_says_which_nodes_are_in_the_subscription(): void
    {
        $a = $this->server('香港一');
        $b = $this->server('日本一');
        $user = $this->user();
        SubscribeSelection::save($user, [$b->id], []);
        $this->assertTrue(SubscribeSelection::includes($user->fresh(), $a->id));
        $this->assertFalse(SubscribeSelection::includes($user->fresh(), $b->id));
    }
}
