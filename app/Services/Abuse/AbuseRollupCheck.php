<?php

namespace App\Services\Abuse;

use App\Services\AccessStat\AccessStatRollup;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 两条从「访问分析」的按天汇总表里看出来的判定（只覆盖 Rust 节点，要先开访问记录）：
 *
 * - multi_accounts（多账号同源）：同一个来源 IP 一天里登过好几个账号。批量注册试用号、一个人倒卖一堆号的特征。
 *   按 IP 而不是网段：运营商的一个 /24 里本来就有很多不相干的用户。校园网、公司出口、运营商大内网（CGNAT）
 *   也会让互不相干的账号落在同一个 IP 上，所以默认阈值不低（4 个），确认没问题的可以给用户加豁免。
 *   一个 IP 上账号再多，也只对流量最大的前 50 个各记一条。
 * - bot_hours（挂机、当服务器用）：连续几天、每天有二十来个小时流量都超过一个门槛。
 *   人会睡觉，下载器、爬虫、拿节点做中转或者共享给很多人的账号不会。数的是「够得上门槛的小时」，
 *   手机后台偶尔几 KB 的心跳不算。
 *
 * 汇总表每 15 分钟才更新一次，所以这里跟着它走：同一份汇总结果只判一遍。
 */
final class AbuseRollupCheck
{
    private const CLAIM_TTL = 2 * 86400;
    /** 一天最多看多少个「有多个账号」的 IP */
    private const MAX_IPS = 2000;
    /** 过了零点多久才判昨天的挂机：等昨天最后几个批次到齐、汇总完 */
    private const SETTLE = 1800;
    private const EVIDENCE = 10;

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
        $rows = DB::table('v2_access_stat_rank')
            ->where('dt', $dt)->where('kind', 'ip')->where('node_type', '')
            ->where('users', '>=', $lowest)
            ->orderByDesc('users')
            ->limit(self::MAX_IPS)
            ->get(['name', 'users', 'extra']);

        // 一个账号可能出现在好几个这样的 IP 上，取账号最多的那个
        $worst = [];
        foreach ($rows as $row) {
            $ids = array_map('intval', (array) ((json_decode((string) $row->extra, true) ?: [])['user_ids'] ?? []));
            foreach ($ids as $userId) {
                if (!isset($worst[$userId]) || (int) $row->users > $worst[$userId][0]) {
                    $worst[$userId] = [(int) $row->users, (string) $row->name, $ids];
                }
            }
        }
        $plans = $this->features->plans(array_keys($worst));
        $hits = [];
        foreach ($worst as $userId => [$count, $ip, $ids]) {
            $threshold = $this->config->threshold('multi_accounts', $plans[$userId] ?? null);
            if ($threshold <= 0) {
                continue;
            }
            $this->features->notePeak($dt, 'multi_accounts', $userId, $count);
            if ($count < $threshold) {
                continue;
            }
            $others = array_values(array_diff($ids, [$userId]));
            $hits[] = new AbuseHit($userId, 'multi_accounts', $count, $threshold, $day->getTimestamp(), [
                'sources' => [$ip => $count],
                'note' => '同一个 IP 上的其它账号：' . implode('、', array_map(static fn(int $id) => "#{$id}", array_slice($others, 0, self::EVIDENCE)))
                    . (count($others) > self::EVIDENCE ? ' 等' : ''),
            ]);
        }
        return $hits;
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
