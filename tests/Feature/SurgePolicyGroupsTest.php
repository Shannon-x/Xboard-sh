<?php

namespace Tests\Feature;

use App\Support\SurgePolicyGroups;
use Tests\TestCase;

/**
 * Surge 订阅按地区 / 线路倍率分组（工单 #5724：「现在是一个大列表，非常杂乱，建议像 clash 那样分组，组内可以 auto」）。
 * 节点名取自现网命名规则。
 */
class SurgePolicyGroupsTest extends TestCase
{
    private const NAMES = [
        '苏菲家宽官网地址：sufe.us/ai.sufe.pro',
        '官网地址防失联发布页：sufe.uk',
        '【6x】透传专线|香港动态家宽-01🇭🇰',
        '【6x】透传专线|美国一🇺🇸',
        '【6x】透传专线|日本NTT家宽',
        '优秀|【3x】中转|香港动态家宽-01🇭🇰',
        '【3x】中转|美国一🇺🇸',
        '【3x】中转|高速新加坡01🇸🇬',
        '优秀｜【3x】中转|新日本KDDI家宽🇯🇵',
        '【3x】中转|台湾🇹🇼',
        '优秀|[3x]中转|台湾hinet家宽02',
        '【3x】中转|台湾seednet动态家宽🇹🇼',
        '【3x】中转|日本NTT家宽',
        '【3x】中转|韩国KT家宽',
        '【3x】中转|英国',
        '【10x】三网优化|美国一🇺🇸',
        '【10x】中转|美国二🇺🇸',
        '优秀|cf加速|香港动态家宽-01🇭🇰',
        'cf加速|日本KDDI家宽🇯🇵',
        '香港动态家宽-01 hy2🇭🇰',
        '日本樱花10gbps🌸hy2',
        '【第一】美国AT&T静态',
        '【10x】日本星链家宽ss【不可直连！小白不要连接！】',
    ];

    private function policyGroups(array $names = self::NAMES, bool $smart = false): array
    {
        return (new SurgePolicyGroups($names, $smart))->toArray();
    }

    public function test_main_group_lists_groups_not_every_node(): void
    {
        $g = $this->policyGroups();
        $this->assertSame([
            '自动选择', '故障转移',
            '🇭🇰 香港节点', '🇹🇼 台湾节点', '🇯🇵 日本节点', '🇺🇸 美国节点', '🇸🇬 新加坡节点', '🇰🇷 韩国节点', '🌍 其他地区',
            '🚇 1.5x 中转节点', '🛣️ 8x 专线节点', '🌐 10x 三网优化', '☁️ cf加速节点',
            'DIRECT',
        ], $g['Proxy']['members']);
    }

    public function test_auto_pools_skip_info_heavy_and_cf_nodes(): void
    {
        $auto = $this->policyGroups()['自动选择']['members'];
        foreach ($auto as $n) {
            $this->assertDoesNotMatchRegularExpression('/(6x|10x|cf加速|官网|不可直连|seednet|NTT)/u', $n);
        }
        $this->assertContains('【3x】中转|美国一🇺🇸', $auto);
        $this->assertContains('香港动态家宽-01 hy2🇭🇰', $auto);
    }

    public function test_region_groups_start_with_their_auto_group(): void
    {
        $g = $this->policyGroups();
        $this->assertSame('url-test', $g['🇭🇰 香港自动']['type']);
        $this->assertSame(['🇭🇰 香港自动', '自动选择'], array_slice($g['🇭🇰 香港节点']['members'], 0, 2));
        // 手动选择里有该地区全部节点（含 6x/cf），自动组里只有 1x/3x
        $this->assertContains('【6x】透传专线|香港动态家宽-01🇭🇰', $g['🇭🇰 香港节点']['members']);
        $this->assertContains('优秀|cf加速|香港动态家宽-01🇭🇰', $g['🇭🇰 香港节点']['members']);
        $this->assertNotContains('【6x】透传专线|香港动态家宽-01🇭🇰', $g['🇭🇰 香港自动']['members']);
        // 日本组不放 vpngate 出口的 NTT 和 cf 日本 KDDI（与 Clash 模板同口径）
        $this->assertNotContains('【3x】中转|日本NTT家宽', $g['🇯🇵 日本节点']['members']);
        $this->assertNotContains('cf加速|日本KDDI家宽🇯🇵', $g['🇯🇵 日本节点']['members']);
        $this->assertContains('【第一】美国AT&T静态', $g['🇺🇸 美国节点']['members']);
        $this->assertContains('【3x】中转|英国', $g['🌍 其他地区']['members']);
    }

    public function test_line_groups_by_multiplier(): void
    {
        $g = $this->policyGroups();
        $this->assertSame('🚇 1.5x 自动', $g['🚇 1.5x 中转节点']['members'][0]);
        $this->assertContains('优秀|[3x]中转|台湾hinet家宽02', $g['🚇 1.5x 中转节点']['members']);
        $this->assertNotContains('【3x】中转|台湾seednet动态家宽🇹🇼', $g['🚇 1.5x 自动']['members']);
        $this->assertSame(['🌐 10x 自动', '【10x】三网优化|美国一🇺🇸', '【10x】中转|美国二🇺🇸'], $g['🌐 10x 三网优化']['members']);
        // 10gbps 不能被认成 10x
        $this->assertNotContains('日本樱花10gbps🌸hy2', $g['🌐 10x 三网优化']['members']);
        $this->assertContains('日本樱花10gbps🌸hy2', $g['自动选择']['members']);
    }

    public function test_ai_group_defaults_to_auto_chain(): void
    {
        $g = $this->policyGroups();
        $this->assertSame('🤖 AI优选', $g['🤖 AI服务']['members'][0]);
        $this->assertSame(['🧠 AI自动', '🇯🇵 日本自动', '🇺🇸 美国自动', '🇹🇼 台湾自动', '🇸🇬 新加坡自动'], $g['🤖 AI优选']['members']);
        foreach ($g['🧠 AI自动']['members'] as $n) {
            $this->assertMatchesRegularExpression('/中转/u', $n);
            $this->assertDoesNotMatchRegularExpression('/(香港|10x|6x)/u', $n);
        }
    }

    public function test_no_group_is_empty_or_dangling(): void
    {
        foreach ([self::NAMES, [], ['【10x】三网优化|美国一🇺🇸'], ['【10x】日本星链家宽ss【不可直连！小白不要连接！】']] as $names) {
          foreach ([false, true] as $smart) {
            $g = $this->policyGroups($names, $smart);
            foreach (['Proxy', '🤖 AI服务', '📲 电报消息', '🎞️ 国际流媒体', '🐟 漏网之鱼'] as $required) {
                $this->assertArrayHasKey($required, $g);
            }
            foreach ($g as $name => $group) {
                $this->assertNotEmpty($group['members'], $name);
                foreach ($group['members'] as $m) {
                    $this->assertTrue(in_array($m, $names, true) || isset($g[$m]) || $m === 'DIRECT', "{$name} 引用了不存在的 {$m}");
                }
            }
          }
        }
    }

    public function test_render_is_one_surge_line_per_group(): void
    {
        $out = (new SurgePolicyGroups(self::NAMES))->render();
        $lines = explode("\r\n", $out);
        $this->assertSame('Proxy = select, 自动选择, 故障转移, 🇭🇰 香港节点', implode(', ', array_slice(explode(', ', $lines[0]), 0, 4)));
        $this->assertStringContainsString('🇭🇰 香港自动 = url-test, ', $out);
        $this->assertStringContainsString('url=http://www.gstatic.com/generate_204, interval=600, timeout=5, tolerance=100, hidden=true', $out);
        // 顶层自动选择在列表里可见
        $this->assertMatchesRegularExpression('/(^|\n)自动选择 = url-test, [^\r\n]*tolerance=100(\r|$)/u', $out);
        $this->assertStringContainsString('🤖 AI优选 = fallback, 🧠 AI自动, ', $out);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^[^=,]+ = (select|url-test|fallback|smart), /u', $line);
        }
    }

    public function test_surge6_uses_smart_for_region_and_line_auto_groups(): void
    {
        $g = $this->policyGroups(self::NAMES, true);
        foreach (['🇭🇰 香港自动', '🇯🇵 日本自动', '🚇 1.5x 自动', '🎬 解锁节点'] as $name) {
            $this->assertSame('smart', $g[$name]['type'], $name);
            $this->assertSame('hidden=true', $g[$name]['params'], $name);
        }
        // 顶层自动选择、故障转移、AI 自动（要用 chatgpt.com 测速）不变
        $this->assertSame('url-test', $g['自动选择']['type']);
        $this->assertSame('fallback', $g['故障转移']['type']);
        $this->assertSame('url-test', $g['🧠 AI自动']['type']);
        $this->assertStringContainsString('chatgpt.com', $g['🧠 AI自动']['params']);
        // smart 组里只放节点，不放组（官方说明 smart 不支持嵌套组）
        foreach ($g as $name => $group) {
            if ($group['type'] === 'smart') {
                foreach ($group['members'] as $m) {
                    $this->assertArrayNotHasKey($m, $g, "{$name} 里不能套组 {$m}");
                    $this->assertNotSame('DIRECT', $m);
                }
            }
        }
    }

    public function test_service_groups(): void
    {
        $g = $this->policyGroups();
        $this->assertSame(['Proxy', '自动选择', '🇭🇰 香港节点'], array_slice($g['📲 电报消息']['members'], 0, 3));
        $this->assertSame(['🎬 解锁节点', '🇯🇵 日本节点', 'Proxy'], array_slice($g['🎞️ 国际流媒体']['members'], 0, 3));
        // 解锁节点与 Clash 模板同口径，不含 cf 加速和高倍率
        $unlock = $g['🎬 解锁节点']['members'];
        $this->assertContains('【3x】中转|美国一🇺🇸', $unlock);
        $this->assertContains('【3x】中转|台湾🇹🇼', $unlock);
        $this->assertContains('优秀｜【3x】中转|新日本KDDI家宽🇯🇵', $unlock);
        $this->assertNotContains('cf加速|日本KDDI家宽🇯🇵', $unlock);
        $this->assertNotContains('【6x】透传专线|美国一🇺🇸', $unlock);
        $this->assertNotContains('日本樱花10gbps🌸hy2', $unlock);
        $this->assertSame(['Proxy', '自动选择', 'DIRECT'], $g['🐟 漏网之鱼']['members']);
        // 没有能解锁的节点时，流媒体组退到主选择，不留空引用
        $g = $this->policyGroups(['【3x】中转|英国']);
        $this->assertArrayNotHasKey('🎬 解锁节点', $g);
        $this->assertSame('Proxy', $g['🎞️ 国际流媒体']['members'][0]);
    }

    /** 2026-12-02 起的规范名：倍率 3x→1.5x、6x→8x，名字末尾统一带旗帜，标签（优秀/独享）放最后 */
    public function test_normalized_names_after_rate_change(): void
    {
        $names = [
            '【8x】透传专线|香港动态家宽-01🇭🇰',
            '【1.5x】中转|香港动态家宽-01🇭🇰|优秀',
            '【1.5x】中转|日本NTT家宽🇯🇵',
            '【8x】透传专线|日本NTT家宽🇯🇵',
            '【1.5x】中转|台湾seednet动态家宽🇹🇼',
            '【1x】CF加速|日本KDDI家宽🇯🇵',
            '【10x】三网优化|美国一🇺🇸',
            '【1.5x】中转|日本独享webarena🇯🇵|独享',
            '【1.5x】中转|美国一🇺🇸',
            '【1x】SS|美国AT&T静态第1车🇺🇸|不可直连',
        ];
        $g = $this->policyGroups($names);
        $auto = $g['自动选择']['members'];
        // 1.5x 不能因为含「5x」被当成高倍率
        $this->assertContains('【1.5x】中转|香港动态家宽-01🇭🇰|优秀', $auto);
        $this->assertContains('【1.5x】中转|美国一🇺🇸', $auto);
        $this->assertNotContains('【8x】透传专线|香港动态家宽-01🇭🇰', $auto);
        $this->assertNotContains('【10x】三网优化|美国一🇺🇸', $auto);
        $this->assertNotContains('【1x】CF加速|日本KDDI家宽🇯🇵', $auto);
        $this->assertNotContains('【1.5x】中转|台湾seednet动态家宽🇹🇼', $auto);
        $this->assertNotContains('【1.5x】中转|日本NTT家宽🇯🇵', $auto);
        $this->assertNotContains('【1x】SS|美国AT&T静态第1车🇺🇸|不可直连', $auto);
        $jp = $g['🇯🇵 日本节点']['members'];
        $this->assertNotContains('【1.5x】中转|日本NTT家宽🇯🇵', $jp);
        $this->assertNotContains('【8x】透传专线|日本NTT家宽🇯🇵', $jp);
        $this->assertNotContains('【1x】CF加速|日本KDDI家宽🇯🇵', $jp);
        $this->assertContains('【1.5x】中转|日本独享webarena🇯🇵|独享', $jp);
        $this->assertContains('【1.5x】中转|香港动态家宽-01🇭🇰|优秀', $g['🚇 1.5x 中转节点']['members']);
        $this->assertNotContains('【1x】CF加速|日本KDDI家宽🇯🇵', $g['🚇 1.5x 中转节点']['members']);
        $this->assertContains('【8x】透传专线|香港动态家宽-01🇭🇰', $g['🛣️ 8x 专线节点']['members']);
        $this->assertNotContains('【1.5x】中转|美国一🇺🇸', $g['🛣️ 8x 专线节点']['members']);
        $this->assertContains('【1x】CF加速|日本KDDI家宽🇯🇵', $g['☁️ cf加速节点']['members']);
        $unlock = $g['🎬 解锁节点']['members'];
        $this->assertContains('【1.5x】中转|日本独享webarena🇯🇵|独享', $unlock);
        $this->assertContains('【1.5x】中转|美国一🇺🇸', $unlock);
        $this->assertNotContains('【10x】三网优化|美国一🇺🇸', $unlock);
    }

    /** 2026-12-06：美国备用(动态)家宽三 出口常不在美国、测速虚快，不进任何自动组，美国节点组里仍可手选 */
    public function test_us_backup_home3_stays_out_of_auto_groups(): void
    {
        $names = [
            '【1.5x】中转|美国一🇺🇸',
            '【1.5x】中转|美国备用家宽三🇺🇸',
            '【8x】透传专线|美国备用家宽三🇺🇸',
            '【1x】CF加速|美国备用动态家宽三🇺🇸',
            '【1.5x】中转|美国备用洛杉矶家宽🇺🇸',
        ];
        $g = $this->policyGroups($names);
        foreach (['自动选择', '故障转移', '🇺🇸 美国自动'] as $auto) {
            $this->assertSame(['【1.5x】中转|美国一🇺🇸', '【1.5x】中转|美国备用洛杉矶家宽🇺🇸'], $g[$auto]['members'], $auto);
        }
        $us = $g['🇺🇸 美国节点']['members'];
        $this->assertContains('【1.5x】中转|美国备用家宽三🇺🇸', $us);
        $this->assertContains('【1x】CF加速|美国备用动态家宽三🇺🇸', $us);
        $this->assertNotContains('【1.5x】中转|美国备用家宽三🇺🇸', $g['🚇 1.5x 自动']['members']);
        $this->assertContains('【1.5x】中转|美国备用家宽三🇺🇸', $g['🚇 1.5x 中转节点']['members']);
    }

    public function test_default_template_only_references_generated_groups(): void
    {
        $tpl = file_get_contents(base_path('resources/rules/default.surge.conf'));
        $this->assertStringContainsString('$proxy_groups', $tpl);
        $this->assertStringNotContainsString('$proxy_group,', $tpl);
        preg_match('/\[Rule\](.*?)(\n\[|$)/s', $tpl, $m);
        $g = $this->policyGroups([]);
        foreach (explode("\n", $m[1]) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = array_map('trim', explode(',', $line));
            $policy = $parts[0] === 'FINAL' ? $parts[1] : $parts[2];
            $this->assertTrue(isset($g[$policy]) || in_array($policy, ['DIRECT', 'REJECT', 'REJECT-TINYGIF'], true), "规则引用了不存在的策略 {$policy}：{$line}");
        }
        $this->assertStringContainsString('FINAL,🐟 漏网之鱼,dns-failed', $tpl);
        // 不含 IP 的规则集要在 IP 规则集前面（SukkaW/Surge 的用法，避免提前做 DNS 解析）
        $this->assertLessThan(strpos($tpl, '/List/ip/'), strrpos($tpl, '/List/non_ip/'));
        $this->assertLessThan(strpos($tpl, 'Loyalsoldier/surge-rules@release/google.txt'), strpos($tpl, '/List/non_ip/stream.conf'));
    }
}
