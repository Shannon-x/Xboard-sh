<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use App\Utils\CacheKey;
use App\Utils\Helper;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * App\Models\Server
 *
 * @property int $id
 * @property string $name 节点名称
 * @property string $type 服务类型
 * @property string $host 主机地址
 * @property string $listen 监听地址（v2node 绑定，默认 0.0.0.0）
 * @property string|int $port 端口
 * @property int|null $server_port 服务器端口
 * @property array|null $group_ids 分组IDs
 * @property array|null $route_ids 路由IDs
 * @property array|null $tags 标签
 * @property boolean $show 是否显示
 * @property string|null $allow_insecure 是否允许不安全
 * @property string|null $network 网络类型
 * @property int|null $parent_id 父节点ID
 * @property float|null $rate 倍率
 * @property boolean $rate_time_enable 是否启用时间范围功能
 * @property array|null $rate_time_ranges 倍率时间范围
 * @property int|null $sort 排序
 * @property array|null $protocol_settings 协议设置
 * @property int $created_at
 * @property int $updated_at
 * 
 * @property-read Server|null $parent 父节点
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StatServer> $stats 节点统计
 * 
 * @property-read int|null $last_check_at 最后检查时间（Unix时间戳）
 * @property-read int|null $last_push_at 最后推送时间（Unix时间戳）
 * @property-read int $online 在线用户数
 * @property-read int $online_conn 在线连接数
 * @property-read array|null $metrics 节点指标指标
 * @property-read int $is_online 是否在线（1在线 0离线）
 * @property-read string $available_status 可用状态描述
 * @property-read string $cache_key 缓存键
 * @property string|null $ports 端口范围
 * @property string|null $password 密码
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $total 总流量
 * @property-read array|null $load_status 负载状态（包含CPU、内存、交换区、磁盘信息）
 */
class Server extends Model
{
    public const TYPE_HYSTERIA = 'hysteria';
    public const TYPE_VLESS = 'vless';
    public const TYPE_TROJAN = 'trojan';
    public const TYPE_VMESS = 'vmess';
    public const TYPE_TUIC = 'tuic';
    public const TYPE_SHADOWSOCKS = 'shadowsocks';
    public const TYPE_ANYTLS = 'anytls';
    public const TYPE_SOCKS = 'socks';
    public const TYPE_NAIVE = 'naive';
    public const TYPE_HTTP = 'http';
    public const TYPE_MIERU = 'mieru';
    public const STATUS_OFFLINE = 0;
    public const STATUS_ONLINE_NO_PUSH = 1;
    public const STATUS_ONLINE = 2;

    public const CHECK_INTERVAL = 300; // 5 minutes in seconds

    private const CIPHER_CONFIGURATIONS = [
        '2022-blake3-aes-128-gcm' => [
            'serverKeySize' => 16,
            'userKeySize' => 16,
        ],
        '2022-blake3-aes-256-gcm' => [
            'serverKeySize' => 32,
            'userKeySize' => 32,
        ],
        '2022-blake3-chacha20-poly1305' => [
            'serverKeySize' => 32,
            'userKeySize' => 32,
        ]
    ];

    public const TYPE_ALIASES = [
        'v2ray' => self::TYPE_VMESS,
        'hysteria2' => self::TYPE_HYSTERIA,
    ];

    public const VALID_TYPES = [
        self::TYPE_HYSTERIA,
        self::TYPE_VLESS,
        self::TYPE_TROJAN,
        self::TYPE_VMESS,
        self::TYPE_TUIC,
        self::TYPE_SHADOWSOCKS,
        self::TYPE_ANYTLS,
        self::TYPE_SOCKS,
        self::TYPE_NAIVE,
        self::TYPE_HTTP,
        self::TYPE_MIERU,
    ];

    protected $table = 'v2_server';

    protected $guarded = ['id'];
    protected $casts = [
        'group_ids' => 'array',
        'route_ids' => 'array',
        'tags' => 'array',
        'protocol_settings' => 'array',
        'custom_outbounds' => 'array',
        'custom_routes' => 'array',
        'cert_config' => 'array',
        'last_check_at' => 'integer',
        'last_push_at' => 'integer',
        'show' => 'boolean',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'rate_time_ranges' => 'array',
        'rate_time_enable' => 'boolean',
    ];

    /**
     * 新建节点时自动给 SS2022 节点生成 ss_secret，让"默认配置即安全"。
     *
     * 历史节点不主动回填（迁移层面是 nullable，回退到 md5($timestamp) 旧行为），原因：
     * 强行回填会让所有现存 SS2022 客户端拉到的新 server_key 与节点端运行中的旧 key 不匹配，
     * 全部断连。所以历史节点必须由运维主动决定何时轮换（在 admin 编辑该节点 → 写入 ss_secret →
     * 节点端按新 key 重启 → 客户端重拉订阅）。
     *
     * 但是新建节点没这个负担：节点和客户端都还没建立任何 SS2022 会话，自动注入强 secret
     * 不影响任何已有连接，且消除了"忘记设置 ss_secret 导致默认弱 key 永久存在"的隐患。
     */
    protected static function booted(): void
    {
        static::creating(function (self $server) {
            if (
                $server->type === self::TYPE_SHADOWSOCKS
                && empty($server->ss_secret)
            ) {
                $cipher = data_get($server->protocol_settings, 'cipher');
                // 仅对 SS2022 cipher 自动生成；非 2022 cipher 的 SS 节点不需要 server_key
                if (is_string($cipher) && str_starts_with($cipher, '2022-blake3-')) {
                    // bin2hex(random_bytes(32)) = 64 hex 字符；与 ss_secret VARCHAR(64) 列长度一致
                    $server->ss_secret = bin2hex(random_bytes(32));
                }
            }
        });
    }

    private const MULTIPLEX_CONFIGURATION = [
        'multiplex' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'protocol' => ['type' => 'string', 'default' => 'yamux'],
                'max_connections' => ['type' => 'integer', 'default' => null],
                // 'min_streams' => ['type' => 'integer', 'default' => null],
                // 'max_streams' => ['type' => 'integer', 'default' => null],
                'padding' => ['type' => 'boolean', 'default' => false],
                'brutal' => [
                    'type' => 'object',
                    'fields' => [
                        'enabled' => ['type' => 'boolean', 'default' => false],
                        'up_mbps' => ['type' => 'integer', 'default' => null],
                        'down_mbps' => ['type' => 'integer', 'default' => null],
                    ]
                ]
            ]
        ]
    ];

    private const REALITY_CONFIGURATION = [
        'reality_settings' => [
            'type' => 'object',
            'fields' => [
                'server_name' => ['type' => 'string', 'default' => null],
                'server_port' => ['type' => 'string', 'default' => null],
                'public_key' => ['type' => 'string', 'default' => null],
                'private_key' => ['type' => 'string', 'default' => null],
                'short_id' => ['type' => 'string', 'default' => null],
                'allow_insecure' => ['type' => 'boolean', 'default' => false],
                // 临时过渡字段：换 REALITY 目标站期间，节点除 server_name 外还认这些
                // 旧名字，每个名字转给自己的 dest（host 或 host:port）。只下发给节点，
                // 不进订阅；为空时节点配置与以前完全一样。见 RealityTransition 命令。
                'extra_names' => ['type' => 'array', 'default' => null],
            ]
        ]
    ];

    /** 节点端（gemini / V2bX）一个节点最多认的额外名字数 */
    public const REALITY_MAX_EXTRA_NAMES = 16;

    private const UTLS_CONFIGURATION = [
        'utls' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'fingerprint' => ['type' => 'string', 'default' => 'chrome'],
            ]
        ]
    ];

    private const ECH_CONFIGURATION = [
        'ech' => [
            'type' => 'object',
            'fields' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'type' => ['type' => 'string', 'default' => null],
                'config' => ['type' => 'string', 'default' => null],
                'query_server_name' => ['type' => 'string', 'default' => null],
                'key' => ['type' => 'string', 'default' => null],
                'key_path' => ['type' => 'string', 'default' => null],
                'config_path' => ['type' => 'string', 'default' => null],
            ]
        ]
    ];

    // 证书指纹固定。
    //
    // 用于「SNI 是伪装域名」的场景：此时任何真实证书都无法通过验证，
    // 而 xray-core 已经移除 allowInsecure（配了直接报错，官方指定改用
    // pinnedPeerCertSha256）。所以只能由面板生成一张长效自签证书、
    // 把证书下发给节点、把指纹写进订阅，客户端靠指纹完成验证。
    //
    // 必须存两个值，因为各客户端固定的对象不同：
    //   pinned_peer_cert_sha256  sha256(证书 DER)
    //       -> xray 的 pinnedPeerCertSha256(pcs)、hysteria 的 tls.pinSHA256
    //   pinned_public_key_sha256 sha256(公钥 SPKI)
    //       -> sing-box 的 certificate_public_key_sha256
    private const CERT_PIN_CONFIGURATION = [
        'pinned_peer_cert_sha256' => ['type' => 'string', 'default' => null],
        'pinned_public_key_sha256' => ['type' => 'string', 'default' => null],
    ];

    private const TLS_SETTINGS_CONFIGURATION = [
        'type' => 'object',
        'fields' => [
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ...self::CERT_PIN_CONFIGURATION,
            ...self::ECH_CONFIGURATION,
        ]
    ];

    private const TLS_CONFIGURATION = [
        'type' => 'object',
        'fields' => [
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            ...self::CERT_PIN_CONFIGURATION,
            ...self::ECH_CONFIGURATION,
        ]
    ];

    private const PROTOCOL_CONFIGURATIONS = [
        self::TYPE_TROJAN => [
            'tls' => ['type' => 'integer', 'default' => 1],
            'network' => ['type' => 'string', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            'server_name' => ['type' => 'string', 'default' => null],
            'allow_insecure' => ['type' => 'boolean', 'default' => false],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            ...self::REALITY_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_VMESS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'network' => ['type' => 'string', 'default' => null],
            'rules' => ['type' => 'array', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_VLESS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION,
            'flow' => ['type' => 'string', 'default' => null],
            'network' => ['type' => 'string', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            'encryption' => ['type' => 'string', 'default' => null],
            'encryption_settings' => ['type' => 'array', 'default' => null],
            ...self::REALITY_CONFIGURATION,
            ...self::MULTIPLEX_CONFIGURATION,
            ...self::UTLS_CONFIGURATION
        ],
        self::TYPE_SHADOWSOCKS => [
            'cipher' => ['type' => 'string', 'default' => null],
            'obfs' => ['type' => 'string', 'default' => null],
            'obfs_settings' => ['type' => 'array', 'default' => null],
            'plugin' => ['type' => 'string', 'default' => null],
            'plugin_opts' => ['type' => 'string', 'default' => null]
        ],
        self::TYPE_HYSTERIA => [
            'version' => ['type' => 'integer', 'default' => 2],
            'bandwidth' => [
                'type' => 'object',
                'fields' => [
                    'up' => ['type' => 'integer', 'default' => null],
                    'down' => ['type' => 'integer', 'default' => null]
                ]
            ],
            'obfs' => [
                'type' => 'object',
                'fields' => [
                    'open' => ['type' => 'boolean', 'default' => false],
                    'type' => ['type' => 'string', 'default' => 'salamander'],
                    'password' => ['type' => 'string', 'default' => null]
                ]
            ],
            'tls' => self::TLS_CONFIGURATION,
            'hop_interval' => ['type' => 'integer', 'default' => null]
        ],
        self::TYPE_TUIC => [
            'version' => ['type' => 'integer', 'default' => 5],
            'congestion_control' => ['type' => 'string', 'default' => 'cubic'],
            'alpn' => ['type' => 'array', 'default' => ['h3']],
            'udp_relay_mode' => ['type' => 'string', 'default' => 'native'],
            'tls' => self::TLS_CONFIGURATION
        ],
        self::TYPE_ANYTLS => [
            'padding_scheme' => [
                'type' => 'array',
                'default' => [
                    "stop=8",
                    "0=30-30",
                    "1=100-400",
                    "2=400-500,c,500-1000,c,500-1000,c,500-1000,c,500-1000",
                    "3=9-9,500-1000",
                    "4=500-1000",
                    "5=500-1000",
                    "6=500-1000",
                    "7=500-1000"
                ]
            ],
            // 外层传输（V2bX / v2node 的 Xray 内核读取 network + network_settings）。
            // null 即 tcp；sing-box 内核与现有订阅客户端只认 tcp，
            // 非 tcp 的节点在订阅里会被过滤（见 AbstractProtocol::filterAnyTlsTransports）。
            'network' => ['type' => 'string', 'default' => null],
            'network_settings' => ['type' => 'array', 'default' => null],
            'tls' => self::TLS_CONFIGURATION
        ],
        self::TYPE_SOCKS => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION
        ],
        self::TYPE_NAIVE => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION
        ],
        self::TYPE_HTTP => [
            'tls' => ['type' => 'integer', 'default' => 0],
            'tls_settings' => self::TLS_SETTINGS_CONFIGURATION
        ],
        self::TYPE_MIERU => [
            'transport' => ['type' => 'string', 'default' => 'TCP'],
            'traffic_pattern' => ['type' => 'string', 'default' => ''],
            'multiplexing' => ['type' => 'string', 'default' => 'low'],
            ...self::MULTIPLEX_CONFIGURATION,
        ]
    ];

    /**
     * 递归地把 stdClass 转成数组。
     * 仅做一层 (array) 强转会把嵌套对象原样留下（例如 network_settings.header），
     * 下游用 $x['key'] 取值时会抛 "Cannot use object of type stdClass as array"。
     */
    private static function toArrayDeep($value)
    {
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return (array) $value;
        }
        foreach ($value as $key => $item) {
            if (is_object($item) || is_array($item)) {
                $value[$key] = self::toArrayDeep($item);
            }
        }
        return $value;
    }

    private function castValueWithConfig($value, array $config)
    {
        if ($value === null && $config['type'] !== 'object') {
            return $config['default'] ?? null;
        }

        return match ($config['type']) {
            'integer' => (int) $value,
            'boolean' => (bool) $value,
            'string' => (string) $value,
            'array' => self::toArrayDeep($value),
            'object' => is_array($value) ?
            $this->castSettingsWithConfig($value, $config['fields']) :
            $config['default'] ?? null,
            default => $value
        };
    }

    private function castSettingsWithConfig(array $settings, array $configs): array
    {
        $result = [];
        foreach ($configs as $key => $config) {
            $value = $settings[$key] ?? null;
            $result[$key] = $this->castValueWithConfig($value, $config);
            if ($key === 'ech' && is_array($result[$key])) {
                $result[$key] = $this->normalizeStoredEchConfig($result[$key]);
            }
            if ($key === 'reality_settings' && is_array($result[$key])) {
                $result[$key]['extra_names'] = self::normalizeRealityExtraNames(
                    $result[$key]['extra_names'] ?? null,
                    (string) ($result[$key]['server_name'] ?? '')
                );
            }
        }
        return $result;
    }

    /**
     * 只留 {server_name, dest} 两个非空字符串，名字转小写、去重、去掉与主名字相同的，
     * 最多 REALITY_MAX_EXTRA_NAMES 个；一个都不剩时为 null（节点配置里不出现这个键）。
     */
    public static function normalizeRealityExtraNames($value, string $mainName): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $seen = [strtolower(trim($mainName)) => true];
        $out = [];
        foreach ($value as $entry) {
            if (is_object($entry)) {
                $entry = (array) $entry;
            }
            if (!is_array($entry)) {
                continue;
            }
            $name = strtolower(trim((string) ($entry['server_name'] ?? '')));
            $dest = trim((string) ($entry['dest'] ?? ''));
            if ($name === '' || $dest === '' || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $out[] = ['server_name' => $name, 'dest' => $dest];
            if (count($out) >= self::REALITY_MAX_EXTRA_NAMES) {
                break;
            }
        }
        return $out === [] ? null : $out;
    }

    private function normalizeStoredEchConfig(array $ech): array
    {
        if (!($ech['enabled'] ?? false) || !empty($ech['type'])) {
            return $ech;
        }

        $config = $ech['config'] ?? null;
        if (is_string($config) && str_starts_with($config, 'cloudflare-ech')) {
            $ech['type'] = 'cloudflare';
            return $ech;
        }

        foreach (['config', 'query_server_name', 'key', 'key_path', 'config_path'] as $field) {
            if (isset($ech[$field]) && trim((string) $ech[$field]) !== '') {
                $ech['type'] = 'custom';
                return $ech;
            }
        }

        $ech['type'] = 'cloudflare';
        return $ech;
    }

    public function getProtocolSettingsAttribute($value)
    {
        $settings = json_decode($value, true) ?? [];
        
        $rawSettings = json_decode($value, false);
        if (isset($rawSettings->network_settings) && is_object($rawSettings->network_settings)) {
            $settings['network_settings'] = self::toArrayDeep($rawSettings->network_settings);
        }

        $configs = self::PROTOCOL_CONFIGURATIONS[$this->type] ?? [];
        return $this->castSettingsWithConfig($settings, $configs);
    }

    public function setProtocolSettingsAttribute($value)
    {
        if (is_string($value)) {
            $rawValue = json_decode($value, false);
            $value = json_decode($value, true) ?? [];
            if (isset($rawValue->network_settings) && is_object($rawValue->network_settings)) {
                $value['network_settings'] = self::toArrayDeep($rawValue->network_settings);
            }
        }

        $configs = self::PROTOCOL_CONFIGURATIONS[$this->type] ?? [];
        $castedSettings = $this->castSettingsWithConfig($value ?? [], $configs);

        $this->attributes['protocol_settings'] = json_encode($castedSettings);
    }

    public function generateServerPassword(User $user): string
    {
        if ($this->type !== self::TYPE_SHADOWSOCKS) {
            return $user->uuid;
        }


        $cipher = data_get($this, 'protocol_settings.cipher');
        if (!$cipher || !isset(self::CIPHER_CONFIGURATIONS[$cipher])) {
            return $user->uuid;
        }

        $config = self::CIPHER_CONFIGURATIONS[$cipher];
        // Use parent's created_at if this is a child node
        $serverCreatedAt = $this->parent_id ? $this->parent->created_at : $this->created_at;
        // 优先取该节点（或父节点）的 ss_secret 走 HMAC 派生；未设置时回退到历史 md5(timestamp) 行为
        $secret = $this->parent_id ? (string) ($this->parent->ss_secret ?? '') : (string) ($this->ss_secret ?? '');
        $serverKey = Helper::getServerKey($serverCreatedAt, $config['serverKeySize'], $secret !== '' ? $secret : null);
        $userKey = Helper::uuidToBase64($user->uuid, $config['userKeySize']);
        return "{$serverKey}:{$userKey}";
    }

    public static function normalizeType(?string $type): string | null
    {
        return $type ? strtolower(self::TYPE_ALIASES[$type] ?? $type) : null;
    }
    
    public static function isValidType(?string $type): bool
    {
        return $type ? in_array(self::normalizeType($type), self::VALID_TYPES, true) : true;
    }

    public function getAvailableStatusAttribute(): int
    {
        $now = time();
        if (!$this->last_check_at || ($now - self::CHECK_INTERVAL) >= $this->last_check_at) {
            return self::STATUS_OFFLINE;
        }
        if (!$this->last_push_at || ($now - self::CHECK_INTERVAL) >= $this->last_push_at) {
            return self::STATUS_ONLINE_NO_PUSH;
        }
        return self::STATUS_ONLINE;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'id');
    }

    public function stats(): HasMany
    {
        return $this->hasMany(StatServer::class, 'server_id', 'id');
    }

    public function groups()
    {
        return ServerGroup::whereIn('id', $this->group_ids)->get();
    }

    public function routes()
    {
        // 委托给 ServerService::getRoutes，确保返回顺序与 route_ids 一致——
        // 否则后台展示和实际下发给 v2node 的优先级会对不上。
        return \App\Services\ServerService::getRoutes($this->route_ids ?? []);
    }

    /**
     * 最后检查时间访问器
     */
    protected function lastCheckAt(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->parent_id ?: $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_LAST_CHECK_AT", $serverId));
            }
        );
    }

    /**
     * 最后推送时间访问器
     */
    protected function lastPushAt(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->parent_id ?: $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_LAST_PUSH_AT", $serverId));
            }
        );
    }

    /**
     * 在线用户数访问器
     */
    protected function online(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->parent_id ?: $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_ONLINE_USER", $serverId)) ?? 0;
            }
        );
    }

    /**
     * 是否在线访问器
     */
    protected function isOnline(): Attribute
    {
        return Attribute::make(
            get: function () {
                return (time() - 300 > $this->last_check_at) ? 0 : 1;
            }
        );
    }

    /**
     * 缓存键访问器
     */
    protected function cacheKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                return "{$this->type}-{$this->id}-{$this->updated_at}-{$this->is_online}";
            }
        );
    }

    /**
     * 服务器密钥访问器
     */
    protected function serverKey(): Attribute
    {
        return Attribute::make(
            get: function () {
                if ($this->type === self::TYPE_SHADOWSOCKS) {
                    $secret = (string) ($this->ss_secret ?? '');
                    return Helper::getServerKey($this->created_at, 16, $secret !== '' ? $secret : null);
                }
                return null;
            }
        );
    }

    /**
     * 指标指标访问器
     */
    protected function metrics(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->parent_id ?: $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_METRICS", $serverId));
            }
        );
    }

    /**
     * 在线连接数访问器
     */
    protected function onlineConn(): Attribute
    {
        return Attribute::make(
            get: function () {
                return $this->metrics['active_connections'] ?? 0;
            }
        );
    }

    /**
     * 负载状态访问器
     */
    protected function loadStatus(): Attribute
    {
        return Attribute::make(
            get: function () {
                $type = strtoupper($this->type);
                $serverId = $this->parent_id ?: $this->id;
                return Cache::get(CacheKey::get("SERVER_{$type}_LOAD_STATUS", $serverId));
            }
        );
    }

    public function getCurrentRate(): float
    {
        if (!$this->rate_time_enable) {
            return (float) $this->rate;
        }

        $now = now()->format('H:i');
        $ranges = $this->rate_time_ranges ?? [];
        $matchedRange = collect($ranges)
            ->first(fn($range) => $now >= $range['start'] && $now <= $range['end']);
        
        return $matchedRange ? (float) $matchedRange['rate'] : (float) $this->rate;
    }
}
