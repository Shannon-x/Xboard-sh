<?php

namespace App\Protocols;

use App\Support\SubscribeDomainRule;
use App\Models\Server;
use App\Support\CertPinHelper;
use App\Utils\Helper;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use App\Support\AbstractProtocol;
use App\Support\UserProxyGroups;

class ClashMeta extends AbstractProtocol
{
    public $flags = ['meta', 'mihomo', 'verge', 'flclash', 'nekobox', 'clashmetaforandroid'];
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.clashmeta.yaml';
    const CUSTOM_CLASH_TEMPLATE_FILE = 'resources/rules/custom.clash.yaml';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.clash.yaml';
    /**
     * Clash Mi（KaringX/clashmi）专用精简模板。Clash Mi 的 UA 固定是 "ClashMeta/<内核版本>; mihomo/<内核版本>"，
     * 看不出系统。iOS 只给 VPN 扩展约 50MB 内存，完整 clashmeta 模板在 mihomo 里要占 110MB 以上，
     * 一连就被系统杀掉（"VPN session failed because an internal error occurred"、一开就断、开关一直转），
     * 所以这个 UA 改发精简模板。其它客户端的 UA 都不是这个样子，照旧拿完整模板。
     */
    const CLASH_MI_TEMPLATE_FILE = 'resources/rules/clashmi.clashmeta.yaml';

    /**
     * VLESS Encryption：mihomo v1.19.14 起是和 Xray 一致的正式格式。v1.19.13 是早期格式，
     * 解析失败会让整份配置报错，所以内核正好是 1.19.13 的版本一定要拦；更早的内核不认识 encryption，
     * 只会把节点当普通 VLESS（连不上），不影响其它节点。
     *
     * 黑名单（UA 里能读到版本的按版本拦，读不到版本的照发）：
     *   mihomo / meta（UA 是内核版本，如 clash.meta/v1.19.33）  < 1.19.14
     *   Clash Verge Rev（clash-verge/v2.5.10）                  < 2.4.3，2.4.3 起内置 mihomo 1.19.15
     *   FlClash（FlClash/v0.8.92 clash-verge Platform/…）       < 0.8.89，v0.8.88 内核是 1.19.13，
     *       v0.8.89 起含 1.19.14（chen08209/Clash.Meta FlClash 分支，transport/vless 与 1.19.14 相同）
     *   ClashMetaForAndroid（ClashMetaForAndroid/2.11.28.Meta）  < 2.11.17，v2.11.16 的内核还是早期格式，
     *       v2.11.17 起与 1.19.14 相同（MetaCubeX/ClashMetaForAndroid 的 core 子模块）
     *   Mihomo Party（mihomo.party/v2.0.4）                      < 1.8.8，构建时打包当时最新的 mihomo，
     *       v1.8.7（2025-09-10）早于 1.19.14（2025-09-24）
     *   NekoBox、Karing                                          全部不发（sing-box 系内核，未核实）
     */
    protected $vlessEncryptionFormat = true;

    protected $vlessEncryptionBlockedClients = [
        'mihomo' => '1.19.14',
        'meta' => '1.19.14',
        'verge' => '2.4.3',
        'flclash' => '0.8.89',
        'clashmetaforandroid' => '2.11.17',
        'mihomo-party' => '1.8.8',
        'nekobox' => null,
        'karing' => null,
    ];
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_VLESS,
        Server::TYPE_HYSTERIA,
        Server::TYPE_TUIC,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
        Server::TYPE_MIERU,
    ];

    protected $protocolRequirements = [
        '*.vless.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'http' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
                'xhttp' => '0.0.0',
            ],
            'strict' => true,
        ],
        '*.vmess.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'http' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
            ],
            'strict' => true,
        ],
        '*.trojan.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'httpupgrade' => '0.0.0',
            ],
            'strict' => true,
        ],
        'nekobox.hysteria.protocol_settings.version' => [
            1 => '0.0.0',
            2 => '1.2.7',
        ],
        'clashmetaforandroid.hysteria.protocol_settings.version' => [
            2 => '2.9.0',
        ],
        'nekoray.hysteria.protocol_settings.version' => [
            2 => '3.24',
        ],
        'verge.hysteria.protocol_settings.version' => [
            2 => '1.3.8',
        ],
        'ClashX Meta.hysteria.protocol_settings.version' => [
            2 => '1.3.5',
        ],
        'flclash.hysteria.protocol_settings.version' => [
            2 => '0.8.0',
        ],
        // ECH: require Clash.Meta core >= 1.19.9 for ECH support
        'meta.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        // FlClash version scheme is 0.8.x (app version), not Mihomo kernel version.
        // FlClash >= 0.8.0 bundles ECH-capable Mihomo core.
        'flclash.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '0.8.0',
        ],
        'flclash.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '0.8.0',
        ],
        'flclash.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '0.8.0',
        ],
        'flclash.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '0.8.0',
        ],
        'nekobox.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        // Bare `mihomo/x.y.z` UA: the kernel itself, same ECH gate as Clash.Meta.
        'mihomo.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'mihomo.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'mihomo.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'mihomo.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
    ];

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;
        $appName = admin_setting('app_name', 'XBoard');

        $template = $this->isClashMi()
            ? File::get(base_path(self::CLASH_MI_TEMPLATE_FILE))
            : subscribe_template('clashmeta');

        $config = Yaml::parse($template);
        $proxy = [];
        $proxies = [];

        foreach ($servers as $item) {
            if ($item['type'] === Server::TYPE_SHADOWSOCKS) {
                array_push($proxy, self::buildShadowsocks($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                array_push($proxy, self::buildVmess($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                array_push($proxy, self::buildTrojan($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_VLESS) {
                array_push($proxy, self::buildVless($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                array_push($proxy, self::buildHysteria($item['password'], $item, $user));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_TUIC) {
                array_push($proxy, self::buildTuic($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                array_push($proxy, self::buildAnyTLS($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                array_push($proxy, self::buildSocks5($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                array_push($proxy, self::buildHttp($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_MIERU) {
                array_push($proxy, self::buildMieru($item['password'], $item));
                array_push($proxies, $item['name']);
            }
        }

        $config['proxies'] = array_merge($config['proxies'] ? $config['proxies'] : [], $proxy);
        self::moveGlobalFingerprintToProxies($config);
        // 连中转优先用 IPv4，IPv4 连不上再回落 IPv6；没有 IPv4 地址的节点照样走 IPv6 [v4prefer-20261116]
        foreach ($config['proxies'] as $i => $p) {
            if (is_array($p) && !isset($p['ip-version'])) {
                $config['proxies'][$i]['ip-version'] = 'ipv4-prefer';
            }
        }
        foreach ($config['proxy-groups'] as $k => $v) {
            if (!is_array($config['proxy-groups'][$k]['proxies']))
                $config['proxy-groups'][$k]['proxies'] = [];
            $isFilter = false;
            foreach ($config['proxy-groups'][$k]['proxies'] as $src) {
                foreach ($proxies as $dst) {
                    if (!$this->isRegex($src))
                        continue;
                    $isFilter = true;
                    $config['proxy-groups'][$k]['proxies'] = array_values(array_diff($config['proxy-groups'][$k]['proxies'], [$src]));
                    if ($this->isMatch($src, $dst)) {
                        array_push($config['proxy-groups'][$k]['proxies'], $dst);
                    }
                }
                if ($isFilter)
                    continue;
            }
            if ($isFilter)
                continue;
            $config['proxy-groups'][$k]['proxies'] = array_merge($config['proxy-groups'][$k]['proxies'], $proxies);
        }
        $config['proxy-groups'] = array_filter($config['proxy-groups'], function ($group) {
            return $group['proxies'];
        });
        $config['proxy-groups'] = array_values($config['proxy-groups']);
        // REJECT 只用作防空组占位：自动测速类组有真实成员时把它挪到末尾，
        // 否则冷启动或整轮测速失败时会回落到 proxies[0]=REJECT，整组断流直到下一轮测速
        foreach ($config['proxy-groups'] as $k => $group) {
            if (!in_array($group['type'] ?? '', ['url-test', 'fallback', 'load-balance'], true)) {
                continue;
            }
            $members = array_values(array_filter($group['proxies'], fn($p) => $p !== 'REJECT'));
            if ($members && count($members) < count($group['proxies'])) {
                // load-balance 的一致性哈希会把 REJECT 当成一个桶，首轮测速完成前哈希到它的网站会被拒，有真实成员时直接去掉 [lb-noreject-20261116]
                $config['proxy-groups'][$k]['proxies'] = (($group['type'] ?? '') === 'load-balance') ? $members : array_merge($members, ['REJECT']);
            }
        }
        // 只剩 REJECT 的自动测速组(客户端不支持池内任何节点，如 3.1 以前的 Stash 不支持 REALITY)：
        // 删掉该组并从引用它的组里摘掉，让上层 select 落到下一个选项。
        // 被规则直接引用、或摘掉后会让引用方变空/默认项变成 DIRECT、REJECT 的组保持原样
        $ruleTargets = [];
        foreach ($config['rules'] ?? [] as $rule) {
            foreach (array_map('trim', explode(',', (string) $rule)) as $part) {
                $ruleTargets[$part] = true;
            }
        }
        do {
            $changed = false;
            foreach (array_keys($config['proxy-groups']) as $k) {
                $group = $config['proxy-groups'][$k] ?? null;
                if (!$group || !in_array($group['type'] ?? '', ['url-test', 'fallback', 'load-balance'], true)
                    || $group['proxies'] !== ['REJECT'] || isset($ruleTargets[$group['name']])) {
                    continue;
                }
                $refs = [];
                foreach ($config['proxy-groups'] as $j => $other) {
                    if ($j !== $k && in_array($group['name'], $other['proxies'], true)) {
                        $rest = array_values(array_diff($other['proxies'], [$group['name']]));
                        // 引用方会变空，或默认项会从该组变成 DIRECT/REJECT(静默直连比连不上更糟)时不删
                        if (!$rest || ($other['proxies'][0] === $group['name'] && in_array($rest[0], ['DIRECT', 'REJECT'], true))) {
                            continue 2;
                        }
                        $refs[] = $j;
                    }
                }
                foreach ($refs as $j) {
                    $config['proxy-groups'][$j]['proxies'] = array_values(array_diff($config['proxy-groups'][$j]['proxies'], [$group['name']]));
                }
                unset($config['proxy-groups'][$k]);
                $changed = true;
            }
        } while ($changed);
        $config['proxy-groups'] = array_values($config['proxy-groups']);
        // 用户自建分组（节点页里建的），放法见 UserProxyGroups
        $config = UserProxyGroups::applyToClash($config, $this->userProxyGroups($proxies));
        $config = $this->buildRules($config);

        $yaml = Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $yaml = str_replace('$app_name', admin_setting('app_name', 'XBoard'), $yaml);
        return response($yaml)
            ->header('content-type', 'text/yaml')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', '24')
            ->header('content-disposition', 'attachment;filename*=UTF-8\'\'' . rawurlencode($appName));
    }

    /**
     * Clash Mi 的 UA：ClashMeta/1.19.32; mihomo/1.19.32。只认这个完整形状，
     * Clash Plus（ClashMeta/v1.4.1 Clash Plus/…）、Karing（…;mihomo/1.19.28;clash-verge;…）等都不算。
     */
    protected function isClashMi(): bool
    {
        $userAgent = trim((string) $this->userAgent);

        return (bool) preg_match('#^clashmeta/v?[0-9][0-9.]*;\s*mihomo/v?[0-9][0-9.]*$#i', $userAgent);
    }

    /**
     * Build the rules for Clash.
     */
    public function buildRules($config)
    {
        // 订阅域名走主选择组（找不到主组才直连），订阅域名被墙时开代理也能更新
        $config = SubscribeDomainRule::prepend($config, request()->header('Host'));
        // // Force the nodes ip to be a direct rule
        // collect($this->servers)->pluck('host')->map(function ($host) {
        //     $host = trim($host);
        //     return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : Helper::getIpByDomainName($host);
        // })->flatten()->unique()->each(function ($nodeIP) use (&$config) {
        //     array_unshift($config['rules'], "IP-CIDR,{$nodeIP}/32,DIRECT,no-resolve");
        // });

        return $config;
    }

    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'ss';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['cipher'] = data_get($server['protocol_settings'], 'cipher');
        $array['password'] = data_get($server, 'password', $password);
        $array['udp'] = true;
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            $array['plugin'] = $plugin;

            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [trim($pair) => true];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();

            // 根据插件类型进行字段映射
            switch ($plugin) {
                case 'obfs':
                case 'obfs-local':
                    $array['plugin'] = 'obfs';
                    $array['plugin-opts'] = array_filter([
                        'mode' => $parsedOpts['obfs'] ?? ($parsedOpts['mode'] ?? 'http'),
                        'host' => $parsedOpts['obfs-host'] ?? ($parsedOpts['host'] ?? 'www.bing.com'),
                    ]);
                    break;

                case 'v2ray-plugin':
                    $array['plugin-opts'] = array_filter([
                        'mode' => $parsedOpts['mode'] ?? 'websocket',
                        'tls' => isset($parsedOpts['tls']) || isset($parsedOpts['server']),
                        'host' => $parsedOpts['host'] ?? null,
                        'path' => $parsedOpts['path'] ?? '/',
                        'mux' => isset($parsedOpts['mux']) ? true : null,
                        'headers' => isset($parsedOpts['host']) ? ['Host' => $parsedOpts['host']] : null
                    ], fn($v) => $v !== null);
                    break;

                case 'shadow-tls':
                    $array['plugin-opts'] = array_filter([
                        'host' => $parsedOpts['host'] ?? null,
                        'password' => $parsedOpts['password'] ?? null,
                        'version' => isset($parsedOpts['version']) ? (int) $parsedOpts['version'] : 2
                    ], fn($v) => $v !== null);
                    break;

                case 'restls':
                    $array['plugin-opts'] = array_filter([
                        'host' => $parsedOpts['host'] ?? null,
                        'password' => $parsedOpts['password'] ?? null,
                        'restls-script' => $parsedOpts['restls-script'] ?? '123'
                    ], fn($v) => $v !== null);
                    break;

                default:
                    $array['plugin-opts'] = $parsedOpts;
            }
        }
        return $array;
    }

    /**
     * remote 模式的面板自签证书：mihomo 系支持 proxy 级 fingerprint
     * （sha256(证书 DER) 的 hex，即 pinned_peer_cert_sha256）做证书固定；
     * 不认识该字段的核心退化为 skip-cert-verify 保连通。
     */
    private static function applyCertPin(array &$array, $protocol_settings, string $path, bool $supportsFingerprint = true): void
    {
        $pin = CertPinHelper::normalizePin(data_get($protocol_settings, $path));
        if ($pin === null) {
            return;
        }
        if ($supportsFingerprint) {
            $array['fingerprint'] = $pin;
        }
        // 有指纹 = 面板自签证书。mihomo 用 fingerprint 时内核本就自置 InsecureSkipVerify；
        // 老内核 / 不支持指纹的出站（hysteria v1）则靠这个键保连通。两种情况都要 true。
        $array['skip-cert-verify'] = true;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $uuid,
            'alterId' => 0,
            'cipher' => 'auto',
            'udp' => true
        ];

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = (bool) data_get($protocol_settings, 'tls');
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
            $array['servername'] = data_get($protocol_settings, 'tls_settings.server_name');
            self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
            self::applyCertPin($array, $protocol_settings, 'tls_settings.pinned_peer_cert_sha256');
        }

        self::appendUtls($array, $protocol_settings);
        self::appendMultiplex($array, $protocol_settings);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                $array['network'] = ($headerType === 'http') ? 'http' : 'tcp';
                if ($headerType === 'http') {
                    if (
                        $httpOpts = array_filter([
                            'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                            'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                        ])
                    ) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            default:
                break;
        }

        return $array;
    }

    public static function buildVless($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'vless',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $password,
            'udp' => true,
            'tls' => false
        ];

        // Only set flow when it's a valid value (e.g. xtls-rprx-vision)
        $flow = data_get($protocol_settings, 'flow');
        if (!empty($flow) && $flow !== 'none') {
            $array['flow'] = $flow;
        }

        switch (data_get($protocol_settings, 'tls')) {
            case 1:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                self::applyCertPin($array, $protocol_settings, 'tls_settings.pinned_peer_cert_sha256');
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $array['servername'] = $serverName;
                }
                self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
                self::appendUtls($array, $protocol_settings);
                break;
            case 2:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $array['servername'] = data_get($protocol_settings, 'reality_settings.server_name');
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id')
                ];
                self::appendUtls($array, $protocol_settings);
                // Reality requires client-fingerprint for uTLS handshake.
                // Default to 'chrome' if not explicitly configured via utls settings.
                if (!isset($array['client-fingerprint'])) {
                    $array['client-fingerprint'] = 'chrome';
                }
                break;
            default:
                break;
        }

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                if ($headerType === 'http') {
                    $array['network'] = 'http';
                    if (
                        $httpOpts = array_filter([
                            'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                            'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                        ])
                    ) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'xhttp':
                $array['network'] = 'xhttp';
                $xhttpOpts = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $xhttpOpts['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $xhttpOpts['host'] = $host;
                if ($mode = data_get($protocol_settings, 'network_settings.mode'))
                    $xhttpOpts['mode'] = $mode;
                if (!empty($xhttpOpts))
                    $array['xhttp-opts'] = $xhttpOpts;
                break;
            default:
                break;
        }

        self::appendMultiplex($array, $protocol_settings);

        // 处理 VLESS encryption (e.g. mlkem768x25519plus)
        $encryption = data_get($protocol_settings, 'encryption');
        if ($encryption === 'mlkem768x25519plus') {
            $encSettings = data_get($protocol_settings, 'encryption_settings', []);
            $encStr = $encryption . '.' . ($encSettings['mode'] ?? 'native') . '.' . ($encSettings['rtt'] ?? '1rtt');
            if (!empty($encSettings['client_padding'])) {
                $encStr .= '.' . $encSettings['client_padding'];
            }
            $encStr .= '.' . ($encSettings['password'] ?? '');
            $array['encryption'] = $encStr;
        }

        return $array;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true,
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        switch ($tlsMode) {
            case 2: // Reality
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $array['sni'] = $serverName;
                }
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id'),
                ];
                break;
            default: // Standard TLS
                // use tls_settings.* first, fallback to legacy flat keys for backward compat
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', data_get($protocol_settings, 'allow_insecure', false));
                self::applyCertPin($array, $protocol_settings, 'tls_settings.pinned_peer_cert_sha256');
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name', data_get($protocol_settings, 'server_name'))) {
                    $array['sni'] = $serverName;
                }
                self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
                break;
        }

        self::appendUtls($array, $protocol_settings);
        // Reality requires client-fingerprint for uTLS handshake
        if ($tlsMode === 2 && !isset($array['client-fingerprint'])) {
            $array['client-fingerprint'] = 'chrome';
        }
        self::appendMultiplex($array, $protocol_settings);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            default:
                $array['network'] = 'tcp';
                break;
        }

        return $array;
    }

    public static function buildHysteria($password, $server, $user)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'server' => $server['host'],
            'port' => $server['port'],
            'sni' => data_get($protocol_settings, 'tls.server_name'),
            'up' => data_get($protocol_settings, 'bandwidth.up'),
            'down' => data_get($protocol_settings, 'bandwidth.down'),
            'skip-cert-verify' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
            'udp' => true,
        ];
        // hysteria v1 出站没有 fingerprint 字段，写了无效，只给 skip-cert-verify
        self::applyCertPin(
            $array,
            $protocol_settings,
            'tls.pinned_peer_cert_sha256',
            (int) data_get($protocol_settings, 'version', 2) === 2
        );
        if (isset($server['ports'])) {
            $array['ports'] = $server['ports'];
            $array['mport'] = $server['ports'];
        }
        if ($hopInterval = data_get($protocol_settings, 'hop_interval')) {
            $array['hop-interval'] = (int) $hopInterval;
        }
        switch (data_get($protocol_settings, 'version')) {
            case 1:
                $array['type'] = 'hysteria';
                $array['auth_str'] = $password;
                $array['protocol'] = 'udp'; // 支持 udp/wechat-video/faketcp
                if (data_get($protocol_settings, 'obfs.open')) {
                    $array['obfs'] = data_get($protocol_settings, 'obfs.password');
                }
                $array['fast-open'] = true;
                $array['disable_mtu_discovery'] = true;
                break;
            case 2:
                $array['type'] = 'hysteria2';
                $array['password'] = $password;
                if (data_get($protocol_settings, 'obfs.open')) {
                    $array['obfs'] = data_get($protocol_settings, 'obfs.type');
                    $array['obfs-password'] = data_get($protocol_settings, 'obfs.password');
                }
                break;
        }

        return $array;
    }

    public static function buildTuic($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'tuic',
            'server' => $server['host'],
            'port' => $server['port'],
            'udp' => true,
        ];

        if (data_get($protocol_settings, 'version') === 4) {
            $array['token'] = $password;
        } else {
            $array['uuid'] = $password;
            $array['password'] = $password;
        }

        $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls.allow_insecure', false);
        self::applyCertPin($array, $protocol_settings, 'tls.pinned_peer_cert_sha256');
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['sni'] = $serverName;
        }

        if ($alpn = data_get($protocol_settings, 'alpn')) {
            $array['alpn'] = $alpn;
        }

        // 存量脏值兜底："newreno" 的规范值是 new_reno
        $array['congestion-controller'] = ($cc = data_get($protocol_settings, 'congestion_control', 'cubic')) === 'newreno' ? 'new_reno' : $cc;
        $array['udp-relay-mode'] = data_get($protocol_settings, 'udp_relay_mode', 'native');

        return $array;
    }

    public static function buildAnyTLS($password, $server)
    {

        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'anytls',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true,
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['sni'] = $serverName;
        }
        if ($allowInsecure = data_get($protocol_settings, 'tls.allow_insecure')) {
            $array['skip-cert-verify'] = (bool) $allowInsecure;
        }
        self::appendEch($array, data_get($protocol_settings, 'tls.ech'));
        self::applyCertPin($array, $protocol_settings, 'tls.pinned_peer_cert_sha256');

        return $array;
    }

    public static function buildMieru($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'mieru',
            'server' => $server['host'],
            'port' => $server['port'],
            'username' => $password,
            'password' => $password,
            'transport' => strtoupper(data_get($protocol_settings, 'transport', 'TCP'))
        ];

        // mihomo 的 mieru 出站枚举形如 MULTIPLEXING_LOW；非法值宁可不输出
        $multiplexing = strtolower((string) data_get($protocol_settings, 'multiplexing', 'low'));
        if (in_array($multiplexing, ['low', 'middle', 'high'], true)) {
            $array['multiplexing'] = 'MULTIPLEXING_' . strtoupper($multiplexing);
        }

        // 如果配置了端口范围
        if (isset($server['ports'])) {
            $array['port-range'] = $server['ports'];
        }

        return $array;
    }

    public static function buildSocks5($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'socks5';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['udp'] = true;

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    public static function buildHttp($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'http';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    private function isMatch($exp, $str)
    {
        try {
            return preg_match($exp, $str) === 1;
        } catch (\Exception $e) {
            return false;
        }
    }

    private function isRegex($exp)
    {
        if (empty($exp)) {
            return false;
        }
        try {
            return preg_match($exp, '') !== false;
        } catch (\Exception $e) {
            return false;
        }
    }

    protected static function appendMultiplex(&$array, $protocol_settings)
    {
        if ($multiplex = data_get($protocol_settings, 'multiplex')) {
            if (data_get($multiplex, 'enabled')) {
                $array['smux'] = array_filter([
                    'enabled' => true,
                    'protocol' => data_get($multiplex, 'protocol', 'yamux'),
                    'max-connections' => data_get($multiplex, 'max_connections'),
                    // 'min-streams' => data_get($multiplex, 'min_streams'),
                    // 'max-streams' => data_get($multiplex, 'max_streams'),
                    'padding' => data_get($multiplex, 'padding') ? true : null,
                ]);

                if (data_get($multiplex, 'brutal.enabled')) {
                    $array['smux']['brutal-opts'] = [
                        'enabled' => true,
                        'up' => data_get($multiplex, 'brutal.up_mbps'),
                        'down' => data_get($multiplex, 'brutal.down_mbps'),
                    ];
                }
            }
        }
    }

    /**
     * mihomo 已移除顶层 global-client-fingerprint（v1.19.30+ 加载即报 error，且不再生效）。
     * 把模板里的全局值下放到每个走 TCP+TLS 的出站上，只补没有自带指纹的节点，语义与旧版一致；
     * proxy 级 client-fingerprint 在所有 Meta 内核上都支持，老客户端不受影响。
     * hysteria2/tuic 走 QUIC，没有 uTLS 指纹；ss 只有 shadow-tls/restls 插件才用 TLS，本站未用。
     */
    protected static function moveGlobalFingerprintToProxies(array &$config): void
    {
        $fingerprint = $config['global-client-fingerprint'] ?? null;
        unset($config['global-client-fingerprint']);
        if (!$fingerprint) {
            return;
        }
        foreach ($config['proxies'] as $i => $proxy) {
            $type = $proxy['type'] ?? '';
            $usesTls = in_array($type, ['trojan', 'anytls'], true)
                || (in_array($type, ['vless', 'vmess'], true) && !empty($proxy['tls']));
            if ($usesTls && !isset($proxy['client-fingerprint'])) {
                $config['proxies'][$i]['client-fingerprint'] = $fingerprint;
            }
        }
    }

    protected static function appendUtls(&$array, $protocol_settings)
    {
        if ($utls = data_get($protocol_settings, 'utls')) {
            if (data_get($utls, 'enabled')) {
                $array['client-fingerprint'] = Helper::getTlsFingerprint($utls);
            }
        }
    }

    protected static function appendEch(&$array, $ech): void
    {
        if ($normalized = Helper::normalizeEchSettings($ech)) {
            $array['ech-opts'] = array_filter([
                'enable' => true,
                'config' => Helper::toMihomoEchConfig(data_get($normalized, 'config')),
                'query-server-name' => data_get($normalized, 'query_server_name'),
            ], fn($value) => $value !== null);
        }
    }
}
