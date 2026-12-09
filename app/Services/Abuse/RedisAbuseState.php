<?php

namespace App\Services\Abuse;

use Illuminate\Support\Facades\Redis;

/** Redis 实现。键都在 abuse: 下面，每次写都续上过期时间。 */
final class RedisAbuseState implements AbuseState
{
    private const PREFIX = 'abuse:';
    /** 一条 PFADD / HSET 最多带多少个成员，免得单条命令太大 */
    private const CHUNK = 1000;

    public function claim(string $key, int $ttl): bool
    {
        return (bool) Redis::connection()->set(self::PREFIX . $key, '1', 'EX', $ttl, 'NX');
    }

    public function distinctAdd(string $key, array $members, int $ttl): int
    {
        $redis = Redis::connection();
        $name = self::PREFIX . $key;
        foreach (array_chunk(array_map('strval', $members), self::CHUNK) as $chunk) {
            $redis->pfadd($name, $chunk);
        }
        $redis->expire($name, $ttl);
        return (int) $redis->pfcount($name);
    }

    public function distinctCount(string $key): int
    {
        return (int) Redis::connection()->pfcount(self::PREFIX . $key);
    }

    public function hashIncrement(string $key, array $fields, int $ttl): void
    {
        if ($fields === []) {
            return;
        }
        $name = self::PREFIX . $key;
        Redis::connection()->pipeline(function ($pipe) use ($name, $fields, $ttl) {
            foreach ($fields as $field => $by) {
                $pipe->hincrby($name, (string) $field, (int) $by);
            }
            $pipe->expire($name, $ttl);
        });
    }

    public function hashSet(string $key, array $fields, int $ttl): void
    {
        if ($fields === []) {
            return;
        }
        $redis = Redis::connection();
        $name = self::PREFIX . $key;
        foreach (array_chunk($fields, self::CHUNK, true) as $chunk) {
            $redis->hmset($name, array_map('strval', $chunk));
        }
        $redis->expire($name, $ttl);
    }

    public function hashAll(string $key): array
    {
        $all = Redis::connection()->hgetall(self::PREFIX . $key);
        return is_array($all) ? array_map('strval', $all) : [];
    }

    public function hashGetMany(array $fields): array
    {
        $fields = array_filter($fields);
        if ($fields === []) {
            return [];
        }
        $replies = Redis::connection()->pipeline(function ($pipe) use ($fields) {
            foreach ($fields as $key => $names) {
                $pipe->hmget(self::PREFIX . $key, array_map('strval', array_values($names)));
            }
        });
        $out = [];
        $i = 0;
        foreach ($fields as $key => $names) {
            foreach ((array) ($replies[$i++] ?? []) as $name => $value) {
                if ($value !== false && $value !== null) {
                    $out[$key][(string) $name] = (string) $value;
                }
            }
        }
        return $out;
    }

    public function hashSetMany(array $hashes, int $ttl): void
    {
        $hashes = array_filter($hashes);
        if ($hashes === []) {
            return;
        }
        Redis::connection()->pipeline(function ($pipe) use ($hashes, $ttl) {
            foreach ($hashes as $key => $fields) {
                $pipe->hmset(self::PREFIX . $key, array_map('strval', $fields));
                $pipe->expire(self::PREFIX . $key, $ttl);
            }
        });
    }

    public function forget(string $key): void
    {
        Redis::connection()->del(self::PREFIX . $key);
    }
}
