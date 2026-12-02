<?php

namespace Tests\Unit;

use App\Support\SubscriptionDomainRule;
use App\Support\SubscriptionDomainTemplatePatch;
use PHPUnit\Framework\TestCase;

/**
 * 订阅域名走主选择组 [subproxy-20261202]（纯数组 / 字符串处理，不触 DB）
 */
class SubscriptionDomainRuleTest extends TestCase
{
    private function config(array $groupNames): array
    {
        return [
            'proxy-groups' => array_map(fn ($n) => ['name' => $n, 'type' => 'select', 'proxies' => ['DIRECT']], $groupNames),
            'rules' => ['GEOIP,CN,DIRECT', 'MATCH,$app_name'],
        ];
    }

    public function test_routes_subscription_domain_to_main_group_placeholder(): void
    {
        $config = SubscriptionDomainRule::prepend($this->config(['$app_name', '自动选择']), 'Sub.Example.com', '苏菲家宽');

        $this->assertSame('DOMAIN,sub.example.com,$app_name', $config['rules'][0]);
        $this->assertSame(['GEOIP,CN,DIRECT', 'MATCH,$app_name'], array_slice($config['rules'], 1));
    }

    public function test_accepts_main_group_already_named_after_site(): void
    {
        $config = SubscriptionDomainRule::prepend($this->config(['苏菲家宽']), 'sub.example.com', '苏菲家宽');

        $this->assertSame('DOMAIN,sub.example.com,苏菲家宽', $config['rules'][0]);
    }

    public function test_falls_back_to_direct_without_main_group(): void
    {
        $config = SubscriptionDomainRule::prepend($this->config(['节点选择']), 'sub.example.com', '苏菲家宽');

        $this->assertSame('DOMAIN,sub.example.com,DIRECT', $config['rules'][0]);
    }

    public function test_strips_port_and_skips_bad_hosts(): void
    {
        $this->assertSame('127.0.0.1', SubscriptionDomainRule::domain('127.0.0.1:7001'));
        $this->assertSame('sub.example.com', SubscriptionDomainRule::domain(' sub.example.com:443 '));
        $this->assertNull(SubscriptionDomainRule::domain(null));
        $this->assertNull(SubscriptionDomainRule::domain(''));
        $this->assertNull(SubscriptionDomainRule::domain('evil.com,DIRECT'));
        $this->assertNull(SubscriptionDomainRule::domain("a.com\nb"));

        $config = $this->config(['$app_name']);
        $this->assertSame($config, SubscriptionDomainRule::prepend($config, 'bad host', '苏菲家宽'));
    }

    public function test_template_patch_switches_surge_and_surfboard_rule_and_reverts(): void
    {
        $surge = "[Proxy Group]\n\$proxy_groups\n\n[Rule]\n# 强制订阅域名直连\nDOMAIN,\$subs_domain,DIRECT\n\nFINAL,Proxy\n";
        $patched = SubscriptionDomainTemplatePatch::apply($surge);

        $this->assertStringContainsString("\nDOMAIN,\$subs_domain,Proxy\n", $patched);
        $this->assertStringNotContainsString('DOMAIN,$subs_domain,DIRECT', $patched);
        $this->assertStringContainsString(SubscriptionDomainTemplatePatch::MARKER, $patched);
        $this->assertSame($patched, SubscriptionDomainTemplatePatch::apply($patched));
        $this->assertSame($surge, SubscriptionDomainTemplatePatch::revert($patched));

        $surfboard = "[Proxy Group]\nProxy = select, auto, \$proxy_group\n[Rule]\n# 强制订阅域名直连\r\nDOMAIN,\$subs_domain,DIRECT\r\n";
        $this->assertStringContainsString("DOMAIN,\$subs_domain,Proxy\r\n", SubscriptionDomainTemplatePatch::apply($surfboard));
        $this->assertSame($surfboard, SubscriptionDomainTemplatePatch::revert(SubscriptionDomainTemplatePatch::apply($surfboard)));
    }

    public function test_template_patch_leaves_templates_without_proxy_group(): void
    {
        $content = "[Proxy Group]\nPROXY = select, a\n[Rule]\nDOMAIN,\$subs_domain,DIRECT\n";

        $this->assertSame($content, SubscriptionDomainTemplatePatch::apply($content));
    }
}
