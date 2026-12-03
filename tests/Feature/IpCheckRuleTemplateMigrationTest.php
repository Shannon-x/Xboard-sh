<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Protocols\ClashMeta;
use App\Support\IpCheckRuleTemplatePatch;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 迁移把测 IP 网站规则集打进库里的 clashmeta、stash 模板，下发的订阅里只剩中性的 tools 规则集，不带注释 [ipcheck-20261202]
 */
class IpCheckRuleTemplateMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_02_000001_route_ip_check_sites_to_main_group.php';

    private const TEMPLATE = <<<'YAML'
mixed-port: 7890
mode: rule
proxies:
proxy-groups:
  - name: $app_name
    type: select
    proxies:
      - 自动选择
      - DIRECT
  - name: 自动选择
    type: url-test
    url: http://www.gstatic.com/generate_204
    interval: 300
    proxies:
      - '/.*/'
  - name: 🐟 漏网之鱼
    type: select
    proxies:
      - $app_name
      - DIRECT
rule-providers:
  direct:
    type: http
    proxy: DIRECT
    behavior: domain
    url: "https://example.invalid/direct.txt"
    path: ./ruleset/direct.yaml
    interval: 86400

rules:
  - RULE-SET,direct,DIRECT
  - GEOIP,CN,DIRECT,no-resolve
  - MATCH,🐟 漏网之鱼

YAML;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
    }

    private function setTemplate(string $name, string $content): void
    {
        DB::table('v2_subscribe_templates')->where('name', $name)->update(['content' => $content]);
        Cache::store('redis')->forget("subscribe_template:{$name}");
    }

    private function template(string $name): string
    {
        return DB::table('v2_subscribe_templates')->where('name', $name)->value('content');
    }

    public function test_patches_clashmeta_and_stash_and_down_reverts(): void
    {
        $stash = str_replace("    proxy: DIRECT\n", '', self::TEMPLATE);
        $clash = $this->template('clash');
        $this->setTemplate('clashmeta', self::TEMPLATE);
        $this->setTemplate('stash', $stash);

        $migration = require base_path(self::MIGRATION);
        $migration->up();

        $this->assertSame(IpCheckRuleTemplatePatch::apply(self::TEMPLATE), $this->template('clashmeta'));
        $this->assertSame(IpCheckRuleTemplatePatch::apply($stash), $this->template('stash'));
        $this->assertNotSame(self::TEMPLATE, $this->template('clashmeta'));
        // 老 Clash 模板不动
        $this->assertSame($clash, $this->template('clash'));

        // 重跑不重复加
        $migration->up();
        $this->assertSame(IpCheckRuleTemplatePatch::apply(self::TEMPLATE), $this->template('clashmeta'));

        $migration->down();
        $this->assertSame(self::TEMPLATE, $this->template('clashmeta'));
        $this->assertSame($stash, $this->template('stash'));
    }

    public function test_fresh_default_templates_are_left_alone(): void
    {
        $before = DB::table('v2_subscribe_templates')->pluck('content', 'name')->all();

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($before, DB::table('v2_subscribe_templates')->pluck('content', 'name')->all());
    }

    public function test_subscription_routes_ip_check_sites_to_the_main_group_without_comments(): void
    {
        $this->mock(Setting::class, function ($mock) {
            $mock->shouldReceive('get')->andReturnUsing(fn($key, $default = null) => $key === 'app_name' ? '苏菲家宽' : $default);
        });
        $this->setTemplate('clashmeta', self::TEMPLATE);
        (require base_path(self::MIGRATION))->up();
        Cache::store('redis')->forget('subscribe_template:clashmeta');

        $base = ['port' => 443, 'type' => Server::TYPE_SHADOWSOCKS, 'password' => 'pw', 'protocol_settings' => ['cipher' => 'aes-128-gcm']];
        $servers = [
            $base + ['id' => 1, 'host' => 'hk.example.com', 'name' => '香港一'],
            $base + ['id' => 2, 'host' => 'us.example.com', 'name' => '美国一'],
        ];
        // Clash Verge 这类拿完整模板的客户端
        $protocol = new ClashMeta(['uuid' => 'u', 'u' => 0, 'd' => 0, 'transfer_enable' => 1, 'expired_at' => null], $servers, 'mihomo', '1.19.32', 'clash-verge/v2.4.2');
        $yaml = $protocol->handle()->getContent();
        $config = Yaml::parse($yaml);

        $this->assertSame(['direct', 'tools'], array_keys($config['rule-providers']));
        $this->assertSame('./ruleset/meta/tools.yaml', $config['rule-providers']['tools']['path']);

        $rules = array_values(array_filter($config['rules'], fn($r) => !str_starts_with($r, 'DOMAIN,')));
        $this->assertSame(['RULE-SET,direct,DIRECT', 'RULE-SET,tools,苏菲家宽', 'GEOIP,CN,DIRECT,no-resolve', 'MATCH,🐟 漏网之鱼'], $rules);

        // 不新增分组（订阅更新兜底组是订阅域名规则加的隐藏组，不算），注释不下发
        $this->assertSame(['苏菲家宽', '自动选择', '🐟 漏网之鱼', '订阅更新'], array_column($config['proxy-groups'], 'name'));
        $this->assertStringNotContainsString(IpCheckRuleTemplatePatch::MARKER, $yaml);
        $this->assertStringNotContainsString('测 IP', $yaml);
    }
}
