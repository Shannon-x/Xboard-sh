<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Protocols\ClashMeta;
use App\Protocols\Stash;
use App\Support\Setting;
use App\Support\SubscriptionDomainTemplatePatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 下发的订阅里订阅域名走主选择组，不再直连；surge、surfboard 模板由迁移改成走 Proxy [subproxy-20261202]
 */
class SubscriptionDomainViaProxyTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_03_000001_route_subscribe_domain_via_proxy.php';

    private const TEMPLATE = <<<'YAML'
mixed-port: 7890
mode: rule
proxies:
proxy-groups:
  - name: $app_name
    type: select
    proxies:
      - DIRECT
rules:
  - GEOIP,CN,DIRECT,no-resolve
  - MATCH,$app_name

YAML;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        $this->mock(Setting::class, function ($mock) {
            $mock->shouldReceive('get')->andReturnUsing(fn ($key, $default = null) => $key === 'app_name' ? '苏菲家宽' : $default);
        });
    }

    private function setTemplate(string $name, string $content): void
    {
        DB::table('v2_subscribe_templates')->where('name', $name)->update(['content' => $content]);
        Cache::store('redis')->forget("subscribe_template:{$name}");
    }

    private function servers(): array
    {
        $base = ['port' => 443, 'type' => Server::TYPE_SHADOWSOCKS, 'password' => 'pw', 'protocol_settings' => ['cipher' => 'aes-128-gcm']];

        return [$base + ['id' => 1, 'host' => 'hk.example.com', 'name' => '香港一']];
    }

    private function user(): array
    {
        return ['uuid' => 'u', 'u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => null];
    }

    public function test_clash_meta_and_stash_route_subscription_domain_to_main_group(): void
    {
        $this->setTemplate('clashmeta', self::TEMPLATE);
        $this->setTemplate('stash', self::TEMPLATE);
        request()->headers->set('Host', 'sub.example.com');

        $meta = Yaml::parse((new ClashMeta($this->user(), $this->servers(), 'mihomo', '1.19.32', 'clash-verge/v2.4.2'))->handle()->getContent());
        $this->assertSame('DOMAIN,sub.example.com,苏菲家宽', $meta['rules'][0]);
        $this->assertNotContains('DOMAIN,sub.example.com,DIRECT', $meta['rules']);

        $stash = Yaml::parse((new Stash($this->user(), $this->servers(), 'stash', '3.6.1', 'Stash/3.6.1 Clash/1.11.0'))->handle()->getContent());
        $this->assertSame('DOMAIN,sub.example.com,苏菲家宽', $stash['rules'][0]);
    }

    public function test_migration_switches_surge_and_surfboard_templates_and_down_reverts(): void
    {
        $surge = "[Proxy Group]\n\$proxy_groups\n\n[Rule]\n# 强制订阅域名直连\nDOMAIN,\$subs_domain,DIRECT\nFINAL,Proxy\n";
        $surfboard = "[Proxy Group]\nProxy = select, auto, \$proxy_group\n\n[Rule]\n# 强制订阅域名直连\nDOMAIN,\$subs_domain,DIRECT\nFINAL,Proxy\n";
        $this->setTemplate('surge', $surge);
        $this->setTemplate('surfboard', $surfboard);
        $clashmeta = DB::table('v2_subscribe_templates')->where('name', 'clashmeta')->value('content');

        $migration = require base_path(self::MIGRATION);
        $migration->up();

        $this->assertSame(SubscriptionDomainTemplatePatch::apply($surge), DB::table('v2_subscribe_templates')->where('name', 'surge')->value('content'));
        $this->assertStringContainsString('DOMAIN,$subs_domain,Proxy', DB::table('v2_subscribe_templates')->where('name', 'surfboard')->value('content'));
        $this->assertSame($clashmeta, DB::table('v2_subscribe_templates')->where('name', 'clashmeta')->value('content'));

        $migration->up();
        $this->assertSame(SubscriptionDomainTemplatePatch::apply($surge), DB::table('v2_subscribe_templates')->where('name', 'surge')->value('content'));

        $migration->down();
        $this->assertSame($surge, DB::table('v2_subscribe_templates')->where('name', 'surge')->value('content'));
        $this->assertSame($surfboard, DB::table('v2_subscribe_templates')->where('name', 'surfboard')->value('content'));
    }
}
