<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\User;

/**
 * 用户自选订阅节点：哪些节点进订阅、自建分组。存在 v2_user.subscribe_prefs（JSON）。
 *
 *   excluded  取消勾选的节点 id。只记「不要的」：没动过的用户、以后新加的节点都默认在订阅里
 *   groups    自建分组 [{name, auto, servers}]，Clash 系、Surge、sing-box 的配置里成为同名策略组
 *             （auto = 自动选最快的那个，否则手选）。小火箭、v2rayN 这类只收节点列表的客户端没有分组
 *
 * 只影响订阅里写哪些节点，不影响节点端的用户名单：取消勾选的节点用户照样有权连，
 * 只是订阅里不再出现。所以这里不用失效 NodeUserListCache，也不用推送节点。
 */
final class SubscribeSelection
{
    public const MAX_GROUPS = 20;
    public const MAX_NAME_LENGTH = 20;

    /**
     * 组名里不能有的字符：Surge 的组定义用逗号、等号分隔，Clash 把 / 开头的成员当正则，
     * 引号、反斜杠、方括号、花括号、竖线在几家配置里都要转义，干脆不让用；再加上控制字符和换行。
     */
    private const NAME_FORBIDDEN = '/[,=\/\\\\"\'`\[\]{}|\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** 客户端内置策略名：自建分组叫这些会和内置的撞上 */
    private const RESERVED_NAMES = [
        'direct', 'reject', 'reject-drop', 'reject-tinygif', 'reject-no-drop', 'pass', 'compatible',
        'global', 'proxy', 'final', 'block', 'dns-out', 'selector', 'urltest',
    ];

    /**
     * 规整后的偏好。库里的值是自己写进去的，这里仍按不可信处理，类型不对的条目直接丢掉。
     *
     * @param User|array $user
     * @return array{excluded: list<int>, groups: list<array{name: string, auto: bool, servers: list<int>}>, updated_at: ?int}
     */
    public static function prefs($user): array
    {
        $raw = $user['subscribe_prefs'] ?? null;
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return ['excluded' => [], 'groups' => [], 'updated_at' => null];
        }
        $groups = [];
        foreach ((array) ($raw['groups'] ?? []) as $group) {
            if (!is_array($group) || !is_string($group['name'] ?? null) || $group['name'] === '') {
                continue;
            }
            $groups[] = [
                'name' => $group['name'],
                'auto' => (bool) ($group['auto'] ?? false),
                'servers' => self::ids($group['servers'] ?? []),
            ];
        }
        return [
            'excluded' => self::ids($raw['excluded'] ?? []),
            'groups' => $groups,
            'updated_at' => isset($raw['updated_at']) && is_numeric($raw['updated_at']) ? (int) $raw['updated_at'] : null,
        ];
    }

    /** 用户端接口返回体 */
    public static function view(User $user): array
    {
        return self::prefs($user) + [
            'limits' => ['groups' => self::MAX_GROUPS, 'name_length' => self::MAX_NAME_LENGTH],
        ];
    }

    /**
     * 整份覆盖保存。节点 id 只留用户现在能用的（别人的节点、已删的节点不存）。
     *
     * @param array $excluded 取消勾选的节点 id
     * @param array $groups [{name, auto?, servers}]
     * @throws ApiException 422：一个节点都不留、组名不合规、组太多
     */
    public static function save(User $user, array $excluded, array $groups): array
    {
        $available = ServerService::availableServerIds($user);
        $availableSet = array_flip($available);

        $excludedSet = array_flip(self::ids($excluded));
        // 按节点排序存，前台对比、后台查看都稳定
        $excluded = array_values(array_filter($available, fn ($id) => isset($excludedSet[$id])));
        if ($available !== [] && count($excluded) >= count($available)) {
            throw new ApiException(__('Keep at least one node in your subscription'), 422);
        }

        if (count($groups) > self::MAX_GROUPS) {
            throw new ApiException(__('You can create up to :count groups', ['count' => self::MAX_GROUPS]), 422);
        }
        $normalized = [];
        $seen = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                throw new ApiException(__('Invalid group'), 422);
            }
            $name = self::normalizeName((string) ($group['name'] ?? ''));
            self::assertValidName($name);
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                throw new ApiException(__('Group name ":name" is used twice', ['name' => $name]), 422);
            }
            $seen[$key] = true;
            $normalized[] = [
                'name' => $name,
                'auto' => (bool) ($group['auto'] ?? false),
                // 组内顺序按用户排的来（客户端里手选组就是这个顺序）
                'servers' => array_values(array_filter(self::ids($group['servers'] ?? []), fn ($id) => isset($availableSet[$id]))),
            ];
        }

        $user->subscribe_prefs = ($excluded === [] && $normalized === [])
            ? null
            : ['excluded' => $excluded, 'groups' => $normalized, 'updated_at' => time()];
        $user->save();

        return self::view($user);
    }

    /**
     * 订阅里去掉用户取消勾选的节点。去完一个不剩（选中的节点全被删了、隐藏了、换了套餐）时给全部，
     * 免得客户端更新订阅后一个节点都没有、用户以为断网。
     *
     * @param User|array $user
     */
    public static function filterServers($user, array $servers): array
    {
        $excluded = self::prefs($user)['excluded'];
        if ($excluded === [] || $servers === []) {
            return $servers;
        }
        $set = array_flip($excluded);
        $kept = array_values(array_filter($servers, fn ($server) => !isset($set[(int) ($server['id'] ?? 0)])));
        return $kept === [] ? $servers : $kept;
    }

    /** 这个节点在不在用户的订阅里（AI 助手的节点列表用） */
    public static function includes($user, int $serverId): bool
    {
        return !in_array($serverId, self::prefs($user)['excluded'], true);
    }

    /**
     * 自建分组 → 这一份客户端配置里的策略组。成员换成配置里实际写进去的节点名，
     * 客户端不支持的协议、不在订阅里的节点自然不在里面；一个成员都没有的组不出。
     *
     * @param User|array $user
     * @param array $servers 交给协议类的节点（订阅信息提示行带 _info，不算）
     * @param list<string> $emitted 这份配置里实际写进去的节点名
     * @return list<array{name: string, auto: bool, members: list<string>}>
     */
    public static function clientGroups($user, array $servers, array $emitted): array
    {
        $groups = self::prefs($user)['groups'];
        if ($groups === []) {
            return [];
        }
        $emittedSet = array_flip(array_map('strval', $emitted));
        $nameById = [];
        foreach ($servers as $server) {
            if (!empty($server['_info']) || !isset($server['id'], $server['name'])) {
                continue;
            }
            $name = (string) $server['name'];
            if (isset($emittedSet[$name]) && !isset($nameById[(int) $server['id']])) {
                $nameById[(int) $server['id']] = $name;
            }
        }
        $out = [];
        foreach ($groups as $group) {
            $members = [];
            foreach ($group['servers'] as $id) {
                if (isset($nameById[$id])) {
                    $members[$nameById[$id]] = true;
                }
            }
            if ($members !== []) {
                $out[] = ['name' => $group['name'], 'auto' => $group['auto'], 'members' => array_keys($members)];
            }
        }
        return $out;
    }

    public static function normalizeName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    /** @throws ApiException */
    private static function assertValidName(string $name): void
    {
        if ($name === '') {
            throw new ApiException(__('Group name is required'), 422);
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new ApiException(__('Group name can be up to :count characters', ['count' => self::MAX_NAME_LENGTH]), 422);
        }
        if (preg_match(self::NAME_FORBIDDEN, $name)) {
            throw new ApiException(__('Group name cannot contain , = / \\ " \' ` [ ] { } |'), 422);
        }
        if (in_array(mb_strtolower($name), self::RESERVED_NAMES, true)) {
            throw new ApiException(__('":name" is reserved by clients, pick another group name', ['name' => $name]), 422);
        }
    }

    /** @return list<int> 去重、只留正整数 */
    private static function ids($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $id = (int) $id;
                if ($id > 0) {
                    $out[$id] = true;
                }
            }
        }
        return array_keys($out);
    }
}
