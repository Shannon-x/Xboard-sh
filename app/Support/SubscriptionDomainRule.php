<?php

namespace App\Support;

/**
 * 订阅域名走主选择组更新 [subproxy-20261202]
 *
 * 原先 Clash / Clash Meta / Stash 下发的配置第一条规则是 DOMAIN,<订阅域名>,DIRECT：
 * 订阅域名在国内被墙（DNS 污染 + SNI 阻断）后，客户端「用代理更新订阅」也会按这条规则直连，
 * 结果开不开代理都更新失败，只能手动把 DIRECT 改成主组。
 *
 * 现在改成 DOMAIN,<订阅域名>,$app_name（主选择组，下发时替换成站点名），
 * 客户端经内核代理更新订阅时走客户当前选的线路。模板里找不到主选择组时沿用 DIRECT，
 * 免得规则引用不存在的组导致整份配置加载失败。
 *
 * Host 只取主机名（去掉端口），不是合法主机名就不加规则。
 */
final class SubscriptionDomainRule
{
    public const MAIN_GROUP = '$app_name';

    /**
     * 在规则最前面插入订阅域名规则。
     */
    public static function prepend(array $config, ?string $host, string $appName): array
    {
        $domain = self::domain($host);
        if ($domain === null) {
            return $config;
        }

        $rules = $config['rules'] ?? [];
        if (!is_array($rules)) {
            $rules = [];
        }
        array_unshift($rules, "DOMAIN,{$domain}," . self::target($config, $appName));
        $config['rules'] = $rules;

        return $config;
    }

    /**
     * 订阅域名规则的出口：主选择组（模板写 $app_name 或已写成站点名都认），找不到就 DIRECT。
     */
    public static function target(array $config, string $appName): string
    {
        $names = [];
        foreach ($config['proxy-groups'] ?? [] as $group) {
            if (is_array($group) && isset($group['name']) && is_string($group['name'])) {
                $names[] = $group['name'];
            }
        }

        if (in_array(self::MAIN_GROUP, $names, true)) {
            return self::MAIN_GROUP;
        }
        if ($appName !== '' && in_array($appName, $names, true)) {
            return $appName;
        }

        return 'DIRECT';
    }

    /**
     * 从 Host 头取出主机名；带端口的去掉端口，不像主机名的返回 null。
     */
    public static function domain(?string $host): ?string
    {
        $host = strtolower(trim((string) $host));
        if ($host === '') {
            return null;
        }
        if (!preg_match('/^([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::\d{1,5})?$/', $host, $m)) {
            return null;
        }

        return $m[1];
    }
}
