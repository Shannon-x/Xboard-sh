<?php

namespace Tests\Feature;

use App\Protocols\SingBox;
use App\Support\SurgePolicyGroups;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 2026-12-09：落地线路丢包严重的节点（biglobe 动态家宽、HiNet-02 和 HiNet-03 的 1.5x 和 HY2、AT&T-02 1.5x）
 * 不进任何自动组；vpngate 出口的日本 NTT/sony/softbank 也不进「自动选择」；韩国自动组不放 cf 加速。
 * 地区节点组里照旧能手选。
 */
class UnstableNodesAutoSkipTest extends TestCase
{
    private const UNSTABLE = [
        '【1.5x】中转|日本biglobe动态家宽🇯🇵|优秀',
        '【1.5x】中转|台湾HiNet家宽-02🇹🇼|优秀',
        '【1x】HY2|台湾HiNet家宽-02🇹🇼',
        '【1.5x】中转|台湾HiNet家宽-03🇹🇼|优秀',
        '【1x】HY2|台湾HiNet家宽-03🇹🇼',
        '【1.5x】中转|美国AT&T家宽-02套餐🇺🇸',
    ];

    private const KEEP = [
        '【1.5x】中转|台湾HiNet动态家宽-01🇹🇼|优秀',
        '【1.5x】中转|日本KDDI家宽🇯🇵',
        '【1.5x】中转|台湾🇹🇼',
        '【1.5x】中转|美国一🇺🇸',
        '【1.5x】中转|韩国KT家宽🇰🇷',
    ];

    private function clashMiRegex(string $group): string
    {
        $cfg = Yaml::parse(file_get_contents(base_path('resources/rules/clashmi.clashmeta.yaml')));
        foreach ($cfg['proxy-groups'] as $g) {
            if ($g['name'] === $group) {
                $re = array_values(array_filter($g['proxies'], fn($p) => is_string($p) && str_starts_with($p, '/^')));
                $this->assertCount(1, $re, $group);
                return $re[0];
            }
        }
        $this->fail("Clash Mi 模板里没有组 $group");
    }

    public function test_clashmi_auto_groups_skip_unstable(): void
    {
        foreach (['⚡ 智能优选', '自动选择', '🧠 AI自动', '🎬 解锁节点'] as $group) {
            $re = $this->clashMiRegex($group);
            foreach (self::UNSTABLE as $n) {
                $this->assertSame(0, preg_match($re, $n), "$group: $n");
            }
        }
        $auto = $this->clashMiRegex('自动选择');
        $this->assertSame(0, preg_match($auto, '【1.5x】中转|日本NTT家宽🇯🇵'));
        foreach (self::KEEP as $n) {
            $this->assertSame(1, preg_match($auto, $n), $n);
        }
        // AI自动只收日本/台湾中转：HiNet-01、KDDI 仍在
        $ai = $this->clashMiRegex('🧠 AI自动');
        $this->assertSame(1, preg_match($ai, '【1.5x】中转|台湾HiNet动态家宽-01🇹🇼|优秀'));
        $this->assertSame(1, preg_match($ai, '【1.5x】中转|日本KDDI家宽🇯🇵'));
    }

    public function test_clashmi_region_select_still_lists_unstable(): void
    {
        $tw = $this->clashMiRegex('🇹🇼 台湾节点');
        $this->assertSame(1, preg_match($tw, '【1.5x】中转|台湾HiNet家宽-02🇹🇼|优秀'));
        $jp = $this->clashMiRegex('🇯🇵 日本节点');
        $this->assertSame(1, preg_match($jp, '【1.5x】中转|日本biglobe动态家宽🇯🇵|优秀'));
    }

    public function test_singbox_urltest_skips_unstable(): void
    {
        $tags = array_merge(self::KEEP, self::UNSTABLE, ['【1.5x】中转|日本sony家宽🇯🇵']);
        $this->assertSame(self::KEEP, SingBox::urltestMembers($tags));
    }

    public function test_surge_auto_groups_skip_unstable_and_korea_cf(): void
    {
        $names = array_merge(self::KEEP, self::UNSTABLE, [
            '【1x】CF加速|韩国KT家宽🇰🇷',
            '【1x】CF加速|韩国sk家宽🇰🇷',
            '【1.5x】中转|日本樱花🇯🇵',
        ]);
        $g = (new SurgePolicyGroups($names, false))->toArray();
        foreach (['自动选择', '故障转移', '🇹🇼 台湾自动', '🇯🇵 日本自动', '🇺🇸 美国自动', '🧠 AI自动', '🎬 解锁节点'] as $auto) {
            if (!isset($g[$auto])) {
                continue;
            }
            foreach (self::UNSTABLE as $n) {
                $this->assertNotContains($n, $g[$auto]['members'], "$auto: $n");
            }
        }
        $this->assertContains('【1.5x】中转|台湾HiNet动态家宽-01🇹🇼|优秀', $g['🇹🇼 台湾自动']['members']);
        $this->assertSame(['【1.5x】中转|韩国KT家宽🇰🇷'], $g['🇰🇷 韩国自动']['members']);
        $this->assertContains('【1x】CF加速|韩国sk家宽🇰🇷', $g['🇰🇷 韩国节点']['members']);
        $this->assertContains('【1.5x】中转|台湾HiNet家宽-02🇹🇼|优秀', $g['🇹🇼 台湾节点']['members']);
    }
}
