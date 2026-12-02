<?php

namespace Tests\Unit;

use App\Support\IpCheckRuleTemplatePatch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 测 IP 网站跟主选择组同出口的模板补丁 [ipcheck-20261202]（纯字符串处理，不触 DB）
 */
class IpCheckRuleTemplatePatchTest extends TestCase
{
    /** 线上 clashmeta 模板的写法：规则集带 proxy: DIRECT，块之间有空行和注释 */
    private const META = <<<'YAML'
mixed-port: 7890
proxies:
proxy-groups:
  - name: $app_name
    type: select
    proxies:
      - DIRECT
  - name: 🐟 漏网之鱼
    type: select
    proxies:
      - $app_name
      - DIRECT
# 规则集
rule-providers:
  # 广告
  reject:
    type: http
    proxy: DIRECT
    behavior: domain
    url: "https://example.invalid/reject.txt"
    path: ./ruleset/reject.yaml
    interval: 86400

  direct:
    type: http
    proxy: DIRECT
    behavior: domain
    url: "https://example.invalid/direct.txt"
    path: ./ruleset/direct.yaml
    interval: 86400

# 规则
rules:
  - RULE-SET,reject,🛑 广告拦截
  - RULE-SET,direct,DIRECT
  - RULE-SET,cncidr,DIRECT,no-resolve
  - GEOIP,CN,DIRECT,no-resolve
  - MATCH,🐟 漏网之鱼

YAML;

    public function test_adds_provider_and_rule_right_after_domestic_direct_list(): void
    {
        $config = Yaml::parse(IpCheckRuleTemplatePatch::apply(self::META));

        $this->assertSame(['reject', 'direct', 'tools'], array_keys($config['rule-providers']));
        $this->assertSame([
            'type' => 'http',
            'proxy' => 'DIRECT',
            'behavior' => 'domain',
            'url' => IpCheckRuleTemplatePatch::URL,
            'path' => './ruleset/meta/tools.yaml',
            'interval' => 86400,
        ], $config['rule-providers']['tools']);

        // 广告拦截、国内名单照旧在前；测 IP 网站在兜底之前跟主组走
        $this->assertSame([
            'RULE-SET,reject,🛑 广告拦截',
            'RULE-SET,direct,DIRECT',
            'RULE-SET,tools,$app_name',
            'RULE-SET,cncidr,DIRECT,no-resolve',
            'GEOIP,CN,DIRECT,no-resolve',
            'MATCH,🐟 漏网之鱼',
        ], $config['rules']);

        // 没有新增分组
        $this->assertSame(['$app_name', '🐟 漏网之鱼'], array_column($config['proxy-groups'], 'name'));
    }

    public function test_follows_template_style_without_proxy_field(): void
    {
        // Stash 模板的规则集不写 proxy
        $stash = str_replace("    proxy: DIRECT\n", '', self::META);
        $config = Yaml::parse(IpCheckRuleTemplatePatch::apply($stash));

        $this->assertArrayNotHasKey('proxy', $config['rule-providers']['tools']);
        $this->assertContains('RULE-SET,tools,$app_name', $config['rules']);
    }

    public function test_is_idempotent_and_revert_restores_the_original(): void
    {
        $patched = IpCheckRuleTemplatePatch::apply(self::META);

        $this->assertNotSame(self::META, $patched);
        $this->assertSame($patched, IpCheckRuleTemplatePatch::apply($patched));
        $this->assertSame(self::META, IpCheckRuleTemplatePatch::revert($patched));
        $this->assertSame(self::META, IpCheckRuleTemplatePatch::revert(self::META));
    }

    public function test_keeps_crlf_line_endings(): void
    {
        $crlf = str_replace("\n", "\r\n", self::META);
        $patched = IpCheckRuleTemplatePatch::apply($crlf);

        // 新加的行也用 CRLF
        $this->assertSame(substr_count($patched, "\n"), substr_count($patched, "\r\n"));
        $this->assertSame(substr_count($crlf, "\n") + 10, substr_count($patched, "\n"));
        $this->assertSame($crlf, IpCheckRuleTemplatePatch::revert($patched));
    }

    public function test_handles_rules_written_before_providers(): void
    {
        $head = strstr(self::META, '# 规则集', true);
        $providers = strstr(strstr(self::META, '# 规则集'), '# 规则' . "\n", true);
        $rules = strstr(self::META, '# 规则' . "\n");
        $reordered = $head . $rules . $providers;

        $patched = IpCheckRuleTemplatePatch::apply($reordered);
        $config = Yaml::parse($patched);

        $this->assertArrayHasKey('tools', $config['rule-providers']);
        $this->assertSame('RULE-SET,tools,$app_name', $config['rules'][2]);
        $this->assertSame($reordered, IpCheckRuleTemplatePatch::revert($patched));
    }

    public function test_skips_templates_it_does_not_recognise(): void
    {
        // 全新安装的默认模板没有规则集，兜底就是 MATCH,$app_name
        $default = file_get_contents(dirname(__DIR__, 2) . '/resources/rules/default.clash.yaml');
        $this->assertSame($default, IpCheckRuleTemplatePatch::apply($default));

        // 运营删掉了国内名单：找不到锚点就不动
        $noDirect = str_replace("  - RULE-SET,direct,DIRECT\n", '', self::META);
        $this->assertSame($noDirect, IpCheckRuleTemplatePatch::apply($noDirect));

        // 运营自己已经有同名规则集：不覆盖
        $own = str_replace("  direct:\n", "  tools:\n    type: http\n    behavior: domain\n    url: \"https://example.invalid/tools.txt\"\n    path: ./ruleset/tools.yaml\n    interval: 86400\n  direct:\n", self::META);
        $this->assertSame($own, IpCheckRuleTemplatePatch::apply($own));
        // 撤回时也不碰别人的同名规则集
        $this->assertSame($own, IpCheckRuleTemplatePatch::revert($own));
    }
}
