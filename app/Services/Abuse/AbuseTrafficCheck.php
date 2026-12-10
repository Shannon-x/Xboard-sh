<?php

namespace App\Services\Abuse;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 流量异常（全部节点都覆盖）：今天用得特别多，或者比本人平时多出好几倍。
 *
 * 数据是 v2_stat_user 的按天统计。那里存的是乘过节点倍率的计费流量，这里除回去按实际流量算：
 * 预警关心的是占了多少带宽，不是扣了多少额度。倍率为 0 的节点不计。
 *
 * 「平时」= 之前 7 天里从第一天有记录起到昨天的日均；记录不到 3 天的新用户没有平时可比，只看绝对值。
 *
 * 新号大流量（traffic_new）：注册不到 abuse_traffic_new_days 天的账号，当天流量到了一个比「单日流量」低得多的阈值。
 * 试用号、刚买就猛跑的号多半是拿去分享或者跑任务的，等它跑到 100 GB 再发现就晚了。
 * 三条判定的阈值都可以按套餐单独设。
 */
final class AbuseTrafficCheck
{
    private const BASELINE_DAYS = 7;
    private const MIN_HISTORY_DAYS = 3;
    private const DAY = 86400;
    /** 一次最多看多少个用户 */
    private const MAX_USERS = 5000;
    private const RAW = 'SUM(CASE WHEN server_rate > 0 THEN (u + d) / server_rate ELSE 0 END)';

    public function __construct(
        private readonly AbuseConfig $config,
        private readonly AbuseFeatures $features,
    ) {
    }

    /** @return AbuseHit[] */
    public function run(?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        $lowest = min(array_filter([
            $this->config->minThreshold('traffic_daily'),
            $this->config->minThreshold('traffic_spike'),
            $this->config->minThreshold('traffic_new'),
        ]) ?: [0]);
        if ($lowest <= 0) {
            return [];
        }
        $local = Carbon::createFromTimestamp($now, config('app.timezone'));
        $dt = $local->format('Y-m-d');
        $today = $local->copy()->startOfDay()->getTimestamp();

        // 到了最低阈值四分之一的都取出来：既用来判定，也记峰值给试算
        $rows = DB::table('v2_stat_user')
            ->where('record_at', $today)
            ->where('record_type', 'd')
            ->groupBy('user_id')
            ->havingRaw(self::RAW . ' >= ?', [intdiv($lowest, 4)])
            ->orderByRaw(self::RAW . ' DESC')
            ->limit(self::MAX_USERS)
            ->get(['user_id', DB::raw(self::RAW . ' as total')]);

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row->user_id] = (int) $row->total;
        }
        // 每个人按自己套餐的阈值判；注册时间给「新号大流量」用
        $users = [];
        foreach (array_chunk(array_keys($totals), 1000) as $chunk) {
            foreach (DB::table('v2_user')->whereIn('id', $chunk)->get(['id', 'plan_id', 'created_at']) as $user) {
                $users[(int) $user->id] = $user;
            }
        }
        $planOf = static fn(int $userId) => isset($users[$userId]) && $users[$userId]->plan_id !== null ? (int) $users[$userId]->plan_id : null;
        $spikeOf = fn(int $userId) => $this->config->threshold('traffic_spike', $planOf($userId));
        $baselines = $this->baselines(
            array_keys(array_filter($totals, static fn(int $t, int $userId) => $spikeOf($userId) > 0 && $t * 4 >= $spikeOf($userId), ARRAY_FILTER_USE_BOTH)),
            $today
        );
        $newSince = $now - $this->config->trafficNewDays * self::DAY;

        $hits = [];
        foreach ($totals as $userId => $total) {
            $daily = $this->config->threshold('traffic_daily', $planOf($userId));
            $spike = $spikeOf($userId);
            $fresh = $this->config->threshold('traffic_new', $planOf($userId));
            if ($daily > 0) {
                $this->features->notePeak($dt, 'traffic_daily', $userId, $total);
                if ($total >= $daily) {
                    $hits[] = new AbuseHit($userId, 'traffic_daily', $total, $daily, $today);
                }
            }
            $createdAt = (int) ($users[$userId]->created_at ?? 0);
            if ($fresh > 0 && $createdAt >= $newSince) {
                // 只有新号才进这条判定的峰值，试算数出来的才是「新号里有多少人会命中」
                $this->features->notePeak($dt, 'traffic_new', $userId, $total);
                if ($total >= $fresh) {
                    $hits[] = new AbuseHit($userId, 'traffic_new', $total, $fresh, $today, [
                        'note' => sprintf('注册于 %s，到现在 %s', date('m-d H:i', $createdAt), self::age($now - $createdAt)),
                    ]);
                }
            }
            $baseline = $baselines[$userId] ?? null;
            if ($spike > 0 && $baseline !== null && $total >= $baseline * $this->config->trafficSpikeMultiple) {
                // 只有「远超平时」成立的人才进这条判定的峰值，这样把 GB 阈值调低时数出来的人数是对的
                $this->features->notePeak($dt, 'traffic_spike', $userId, $total);
                if ($total >= $spike) {
                    $hits[] = new AbuseHit($userId, 'traffic_spike', $total, $spike, $today, [
                        'note' => sprintf(
                            '平时日均 %s GB，今天是它的 %s 倍',
                            round($baseline / AbuseConfig::GB, 1),
                            $baseline > 0 ? round($total / $baseline, 1) : '∞'
                        ),
                    ]);
                }
            }
        }
        return $hits;
    }

    private static function age(int $seconds): string
    {
        return $seconds < self::DAY ? max(1, intdiv($seconds, 3600)) . ' 小时' : intdiv($seconds, self::DAY) . ' 天';
    }

    /**
     * 之前 7 天的日均实际流量（字节）。记录不够 3 天的用户不在结果里。
     *
     * @param int[] $userIds
     * @return array<int,float>
     */
    private function baselines(array $userIds, int $today): array
    {
        $out = [];
        foreach (array_chunk($userIds, 1000) as $chunk) {
            $rows = DB::table('v2_stat_user')
                ->whereIn('user_id', $chunk)
                ->where('record_type', 'd')
                ->where('record_at', '>=', $today - self::BASELINE_DAYS * self::DAY)
                ->where('record_at', '<', $today)
                ->groupBy('user_id')
                ->get(['user_id', DB::raw(self::RAW . ' as total'), DB::raw('MIN(record_at) as first_at')]);
            foreach ($rows as $row) {
                // 夏令时切换那天一天不是 86400 秒，四舍五入到整天
                $days = (int) round(($today - (int) $row->first_at) / self::DAY);
                if ($days >= self::MIN_HISTORY_DAYS) {
                    $out[(int) $row->user_id] = (float) $row->total / $days;
                }
            }
        }
        return $out;
    }
}
