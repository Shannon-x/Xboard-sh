<?php

namespace App\Services\Abuse;

use App\Models\AbuseAlert;
use App\Models\UserBan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 封号后换号：被封的人重新注册一个账号接着用。只提示，不处置。两条线索，任何一条对上就算：
 *
 * - banned_source：新账号和被封账号用过同一个来源 IP。
 *   大内网、公司和学校的出口 IP 上本来就有很多互不相干的人，所以一个 IP 上账号超过 abuse_return_shared 个就不比。
 * - banned_target：新账号的预警证据里，有一个少见的目标（全部预警里最多 3 个账号连过）和被封账号的相同。
 *   扫描的人换了号、换了网络，扫的往往还是同一个网站。漏洞回连域名和常用大站不算「少见的目标」。
 *
 * 只比封号之后（往前放宽一天）注册的账号：封号之前就在的老账号多半是家人、室友。
 *
 * 被封账号用过的 IP：封号前 7 天的来源记录（AbuseFeatures::recordIps），加上它自己预警证据里的来源。
 * 第一次见到这个封号时取出来另存一份，之后来源记录过期了也还能比。
 * 每小时看一次。
 */
final class AbuseReturnCheck
{
    /** 封号前往回看几天的来源 IP */
    private const LOOKBACK_DAYS = 7;
    private const KNOWN_TTL = 100 * 86400;
    private const DAY = 86400;
    /** 少见的目标：全部预警证据里最多这么多个账号连过 */
    private const RARE = 3;
    /** 看最近多少天的预警证据 */
    private const ALERT_DAYS = 60;

    public function __construct(
        private readonly AbuseState $state,
        private readonly AbuseConfig $config,
        private readonly AbuseFeatures $features,
    ) {
    }

    /** @return AbuseHit[] */
    public function run(int $now, bool $dryRun = false): array
    {
        $bySource = $this->config->threshold('banned_source');
        $byTarget = $this->config->threshold('banned_target');
        if ($bySource <= 0 && $byTarget <= 0) {
            return [];
        }
        $local = Carbon::createFromTimestamp($now, config('app.timezone'));
        if (!$dryRun && !$this->state->claim('return:' . $local->format('Y-m-d-H'), 2 * 3600)) {
            return [];
        }
        $banned = $this->banned($now);
        if ($banned === []) {
            return [];
        }
        $alerts = $this->alertEvidence(array_keys($banned), $now);

        /** @var array<string,array<int,array<int,int>>> $found 判定 => 新账号 => 被封账号 => 对上几个 */
        $found = [];
        if ($bySource > 0) {
            $found['banned_source'] = $this->matchSources($banned, $alerts, $local);
        }
        if ($byTarget > 0) {
            $found['banned_target'] = $this->matchTargets($banned, $alerts);
        }
        return $this->hits($found, $banned, $local);
    }

    /**
     * 最近被封、没有注销的账号，和它大致什么时候停用的：封禁记录里的时间；早期封禁没有时间，用最后修改时间代替。
     * 封之前就不在线了的，按最后在线时间算。
     *
     * @return array<int,array{ended:int}>
     */
    private function banned(int $now): array
    {
        $since = $now - $this->config->returnDays * self::DAY;
        $out = [];
        $rows = DB::table('v2_user')
            ->where('banned', 1)->where('is_admin', 0)->whereNull('account_deleted_at')
            ->where('updated_at', '>=', $since)
            ->get(['id', 'last_online_at', 'updated_at']);
        $bannedAt = UserBan::query()->active()->whereNotNull('banned_at')->whereIn('user_id', $rows->pluck('id'))->pluck('banned_at', 'user_id');
        foreach ($rows as $row) {
            $stopped = (int) ($bannedAt[$row->id] ?? $row->updated_at);
            $online = $row->last_online_at === null ? 0 : Carbon::parse($row->last_online_at, config('app.timezone'))->getTimestamp();
            $ended = $online > 0 ? min($online, $stopped) : $stopped;
            if ($ended >= $since) {
                $out[(int) $row->id] = ['ended' => $ended];
            }
        }
        return $out;
    }

    /**
     * 被封账号和之后注册的账号，各自预警证据里的目标和来源。
     *
     * @param int[] $bannedIds
     * @return array{targets:array<string,array<int,true>>,sources:array<int,array<string,true>>}
     */
    private function alertEvidence(array $bannedIds, int $now): array
    {
        $out = ['targets' => [], 'sources' => []];
        $isBanned = array_fill_keys($bannedIds, true);
        $query = AbuseAlert::query()
            ->where('last_at', '>=', $now - self::ALERT_DAYS * self::DAY)
            ->select(['id', 'user_id', 'detail']);
        foreach ($query->lazyById(1000) as $alert) {
            $detail = (array) $alert->detail;
            foreach (array_keys((array) ($detail['targets'] ?? [])) as $target) {
                $out['targets'][(string) $target][$alert->user_id] = true;
            }
            if (isset($isBanned[$alert->user_id])) {
                foreach (array_keys((array) ($detail['sources'] ?? [])) as $ip) {
                    $out['sources'][$alert->user_id][(string) $ip] = true;
                }
            }
        }
        return $out;
    }

    /**
     * @param array<int,array{ended:int}> $banned
     * @param array{targets:array<string,array<int,true>>,sources:array<int,array<string,true>>} $alerts
     * @return array<int,array<int,int>>
     */
    private function matchSources(array $banned, array $alerts, Carbon $local): array
    {
        /** @var array<string,array<int,true>> $wanted 来源摘要 => 被封账号 */
        $wanted = [];
        foreach ($banned as $id => $ban) {
            foreach ($this->knownIps($id, $ban['ended'], $alerts['sources'][$id] ?? [], $local) as $digest) {
                $wanted[$digest][$id] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }
        // 今天和昨天谁用过这些 IP 就比谁；IP 上一共有多少人按留着的全部天数数。
        // 拨号和手机网络的 IP 会轮给不同的人，只看两天的话人还没到齐，会把后来轮到的人当成换号
        $onIp = $recent = [];
        for ($i = 0; $i <= self::LOOKBACK_DAYS; $i++) {
            $dt = $local->copy()->subDays($i)->format('Y-m-d');
            for ($bucket = 0; $bucket < AbuseFeatures::SOURCE_BUCKETS; $bucket++) {
                foreach ($this->state->hashAll("d:{$dt}:ip:{$bucket}") as $uid => $packed) {
                    foreach (str_split($packed, 4) as $digest) {
                        if (isset($wanted[$digest])) {
                            $onIp[$digest][(int) $uid] = true;
                            if ($i < 2) {
                                $recent[$digest][(int) $uid] = true;
                            }
                        }
                    }
                }
            }
        }
        $out = [];
        foreach ($recent as $digest => $uids) {
            if (count(array_diff_key($onIp[$digest], $banned)) > $this->config->returnShared) {
                continue;
            }
            foreach (array_keys(array_diff_key($uids, $banned)) as $uid) {
                foreach (array_keys($wanted[$digest]) as $id) {
                    $out[$uid][$id] = ($out[$uid][$id] ?? 0) + 1;
                }
            }
        }
        return $out;
    }

    /**
     * 一个被封账号用过的来源 IP（摘要）。
     *
     * @param array<string,true> $fromAlerts
     * @return string[]
     */
    private function knownIps(int $id, int $ended, array $fromAlerts, Carbon $local): array
    {
        $key = "ret:{$id}";
        $known = array_map('strval', array_keys($this->state->hashAll($key)));
        // 停用不到一天：迟到的批次还在补，每次重新取
        if ($known === [] || $local->getTimestamp() - $ended < self::DAY) {
            $fields = [];
            $day = Carbon::createFromTimestamp($ended, config('app.timezone'));
            for ($i = -1; $i <= self::LOOKBACK_DAYS; $i++) {
                $fields['d:' . $day->copy()->subDays($i)->format('Y-m-d') . ':ip:' . ($id % AbuseFeatures::SOURCE_BUCKETS)] = [$id];
            }
            $digests = [];
            foreach ($this->state->hashGetMany($fields) as $values) {
                foreach ($values as $packed) {
                    foreach (str_split($packed, 4) as $digest) {
                        $digests[bin2hex($digest)] = '1';
                    }
                }
            }
            foreach (array_keys($fromAlerts) as $ip) {
                $digests[bin2hex(AbuseFeatures::ipDigest((string) $ip))] = '1';
            }
            // 什么都没有也记一笔，免得每小时重找
            $this->state->hashSet($key, $digests ?: ['none' => '1'], self::KNOWN_TTL);
            $known = array_values(array_unique([...$known, ...array_map('strval', array_keys($digests))]));
        }
        return array_map('hex2bin', array_values(array_filter($known, static fn(string $hex) => strlen($hex) === 8 && ctype_xdigit($hex))));
    }

    /**
     * @param array<int,array{ended:int}> $banned
     * @param array{targets:array<string,array<int,true>>,sources:array<int,array<string,true>>} $alerts
     * @return array<int,array<int,int>>
     */
    private function matchTargets(array $banned, array $alerts): array
    {
        $out = [];
        foreach ($alerts['targets'] as $target => $uids) {
            $from = array_intersect_key($uids, $banned);
            if ($from === [] || count($uids) > self::RARE) {
                continue;
            }
            $host = (string) preg_replace('/:\d+$/', '', (string) $target);
            if ($this->config->commonHosts->has($host) || $this->config->callbackHosts->has($host)) {
                continue;
            }
            foreach (array_keys(array_diff_key($uids, $banned)) as $uid) {
                foreach (array_keys($from) as $id) {
                    $out[$uid][$id] = ($out[$uid][$id] ?? 0) + 1;
                }
            }
        }
        return $out;
    }

    /**
     * 只留封号之后（放宽一天）注册的账号，写成命中。一个新账号对上好几个被封账号时，取注册前最近停用的那个。
     *
     * @param array<string,array<int,array<int,int>>> $found
     * @param array<int,array{ended:int}> $banned
     * @return AbuseHit[]
     */
    private function hits(array $found, array $banned, Carbon $local): array
    {
        $uids = [];
        foreach ($found as $matches) {
            $uids += $matches;
        }
        $registered = [];
        foreach (array_chunk(array_keys($uids), 1000) as $chunk) {
            $registered += DB::table('v2_user')->whereIn('id', $chunk)->where('banned', 0)->where('is_admin', 0)->pluck('created_at', 'id')->all();
        }
        $labels = ['banned_source' => '用过同一个来源 IP', 'banned_target' => '连过同一个少见的目标'];
        $dt = $local->format('Y-m-d');
        $today = $local->copy()->startOfDay()->getTimestamp();

        // 先给每个新账号认定一个被封账号，两条判定说的是同一个人
        $origin = [];
        $values = [];
        foreach ($found as $metric => $matches) {
            foreach ($matches as $uid => $ids) {
                $at = (int) ($registered[$uid] ?? 0);
                foreach ($ids as $id => $count) {
                    if ($at < $banned[$id]['ended'] - self::DAY) {
                        continue;
                    }
                    $gap = abs($at - $banned[$id]['ended']);
                    if (!isset($origin[$uid]) || $gap < $origin[$uid][1]) {
                        $origin[$uid] = [$id, $gap];
                    }
                    $values[$uid][$metric][$id] = $count;
                }
            }
        }
        $hits = [];
        foreach ($origin as $uid => [$id, $gap]) {
            $clues = [];
            foreach ($values[$uid] as $metric => $counts) {
                if (isset($counts[$id])) {
                    $clues[] = $labels[$metric];
                }
            }
            $ended = $banned[$id]['ended'];
            $note = sprintf(
                '和被封的 #%d %s；#%d 最后在线 %s，这个账号是%s注册的',
                $id, implode('、', $clues), $id, Carbon::createFromTimestamp($ended, config('app.timezone'))->format('m-d H:i'),
                $registered[$uid] >= $ended ? '之后 ' . self::gap($gap) : '之前 ' . self::gap($gap)
            );
            foreach ($values[$uid] as $metric => $counts) {
                $value = $counts[$id] ?? 0;
                if ($value <= 0) {
                    continue;
                }
                $threshold = $this->config->threshold($metric);
                $this->features->notePeak($dt, $metric, $uid, $value);
                if ($value >= $threshold) {
                    $hits[] = new AbuseHit($uid, $metric, $value, $threshold, $today, ['note' => $note]);
                }
            }
        }
        return $hits;
    }

    private static function gap(int $seconds): string
    {
        return match (true) {
            $seconds < 3600 => max(1, intdiv($seconds, 60)) . ' 分钟',
            $seconds < 2 * self::DAY => intdiv($seconds, 3600) . ' 小时',
            default => intdiv($seconds, self::DAY) . ' 天',
        };
    }
}
