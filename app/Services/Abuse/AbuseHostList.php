<?php

namespace App\Services\Abuse;

/**
 * 一张目标名单：域名（连同子域名）、关键字（不带点的，域名里含它就算）、IP 和 IPv4 网段（1.2.3.0/24）。
 * 写法和「名单网站」一样：一行一个，逗号、空格分开也行，# 开头的行是注释。
 *
 * 用在四处：漏洞回连域名、常用大站、不算 tracker 的统计网站、扫描类规则不看的目标（代码托管的 SSH）。
 */
final class AbuseHostList
{
    /** 记住多少个目标的比对结果，同一批里目标大量重复 */
    private const CACHE = 50000;

    /** @var array<string,string> 目标 => 命中的条目，'' = 不在名单里 */
    private array $cache = [];

    /**
     * @param array<string,true> $domains
     * @param string[] $keywords
     * @param array<string,true> $ips
     * @param array<int,array{0:int,1:int,2:string}> $ranges [网络地址, 掩码, 原文]
     */
    private function __construct(
        private readonly array $domains,
        private readonly array $keywords,
        private readonly array $ips,
        private readonly array $ranges,
    ) {
    }

    public static function parse(string $text): self
    {
        $ranges = [];
        // 网段先挑出来：名单网站的解析会把「/」后面当成网址路径去掉
        $rest = preg_replace_callback('#(?<![\w.])(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})(?!\d)#', static function (array $m) use (&$ranges) {
            $ip = ip2long($m[1]);
            $bits = (int) $m[2];
            if ($ip !== false && $bits >= 8 && $bits <= 32) {
                $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
                $ranges[] = [$ip & $mask, $mask, $m[0]];
            }
            return ' ';
        }, $text);
        $list = AbuseConfig::watchList((string) $rest);
        return new self($list['domains'], $list['keywords'], $list['ips'], $ranges);
    }

    public function has(string $host): bool
    {
        return $this->match($host) !== null;
    }

    /** 命中名单里的哪一条；不在名单里返回 null */
    public function match(string $host): ?string
    {
        if ($host === '') {
            return null;
        }
        if (!isset($this->cache[$host])) {
            if (count($this->cache) >= self::CACHE) {
                $this->cache = [];
            }
            $this->cache[$host] = $this->find($host);
        }
        return $this->cache[$host] === '' ? null : $this->cache[$host];
    }

    private function find(string $host): string
    {
        if (AbuseBatchScan::isIp($host)) {
            if (isset($this->ips[$host])) {
                return $host;
            }
            $ip = $this->ranges === [] ? false : ip2long($host);
            if ($ip !== false) {
                foreach ($this->ranges as [$network, $mask, $entry]) {
                    if (($ip & $mask) === $network) {
                        return $entry;
                    }
                }
            }
            return '';
        }
        $host = strtolower($host);
        for ($suffix = $host; ; $suffix = substr($suffix, $dot + 1)) {
            if (isset($this->domains[$suffix])) {
                return $suffix;
            }
            $dot = strpos($suffix, '.');
            if ($dot === false) {
                break;
            }
        }
        foreach ($this->keywords as $keyword) {
            if (str_contains($host, $keyword)) {
                return $keyword;
            }
        }
        return '';
    }
}
