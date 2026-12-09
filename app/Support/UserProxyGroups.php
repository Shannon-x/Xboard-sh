<?php

namespace App\Support;

/**
 * 把用户自建分组（SubscribeSelection::clientGroups 的结果）放进客户端配置。
 *
 * 放法三家一样：
 *   - 组定义紧跟在主选择组后面，客户端里一打开就能看到；
 *   - 主选择组（第一个手选组）里，加在模板自带的那串组（自动选择、各地区…）后面、DIRECT / 单个节点前面，
 *     所以主选择组的默认项不变；
 *   - 其它把主选择组列为成员的手选组（AI、流媒体、电报…），加在主选择组后面，同样不改默认项。
 * 和模板里的组、节点同名时在后面加「 2」「 3」，免得配置里两个同名对象互相覆盖。
 */
final class UserProxyGroups
{
    public const TEST_URL = 'http://www.gstatic.com/generate_204';

    /**
     * Clash / Clash Meta / Stash：$config['proxy-groups'] 里加组。
     *
     * @param list<array{name: string, auto: bool, members: list<string>}> $groups
     */
    public static function applyToClash(array $config, array $groups): array
    {
        if ($groups === [] || !is_array($config['proxy-groups'] ?? null)) {
            return $config;
        }
        $proxyGroups = array_values($config['proxy-groups']);
        $groupNames = array_values(array_filter(array_map(fn ($g) => is_array($g) ? ($g['name'] ?? null) : null, $proxyGroups), 'is_string'));
        $proxyNames = array_values(array_filter(array_map(fn ($p) => is_array($p) ? ($p['name'] ?? null) : null, (array) ($config['proxies'] ?? [])), 'is_string'));
        $groups = self::uniqueNames($groups, array_merge($groupNames, $proxyNames));
        $names = array_column($groups, 'name');

        $definitions = array_map(function (array $group) {
            if ($group['auto']) {
                return ['name' => $group['name'], 'type' => 'url-test', 'proxies' => $group['members'],
                    'url' => self::TEST_URL, 'interval' => 300, 'tolerance' => 50];
            }
            return ['name' => $group['name'], 'type' => 'select', 'proxies' => $group['members']];
        }, $groups);

        $mainIndex = null;
        foreach ($proxyGroups as $i => $group) {
            if (($group['type'] ?? '') === 'select') {
                $mainIndex = $i;
                break;
            }
        }
        if ($mainIndex === null) {
            $config['proxy-groups'] = array_merge($proxyGroups, $definitions);
            return $config;
        }
        $main = $proxyGroups[$mainIndex]['name'];
        $groupSet = array_flip($groupNames);
        foreach ($proxyGroups as $i => $group) {
            if (($group['type'] ?? '') !== 'select' || !is_array($group['proxies'] ?? null)) {
                continue;
            }
            $proxyGroups[$i]['proxies'] = $i === $mainIndex
                ? self::insertAfterLeadingGroups($group['proxies'], $names, $groupSet)
                : self::insertAfter($group['proxies'], $names, $main);
        }
        array_splice($proxyGroups, $mainIndex + 1, 0, $definitions);
        $config['proxy-groups'] = $proxyGroups;
        return $config;
    }

    /**
     * sing-box：outbounds 里加 selector / urltest。
     *
     * @param list<array{name: string, auto: bool, members: list<string>}> $groups
     */
    public static function applyToSingBox(array $outbounds, array $groups): array
    {
        if ($groups === []) {
            return $outbounds;
        }
        $outbounds = array_values($outbounds);
        $tags = array_values(array_filter(array_map(fn ($o) => is_array($o) ? ($o['tag'] ?? null) : null, $outbounds), 'is_string'));
        $groups = self::uniqueNames($groups, $tags);
        $names = array_column($groups, 'name');
        $groupSet = [];
        $mainIndex = null;
        foreach ($outbounds as $i => $outbound) {
            if (in_array($outbound['type'] ?? '', ['selector', 'urltest'], true) && isset($outbound['tag'])) {
                $groupSet[$outbound['tag']] = true;
                if ($mainIndex === null && $outbound['type'] === 'selector') {
                    $mainIndex = $i;
                }
            }
        }
        $definitions = array_map(fn (array $group) => $group['auto']
            ? ['type' => 'urltest', 'tag' => $group['name'], 'outbounds' => $group['members'], 'url' => 'https://www.gstatic.com/generate_204', 'interval' => '5m']
            : ['type' => 'selector', 'tag' => $group['name'], 'outbounds' => $group['members']], $groups);
        if ($mainIndex === null) {
            return array_merge($outbounds, $definitions);
        }
        $main = $outbounds[$mainIndex]['tag'];
        foreach ($outbounds as $i => $outbound) {
            if (($outbound['type'] ?? '') !== 'selector' || !is_array($outbound['outbounds'] ?? null)) {
                continue;
            }
            $outbounds[$i]['outbounds'] = $i === $mainIndex
                ? self::insertAfterLeadingGroups($outbound['outbounds'], $names, $groupSet)
                : self::insertAfter($outbound['outbounds'], $names, $main);
        }
        array_splice($outbounds, $mainIndex + 1, 0, $definitions);
        return $outbounds;
    }

    /**
     * 和已有名字撞了就在后面加「 2」「 3」。组之间本来就不重名（保存时查过，不分大小写）。
     *
     * @param list<string> $taken
     */
    public static function uniqueNames(array $groups, array $taken): array
    {
        $used = [];
        foreach ($taken as $name) {
            $used[mb_strtolower($name)] = true;
        }
        foreach (['direct', 'reject', 'proxy', 'global', 'pass'] as $builtin) {
            $used[$builtin] = true;
        }
        foreach ($groups as $i => $group) {
            $name = $group['name'];
            for ($n = 2; isset($used[mb_strtolower($name)]); $n++) {
                $name = $group['name'] . ' ' . $n;
            }
            $used[mb_strtolower($name)] = true;
            $groups[$i]['name'] = $name;
        }
        return $groups;
    }

    /** 主选择组：插在开头那一串组名后面（DIRECT、单个节点之前） */
    public static function insertAfterLeadingGroups(array $members, array $names, array $groupSet): array
    {
        $members = array_values($members);
        $at = 0;
        while ($at < count($members) && isset($groupSet[$members[$at]])) {
            $at++;
        }
        array_splice($members, $at, 0, $names);
        return $members;
    }

    /** 引用了主选择组的组：插在主选择组后面；没引用就不动 */
    public static function insertAfter(array $members, array $names, string $anchor): array
    {
        $members = array_values($members);
        $at = array_search($anchor, $members, true);
        if ($at === false) {
            return $members;
        }
        array_splice($members, $at + 1, 0, $names);
        return $members;
    }
}
