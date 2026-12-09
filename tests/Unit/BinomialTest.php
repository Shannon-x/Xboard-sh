<?php

namespace Tests\Unit;

use App\Support\Binomial;
use PHPUnit\Framework\TestCase;

class BinomialTest extends TestCase
{
    public function test_upper_tail_matches_hand_computed_values(): void
    {
        // P(X ≥ 2), n = 4, p = 0.1：1 − 0.9⁴ − 4·0.1·0.9³
        $this->assertEqualsWithDelta(1 - 0.9 ** 4 - 4 * 0.1 * 0.9 ** 3, Binomial::upperTail(4, 2, 0.1), 1e-12);
        $this->assertEqualsWithDelta(0.8 ** 6, Binomial::upperTail(6, 6, 0.8), 1e-12);
        $this->assertEqualsWithDelta(1e-4, Binomial::upperTail(4, 4, 0.1), 1e-12);
    }

    public function test_thresholds_from_the_article(): void
    {
        // 10% 失败率上限、99.9% 置信：10 次里 6 次失败就熔断，1000 次里要 131 次
        $this->assertTrue(Binomial::surprising(10, 6, 0.1, 0.001));
        $this->assertFalse(Binomial::surprising(10, 5, 0.1, 0.001));
        $this->assertTrue(Binomial::surprising(1000, 131, 0.1, 0.001));
        $this->assertFalse(Binomial::surprising(1000, 130, 0.1, 0.001));
    }

    public function test_edges(): void
    {
        $this->assertSame(1.0, Binomial::upperTail(5, 0, 0.3));
        $this->assertSame(0.0, Binomial::upperTail(5, 6, 0.3));
        $this->assertSame(0.0, Binomial::upperTail(5, 1, 0.0));
        $this->assertSame(1.0, Binomial::upperTail(5, 1, 1.0));
        $this->assertFalse(Binomial::surprising(0, 0, 0.1, 0.01));
        $this->assertLessThan(1e-300, Binomial::upperTail(20000, 20000, 0.5) + 0.0, '极端值不报错');
    }
}
