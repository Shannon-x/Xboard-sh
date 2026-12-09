<?php

namespace App\Support;

/**
 * 节点上报的 metrics 里，Rust 节点（gemini）独有的那部分：清洗后保留，并据此算出上下行速率。
 *
 * ServerService::updateMetrics 原来只按 Xboard-Node 的字段白名单取值，gemini 发来的
 * rust_runtime（同步失败、流量待确认等运行计数）、tracked_users 等全部被丢掉；
 * gemini 又不发 inbound_speed / outbound_speed，存下来的速率永远是 0。
 *
 * - 清洗按「形状」而不是按字段名：gemini 以后加计数不用再改这里，但节点发不进
 *   任意结构或超长内容（键名、条数、字符串长度都有上限）。
 * - 速率由两次上报之间 rust_runtime.traffic_bytes_collected 的差值算出：这是节点进程
 *   启动以来采集到的 [上行, 下行] 原始字节累计（未乘倍率），单位字节 / 秒。
 *   inbound_speed = 用户上行，outbound_speed = 用户下行，与流量上报 [u, d] 的顺序一致。
 */
final class NodeRuntimeMetrics
{
    /** 两次样本至少隔这么久才算速率；更近的（同一时刻 WS 和 HTTP 各报一次）沿用上一次的结果 */
    public const MIN_SAMPLE_SECONDS = 10;

    /**
     * gemini 在 rust_runtime 之外报的整数字段。account_sessions_max 是会话最多的那个用户此刻的会话数，
     * 用来给节点的单用户会话上限（GEMINI_ACCOUNT_MAX_SESSIONS）定值。
     * 字段全集见 tests/Fixtures/gemini-status-metrics.json（从 sufe-node-rust contracts/ 拷来）。
     */
    private const EXTRA_COUNTERS = ['tracked_users', 'active_source_ips', 'user_source_ip_pairs', 'reused_source_ip_pairs', 'account_sessions_max'];
    /** pressure 是哪一项顶上去的；gemini 只发这几个值 */
    public const PRESSURE_SOURCES = ['cpu', 'sessions', 'egress', 'memory'];
    /** 正常在 0..1；超过 1 表示已经超载，但不信任离谱的值 */
    private const MAX_PRESSURE = 4.0;

    private const MAX_RUNTIME_KEYS = 64;
    private const MAX_MAP_ENTRIES = 32;
    private const MAX_STRING_LENGTH = 64;
    private const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * gemini 独有、清洗后要存下来的字段；别的节点不发这些，返回空数组。
     */
    public static function extras(array $metrics): array
    {
        $extras = [];
        foreach (self::EXTRA_COUNTERS as $key) {
            if (self::isCounter($metrics[$key] ?? null)) {
                $extras[$key] = $metrics[$key];
            }
        }
        if (is_array($metrics['rust_runtime'] ?? null)) {
            $extras['rust_runtime'] = self::runtime($metrics['rust_runtime']);
        }
        $pressure = self::pressure($metrics['pressure'] ?? null);
        if ($pressure !== null) {
            $extras['pressure'] = $pressure;
            $source = $metrics['pressure_source'] ?? null;
            if (is_string($source) && in_array($source, self::PRESSURE_SOURCES, true)) {
                $extras['pressure_source'] = $source;
            }
        }
        return $extras;
    }

    /**
     * 节点自评的负载：max(CPU 占用, 会话名额占用, 出口带宽占用)，内存告急时直接是 1。
     * 只收有限的非负数，保留三位小数。
     */
    public static function pressure(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (float) $value;
        if (!is_finite($value) || $value < 0) {
            return null;
        }
        return round(min($value, self::MAX_PRESSURE), 3);
    }

    /**
     * 上下行速率（字节 / 秒）以及要存下来供下次计算的样本。
     *
     * - 节点自己报了 inbound_speed / outbound_speed（Xboard-Node）：原样使用，与以前一致；
     * - Rust 节点：用这次和上次的累计字节算；第一次上报、节点进程重启（累计变小）时还算不出，返回 null；
     * - 两样都没有：0，与以前一致。
     *
     * @param  array|null  $previous  上一次存下的 metrics（缓存过期则为 null）
     * @return array{0: int|null, 1: int|null, 2: array{bytes: array{0: int, 1: int}, at: int}|null}
     */
    public static function speeds(array $metrics, ?array $previous, int $now): array
    {
        if (array_key_exists('inbound_speed', $metrics) || array_key_exists('outbound_speed', $metrics)) {
            return [(int) ($metrics['inbound_speed'] ?? 0), (int) ($metrics['outbound_speed'] ?? 0), null];
        }
        $runtime = $metrics['rust_runtime'] ?? null;
        if (!is_array($runtime)) {
            return [0, 0, null];
        }
        // gemini 在一个字节都没采到时不序列化这个字段，缺省就是 [0, 0]
        $bytes = $runtime['traffic_bytes_collected'] ?? [0, 0];
        if (!self::isPair($bytes)) {
            return [null, null, null];
        }
        $sample = ['bytes' => [$bytes[0], $bytes[1]], 'at' => $now];

        $last = $previous['traffic_sample'] ?? null;
        if (!is_array($last) || !self::isPair($last['bytes'] ?? null) || !is_int($last['at'] ?? null)) {
            return [null, null, $sample];
        }
        $elapsed = $now - $last['at'];
        if ($elapsed < self::MIN_SAMPLE_SECONDS && $elapsed >= 0) {
            // 上一次的样本留着，下次和它比，免得间隔太短算出离谱的值
            return [$previous['inbound_speed'] ?? null, $previous['outbound_speed'] ?? null, $last];
        }
        [$up, $down] = $last['bytes'];
        if ($elapsed < 0 || $bytes[0] < $up || $bytes[1] < $down) {
            // 节点进程重启，累计从 0 重来
            return [null, null, $sample];
        }
        return [intdiv($bytes[0] - $up, $elapsed), intdiv($bytes[1] - $down, $elapsed), $sample];
    }

    private static function runtime(array $runtime): array
    {
        $clean = [];
        foreach ($runtime as $key => $value) {
            if (count($clean) >= self::MAX_RUNTIME_KEYS) {
                break;
            }
            if (!is_string($key) || !preg_match(self::KEY_PATTERN, $key)) {
                continue;
            }
            if (self::isCounter($value)) {
                $clean[$key] = $value;
            } elseif (self::isPair($value)) {
                $clean[$key] = [$value[0], $value[1]];
            } elseif (is_string($value) && strlen($value) <= self::MAX_STRING_LENGTH
                && preg_match('/^[A-Za-z0-9_.:-]*$/', $value)) {
                $clean[$key] = $value;
            } elseif (is_array($value) && !array_is_list($value)) {
                // 例如 data_plane_failures：{ "timeout": 3, "dns": 1 }
                $map = [];
                foreach ($value as $name => $count) {
                    if (count($map) >= self::MAX_MAP_ENTRIES) {
                        break;
                    }
                    if (is_string($name) && preg_match(self::KEY_PATTERN, $name) && self::isCounter($count)) {
                        $map[$name] = $count;
                    }
                }
                if ($map !== []) {
                    $clean[$key] = $map;
                }
            }
        }
        return $clean;
    }

    private static function isCounter(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }

    private static function isPair(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value) === 2
            && self::isCounter($value[0]) && self::isCounter($value[1]);
    }
}
