<?php

namespace App\Services\AccessStat;

use App\Services\Abuse\AbuseBatchScan;

/**
 * 访问目标归并成「站点」，站点再对到「服务」（YouTube、Telegram……）。口径和 tools/access-lake 一样：
 *
 * - 域名按最后两段算一个站点；国家域名下面是 co、com、net 这类通用二级域时按最后三段
 *   （www.bbc.co.uk → bbc.co.uk）。这是粗略的规则，没有用公共后缀表：foo.github.io 会并进 github.io。
 * - IP 按网段：IPv4 取 /24，IPv6 取 /48。
 * - 节点写成 [redacted] 的非法域名、空目标各成一个站点。
 *
 * 服务对照表和 access-lake 共用 tools/access-lake/services.csv（pattern,service,category），
 * pattern 是站点，或 IPv4 网段（展开成它覆盖的各个 /24）。两边的「服务排行」因此一致。
 */
final class SiteClassifier
{
    public const EMPTY = '(empty)';
    public const REDACTED = '(redacted)';

    private const GENERIC_SLD = [
        'co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'or', 'ne', 'go', 'mil', 'gob', 'nom', 'ltd', 'plc', 'sch', 'idv',
    ];
    /** 一条 IPv4 网段最多展开成这么多个 /24（/12） */
    private const MAX_SLASH24 = 4096;

    /** @var array<string,array{0:string,1:string}> 站点 => [服务, 分类] */
    private array $services;
    /** @var array<string,true> */
    private array $generic;

    /** @param array<string,array{0:string,1:string}>|null $services */
    public function __construct(?array $services = null)
    {
        $this->services = $services ?? self::loadServices(self::servicesPath());
        $this->generic = array_fill_keys(self::GENERIC_SLD, true);
    }

    /**
     * 对照表在仓库里的位置。镜像里要有这个文件：`.dockerignore` 排除了 tools/access-lake 的其余内容、单独放行它，
     * CI 构建出镜像后用 scripts/assert-bundled-data.php 核对（它曾经没被打进镜像，线上的服务排行全是未归类）。
     */
    public static function servicesPath(): string
    {
        return base_path('tools/access-lake/services.csv');
    }

    /** 对照表里有多少条（站点和展开后的 /24）。0 = 文件没读到，所有站点都会是未归类 */
    public function knownServices(): int
    {
        return count($this->services);
    }

    public function site(string $host): string
    {
        if ($host === '') {
            return self::EMPTY;
        }
        if ($host[0] === '[') {
            return self::REDACTED;
        }
        if (AbuseBatchScan::isIp($host)) {
            return AbuseBatchScan::prefix($host);
        }
        $host = strtolower(rtrim($host, '.'));
        $labels = explode('.', $host);
        $n = count($labels);
        if ($n <= 2) {
            return $host;
        }
        if (strlen($labels[$n - 1]) === 2 && isset($this->generic[$labels[$n - 2]])) {
            return implode('.', array_slice($labels, -3));
        }
        return $labels[$n - 2] . '.' . $labels[$n - 1];
    }

    /** @return array{0:string,1:string}|null [服务, 分类] */
    public function service(string $site): ?array
    {
        return $this->services[$site] ?? null;
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function loadServices(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        return self::parseServices((string) file_get_contents($path));
    }

    /**
     * 读对照表。写错的行跳过，不让一行笔误拖垮整个汇总。
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function parseServices(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $index => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $fields = array_map('trim', explode(',', $line));
            if ($index === 0 && $fields[0] === 'pattern') {
                continue;
            }
            if (count($fields) < 2 || count($fields) > 3 || $fields[0] === '' || $fields[1] === '') {
                continue;
            }
            foreach (self::expand(strtolower($fields[0])) as $site) {
                $rows[$site] = [$fields[1], $fields[2] ?? ''];
            }
        }
        return $rows;
    }

    /** @return string[] */
    private static function expand(string $pattern): array
    {
        if (!preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $pattern, $m)) {
            return [$pattern];
        }
        $base = ip2long($m[1]);
        $bits = (int) $m[2];
        if ($base === false || $bits < 12 || $bits > 32) {
            return [];
        }
        $count = $bits >= 24 ? 1 : 1 << (24 - $bits);
        if ($count > self::MAX_SLASH24) {
            return [];
        }
        $start = ($base >> 8) & ~($count - 1);
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = long2ip((($start + $i) << 8) & 0xFFFFFFFF) . '/24';
        }
        return $out;
    }
}
