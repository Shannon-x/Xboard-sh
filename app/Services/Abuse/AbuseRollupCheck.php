<?php

namespace App\Services\Abuse;

use App\Services\AccessStat\AccessStatRollup;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 两条从「访问分析」的按天汇总表里看出来的判定（只覆盖 Rust 节点，要先开访问记录）：
 *
 * - multi_accounts（多账号同源）：同一个来源 IP 上有一组**互相关联**的账号。批量注册试用号、自己邀请自己拿返利、
 *   一个人倒卖一堆号的特征。只看「同一个 IP 上有几个账号」没法用：校园网、公司出口、运营商大内网（CGNAT）的
 *   一个出口 IP 上本来就有几十个互不相干的老用户（上线第一天按这个口径判了 225 个账号，几乎全是误报）。
 *   所以要再看账号之间有没有关系：一个邀请了另一个、同一个邀请人，或者注册时间相差不到一天。
 *   有关系的连成一组，组里账号数到了阈值才记，而且一组只记一条，记在组里的「头」上
 *   （邀请了组里最多人的那个；没有邀请关系就是最早注册的），其余账号和各自的关系写在证据里。
 *   一个 IP 上只看流量最大的前 50 个账号。
 * - bot_hours（挂机、当服务器用）：连续几天、每天有二十来个小时流量都超过一个门槛。
 *   人会睡觉，下载器、爬虫、拿节点做中转或者共享给很多人的账号不会。数的是「够得上门槛的小时」，
 *   手机后台偶尔几 KB 的心跳不算。
 *
 * 汇总表隔一阵才更新一次（见 AccessStatRollup::pending），所以这里跟着它走：同一份汇总结果只判一遍。
 */
final class AbuseRollupCheck
{
    private const CLAIM_TTL = 2 * 86400;
    /** 一天最多看多少个「有多个账号」的 IP */
    private const MAX_IPS = 5000;
    /** 过了零点多久才判昨天的挂机：等昨天最后几个批次到齐、汇总完 */
    private const SETTLE = 1800;
    private const EVIDENCE = 10;
    /** 两个账号注册时间相差不到这么久，算「先后注册」 */
    public const REGISTERED_WITHIN = 86400;

    public function __construct(
        private readonly AbuseState $state,
        private readonly AbuseConfig $config,
        private readonly AbuseFeatures $features,
    ) {
    }

    /**
     * @param bool $dryRun 试算：不占「这份汇总已经判过」的标记，每次都算
     * @return AbuseHit[]
     */
    public function run(int $now, bool $dryRun = false): array
    {
        $today = Carbon::createFromTimestamp($now, config('app.timezone'))->startOfDay();
        return [
            ...$this->multiAccounts($today->copy()->subDay(), $dryRun),
            ...$this->multiAccounts($today, $dryRun),
            ...$this->bots($today, $now, $dryRun),
        ];
    }

    /** @return AbuseHit[] */
    private function multiAccounts(Carbon $day, bool $dryRun): array
    {
        $lowest = $this->config->minThreshold('multi_accounts');
        if ($lowest <= 0) {
            return [];
        }
        $dt = $day->format('Y-m-d');
        $rolled = DB::table('v2_access_stat_rollup')->where('dt', $dt)->value('rolled_at');
        if ($rolled === null || (!$dryRun && !$this->state->claim("multi:{$dt}:{$rolled}", self::CLAIM_TTL))) {
            return [];
        }
        // 账号数不到 2 个的 IP 连不成组；peak（试算用）从阈值的四分之一记起，所以不能按阈值筛
        $rows = DB::table('v2_access_stat_rank')
            ->where('dt', $dt)->where('kind', 'ip')->where('node_type', '')
            ->where('users', '>=', 2)
            ->orderByDesc('users')
            ->limit(self::MAX_IPS)
            ->get(['name', 'extra']);
        $onIp = [];
        $seen = [];
        foreach ($rows as $row) {
            $ids = array_values(array_unique(array_map('intval', (array) ((json_decode((string) $row->extra, true) ?: [])['user_ids'] ?? []))));
            if (count($ids) >= 2) {
                $onIp[(string) $row->name] = $ids;
                $seen += array_fill_keys($ids, true);
            }
        }
        if ($onIp === []) {
            return [];
        }
        /** @var array<int,array{0:int,1:int}> $accounts 账号 => [注册时间, 邀请人] */
        $accounts = [];
        foreach (array_chunk(array_keys($seen), 1000) as $chunk) {
            foreach (DB::table('v2_user')->whereIn('id', $chunk)->get(['id', 'created_at', 'invite_user_id']) as $user) {
                $accounts[(int) $user->id] = [(int) $user->created_at, (int) $user->invite_user_id];
            }
        }

        // 每个 IP 上连成的组，大的在前；一个组在几个 IP 上都出现（或者只是小了一圈）时只记最大的那次
        $groups = [];
        foreach ($onIp as $ip => $ids) {
            foreach (self::relatedGroups(array_values(array_filter($ids, static fn(int $id) => isset($accounts[$id]))), $accounts) as $group) {
                $groups[] = [$group, $ip];
            }
        }
        usort($groups, static fn(array $a, array $b) => count($b[0]) <=> count($a[0]) ?: $a[0][0] <=> $b[0][0]);
        $covered = [];
        $leads = [];
        foreach ($groups as [$group, $ip]) {
            if (array_diff_key(array_fill_keys($group, true), $covered) === []) {
                continue;
            }
            $covered += array_fill_keys($group, true);
            $lead = self::lead($group, $accounts);
            if (!isset($leads[$lead])) {
                $leads[$lead] = [$group, $ip];
            }
        }

        $plans = $this->features->plans(array_keys($leads));
        $hits = [];
        foreach ($leads as $lead => [$group, $ip]) {
            $count = count($group);
            $threshold = $this->config->threshold('multi_accounts', $plans[$lead] ?? null);
            if ($threshold <= 0) {
                continue;
            }
            $this->features->notePeak($dt, 'multi_accounts', $lead, $count);
            if ($count < $threshold) {
                continue;
            }
            $others = [];
            foreach ($group as $id) {
                if ($id !== $lead && count($others) < self::EVIDENCE) {
                    $others[] = "#{$id}（" . self::relation($id, $lead, $group, $accounts) . '）';
                }
            }
            $hits[] = new AbuseHit($lead, 'multi_accounts', $count, $threshold, $day->getTimestamp(), [
                'sources' => [$ip => $count],
                'note' => '同一个 IP 上和它有关联的账号：' . implode('、', $others) . ($count - 1 > self::EVIDENCE ? ' 等' : ''),
            ]);
        }
        return $hits;
    }

    /**
     * 把一个 IP 上的账号按关系连成组（只返回两个账号以上的组，组内按账号 ID 排序）。
     * 有关系 = 一个邀请了另一个、同一个邀请人，或者注册时间相差不到 REGISTERED_WITHIN。
     *
     * @param int[] $ids
     * @param array<int,array{0:int,1:int}> $accounts 账号 => [注册时间, 邀请人]
     * @return array<int,int[]>
     */
    public static function relatedGroups(array $ids, array $accounts): array
    {
        $parent = array_combine($ids, $ids);
        $find = static function (int $id) use (&$parent, &$find): int {
            return $parent[$id] === $id ? $id : ($parent[$id] = $find($parent[$id]));
        };
        $join = static function (int $a, int $b) use (&$parent, $find): void {
            $parent[$find($a)] = $find($b);
        };
        // 邀请：邀请人自己也在这个 IP 上，或者几个账号是同一个人邀请的
        $invitedBy = [];
        foreach ($ids as $id) {
            $inviter = $accounts[$id][1];
            if ($inviter <= 0) {
                continue;
            }
            if (isset($parent[$inviter])) {
                $join($id, $inviter);
            }
            if (isset($invitedBy[$inviter])) {
                $join($id, $invitedBy[$inviter]);
            }
            $invitedBy[$inviter] = $id;
        }
        // 注册时间：排好序以后相邻两个差得不多就连上，一串先后注册的号会连成一组
        $byTime = $ids;
        usort($byTime, static fn(int $a, int $b) => $accounts[$a][0] <=> $accounts[$b][0] ?: $a <=> $b);
        for ($i = 1; $i < count($byTime); $i++) {
            if ($accounts[$byTime[$i]][0] - $accounts[$byTime[$i - 1]][0] <= self::REGISTERED_WITHIN) {
                $join($byTime[$i], $byTime[$i - 1]);
            }
        }
        $groups = [];
        foreach ($ids as $id) {
            $groups[$find($id)][] = $id;
        }
        $out = [];
        foreach ($groups as $group) {
            if (count($group) >= 2) {
                sort($group);
                $out[] = $group;
            }
        }
        return $out;
    }

    /**
     * 一组里记预警的那个账号：邀请了组里最多人的；没有邀请关系就是最早注册的。
     *
     * @param int[] $group
     * @param array<int,array{0:int,1:int}> $accounts
     */
    private static function lead(array $group, array $accounts): int
    {
        $members = array_fill_keys($group, true);
        $invited = [];
        foreach ($group as $id) {
            $inviter = $accounts[$id][1];
            if ($inviter > 0 && isset($members[$inviter])) {
                $invited[$inviter] = ($invited[$inviter] ?? 0) + 1;
            }
        }
        usort($group, static fn(int $a, int $b) => ($invited[$b] ?? 0) <=> ($invited[$a] ?? 0)
            ?: $accounts[$a][0] <=> $accounts[$b][0]
            ?: $a <=> $b);
        return $group[0];
    }

    /**
     * 证据里写的一句：这个账号和组里的「头」（或别的账号）是什么关系。
     *
     * @param int[] $group
     * @param array<int,array{0:int,1:int}> $accounts
     */
    private static function relation(int $id, int $lead, array $group, array $accounts): string
    {
        [$registered, $inviter] = $accounts[$id];
        if ($inviter === $lead) {
            return '它邀请的';
        }
        if ($accounts[$lead][1] === $id) {
            return '它的邀请人';
        }
        if ($inviter > 0) {
            if (in_array($inviter, $group, true)) {
                return "#{$inviter} 邀请的";
            }
            foreach ($group as $other) {
                if ($other !== $id && $accounts[$other][1] === $inviter) {
                    return "邀请人同为 #{$inviter}";
                }
            }
        }
        foreach ($group as $other) {
            if ($accounts[$other][1] === $id) {
                return "#{$other} 的邀请人";
            }
        }
        // 剩下的是靠注册时间连进来的：说出离得最近的那个
        $nearest = null;
        foreach ($group as $other) {
            if ($other === $id) {
                continue;
            }
            $gap = abs($accounts[$other][0] - $registered);
            if ($nearest === null || $gap < $nearest[1]) {
                $nearest = [$other, $gap];
            }
        }
        if ($nearest === null) {
            return '注册时间相近';
        }
        $gap = $nearest[1] < 3600 ? max(1, intdiv($nearest[1], 60)) . ' 分钟' : intdiv($nearest[1], 3600) . ' 小时';
        return "和 #{$nearest[0]} 注册只差 {$gap}";
    }

    /** @return AbuseHit[] */
    private function bots(Carbon $today, int $now, bool $dryRun): array
    {
        $lowest = $this->config->minThreshold('bot_hours');
        if ($lowest <= 0 || $now - $today->getTimestamp() < self::SETTLE) {
            return [];
        }
        $days = $this->config->botDays;
        $hourBytes = $this->config->botHourBytes;
        $last = $today->copy()->subDay();
        $dt = $last->format('Y-m-d');
        if (!AccessStatRollup::isCurrent($dt) || (!$dryRun && !$this->state->claim("bot:{$dt}", self::CLAIM_TTL))) {
            return [];
        }
        $first = $last->copy()->subDays($days - 1)->format('Y-m-d');

        // 一天的流量至少要有「小时数 × 门槛」那么多，先用它筛掉绝大多数人
        $rows = DB::table('v2_access_stat_user')
            ->whereBetween('dt', [$first, $dt])
            ->whereRaw('up + down >= ?', [$lowest * $hourBytes])
            ->get(['user_id', 'dt', 'up', 'down', 'hour_bytes']);
        $active = [];
        $bytes = [];
        foreach ($rows as $row) {
            $hours = (array) (json_decode((string) $row->hour_bytes, true) ?: []);
            $day = substr((string) $row->dt, 0, 10);
            $active[(int) $row->user_id][$day] = count(array_filter($hours, static fn($b) => (int) $b >= $hourBytes));
            if ($day === $dt) {
                $bytes[(int) $row->user_id] = (int) $row->up + (int) $row->down;
            }
        }
        $plans = $this->features->plans(array_keys($active));
        $hits = [];
        foreach ($active as $userId => $perDay) {
            if (count($perDay) < $days) {
                continue;
            }
            $threshold = $this->config->threshold('bot_hours', $plans[$userId] ?? null);
            if ($threshold <= 0) {
                continue;
            }
            // 连续几天里最少的那天也到了阈值才算
            $value = min($perDay);
            $this->features->notePeak($dt, 'bot_hours', $userId, $value);
            if ($value < $threshold) {
                continue;
            }
            $most = max($perDay);
            $hits[] = new AbuseHit($userId, 'bot_hours', $value, $threshold, $last->getTimestamp(), [
                'note' => sprintf(
                    '连续 %d 天，每天有 %s 个小时流量超过 %d MB；%s 当天 %s GB',
                    $days, $most === $value ? (string) $value : "{$value}–{$most}",
                    intdiv($hourBytes, AbuseConfig::MB), $dt,
                    round(($bytes[$userId] ?? 0) / AbuseConfig::GB, 1)
                ),
            ]);
        }
        return $hits;
    }
}
