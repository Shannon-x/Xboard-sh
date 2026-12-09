<?php

namespace App\Support;

/**
 * 精确单侧二项检验：在「健康时每次失败的概率是 p」的前提下，n 次里出现至少 k 次失败有多意外。
 *
 * 用于告警：与其写死「至少 5 次、失败过半」这样的门槛，不如问这组数在健康通道上出现的概率，
 * 小于显著性水平才算异常。样本少时要更极端才告警，样本多时比例不高也能看出问题。
 * 做法见 Shopify「Rewriting Shopify's Storefront Renderer in Rust」里的熔断器。
 */
final class Binomial
{
    /**
     * P(X ≥ k)，X ~ Binomial(n, p)。在对数空间里累加，n 上万也不会下溢。
     */
    public static function upperTail(int $n, int $k, float $p): float
    {
        if ($k <= 0) {
            return 1.0;
        }
        if ($k > $n) {
            return 0.0;
        }
        if ($p <= 0.0) {
            return 0.0;
        }
        if ($p >= 1.0) {
            return 1.0;
        }
        $logP = log($p);
        $logQ = log1p(-$p);
        // log P(X = i)，从 i = 0 递推到 n
        $log = $n * $logQ;
        $terms = [];
        for ($i = 0; $i < $n; $i++) {
            if ($i >= $k) {
                $terms[] = $log;
            }
            $log += log(($n - $i) / ($i + 1)) + $logP - $logQ;
        }
        $terms[] = $log; // i = n
        $max = max($terms);
        $sum = 0.0;
        foreach ($terms as $term) {
            $sum += exp($term - $max);
        }
        return min(1.0, exp($max) * $sum);
    }

    /**
     * 健康时（失败概率不超过 p）出现 n 次里至少 k 次失败的概率小于 alpha，即可判定异常。
     */
    public static function surprising(int $n, int $k, float $p, float $alpha): bool
    {
        return $n > 0 && self::upperTail($n, $k, $p) < $alpha;
    }
}
