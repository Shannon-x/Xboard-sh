<?php

namespace App\Support;

/**
 * Surge / Surfboard 模板里的订阅域名规则改走主选择组 Proxy [subproxy-20261202]
 *
 * 这两个模板把订阅域名写成 DOMAIN,$subs_domain,DIRECT（Clash 系是代码里插的，见 SubscriptionDomainRule）。
 * 订阅域名在国内被墙后直连更新失败，这里把这一行改成走 Proxy，注释一并改掉。
 *
 * 只改整行完全对得上的写法，并且模板里要有 Proxy 组（Surfboard 写死 Proxy = select，
 * Surge 新模板由 $proxy_groups 生成，一定带 Proxy）；对不上就原样返回。
 * revert() 只把这两行改回去。
 */
final class SubscriptionDomainTemplatePatch
{
    public const MARKER = '[subproxy-20261202]';

    public const OLD_RULE = 'DOMAIN,$subs_domain,DIRECT';

    public const NEW_RULE = 'DOMAIN,$subs_domain,Proxy';

    public const OLD_COMMENT = '# 强制订阅域名直连';

    public const NEW_COMMENT = '# 订阅域名走代理更新（国内直连订阅域名可能被墙）' . ' ' . self::MARKER;

    public static function apply(string $content): string
    {
        if (!self::hasProxyGroup($content)) {
            return $content;
        }

        return self::swap($content, self::OLD_RULE, self::NEW_RULE, self::OLD_COMMENT, self::NEW_COMMENT);
    }

    public static function revert(string $content): string
    {
        return self::swap($content, self::NEW_RULE, self::OLD_RULE, self::NEW_COMMENT, self::OLD_COMMENT);
    }

    private static function hasProxyGroup(string $content): bool
    {
        return str_contains($content, '$proxy_groups')
            || (bool) preg_match('/^\s*Proxy\s*=\s*select\b/m', $content);
    }

    private static function swap(string $content, string $fromRule, string $toRule, string $fromComment, string $toComment): string
    {
        $ruleRe = '/^(\s*)' . preg_quote($fromRule, '/') . '(\s*)$/m';
        if (!preg_match($ruleRe, $content)) {
            return $content;
        }

        $content = preg_replace_callback($ruleRe, fn ($m) => $m[1] . $toRule . $m[2], $content);
        $commentRe = '/^(\s*)' . preg_quote($fromComment, '/') . '(\s*)$/m';

        return preg_replace_callback($commentRe, fn ($m) => $m[1] . $toComment . $m[2], $content);
    }
}
