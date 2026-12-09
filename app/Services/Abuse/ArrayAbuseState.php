<?php

namespace App\Services\Abuse;

/** 进程内实现，测试用。不同成员数是精确的，过期时间不生效。 */
final class ArrayAbuseState implements AbuseState
{
    /** @var array<string,true> */
    private array $claimed = [];
    /** @var array<string,array<string,true>> */
    private array $distinct = [];
    /** @var array<string,array<int|string,int|string>> */
    private array $hashes = [];

    public function claim(string $key, int $ttl): bool
    {
        if (isset($this->claimed[$key])) {
            return false;
        }
        return $this->claimed[$key] = true;
    }

    public function distinctAdd(string $key, array $members, int $ttl): int
    {
        foreach ($members as $member) {
            $this->distinct[$key][(string) $member] = true;
        }
        return $this->distinctCount($key);
    }

    public function distinctCount(string $key): int
    {
        return count($this->distinct[$key] ?? []);
    }

    public function hashIncrement(string $key, array $fields, int $ttl): void
    {
        foreach ($fields as $field => $by) {
            $this->hashes[$key][(string) $field] = (int) ($this->hashes[$key][(string) $field] ?? 0) + $by;
        }
    }

    public function hashSet(string $key, array $fields, int $ttl): void
    {
        foreach ($fields as $field => $value) {
            $this->hashes[$key][(string) $field] = $value;
        }
    }

    public function hashAll(string $key): array
    {
        return array_map('strval', $this->hashes[$key] ?? []);
    }

    public function hashGetMany(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $names) {
            foreach ($names as $name) {
                if (isset($this->hashes[$key][(string) $name])) {
                    $out[$key][(string) $name] = (string) $this->hashes[$key][(string) $name];
                }
            }
        }
        return $out;
    }

    public function hashSetMany(array $hashes, int $ttl): void
    {
        foreach ($hashes as $key => $fields) {
            $this->hashSet((string) $key, $fields, $ttl);
        }
    }

    public function forget(string $key): void
    {
        unset($this->claimed[$key], $this->distinct[$key], $this->hashes[$key]);
    }
}
