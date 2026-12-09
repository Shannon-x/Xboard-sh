<?php

namespace App\Services\Abuse;

/** 一条判定在一个时间窗里到了阈值。同一用户、同一规则、同一天的命中会并进同一条预警。 */
final class AbuseHit
{
    /**
     * @param int $windowAt 时间窗的起点（小时或一天的开始，Unix 时间）
     * @param array{nodes?:string[],ports?:array<int|string,int>,targets?:array<string,int>,sources?:array<string,int>,note?:string} $evidence
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $metric,
        public readonly int $value,
        public readonly int $threshold,
        public readonly int $windowAt,
        public readonly array $evidence = [],
    ) {
    }

    public function rule(): string
    {
        return AbuseRule::ruleOf($this->metric);
    }

    /** 超出阈值的倍数，用来在一条预警的几条判定里挑最严重的 */
    public function ratio(): float
    {
        return $this->threshold > 0 ? $this->value / $this->threshold : 0.0;
    }
}
