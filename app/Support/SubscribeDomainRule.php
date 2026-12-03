<?php

namespace App\Support;

/**
 * 订阅域名走主选择组，不再强制直连 [subs-via-proxy-20261203]
 *
 * 原来 Clash / Clash Meta / Stash 订阅会在规则最前面插一条 DOMAIN,<订阅域名>,DIRECT，
 * Surge / Surfboard 模板里也写死了 DOMAIN,$subs_domain,DIRECT。订阅域名一旦被墙，
 * 客户无论开不开代理（开 TUN、或 Clash Verge「使用 Clash 代理更新」）都会被这条规则送去直连，
 * 订阅永远更新不了，只能手工改配置或换别的梯子。
 *
 * 现在这条规则指向主选择组（Clash 系为 $app_name，Surge / Surfboard 为 Proxy），
 * 下发后订阅更新跟客户当前选的节点走同一出口；客户端自身「不走代理直接拉」的第一次尝试不受影响。
 * 配置里找不到主选择组时（自定义模板）退回原来的 DIRECT，避免引用不存在的组导致整份配置报错。
 *
 * Clash 系再加一层兜底 [subs-fallback-20261203]：规则指向隐藏的「订阅更新」组，
 * 按 主选择组 → 自动选择 → 直连 依次回落（见 addFallbackGroup）。
 */
final class SubscribeDomainRule
{
    public const MAIN_GROUP = '$app_name';

    public const SURGE_MAIN_GROUP = 'Proxy';

    public const LEGACY_TEMPLATE_RULE = 'DOMAIN,$subs_domain,DIRECT';

    public const TEMPLATE_RULE = 'DOMAIN,$subs_domain,' . self::SURGE_MAIN_GROUP;

    /**
     * 订阅更新专用的隐藏兜底组 [subs-fallback-20261203]：主选择组 → 自动选择 → 直连，依次回落。
     * 客户当前选的节点挂了还能换别的节点拉订阅；节点全挂、订阅域名又没被墙时还能直连拉。
     */
    public const FALLBACK_GROUP = '订阅更新';

    public const AUTO_GROUP = '自动选择';

    /**
     * 在 Clash 系配置的 rules 最前面插入订阅域名规则；有主选择组时同时加上订阅更新兜底组，规则指向它。
     */
    public static function prepend(array $config, ?string $subsDomain): array
    {
        $subsDomain = self::domain($subsDomain);
        if ($subsDomain === null) {
            return $config;
        }

        $target = self::target($config);
        if ($target === self::MAIN_GROUP) {
            $config = self::addFallbackGroup($config, $subsDomain);
            $target = self::FALLBACK_GROUP;
        }

        $rules = $config['rules'] ?? [];
        if (!is_array($rules)) {
            $rules = [];
        }
        array_unshift($rules, 'DOMAIN,' . $subsDomain . ',' . $target);
        $config['rules'] = $rules;

        return $config;
    }

    /**
     * 订阅更新兜底组：fallback 按顺序取第一个能通的成员。
     * 测速地址就用订阅域名本身（任何 HTTP 响应都算通，不设 expected-status），
     * 这样「直连」只有在订阅域名国内没被墙时才算可用；lazy 只在真去更新订阅时才测，不给面板加常驻流量。
     */
    public static function addFallbackGroup(array $config, string $subsDomain): array
    {
        $groups = is_array($config['proxy-groups'] ?? null) ? $config['proxy-groups'] : [];
        $names = self::groupNames($groups);
        if (in_array(self::FALLBACK_GROUP, $names, true)) {
            return $config;
        }

        $members = [self::MAIN_GROUP];
        if (in_array(self::AUTO_GROUP, $names, true)) {
            $members[] = self::AUTO_GROUP;
        }
        $members[] = 'DIRECT';

        $groups[] = [
            'name' => self::FALLBACK_GROUP,
            'type' => 'fallback',
            'hidden' => true,
            'lazy' => true,
            'url' => 'https://' . $subsDomain . '/',
            'interval' => 300,
            'timeout' => 5000,
            'proxies' => $members,
        ];
        $config['proxy-groups'] = $groups;

        return $config;
    }

    /**
     * 从 Host 头取出主机名；带端口的去掉端口，不像主机名的返回 null（不加规则）。
     */
    public static function domain(?string $host): ?string
    {
        $host = strtolower(trim((string) $host));
        if ($host === '' || !preg_match('/^([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::\d{1,5})?$/', $host, $m)) {
            return null;
        }

        return $m[1];
    }

    private static function groupNames(array $groups): array
    {
        $names = [];
        foreach ($groups as $group) {
            if (is_array($group) && isset($group['name']) && is_string($group['name'])) {
                $names[] = $group['name'];
            }
        }

        return $names;
    }

    /**
     * 主选择组存在就走它，否则直连。
     */
    public static function target(array $config): string
    {
        foreach ($config['proxy-groups'] ?? [] as $group) {
            if (is_array($group) && ($group['name'] ?? null) === self::MAIN_GROUP) {
                return self::MAIN_GROUP;
            }
        }

        return 'DIRECT';
    }

    /**
     * 库里的 Surge / Surfboard 模板：把写死直连的订阅域名规则改成走 Proxy 组。
     * 模板里没有 Proxy 组（Surfboard 看 "Proxy =" 定义行；Surge 的组由面板生成，主组固定叫 Proxy）时原样返回。
     */
    public static function patchTemplate(string $name, string $content): string
    {
        if (!str_contains($content, self::LEGACY_TEMPLATE_RULE)) {
            return $content;
        }
        if ($name === 'surfboard' && !preg_match('/^\s*Proxy\s*=/m', $content)) {
            return $content;
        }

        return preg_replace(
            '/^([ \t]*)' . preg_quote(self::LEGACY_TEMPLATE_RULE, '/') . '([ \t]*\r?)$/m',
            '${1}' . self::TEMPLATE_RULE . '${2}',
            $content
        ) ?? $content;
    }

    public static function revertTemplate(string $content): string
    {
        return preg_replace(
            '/^([ \t]*)' . preg_quote(self::TEMPLATE_RULE, '/') . '([ \t]*\r?)$/m',
            '${1}' . self::LEGACY_TEMPLATE_RULE . '${2}',
            $content
        ) ?? $content;
    }
}
