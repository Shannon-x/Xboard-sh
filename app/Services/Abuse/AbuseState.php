<?php

namespace App\Services\Abuse;

/**
 * 预警在两次检查之间要记住的东西：某用户这一小时碰过多少不同的目标、连了多少次、谁值得再看一眼。
 *
 * 生产用 Redis（RedisAbuseState），测试用数组（ArrayAbuseState）。全部带过期时间，丢了也只是少算一段。
 *
 * hash 的字段常常就是用户 ID。PHP 会把纯数字的数组键变成整数，所以字段这一层的键写成 int|string。
 */
interface AbuseState
{
    /** 第一次见到这个键时返回 true，并记住它 $ttl 秒 */
    public function claim(string $key, int $ttl): bool;

    /**
     * 往一个「只数有多少不同成员」的集合里加成员，返回加完后的不同成员数。
     * Redis 用 HyperLogLog，数出来有约 1% 的误差；成员多少都只占十几 KB。
     *
     * @param string[] $members
     */
    public function distinctAdd(string $key, array $members, int $ttl): int;

    public function distinctCount(string $key): int;

    /** @param array<int|string,int> $fields 字段 => 增量 */
    public function hashIncrement(string $key, array $fields, int $ttl): void;

    /** @param array<int|string,int|string> $fields */
    public function hashSet(string $key, array $fields, int $ttl): void;

    /** @return array<int|string,string> */
    public function hashAll(string $key): array;

    /**
     * 一次读很多个 hash 里的若干字段。没有的字段不出现在结果里。
     *
     * @param array<string,array<int,int|string>> $fields 键 => 字段
     * @return array<string,array<int|string,string>>
     */
    public function hashGetMany(array $fields): array;

    /**
     * 一次写很多个 hash。值可以是二进制串。
     *
     * @param array<string,array<int|string,string>> $hashes 键 => 字段 => 值
     */
    public function hashSetMany(array $hashes, int $ttl): void;

    public function forget(string $key): void;
}
