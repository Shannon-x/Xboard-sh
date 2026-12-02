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
 */
final class SubscribeDomainRule
{
    public const MAIN_GROUP = '$app_name';

    public const SURGE_MAIN_GROUP = 'Proxy';

    public const LEGACY_TEMPLATE_RULE = 'DOMAIN,$subs_domain,DIRECT';

    public const TEMPLATE_RULE = 'DOMAIN,$subs_domain,' . self::SURGE_MAIN_GROUP;

    /**
     * 在 Clash 系配置的 rules 最前面插入订阅域名规则。
     */
    public static function prepend(array $config, ?string $subsDomain): array
    {
        $subsDomain = is_string($subsDomain) ? trim($subsDomain) : '';
        if ($subsDomain === '') {
            return $config;
        }

        $rules = $config['rules'] ?? [];
        if (!is_array($rules)) {
            $rules = [];
        }
        array_unshift($rules, 'DOMAIN,' . $subsDomain . ',' . self::target($config));
        $config['rules'] = $rules;

        return $config;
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
