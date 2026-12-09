<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Protocols\ClashMeta;
use App\Protocols\Stash;
use App\Support\Setting;
use App\Support\SubscribeDomainRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 订阅域名走主选择组，不再强制直连 [subs-via-proxy-20261203]
 */
class SubscribeDomainRuleTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_03_000001_route_subscribe_domain_via_main_group.php';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
    }

    public function test_prepend_targets_main_group_when_present(): void
    {
        $config = ['proxy-groups' => [['name' => '$app_name', 'type' => 'select', 'proxies' => ['DIRECT']]], 'rules' => ['MATCH,$app_name']];

        $out = SubscribeDomainRule::prepend($config, 'Sub.Example.com:443');

        $this->assertSame(['DOMAIN,sub.example.com,订阅更新', 'MATCH,$app_name'], $out['rules']);
        $fallback = end($out['proxy-groups']);
        $this->assertSame('订阅更新', $fallback['name']);
        $this->assertSame('fallback', $fallback['type']);
        $this->assertTrue($fallback['hidden']);
        $this->assertSame('https://sub.example.com/', $fallback['url']);
        $this->assertArrayNotHasKey('expected-status', $fallback);
        $this->assertSame(['$app_name', 'DIRECT'], $fallback['proxies']);
    }

    public function test_fallback_group_includes_auto_group_when_present(): void
    {
        $config = ['proxy-groups' => [
            ['name' => '$app_name', 'type' => 'select', 'proxies' => ['自动选择', 'DIRECT']],
            ['name' => '自动选择', 'type' => 'url-test', 'proxies' => ['a']],
        ], 'rules' => []];

        $out = SubscribeDomainRule::prepend($config, 'sub.example.com');

        $this->assertSame(['$app_name', '自动选择', 'DIRECT'], end($out['proxy-groups'])['proxies']);
        $this->assertCount(3, $out['proxy-groups']);
        // 再插一次不会重复加组
        $this->assertCount(3, SubscribeDomainRule::prepend($out, 'sub.example.com')['proxy-groups']);
    }

    public function test_domain_strips_port_and_rejects_bad_hosts(): void
    {
        $this->assertSame('sub.example.com', SubscribeDomainRule::domain(' Sub.Example.com:8443 '));
        $this->assertSame('127.0.0.1', SubscribeDomainRule::domain('127.0.0.1:7001'));
        $this->assertNull(SubscribeDomainRule::domain('evil.com,DIRECT'));
        $this->assertNull(SubscribeDomainRule::domain("a.com\nb"));
        $this->assertNull(SubscribeDomainRule::domain('bad host'));
    }

    public function test_prepend_falls_back_to_direct_without_main_group(): void
    {
        $config = ['proxy-groups' => [['name' => 'Proxy', 'type' => 'select', 'proxies' => ['DIRECT']]], 'rules' => ['MATCH,Proxy']];

        $this->assertSame('DOMAIN,sub.example.com,DIRECT', SubscribeDomainRule::prepend($config, 'sub.example.com')['rules'][0]);
        $this->assertSame($config, SubscribeDomainRule::prepend($config, null));
        $this->assertSame($config, SubscribeDomainRule::prepend($config, '  '));
    }

    public function test_surge_and_surfboard_template_patch_and_revert(): void
    {
        $surfboard = "[Proxy Group]\nProxy = select, auto\n\n[Rule]\nDOMAIN,\$subs_domain,DIRECT\nFINAL,Proxy\n";
        $patched = SubscribeDomainRule::patchTemplate('surfboard', $surfboard);
        $this->assertStringContainsString("\nDOMAIN,\$subs_domain,Proxy\n", $patched);
        $this->assertStringNotContainsString('DOMAIN,$subs_domain,DIRECT', $patched);
        $this->assertSame($patched, SubscribeDomainRule::patchTemplate('surfboard', $patched));
        $this->assertSame($surfboard, SubscribeDomainRule::revertTemplate($patched));

        // Surfboard 模板里没有 Proxy 组就不动
        $noProxy = str_replace("Proxy = select, auto\n", "Main = select, auto\n", $surfboard);
        $this->assertSame($noProxy, SubscribeDomainRule::patchTemplate('surfboard', $noProxy));

        $surge = "[Rule]\nDOMAIN,\$subs_domain,DIRECT\nFINAL,Proxy\n";
        $this->assertSame("[Rule]\nDOMAIN,\$subs_domain,Proxy\nFINAL,Proxy\n", SubscribeDomainRule::patchTemplate('surge', $surge));
    }

    public function test_migration_updates_surge_and_surfboard_templates_and_down_reverts(): void
    {
        // 测试库里种的是本次已改好的默认模板，先改回线上那种直连写法，模拟上线前的库
        $legacy = [];
        foreach (['surge', 'surfboard'] as $name) {
            $content = DB::table('v2_subscribe_templates')->where('name', $name)->value('content');
            if (!is_string($content) || $content === '') {
                continue;
            }
            $legacy[$name] = SubscribeDomainRule::revertTemplate($content);
            $this->assertStringContainsString('DOMAIN,$subs_domain,DIRECT', $legacy[$name]);
            DB::table('v2_subscribe_templates')->where('name', $name)->update(['content' => $legacy[$name]]);
        }
        $this->assertNotEmpty($legacy);
        $migration = require base_path(self::MIGRATION);

        $migration->up();
        foreach ($legacy as $name => $content) {
            $patched = DB::table('v2_subscribe_templates')->where('name', $name)->value('content');
            $this->assertStringContainsString('DOMAIN,$subs_domain,Proxy', $patched);
            $this->assertStringNotContainsString('DOMAIN,$subs_domain,DIRECT', $patched);
            $this->assertSame(substr_count($content, "\n"), substr_count($patched, "\n"));
        }

        $migration->up();
        $migration->down();
        foreach ($legacy as $name => $content) {
            $this->assertSame($content, DB::table('v2_subscribe_templates')->where('name', $name)->value('content'));
        }
    }

    public function test_clashmeta_and_stash_subscriptions_route_subscribe_domain_via_main_group(): void
    {
        $this->mock(Setting::class, function ($mock) {
            $mock->shouldReceive('get')->andReturnUsing(fn($key, $default = null) => $key === 'app_name' ? '苏菲家宽' : $default);
        });
        $this->app['request']->headers->set('Host', 'sub.example.com');

        $base = ['port' => 443, 'type' => Server::TYPE_SHADOWSOCKS, 'password' => 'pw', 'protocol_settings' => ['cipher' => 'aes-128-gcm']];
        $servers = [
            $base + ['id' => 1, 'host' => 'hk.example.com', 'name' => '香港一'],
            $base + ['id' => 2, 'host' => 'us.example.com', 'name' => '美国一'],
        ];
        $user = ['uuid' => 'u', 'u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => null];

        $meta = Yaml::parse((new ClashMeta($user, $servers, 'mihomo', '1.19.32', 'clash-verge/v2.4.2'))->handle()->getContent());
        $this->assertSame('DOMAIN,sub.example.com,订阅更新', $meta['rules'][0]);
        $groups = array_column($meta['proxy-groups'], null, 'name');
        $this->assertArrayHasKey('苏菲家宽', $groups);
        $this->assertSame('苏菲家宽', $groups['订阅更新']['proxies'][0]);
        $this->assertSame('DIRECT', end($groups['订阅更新']['proxies']));
        $this->assertNotContains('DOMAIN,sub.example.com,DIRECT', $meta['rules']);

        $stash = Yaml::parse((new Stash($user, $servers, 'stash', '3.6.1', 'Stash/3.6.1 Clash/1.13.0'))->handle()->getContent());
        $this->assertSame('DOMAIN,sub.example.com,订阅更新', $stash['rules'][0]);
        $groups = array_column($stash['proxy-groups'], null, 'name');
        $this->assertArrayHasKey('苏菲家宽', $groups);
        $this->assertSame('苏菲家宽', $groups['订阅更新']['proxies'][0]);
        $this->assertSame('DIRECT', end($groups['订阅更新']['proxies']));
        $this->assertNotContains('DOMAIN,sub.example.com,DIRECT', $stash['rules']);
    }
}
