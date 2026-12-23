<?php

namespace App\Services\Abuse;

/**
 * 把访问记录批次里的一段（一个 gzip 成员解开后的文本）按用户归纳成预警要看的几个数。
 *
 * 行的格式见 AccessLogBatch：
 *   user  start  seconds  tcp|udp  host  port  outbound  source  up  down  finished
 * finished：1 连接结束，0 长连接的中途上报，不算一次新连接。
 *
 * 节点只记连上的连接，没连上的、被规则拦下的都不在记录里，这里也不要求节点为预警多记什么。
 * 所以扫描类的几个数说的都是「连通了的」目标。
 *
 * 归纳结果（每个用户一个数组）：
 *   conns        连接数
 *   targets      "host:port" => 连接数
 *   sens         在敏感端口上连通过的 IP => true（不算代码托管这类 abuse_scan_ignore 里的目标，下一行同）
 *   sensTargets  敏感端口的 "host:port" => 连接数
 *   sensPorts    敏感端口 => 连接数
 *   silent       连上却没有任何返回的 "ip:port" => true（只算 1024 以下和敏感端口，高位端口算 P2P）
 *   ports        ip => [port => true]，只算 TCP，看有没有在同一 IP 上连通一大片端口。UDP 不算：客户在我们的代理里面
 *                再连一层 HY2（包括我们自己的节点），端口跳跃会在同一个 IP 上用几百个 UDP 端口；打洞直连也是这样
 *   mail         发信端口的连接数
 *   mailHosts    邮件服务器 => true
 *   peers        直连过高位端口的 IP => true
 *   trackers     连 tracker 端口的次数
 *   trackerNames 名字里带 tracker 的域名（去掉广告、统计类的）=> 连接数。不同的够多才算 BT，见 AbuseFeatures
 *   trackerTargets 上面两样的目标 => 连接数，给证据用
 *   callbacks    连漏洞回连域名的次数
 *   callbackTargets 名单里的回连域名 => 次数（扫描器每次用随机子域名，这里并到名单里的那一条）
 *   sites        连过的不同域名 => true
 *   sources      客户端 IP => 连接数
 *   prefixes     客户端网段 => true（IPv4 取 /24，IPv6 取 /48）
 *   watch        访问名单网站的次数（长连接的中途上报也算：连接还开着就是还在访问）
 *   watchTargets 名单里的目标 => 次数
 *
 * 目标是域名的连接只参与连接数、发信和 tracker 的判定：扫描和 P2P 的特征是直接连 IP。
 */
final class AbuseBatchScan
{
    private const COLUMNS = 11;
    /** 一个用户在一个批次里每种集合最多记多少个成员，够判定就行，免得一个批次吃光内存 */
    private const SET_CAP = 20000;
    /** 最多为多少个 IP 记它被连通过的端口 */
    private const PORT_HOSTS_CAP = 2000;

    /** 记住多少个目标「在不在名单里」，同一批里目标大量重复 */
    private const WATCH_CACHE = 50000;

    /** @var array<string,string> */
    private array $prefixes = [];
    /** @var array<string,bool> */
    private array $watchCache = [];
    private readonly bool $watching;

    /**
     * @param array<int,true> $sensitivePorts
     * @param array<int,true> $mailPorts
     * @param array<int,true> $trackerPorts
     * @param array{domains:array<string,true>,keywords:string[],ips:array<string,true>} $watch 名单网站，见 AbuseConfig::watchList
     */
    public function __construct(
        private readonly array $sensitivePorts,
        private readonly array $mailPorts,
        private readonly array $trackerPorts,
        private readonly array $watch = ['domains' => [], 'keywords' => [], 'ips' => []],
        private readonly ?AbuseHostList $callbackHosts = null,
        private readonly ?AbuseHostList $trackerIgnore = null,
        private readonly ?AbuseHostList $scanIgnore = null,
    ) {
        $this->watching = $watch['domains'] !== [] || $watch['keywords'] !== [] || $watch['ips'] !== [];
    }

    public static function fromConfig(AbuseConfig $config): self
    {
        // 规则关着或阈值填了 0 时不比对名单，省下每行一次查找
        $watch = $config->minThreshold('watch_hits') > 0 ? $config->watch : ['domains' => [], 'keywords' => [], 'ips' => []];
        return new self(
            $config->sensitivePorts,
            $config->mailPorts,
            $config->trackerPorts,
            $watch,
            $config->minThreshold('scan_callbacks') > 0 ? $config->callbackHosts : null,
            $config->trackerIgnore,
            $config->scanIgnore,
        );
    }

    /** 目标在不在名单里：域名连同子域名、关键字、IP 原样 */
    public function watched(string $host): bool
    {
        if (!$this->watching || $host === '') {
            return false;
        }
        if (isset($this->watchCache[$host])) {
            return $this->watchCache[$host];
        }
        if (count($this->watchCache) >= self::WATCH_CACHE) {
            $this->watchCache = [];
        }
        return $this->watchCache[$host] = $this->matchWatch($host);
    }

    private function matchWatch(string $host): bool
    {
        if (self::isIp($host)) {
            return isset($this->watch['ips'][$host]);
        }
        $host = strtolower($host);
        $suffix = $host;
        while (true) {
            if (isset($this->watch['domains'][$suffix])) {
                return true;
            }
            $dot = strpos($suffix, '.');
            if ($dot === false) {
                break;
            }
            $suffix = substr($suffix, $dot + 1);
        }
        foreach ($this->watch['keywords'] as $keyword) {
            if (str_contains($host, $keyword)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<int,array<string,mixed>> 用户 ID => 归纳结果
     */
    public function group(string $text): array
    {
        $users = [];
        foreach (explode("\n", $text) as $line) {
            if ($line === '') {
                continue;
            }
            $cols = explode("\t", $line);
            if (count($cols) !== self::COLUMNS) {
                continue;
            }
            $uid = (int) $cols[0];
            if ($uid <= 0) {
                continue;
            }
            $u = &$users[$uid];
            $u ??= self::blank();

            $source = $cols[7];
            if (count($u['sources']) < self::SET_CAP || isset($u['sources'][$source])) {
                $u['sources'][$source] = ($u['sources'][$source] ?? 0) + 1;
                $u['prefixes'][$this->prefixes[$source] ??= self::prefix($source)] = true;
            }

            $host = $cols[4];
            if ($this->watching && $this->watched($host)) {
                $u['watch']++;
                if (isset($u['watchTargets'][$host]) || count($u['watchTargets']) < self::SET_CAP) {
                    $u['watchTargets'][$host] = ($u['watchTargets'][$host] ?? 0) + 1;
                }
            }
            if ($cols[10] === '0') {
                unset($u);
                continue;
            }
            $port = (int) $cols[5];
            $target = "{$host}:{$port}";
            $u['conns']++;
            if (isset($u['targets'][$target]) || count($u['targets']) < self::SET_CAP) {
                $u['targets'][$target] = ($u['targets'][$target] ?? 0) + 1;
            }

            $sensitive = isset($this->sensitivePorts[$port]);
            if ($sensitive) {
                $u['sensPorts'][$port] = ($u['sensPorts'][$port] ?? 0) + 1;
                if ($this->scanIgnore?->has($host)) {
                    $sensitive = false;
                } elseif (isset($u['sensTargets'][$target]) || count($u['sensTargets']) < self::SET_CAP) {
                    $u['sensTargets'][$target] = ($u['sensTargets'][$target] ?? 0) + 1;
                }
            }
            $mail = isset($this->mailPorts[$port]);
            if ($mail) {
                $u['mail']++;
                if (count($u['mailHosts']) < self::SET_CAP) {
                    $u['mailHosts'][$host] = true;
                }
            }
            $literal = self::isIp($host);
            if (isset($this->trackerPorts[$port])) {
                $u['trackers']++;
                $u['trackerTargets'][$target] = ($u['trackerTargets'][$target] ?? 0) + 1;
            } elseif (!$literal && str_contains($host, 'tracker') && !$this->trackerIgnore?->has($host)) {
                $u['trackerNames'][$host] = ($u['trackerNames'][$host] ?? 0) + 1;
                $u['trackerTargets'][$target] = ($u['trackerTargets'][$target] ?? 0) + 1;
            }
            if (!$literal) {
                if (count($u['sites']) < self::SET_CAP) {
                    $u['sites'][$host] = true;
                }
                $callback = $this->callbackHosts?->match($host);
                if ($callback !== null) {
                    $u['callbacks']++;
                    $u['callbackTargets'][$callback] = ($u['callbackTargets'][$callback] ?? 0) + 1;
                }
                unset($u);
                continue;
            }

            if ($sensitive && count($u['sens']) < self::SET_CAP) {
                $u['sens'][$host] = true;
            }
            if ($cols[3] === 'tcp' && (isset($u['ports'][$host]) || count($u['ports']) < self::PORT_HOSTS_CAP)) {
                $u['ports'][$host][$port] = true;
            }
            if ($port >= 1024 && !$sensitive && !$mail) {
                if (count($u['peers']) < self::SET_CAP) {
                    $u['peers'][$host] = true;
                }
            } elseif ($cols[9] === '0' && count($u['silent']) < self::SET_CAP) {
                $u['silent'][$target] = true;
            }
            unset($u);
        }
        return $users;
    }

    private static function blank(): array
    {
        return [
            'conns' => 0, 'targets' => [], 'sens' => [], 'sensTargets' => [], 'sensPorts' => [], 'silent' => [],
            'ports' => [], 'mail' => 0, 'mailHosts' => [], 'peers' => [], 'trackers' => 0, 'sources' => [], 'prefixes' => [],
            'watch' => 0, 'watchTargets' => [], 'trackerNames' => [], 'trackerTargets' => [], 'callbacks' => 0, 'callbackTargets' => [],
            'sites' => [],
        ];
    }

    /** 目标是不是 IP。域名里没有冒号，顶级域也不会以数字结尾，所以只有像 IPv4 的才需要细看 */
    public static function isIp(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        if (str_contains($host, ':')) {
            return true;
        }
        return ctype_digit($host[strlen($host) - 1]) && ip2long($host) !== false;
    }

    /** 客户端 IP 所在的网段：IPv4 取 /24，IPv6 取 /48。同一个家或同一部手机换地址多数落在同一段里 */
    public static function prefix(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        if (strlen($packed) === 4) {
            return inet_ntop(substr($packed, 0, 3) . "\0") . '/24';
        }
        return inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10)) . '/48';
    }
}
