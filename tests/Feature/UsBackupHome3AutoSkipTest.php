<?php

namespace Tests\Feature;

use App\Protocols\SingBox;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 2026-12-06：美国备用(动态)家宽三 出口大多时候不在美国，测速又显得特别快，
 * Clash Mi 模板的「自动选择」和 sing-box 的测速组都不放它；手选的组照旧能选。
 */
class UsBackupHome3AutoSkipTest extends TestCase
{
    private const HOME3 = [
        '【1.5x】中转|美国备用家宽三🇺🇸',
        '【8x】透传专线|美国备用家宽三🇺🇸',
        '【1x】CF加速|美国备用动态家宽三🇺🇸',
    ];

    private const KEEP = [
        '【1.5x】中转|美国一🇺🇸',
        '【1.5x】中转|美国备用洛杉矶家宽🇺🇸',
        '【1.5x】中转|日本独享webarena🇯🇵|独享',
    ];

    private function clashMiGroup(string $name): array
    {
        $cfg = Yaml::parse(file_get_contents(base_path('resources/rules/clashmi.clashmeta.yaml')));
        foreach ($cfg['proxy-groups'] as $g) {
            if ($g['name'] === $name) {
                return $g;
            }
        }
        $this->fail("Clash Mi 模板里没有组 $name");
    }

    public function test_clashmi_auto_select_filter_skips_home3(): void
    {
        $regexes = array_values(array_filter($this->clashMiGroup('自动选择')['proxies'],
            fn($p) => is_string($p) && str_starts_with($p, '/')));
        $this->assertCount(1, $regexes);
        foreach (self::HOME3 as $n) {
            $this->assertSame(0, preg_match($regexes[0], $n), $n);
        }
        foreach (self::KEEP as $n) {
            $this->assertSame(1, preg_match($regexes[0], $n), $n);
        }
    }

    public function test_clashmi_us_select_still_lists_home3(): void
    {
        $regexes = array_values(array_filter($this->clashMiGroup('🇺🇸 美国节点')['proxies'],
            fn($p) => is_string($p) && str_starts_with($p, '/')));
        $this->assertCount(1, $regexes);
        foreach (self::HOME3 as $n) {
            $this->assertSame(1, preg_match($regexes[0], $n), $n);
        }
    }

    public function test_singbox_urltest_members_skip_home3(): void
    {
        $tags = array_merge(self::KEEP, self::HOME3);
        $this->assertSame(self::KEEP, SingBox::urltestMembers($tags));
    }

    public function test_singbox_urltest_keeps_everything_when_only_home3(): void
    {
        $this->assertSame(self::HOME3, SingBox::urltestMembers(self::HOME3));
    }
}
