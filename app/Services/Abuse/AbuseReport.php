<?php

namespace App\Services\Abuse;

use Carbon\Carbon;

/**
 * 试算：最近几天里，各条判定在「阈值的 1/4、1/2、1 倍、2 倍、4 倍」上各会命中多少个用户。
 *
 * 用来定阈值：默认值没有拿真实数据校准过，先开预警不开通知跑几天，看这张表再调。
 * 数据是 AbuseFeatures 记下的每人每天峰值，只留到了当时阈值 1/4 的；把阈值调低之后，
 * 之前没到旧阈值 1/4 的人不在记录里，要再跑一两天才准。
 */
final class AbuseReport
{
    public const MULTIPLES = [0.25, 0.5, 1, 2, 4];
    public const MAX_DAYS = 7;

    public function __construct(private readonly AbuseState $state)
    {
    }

    /**
     * @return array<int,array{metric:string,rule:string,label:string,threshold:int,threshold_text:string,users:array<int|string,int>}>
     */
    public function distribution(int $days = self::MAX_DAYS, ?int $now = null): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $config = AbuseConfig::fromSettings();
        $features = new AbuseFeatures($this->state, $config);
        $today = Carbon::createFromTimestamp($now ?? now()->getTimestamp(), config('app.timezone'))->startOfDay();

        $out = [];
        foreach (AbuseRule::METRICS as $metric => $meta) {
            $threshold = $config->threshold($metric);
            $peaks = [];
            for ($i = 0; $i < $days; $i++) {
                foreach ($features->peaks($today->copy()->subDays($i)->format('Y-m-d'), $metric) as $uid => $value) {
                    $peaks[$uid] = max($peaks[$uid] ?? 0, $value);
                }
            }
            // 每个人按自己套餐的阈值数：某个套餐单独设过阈值时，「1 倍」这一列才和实际会命中的人数对得上
            $plans = $config->hasPlanOverrides($metric) ? $features->plans(array_keys($peaks)) : [];
            $users = [];
            foreach (self::MULTIPLES as $multiple) {
                $n = 0;
                foreach ($peaks as $uid => $value) {
                    $own = $config->threshold($metric, $plans[$uid] ?? null);
                    if ($own > 0 && $value >= $own * $multiple) {
                        $n++;
                    }
                }
                $users[(string) $multiple] = $n;
            }
            $out[] = [
                'metric' => $metric,
                'rule' => $meta[0],
                'label' => $meta[2],
                'threshold' => $threshold,
                'threshold_text' => $threshold > 0 ? AbuseRule::format($metric, $threshold) : '不看',
                'users' => $users,
            ];
        }
        return $out;
    }
}
