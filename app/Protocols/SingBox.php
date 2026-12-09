<?php
namespace App\Protocols;

use App\Utils\Helper;
use Illuminate\Support\Arr;
use App\Support\AbstractProtocol;
use App\Models\Server;
use Log;
use App\Support\UserProxyGroups;

class SingBox extends AbstractProtocol
{
    public $flags = ['sing-box', 'hiddify', 'sfm'];

    /**
     * VLESS Encryption：官方 sing-box（含 SFA / SFI / SFM）没有 encryption 字段，遇到未知字段会拒绝整份配置。
     * Hiddify、Karing、GUI.for.SingBox 也走这个格式，从哪个版本起支持还没核实，旧版同样整份报错。
     * 所以整个格式不下发（$vlessEncryptionFormat 保持 false）。
     */
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_TROJAN,
        Server::TYPE_VMESS,
        Server::TYPE_VLESS,
        Server::TYPE_HYSTERIA,
        Server::TYPE_TUIC,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
    ];
    private $config;

    /**
     * 测速组（urltest）不放的节点，和 Clash Meta 模板、Surge 自动组的整名剔除同口径：
     * 美国备用(动态)家宽三 出口大多时候不在美国，测速又显得特别快，会被自动选中（2026-12-06）；
     * biglobe 动态家宽、HiNet-02 和 HiNet-03（1.5x 和 HY2）、AT&T-02 1.5x 落地线路丢包严重，
     * vpngate 出口的日本 NTT/sony/softbank 不稳，也不进测速组（2026-12-09）。
     * 选择组（selector）照旧列出全部节点，客户仍可手选。
     */
    private const URLTEST_SKIP = '/([|]美国备用(动态)?家宽三(🇺🇸)?$|[|]日本(NTT|sony|softbank)家宽(🇯🇵)?$'
        . '|[|](日本biglobe动态家宽🇯🇵|台湾HiNet家宽-0[23]🇹🇼)([|]优秀)?$|^【1[.]5x】中转[|](美国AT&T家宽-02套餐🇺🇸)([|]优秀)?$)/iu';

    /** 测速组成员：去掉 URLTEST_SKIP 的节点；全被去掉时保留原样，免得组是空的 */
    public static function urltestMembers(array $tags): array
    {
        $kept = array_values(array_filter($tags, fn($t) => !preg_match(self::URLTEST_SKIP, (string) $t)));
        return $kept ?: $tags;
    }
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.sing-box.json';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.sing-box.json';

    /**
     * 多客户端协议支持配置
     */
    protected $protocolRequirements = [
        'sing-box' => [
            'vless' => [
                'base_version' => '1.5.0',
                'protocol_settings.flow' => [
                    'xtls-rprx-vision' => '1.5.0'
                ],
                'protocol_settings.tls' => [
                    '2' => '1.6.0' // Reality
                ],
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'vmess' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'trojan' => [
                'protocol_settings.tls_settings.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'hysteria' => [
                'base_version' => '1.5.0',
                'protocol_settings.version' => [
                    '2' => '1.5.0' // Hysteria 2
                ],
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'tuic' => [
                'base_version' => '1.5.0',
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.5.0'
                ]
            ],
            'ssh' => [
                'base_version' => '1.8.0'
            ],
            'juicity' => [
                'base_version' => '1.7.0'
            ],
            'wireguard' => [
                'base_version' => '1.5.0'
            ],
            'anytls' => [
                'base_version' => '1.12.0',
                'protocol_settings.tls.ech.enabled' => [
                    1 => '1.12.0'
                ]
            ],
        ]
    ];

    public function handle()
    {
        $appName = admin_setting('app_name', 'XBoard');
        $this->config = $this->loadConfig();
        $this->buildOutbounds();
        $this->buildRule();
        $this->adaptConfigForVersion();
        $user = $this->user;

        return response()
            ->json($this->config)
            ->header('profile-title', 'base64:' . base64_encode($appName))
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', '24');
    }

    protected function loadConfig()
    {
        $jsonData = subscribe_template('singbox');

        return is_array($jsonData) ? $jsonData : json_decode($jsonData, true);
    }

    protected function buildOutbounds()
    {
        $outbounds = $this->config['outbounds'];
        $proxies = [];
        foreach ($this->servers as $item) {
            $protocol_settings = $item['protocol_settings'];
            if ($item['type'] === Server::TYPE_SHADOWSOCKS) {
                $ssConfig = $this->buildShadowsocks($item['password'], $item);
                $proxies[] = $ssConfig;
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                $trojanConfig = $this->buildTrojan($this->user['uuid'], $item);
                $proxies[] = $trojanConfig;
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                $vmessConfig = $this->buildVmess($this->user['uuid'], $item);
                $proxies[] = $vmessConfig;
            }
            if (
                $item['type'] === Server::TYPE_VLESS
                && in_array(data_get($protocol_settings, 'network'), ['tcp', 'ws', 'grpc', 'http', 'quic', 'httpupgrade'])
            ) {
                $vlessConfig = $this->buildVless($this->user['uuid'], $item);
                $proxies[] = $vlessConfig;
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                $hysteriaConfig = $this->buildHysteria($this->user['uuid'], $item);
                $proxies[] = $hysteriaConfig;
            }
            if ($item['type'] === Server::TYPE_TUIC) {
                $tuicConfig = $this->buildTuic($this->user['uuid'], $item);
                $proxies[] = $tuicConfig;
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                $anytlsConfig = $this->buildAnyTLS($this->user['uuid'], $item);
                $proxies[] = $anytlsConfig;
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                $socksConfig = $this->buildSocks($this->user['uuid'], $item);
                $proxies[] = $socksConfig;
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                $httpConfig = $this->buildHttp($this->user['uuid'], $item);
                $proxies[] = $httpConfig;
            }
        }
        $tags = array_column($proxies, 'tag');
        foreach ($outbounds as &$outbound) {
            if ($outbound['type'] === 'urltest') {
                array_push($outbound['outbounds'], ...self::urltestMembers($tags));
            } elseif ($outbound['type'] === 'selector') {
                array_push($outbound['outbounds'], ...$tags);
            }
        }

        $outbounds = array_merge($outbounds, $proxies);
        // 用户自建分组（节点页里建的），放法见 UserProxyGroups
        $outbounds = UserProxyGroups::applyToSingBox($outbounds, $this->userProxyGroups($tags));
        $this->config['outbounds'] = $outbounds;
        return $outbounds;
    }

    /**
     * Build rule
     */
    protected function buildRule()
    {
        $rules = $this->config['route']['rules'];
        $this->config['route']['rules'] = $rules;
    }

    /**
     * 根据客户端版本自适应配置格式
     * 模板基准格式: 1.11.0+ rule action 写法（对 1.14.0 亦有效）
     */
    protected function adaptConfigForVersion(): void
    {
        $coreVersion = $this->getSingBoxCoreVersion();
        if (empty($coreVersion)) {
            // 版本未知时按最保守的 1.12.0 处理：猜高会让整份配置解码失败
            // (例如 1.13 才有的 ech.query_server_name)，猜低只损失个别节点的
            // ECH——风险不对称，宁可猜低。
            $coreVersion = '1.12.0';
        }

        // >= 1.13.0: 移除已删除的 block/dns 出站
        if (version_compare($coreVersion, '1.13.0', '>=')) {
            $this->upgradeSpecialOutboundsToActions();
        }

        // < 1.11.0: rule action 降级为旧出站; 恢复废弃字段
        if (version_compare($coreVersion, '1.11.0', '<')) {
            $this->downgradeActionsToSpecialOutbounds();
            $this->restoreDeprecatedInboundFields();
        }

        // < 1.12.0: DNS type+server → 旧 address 格式; default_domain_resolver → dns 出站规则项
        if (version_compare($coreVersion, '1.12.0', '<')) {
            $this->convertDnsServersToLegacy();
            $this->convertDomainResolverToLegacy();
        }

        // < 1.13.0: tls.ech.query_server_name 尚不存在，留着会解码失败
        if (version_compare($coreVersion, '1.13.0', '<')) {
            $this->stripEchQueryServerName();
        }

        // >= 1.14.0: independent_cache 已废弃（DNS 缓存恒按 transport 隔离）;
        // 远程规则集的 download_detour 已废弃（1.14 警告、1.15 起不设环境变量直接致命、1.16 删除）
        if (version_compare($coreVersion, '1.14.0', '>=')) {
            unset($this->config['dns']['independent_cache']);
            $this->migrateRuleSetDownloadDetour();
        }

        // >= 1.15.0: TUN stack 已废弃（1.17 删除），sing-tun 改用自带协议栈
        if (version_compare($coreVersion, '1.15.0', '>=')) {
            $this->stripTunStack();
        }

        // < 1.10.0: tun address 数组 → inet4_address/inet6_address
        if (version_compare($coreVersion, '1.10.0', '<')) {
            $this->convertTunAddressToLegacy();
        }
    }

    /**
     * 获取核心版本 (Hiddify/SFM 等映射到内核版本)
     */
    private function getSingBoxCoreVersion(): ?string
    {
        // 优先从 UA 提取核心版本 (SFI/SFA/SFM 括号内、Karing 能力串、sing-box/x.y.z)
        if (!empty($this->userAgent)) {
            if (preg_match('/sing-box[\/\s]+v?(\d+(?:\.\d+){0,2})/i', $this->userAgent, $matches)) {
                return $matches[1];
            }
        }

        if (empty($this->clientVersion)) {
            return null;
        }

        // clientName 是靠 UA 里出现 "sing-box" 字样匹配出来的，而 clientVersion 可能
        // 来自应用自身版本号（如 HiddifyNext/4.1.1 → "4.1.1"）。sing-box 内核至今
        // 都是 1.x，主版本不是 1 就说明这不是内核版本，不能拿来做版本门槛。
        // 预发布后缀（1.15.0-alpha.10、1.14.0-rc.5）要去掉：version_compare 会把
        // 1.15.0-alpha.10 判成 < 1.15.0，测试版用户就拿不到该版本已需要的迁移。
        if ($this->clientName === 'sing-box' && str_starts_with($this->clientVersion, '1.')) {
            return preg_replace('/[^0-9.].*$/', '', $this->clientVersion);
        }

        return null;
    }

    /**
     * sing-box >= 1.13.0: block/dns 出站升级为 action
     */
    private function upgradeSpecialOutboundsToActions(): void
    {
        $removedTags = [];
        $this->config['outbounds'] = array_values(array_filter(
            $this->config['outbounds'] ?? [],
            function ($outbound) use (&$removedTags) {
                if (in_array($outbound['type'] ?? '', ['block', 'dns'])) {
                    $removedTags[$outbound['tag']] = $outbound['type'];
                    return false;
                }
                return true;
            }
        ));

        if (empty($removedTags)) {
            return;
        }

        if (isset($this->config['route']['rules'])) {
            foreach ($this->config['route']['rules'] as &$rule) {
                if (!isset($rule['outbound']) || !isset($removedTags[$rule['outbound']])) {
                    continue;
                }
                $type = $removedTags[$rule['outbound']];
                unset($rule['outbound']);
                $rule['action'] = $type === 'dns' ? 'hijack-dns' : 'reject';
            }
            unset($rule);
        }
    }

    /**
     * sing-box < 1.11.0: rule action 降级为旧 block/dns 出站
     */
    private function downgradeActionsToSpecialOutbounds(): void
    {
        $needsDnsOutbound = false;
        $needsBlockOutbound = false;

        if (isset($this->config['route']['rules'])) {
            foreach ($this->config['route']['rules'] as &$rule) {
                if (!isset($rule['action'])) {
                    continue;
                }
                switch ($rule['action']) {
                    case 'hijack-dns':
                        unset($rule['action']);
                        $rule['outbound'] = 'dns-out';
                        $needsDnsOutbound = true;
                        break;
                    case 'reject':
                        unset($rule['action']);
                        $rule['outbound'] = 'block';
                        $needsBlockOutbound = true;
                        break;
                }
            }
            unset($rule);
        }

        if ($needsBlockOutbound) {
            $this->config['outbounds'][] = ['type' => 'block', 'tag' => 'block'];
        }
        if ($needsDnsOutbound) {
            $this->config['outbounds'][] = ['type' => 'dns', 'tag' => 'dns-out'];
        }
    }

    /**
     * sing-box < 1.11.0: 将 sniff/resolve rule action 还原为废弃的入站字段
     *
     * 模板基准是 rule action 写法（legacy 入站字段自 1.13.4 起解码即失败），
     * 若不反向还原，1.11 以下客户端拿到的配置将没有域名嗅探与域名解析。
     */
    private function restoreDeprecatedInboundFields(): void
    {
        if (!isset($this->config['inbounds'])) {
            return;
        }

        $sniff = false;
        $domainStrategy = null;

        if (isset($this->config['route']['rules'])) {
            $kept = [];
            foreach ($this->config['route']['rules'] as $rule) {
                switch ($rule['action'] ?? null) {
                    case 'sniff':
                        $sniff = true;
                        continue 2;
                    case 'resolve':
                        $domainStrategy = $rule['strategy'] ?? null;
                        continue 2;
                }
                $kept[] = $rule;
            }
            $this->config['route']['rules'] = $kept;
        }

        foreach ($this->config['inbounds'] as &$inbound) {
            if ($inbound['type'] === 'tun') {
                $inbound['endpoint_independent_nat'] = true;
            }
            if ($sniff || !empty($inbound['sniff'])) {
                $inbound['sniff'] = true;
                $inbound['sniff_override_destination'] = true;
            }
            if ($domainStrategy !== null && !isset($inbound['domain_strategy'])) {
                $inbound['domain_strategy'] = $domainStrategy;
            }
        }
        unset($inbound);
    }

    /**
     * sing-box < 1.13.0: 移除 tls.ech.query_server_name（该字段 1.13.0 才引入）
     */
    private function stripEchQueryServerName(): void
    {
        if (!isset($this->config['outbounds'])) {
            return;
        }
        foreach ($this->config['outbounds'] as &$outbound) {
            if (isset($outbound['tls']['ech']['query_server_name'])) {
                unset($outbound['tls']['ech']['query_server_name']);
            }
        }
        unset($outbound);
    }

    /**
     * sing-box < 1.12.0: route.default_domain_resolver 还原为 dns 出站规则项
     */
    private function convertDomainResolverToLegacy(): void
    {
        $resolver = $this->config['route']['default_domain_resolver'] ?? null;
        if ($resolver === null) {
            return;
        }
        unset($this->config['route']['default_domain_resolver']);

        $server = is_array($resolver) ? ($resolver['server'] ?? null) : $resolver;
        if (empty($server)) {
            return;
        }
        if (!isset($this->config['dns']['rules']) || !is_array($this->config['dns']['rules'])) {
            $this->config['dns']['rules'] = [];
        }
        array_unshift($this->config['dns']['rules'], [
            'outbound' => ['any'],
            'server' => $server,
        ]);
    }

    /**
     * sing-box < 1.12.0: 将新 DNS server type+server 格式转换为旧 address 格式
     */
    private function convertDnsServersToLegacy(): void
    {
        if (!isset($this->config['dns']['servers'])) {
            return;
        }
        foreach ($this->config['dns']['servers'] as &$server) {
            // 1.12 起 DNS 传输默认直连，detour:direct 反被拒绝启动；旧版需显式补回
            if (!isset($server['detour'])) {
                $server['detour'] = 'direct';
            }
            if (!isset($server['type'])) {
                continue;
            }
            $type = $server['type'];
            $host = $server['server'] ?? null;
            switch ($type) {
                case 'https':
                    $server['address'] = "https://{$host}/dns-query";
                    break;
                case 'tls':
                    $server['address'] = "tls://{$host}";
                    break;
                case 'tcp':
                    $server['address'] = "tcp://{$host}";
                    break;
                case 'quic':
                    $server['address'] = "quic://{$host}";
                    break;
                case 'udp':
                    $server['address'] = $host;
                    break;
                case 'block':
                    $server['address'] = 'rcode://refused';
                    break;
                case 'rcode':
                    $server['address'] = 'rcode://' . ($server['rcode'] ?? 'success');
                    unset($server['rcode']);
                    break;
                default:
                    $server['address'] = $host;
                    break;
            }
            unset($server['type'], $server['server']);
        }
        unset($server);
    }

    /**
     * sing-box >= 1.14.0: rule_set.download_detour → 顶层 http_clients + rule_set.http_client
     *
     * 必须显式定义 http_clients：只删字段会落到「用默认出站的隐式默认客户端」，那条路 1.14 同样废弃。
     * detour 为 direct 的走一个不带 detour 的客户端（不带即直连；detour 指向空 direct 出站在 DNS 侧
     * 1.12 起就是致命错误，这里同样不写）。没写 detour 的旧语义是「走默认出站」，按 route.final 还原。
     */
    private function migrateRuleSetDownloadDetour(): void
    {
        $ruleSets = $this->config['route']['rule_set'] ?? [];
        $clients = [];
        foreach ($ruleSets as $i => $ruleSet) {
            if (($ruleSet['type'] ?? '') !== 'remote') {
                continue;
            }
            $detour = $ruleSet['download_detour'] ?? ($this->config['route']['final'] ?? '');
            unset($ruleSets[$i]['download_detour']);
            if (isset($ruleSet['http_client'])) {
                continue; // 模板已是新写法
            }
            if ($detour === '' || $detour === 'direct') {
                $clients['direct'] = ['tag' => 'direct'];
                $ruleSets[$i]['http_client'] = 'direct';
                continue;
            }
            $tag = 'via-' . $detour;
            $clients[$tag] = ['tag' => $tag, 'detour' => $detour];
            $ruleSets[$i]['http_client'] = $tag;
        }
        if (!$clients) {
            return;
        }
        $this->config['route']['rule_set'] = $ruleSets;

        $existingTags = array_column($this->config['http_clients'] ?? [], 'tag');
        foreach ($clients as $tag => $client) {
            if (!in_array($tag, $existingTags, true)) {
                $this->config['http_clients'][] = $client;
            }
        }
        if (empty($this->config['route']['default_http_client'])) {
            $this->config['route']['default_http_client'] = isset($clients['direct']) ? 'direct' : array_key_first($clients);
        }
    }

    /**
     * sing-box >= 1.15.0: TUN 入站的 stack 选项已废弃，删掉即使用新的 sing-tun 自带协议栈
     */
    private function stripTunStack(): void
    {
        foreach ($this->config['inbounds'] ?? [] as $i => $inbound) {
            if (($inbound['type'] ?? '') === 'tun') {
                unset($this->config['inbounds'][$i]['stack']);
            }
        }
    }

    /**
     * sing-box < 1.10.0: 将 tun address 数组转换为 inet4_address/inet6_address
     */
    private function convertTunAddressToLegacy(): void
    {
        if (!isset($this->config['inbounds'])) {
            return;
        }
        foreach ($this->config['inbounds'] as &$inbound) {
            if ($inbound['type'] !== 'tun' || !isset($inbound['address'])) {
                continue;
            }
            foreach ($inbound['address'] as $addr) {
                if (str_contains($addr, ':')) {
                    $inbound['inet6_address'] = $addr;
                } else {
                    $inbound['inet4_address'] = $addr;
                }
            }
            unset($inbound['address']);
        }
    }

    protected function buildShadowsocks($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings');
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'shadowsocks';
        $array['server'] = $server['host'];
        $array['server_port'] = $server['port'];
        $array['method'] = data_get($protocol_settings, 'cipher');
        $array['password'] = data_get($server, 'password', $password);
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $array['plugin'] = data_get($protocol_settings, 'plugin');
            $array['plugin_opts'] = data_get($protocol_settings, 'plugin_opts', '');
        }

        return $array;
    }


    protected function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [
            'tag' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'server_port' => $server['port'],
            'uuid' => $uuid,
            'security' => 'auto',
            'alter_id' => 0,
        ];

        if ($protocol_settings['tls']) {
            $array['tls'] = [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls_settings.allow_insecure'),
            ];

            $this->appendUtls($array['tls'], $protocol_settings);
            $this->appendEch($array['tls'], data_get($protocol_settings, 'tls_settings.ech'));

            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['tls']['server_name'] = $serverName;
            }
            $this->applyPublicKeyPin($array['tls'], $protocol_settings, 'tls_settings.pinned_public_key_sha256');
        }

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }
        return $array;
    }

    protected function buildVless($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            "type" => "vless",
            "tag" => $server['name'],
            "server" => $server['host'],
            "server_port" => $server['port'],
            "uuid" => $password,
            "packet_encoding" => "xudp",
        ];
        // sing-box 仅接受 xtls-rprx-vision；面板存的 "none" 会让整份配置启动失败
        // (unsupported flow: none)，必须整字段省略而不是下发空值
        $flow = data_get($protocol_settings, 'flow');
        if ($flow && $flow !== 'none') {
            $array['flow'] = $flow;
        }

        if ($protocol_settings['tls']) {
            $tlsMode = (int) $protocol_settings['tls'];
            $tlsConfig = [
                'enabled' => true,
                'insecure' => $tlsMode === 2
                    ? (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false)
                    : (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            ];

            $this->appendUtls($tlsConfig, $protocol_settings);

            switch ($tlsMode) {
                case 1:
                    if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                        $tlsConfig['server_name'] = $serverName;
                    }
                    $this->appendEch($tlsConfig, data_get($protocol_settings, 'tls_settings.ech'));
                    $this->applyPublicKeyPin($tlsConfig, $protocol_settings, 'tls_settings.pinned_public_key_sha256');
                    break;
                case 2:
                    $tlsConfig['server_name'] = data_get($protocol_settings, 'reality_settings.server_name');
                    $tlsConfig['reality'] = [
                        'enabled' => true,
                        'public_key' => data_get($protocol_settings, 'reality_settings.public_key'),
                        'short_id' => data_get($protocol_settings, 'reality_settings.short_id')
                    ];
                    break;
            }

            $array['tls'] = $tlsConfig;
        }

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }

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

    protected function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [
            'tag' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'server_port' => $server['port'],
            'password' => $password,
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        $tlsConfig = ['enabled' => true];

        switch ($tlsMode) {
            case 2: // Reality
                $tlsConfig['insecure'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $tlsConfig['server_name'] = data_get($protocol_settings, 'reality_settings.server_name');
                $tlsConfig['reality'] = [
                    'enabled' => true,
                    'public_key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short_id' => data_get($protocol_settings, 'reality_settings.short_id'),
                ];
                break;
            default: // Standard TLS
                // use tls_settings.* first, fallback to legacy flat keys for backward compat
                $tlsConfig['insecure'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', data_get($protocol_settings, 'allow_insecure', false));
                $this->appendEch($tlsConfig, data_get($protocol_settings, 'tls_settings.ech'));
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name', data_get($protocol_settings, 'server_name'))) {
                    $tlsConfig['server_name'] = $serverName;
                }
                $this->applyPublicKeyPin($tlsConfig, $protocol_settings, 'tls_settings.pinned_public_key_sha256');
                break;
        }

        $this->appendUtls($tlsConfig, $protocol_settings);
        $array['tls'] = $tlsConfig;

        $this->appendMultiplex($array, $protocol_settings);

        if ($transport = $this->buildTransport($protocol_settings, $server)) {
            $array['transport'] = $transport;
        }
        return $array;
    }

    /**
     * remote 模式的面板自签证书：为 sing-box 固定公钥 SPKI 哈希。
     *
     * 库里的 pinned_public_key_sha256 是小写 hex（hysteria pinSHA256 / xray pcs
     * 也用 hex），而 sing-box 的 certificate_public_key_sha256 按 []byte 解码、
     * 要求 base64——hex 直发会被静默解码成 48 字节，与 32 字节哈希永远比不上，
     * 连接全量失败且极难排查。该字段 1.13.0 才引入，且 sing-box 严格解码
     * （未知字段拒载整份配置），旧核心/未知版本退化为 insecure 保连通。
     * pin 生效时 sing-box 自动置 InsecureSkipVerify（common/tls/std_client.go），
     * 不需要也不应该再单独开 insecure。
     */
    private function applyPublicKeyPin(array &$tlsConfig, $protocol_settings, string $path): void
    {
        $pubPin = (string) data_get($protocol_settings, $path, '');
        if ($pubPin === '') {
            return;
        }
        // 不能用 supportsFeature()：它直接比较 clientVersion，而 clientVersion 可能是
        // 应用版本而非内核版本（HiddifyNext/4.1.1 会被判成 >= 1.13）。
        $coreVersion = $this->getSingBoxCoreVersion();
        if (
            strlen($pubPin) === 64
            && ctype_xdigit($pubPin)
            && $coreVersion !== null
            && version_compare($coreVersion, '1.13.0', '>=')
        ) {
            $tlsConfig['certificate_public_key_sha256'] = [base64_encode(hex2bin($pubPin))];
            unset($tlsConfig['insecure']);
            return;
        }
        // 自签证书 + 无法下发 pin：只能退化 insecure，否则客户端证书校验必败
        $tlsConfig['insecure'] = true;
    }

    protected function buildHysteria($password, $server): array
    {
        $protocol_settings = $server['protocol_settings'];
        $baseConfig = [
            'server' => $server['host'],
            'server_port' => $server['port'],
            'tag' => $server['name'],
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
            ]
        ];
        // 支持 1.11.0 版本及以上 `server_ports` 和 `hop_interval` 配置
        if ($this->supportsFeature('sing-box', '1.11.0')) {
            if (isset($server['ports'])) {
                $baseConfig['server_ports'] = [str_replace('-', ':', $server['ports'])];
            }
            if (isset($protocol_settings['hop_interval'])) {
                $baseConfig['hop_interval'] = "{$protocol_settings['hop_interval']}s";
            }
        }

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $baseConfig['tls']['server_name'] = $serverName;
        }
        $this->applyPublicKeyPin($baseConfig['tls'], $protocol_settings, 'tls.pinned_public_key_sha256');
        $this->appendEch($baseConfig['tls'], data_get($protocol_settings, 'tls.ech'));
        $speedConfig = [
            'up_mbps' => data_get($protocol_settings, 'bandwidth.up'),
            'down_mbps' => data_get($protocol_settings, 'bandwidth.down'),
        ];
        $versionConfig = match (data_get($protocol_settings, 'version', 1)) {
            2 => [
                'type' => 'hysteria2',
                'password' => $password,
                'obfs' => data_get($protocol_settings, 'obfs.open') ? [
                    'type' => data_get($protocol_settings, 'obfs.type'),
                    'password' => data_get($protocol_settings, 'obfs.password')
                ] : null,
            ],
            default => [
                'type' => 'hysteria',
                'auth_str' => $password,
                'obfs' => data_get($protocol_settings, 'obfs.password'),
                'disable_mtu_discovery' => true,
            ]
        };

        return array_filter(
            array_merge($baseConfig, $speedConfig, $versionConfig),
            fn($v) => !is_null($v)
        );
    }

    protected function buildTuic($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'tuic',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            // 存量脏值兜底：sing-box 只认 bbr/cubic/new_reno，"newreno" 会让整份配置拒载
            'congestion_control' => ($cc = data_get($protocol_settings, 'congestion_control', 'cubic')) === 'newreno' ? 'new_reno' : $cc,
            'udp_relay_mode' => data_get($protocol_settings, 'udp_relay_mode', 'native'),
            'zero_rtt_handshake' => true,
            'heartbeat' => '10s',
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
                'alpn' => data_get($protocol_settings, 'alpn', ['h3']),
            ]
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['tls']['server_name'] = $serverName;
        }
        $this->appendEch($array['tls'], data_get($protocol_settings, 'tls.ech'));
        $this->applyPublicKeyPin($array['tls'], $protocol_settings, 'tls.pinned_public_key_sha256');

        if (data_get($protocol_settings, 'version') === 4) {
            $array['token'] = $password;
        } else {
            $array['uuid'] = $password;
            $array['password'] = $password;
        }

        return $array;
    }

    protected function buildAnyTLS($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'anytls',
            'tag' => $server['name'],
            'server' => $server['host'],
            'password' => $password,
            'server_port' => $server['port'],
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
            ]
        ];

        // AnyTLS 是 TCP 上的 TLS，不能像 hysteria/tuic 那样默认塞 h3：
        // Xray 内核（V2bX / v2node）的 TLS 监听在未配置 ALPN 时声明 h2 + http/1.1，
        // 客户端只报 h3 会被 Go TLS 以 no_application_protocol 拒绝握手。
        // 不带 ALPN 则两种内核都能握手；只有显式配置时才输出。
        $alpn = data_get($protocol_settings, 'alpn');
        if (is_string($alpn)) {
            $alpn = array_map('trim', explode(',', $alpn));
        }
        $alpn = array_values(array_filter((array) $alpn, fn($v) => is_string($v) && $v !== ''));
        if (!empty($alpn)) {
            $array['tls']['alpn'] = $alpn;
        }

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['tls']['server_name'] = $serverName;
        }
        $this->appendEch($array['tls'], data_get($protocol_settings, 'tls.ech'));
        $this->applyPublicKeyPin($array['tls'], $protocol_settings, 'tls.pinned_public_key_sha256');

        return $array;
    }

    protected function buildSocks($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'socks',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'version' => '5', // 默认使用 socks5
            'username' => $password,
            'password' => $password,
        ];

        if (data_get($protocol_settings, 'udp_over_tcp')) {
            $array['udp_over_tcp'] = true;
        }

        return $array;
    }

    protected function buildHttp($password, $server): array
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'type' => 'http',
            'tag' => $server['name'],
            'server' => $server['host'],
            'server_port' => $server['port'],
            'username' => $password,
            'password' => $password,
        ];

        if ($path = data_get($protocol_settings, 'path')) {
            $array['path'] = $path;
        }

        if ($headers = data_get($protocol_settings, 'headers')) {
            $array['headers'] = $headers;
        }

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = [
                'enabled' => true,
                'insecure' => (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            ];

            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['tls']['server_name'] = $serverName;
            }
        }

        return $array;
    }

    protected function buildTransport(array $protocol_settings, array $server): ?array
    {
        $transport = match (data_get($protocol_settings, 'network')) {
            'tcp' => data_get($protocol_settings, 'network_settings.header.type') === 'http' ? [
                'type' => 'http',
                'path' => Arr::random(data_get($protocol_settings, 'network_settings.header.request.path', ['/'])),
                'host' => data_get($protocol_settings, 'network_settings.header.request.headers.Host', [])
            ] : null,
            'ws' => [
                'type' => 'ws',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'headers' => ($host = data_get($protocol_settings, 'network_settings.headers.Host')) ? ['Host' => $host] : null,
                'max_early_data' => 0,
                // 'early_data_header_name' => 'Sec-WebSocket-Protocol'
            ],
            'grpc' => [
                'type' => 'grpc',
                'service_name' => data_get($protocol_settings, 'network_settings.serviceName')
            ],
            'h2' => [
                'type' => 'http',
                'host' => data_get($protocol_settings, 'network_settings.host'),
                'path' => data_get($protocol_settings, 'network_settings.path')
            ],
            'httpupgrade' => [
                'type' => 'httpupgrade',
                'path' => data_get($protocol_settings, 'network_settings.path'),
                'host' => data_get($protocol_settings, 'network_settings.host', $server['host']),
                'headers' => data_get($protocol_settings, 'network_settings.headers')
            ],
            'quic' => ['type' => 'quic'],
            default => null
        };

        if (!$transport) {
            return null;
        }

        return array_filter($transport, fn($v) => !is_null($v));
    }

    protected function appendMultiplex(&$array, $protocol_settings)
    {
        if ($multiplex = data_get($protocol_settings, 'multiplex')) {
            if (data_get($multiplex, 'enabled')) {
                $array['multiplex'] = [
                    'enabled' => true,
                    'protocol' => data_get($multiplex, 'protocol', 'yamux'),
                    'max_connections' => data_get($multiplex, 'max_connections'),
                    'min_streams' => data_get($multiplex, 'min_streams'),
                    'max_streams' => data_get($multiplex, 'max_streams'),
                    'padding' => (bool) data_get($multiplex, 'padding', false),
                ];
                if (data_get($multiplex, 'brutal.enabled')) {
                    $array['multiplex']['brutal'] = [
                        'enabled' => true,
                        'up_mbps' => data_get($multiplex, 'brutal.up_mbps'),
                        'down_mbps' => data_get($multiplex, 'brutal.down_mbps'),
                    ];
                }
                $array['multiplex'] = array_filter($array['multiplex'], fn($v) => !is_null($v));
            }
        }
    }

    protected function appendUtls(&$tlsConfig, $protocol_settings)
    {
        if ($utls = data_get($protocol_settings, 'utls')) {
            if (data_get($utls, 'enabled')) {
                $tlsConfig['utls'] = [
                    'enabled' => true,
                    'fingerprint' => Helper::getTlsFingerprint($utls)
                ];
            }
        }
    }

    /**
     * Append ECH (Encrypted Client Hello) to a sing-box TLS config block.
     * Client outbound only needs the public ECH config, not the server's private key.
     * Clients on older versions are excluded via $protocolRequirements version gates.
     */
    protected function appendEch(array &$tlsConfig, $ech): void
    {
        if (!$normalized = Helper::normalizeEchSettings($ech)) {
            return;
        }
        // sing-box 的 ech.config 只接受 PEM 形式的 ECHConfigList（逐行一个数组元素）。
        // 面板 type=cloudflare 存的是 Xray 语法 "domain+doh-url"，直接下发会
        // "invalid ECH configs pem" 致整份配置启动失败；此时省略 config，
        // 由 sing-box 自行按 query_server_name / SNI 查 HTTPS 记录取回 ECH 配置。
        $rawConfig = (string) data_get($normalized, 'config');
        $config = str_contains($rawConfig, 'BEGIN ECH CONFIGS')
            ? preg_split('/\R/', trim($rawConfig))
            : null;

        // Client outbound only needs the public ECH config, not the server's private key
        $tlsConfig['ech'] = array_filter([
            'enabled'           => true,
            'config'            => $config ?: null,
            'query_server_name' => data_get($normalized, 'query_server_name'),
        ], fn($value) => $value !== null);
    }
}
