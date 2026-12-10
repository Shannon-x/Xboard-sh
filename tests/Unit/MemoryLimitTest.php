<?php

namespace Tests\Unit;

use App\Support\MemoryLimit;
use PHPUnit\Framework\TestCase;

class MemoryLimitTest extends TestCase
{
    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = (string) ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->original);
        parent::tearDown();
    }

    public function test_reads_the_ini_notation(): void
    {
        $this->assertSame(128 * 1024 * 1024, MemoryLimit::bytes('128M'));
        $this->assertSame(2 * 1024 * 1024 * 1024, MemoryLimit::bytes('2G'));
        $this->assertSame(536870912, MemoryLimit::bytes('536870912'));
        $this->assertSame(-1, MemoryLimit::bytes('-1'));
        $this->assertSame(-1, MemoryLimit::bytes(''));
    }

    public function test_raises_the_limit_only_while_the_work_runs(): void
    {
        // 测试进程自己可能不限内存，先压到一个够用的固定值再看抬高和复原
        ini_set('memory_limit', '2048M');
        $during = MemoryLimit::atLeast(3072 * 1024 * 1024, fn () => MemoryLimit::bytes((string) ini_get('memory_limit')));
        $this->assertSame(3072 * 1024 * 1024, $during);
        // Octane 的进程常驻，不改回去的话这个进程以后的请求都沿用抬高后的上限
        $this->assertSame('2048M', ini_get('memory_limit'));
    }

    public function test_puts_the_limit_back_when_the_work_throws(): void
    {
        ini_set('memory_limit', '2048M');
        try {
            MemoryLimit::atLeast(3072 * 1024 * 1024, fn () => throw new \RuntimeException('boom'));
            $this->fail('异常应当原样抛出');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame('2048M', ini_get('memory_limit'));
    }

    public function test_never_lowers_a_limit_that_is_already_enough(): void
    {
        ini_set('memory_limit', '2048M');
        $this->assertSame('2048M', MemoryLimit::atLeast(512 * 1024 * 1024, fn () => ini_get('memory_limit')));
        ini_set('memory_limit', '-1');
        $this->assertSame('-1', MemoryLimit::atLeast(512 * 1024 * 1024, fn () => ini_get('memory_limit')));
        $this->assertSame('-1', ini_get('memory_limit'));
    }
}
