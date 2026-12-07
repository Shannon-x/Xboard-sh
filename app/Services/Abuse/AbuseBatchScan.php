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
 *   sens         在敏感端口上连通过的 IP => true
 *   sensTargets  敏感端口的 "host:port" => 连接数
 *   sensPorts    敏感端口 => 连接数
 *   silent       连上却没有任何返回的 "ip:port" => true（只算 1024 以下和敏感端口，高位端口算 P2P）
 *   ports        ip => [port => true]，看有没有在同一 IP 上连通一大片端口
 *   mail         发信端口的连接数
 *   mailHosts    邮件服务器 => true
 *   peers        直连过高位端口的 IP => true
 *   trackers     连 tracker 的次数
 *   sources      客户端 IP => 连接数
 *   prefixes     客户端网段 => true（IPv4 取 /24，IPv6 取 /48）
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

    /** @var array<string,string> */
    private array $prefixes = [];

    /**
     * @param array<int,true> $sensitivePorts
     * @param array<int,true> $mailPorts
     * @param array<int,true> $trackerPorts
     */
    public function __construct(
        private readonly array $sensitivePorts,
        private readonly array $mailPorts,
        private readonly array $trackerPorts,
    ) {
    }

    public static function fromConfig(AbuseConfig $config): self
    {
        return new self($config->sensitivePorts, $config->mailPorts, $config->trackerPorts);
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

            if ($cols[10] === '0') {
                unset($u);
                continue;
            }
            $host = $cols[4];
            $port = (int) $cols[5];
            $target = "{$host}:{$port}";
            $u['conns']++;
            if (isset($u['targets'][$target]) || count($u['targets']) < self::SET_CAP) {
                $u['targets'][$target] = ($u['targets'][$target] ?? 0) + 1;
            }

            $sensitive = isset($this->sensitivePorts[$port]);
            if ($sensitive) {
                $u['sensPorts'][$port] = ($u['sensPorts'][$port] ?? 0) + 1;
                if (isset($u['sensTargets'][$target]) || count($u['sensTargets']) < self::SET_CAP) {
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
            if (isset($this->trackerPorts[$port])
                || (!$literal && (str_contains($host, 'tracker') || str_contains($host, 'torrent')))) {
                $u['trackers']++;
            }
            if (!$literal) {
                unset($u);
                continue;
            }

            if ($sensitive && count($u['sens']) < self::SET_CAP) {
                $u['sens'][$host] = true;
            }
            if (isset($u['ports'][$host]) || count($u['ports']) < self::PORT_HOSTS_CAP) {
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
