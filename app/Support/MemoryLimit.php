<?php

namespace App\Support;

/**
 * 给一段吃内存的工作临时抬高 memory_limit，做完改回去。
 *
 * 为什么不能靠「超了就报错」：生产是 Octane（Swoole 常驻进程）+ PHP 8.5。一次请求内存超限后进程并不退出，
 * 而是从此每个派给它的请求都由 Swoole 直接回一个空的 503，不执行任何 PHP、也不写日志，直到容器重启
 * （2026-12-10：收款码识别超过 128M，一下午攒出 7 个这样的进程，约七分之一的请求 503，管理后台白屏）。
 * 所以已知会吃内存的地方要自己先把上限抬够，不要指望事后从错误里恢复。
 *
 * Octane 里 ini_set 不随请求结束复原，必须在 finally 里改回去（否则这个进程之后的请求都沿用新上限）。
 */
final class MemoryLimit
{
    /**
     * 保证 $work 运行期间 memory_limit 不低于 $bytes；已经更高或不限（-1）时不动。
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function atLeast(int $bytes, callable $work): mixed
    {
        $before = (string) ini_get('memory_limit');
        $current = self::bytes($before);
        if ($current <= 0 || $current >= $bytes) {
            return $work();
        }
        if (@ini_set('memory_limit', (string) $bytes) === false) {
            return $work();
        }
        try {
            return $work();
        } finally {
            // 此刻用量还高于原上限时 PHP 会拒绝调低，那就留着高的：下一次调用结束时会再试
            @ini_set('memory_limit', $before);
        }
    }

    /** memory_limit 的写法（128M、1G、-1）换成字节数；不限或认不出时返回 -1 */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        try {
            $bytes = @ini_parse_quantity($value);
        } catch (\Throwable) {
            return -1;
        }
        return $bytes > 0 ? $bytes : -1;
    }
}
