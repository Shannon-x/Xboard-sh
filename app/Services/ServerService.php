<?php

namespace App\Services;

use App\Services\EmailVerification;
use App\Models\Server;
use App\Models\ServerRoute;
use App\Models\User;
use App\Services\PlanCustomizationService;
use App\Services\Plugin\HookManager;
use App\Support\NodeRuntimeMetrics;
use App\Support\NodeUserListCache;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class ServerService
{
    /**
     * 在线节点数（仪表盘用）。
     *
     * 旧实现 Server::all()->filter(is_online) 会把全表 30+ 列拉到内存，再对每条
     * 走一次 Cache::get(LAST_CHECK_AT)。节点 200+ 时仪表盘单次刷新可触发数百次 Cache 命中。
     *
     * 这里只 SELECT 必要列、批量 Cache::many 一次拿完，并对结果做 30s 缓存（仪表盘
     * 不需要秒级精度）。如需绕过缓存可调 ::flush 配合手动失效。
     */
    public static function getOnlineServerCount(int $ttlSeconds = 30): int
    {
        $cacheKey = 'stat:online_server_count';
        return Cache::remember($cacheKey, $ttlSeconds, function () {
            $servers = Server::select(['id', 'parent_id', 'type'])->get();
            if ($servers->isEmpty()) {
                return 0;
            }

            $cacheKeys = $servers->map(function ($s) {
                $type = strtoupper((string) $s->type);
                $sid = $s->parent_id ?: $s->id;
                return CacheKey::get("SERVER_{$type}_LAST_CHECK_AT", $sid);
            })->all();

            $checkAts = Cache::many($cacheKeys);
            $threshold = time() - 300;

            return collect($checkAts)->filter(fn ($ts) => $ts && $ts > $threshold)->count();
        });
    }

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        $query = Server::orderBy('sort', 'ASC');

        return $query->get()->append([
            'last_check_at',
            'last_push_at',
            'online',
            'is_online',
            'available_status',
            'cache_key',
            'load_status',
            'metrics',
            'online_conn'
        ]);
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        // 基础组 ∪ 已生效的增值组（plan_options.granted_groups）。旧用户没有增值键，
        // 这里退化成单一 group_id，与本功能上线前逐字相同。
        $groupIds = $user->effectiveGroupIds();
        if ($groupIds === []) {
            return [];
        }
        $servers = self::availableServersQuery($groupIds)
            ->get()
            ->append(['last_check_at', 'last_push_at', 'online', 'is_online', 'available_status', 'cache_key', 'server_key']);

        $servers = collect($servers)->map(function ($server) use ($user) {
            // 判断动态端口
            if (str_contains($server->port, '-')) {
                $port = $server->port;
                $server->port = (int) Helper::randomPort($port);
                $server->ports = $port;
            } else {
                $server->port = (int) $server->port;
            }
            $server->password = $server->generateServerPassword($user);
            $server->rate = $server->getCurrentRate();
            return $server;
        })->toArray();

        return $servers;
    }

    /**
     * 用户能看到的节点 id（顺序同 getAvailableServers），不算密码、不读缓存，给保存节点选择时校验用。
     *
     * @return list<int>
     */
    public static function availableServerIds(User $user): array
    {
        $groupIds = $user->effectiveGroupIds();
        if ($groupIds === []) {
            return [];
        }
        return self::availableServersQuery($groupIds)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * @param array<int, int|string> $groupIds
     * @return \Illuminate\Database\Eloquent\Builder<Server>
     */
    private static function availableServersQuery(array $groupIds): \Illuminate\Database\Eloquent\Builder
    {
        return Server::where(function ($query) use ($groupIds) {
                foreach ($groupIds as $groupId) {
                    $query->orWhereJsonContains('group_ids', (string) $groupId);
                }
            })
            ->where('show', true)
            ->orderBy('sort', 'ASC');
    }

    /**
     * 根据权限组获取可用的用户列表。同组合的节点共用几秒内的同一份结果（见 NodeUserListCache）。
     * @return Collection
     */
    public static function getAvailableUsers(Server $node)
    {
        $groupIds = array_values(array_map('intval', array_filter((array) ($node->group_ids ?? []), 'is_numeric')));
        if (empty($groupIds)) {
            return collect();
        }
        $users = NodeUserListCache::remember($groupIds, fn () => self::queryAvailableUsers($groupIds));
        // 插件钩子按节点算，放在缓存外面
        return HookManager::filter('server.users.get', $users, $node);
    }

    /**
     * @param list<int> $groupIds
     */
    private static function queryAvailableUsers(array $groupIds): Collection
    {
        // 288 个节点每分钟各拉一次名单，这条查询的形状直接决定 MySQL 负载。
        // 最多三条独立查询在 PHP 里按 id 去重，而不是一条大 OR（OR 会让索引失效退化成全表扫）：
        //   ① 基础分支 whereIn(group_id) —— 走 idx_v2_user_group_id；
        //   ② 包含分支 whereIn(plan_id) —— 只在「本节点所属组被某套餐设为包含」时才跑，走 plan_id 索引；
        //      管理员改套餐的包含组，订阅者下一次 pull 就能连上 / 断开，不用等续费；
        //   ③ JSON 分支 —— 只在「本节点所属组被当 optional 卖过 / 被管理员手动授予过」时才跑。
        // 绝大多数节点属于纯基础组，只跑①，查询与增值组功能上线前逐字相同。
        //
        // 安全关键不变：增值节点只把三类有资格的用户放进名单，
        // 没买 10x 组的用户即使手工拼出节点配置，名单里也没有他，连不上。
        $activeFilter = function ($query) {
            $query->whereRaw('u + d < transfer_enable')
                ->where(function ($q) {
                    $q->where('expired_at', '>=', time())
                        ->orWhere('expired_at', NULL);
                })
                ->where('banned', 0);
            // 邮箱软验证 subscribe 模式：宽限期过了还没验证的用户不下发给节点（其余模式这一行不加条件）
            EmailVerification::scopeNotBlocked($query);
        };
        $columns = ['id', 'uuid', 'speed_limit', 'device_limit'];

        $users = User::toBase()
            ->whereIn('group_id', $groupIds)
            ->where($activeFilter)
            ->select($columns)
            ->get();

        $planIds = PlanCustomizationService::plansIncludingGroups($groupIds);
        if ($planIds !== []) {
            $includedUsers = User::toBase()
                ->whereIn('plan_id', $planIds)
                ->where($activeFilter)
                ->select($columns)
                ->get();
            if ($includedUsers->isNotEmpty()) {
                $users = $users->concat($includedUsers)->unique('id')->values();
            }
        }

        $addonGroupIds = array_values(array_intersect($groupIds, PlanCustomizationService::addonGroupIdsInUse()));
        if ($addonGroupIds !== []) {
            // 两个 JSON 列存的都是 int，whereJsonContains 在 MySQL(json_contains)与 SQLite(json_each)下都按值匹配。
            $addonUsers = User::toBase()
                ->where(function ($q) use ($addonGroupIds) {
                    foreach ($addonGroupIds as $groupId) {
                        $q->orWhereJsonContains('plan_options->addon_groups', $groupId)
                            ->orWhereJsonContains('admin_group_ids', $groupId);
                    }
                })
                ->where($activeFilter)
                ->select($columns)
                ->get();
            if ($addonUsers->isNotEmpty()) {
                $users = $users->concat($addonUsers)->unique('id')->values();
            }
        }

        return $users;
    }

    /**
     * 获取路由规则，并按 $routeIds 数组中给出的顺序返回。
     *
     * 关键点：v2node / Xray 的 RouterConfig.RuleList 是 first-match-wins，
     * 规则的生效优先级 = $routeIds 数组中的下标。MySQL `WHERE id IN (...)` 默认按
     * 主键升序返回，会把管理员在前端拖拽排定的优先级抹平。这里必须按入参顺序
     * 重排，并顺便清掉重复 / 非整型 / 已被删除的脏 ID。
     */
    public static function getRoutes(array $routeIds)
    {
        $orderedIds = array_values(array_unique(
            array_map('intval', array_filter($routeIds, 'is_numeric'))
        ));
        if (empty($orderedIds)) {
            return collect();
        }

        $byId = ServerRoute::select(['id', 'match', 'action', 'action_value'])
            ->whereIn('id', $orderedIds)
            ->get()
            ->keyBy('id');

        return collect($orderedIds)
            ->map(fn ($id) => $byId->get($id))
            ->filter()
            ->values();
    }

    /**
     * 节点上报流量数据的统一清洗。
     *
     * V1 UniProxy push 与 V2 ServerController report 两个入口都吃 `{uid: [u, d]}`
     * 这种结构。历史实现只过滤 `is_numeric`，对负数、浮点、超大数、非整数 key 全部放行，
     * 直接落进 TrafficFetchJob 后会让 u/d 变负、溢出、错算。
     *
     * 这里拒绝所有可疑条目：
     *   - key 必须是字符串/整数形式的正整数 user id
     *   - value 必须是 [int, int] 且都 >= 0
     *   - value 单边上限 1 TiB（节点单次心跳合理上限远小于此）
     *
     * 对合法节点完全透明（合法上报本来就是非负整数）；只过滤明显异常。
     */
    public static function sanitizeTrafficData(array $raw): array
    {
        // 单条上报单边硬上限：1 TiB。普通节点 60s 心跳几乎不可能上报到这个量级，
        // 超过的视为脏数据丢弃，避免恶意/异常上报让 u/d bigint 失真或溢出。
        $maxPerEntry = 1024 * 1024 * 1024 * 1024;

        $sanitized = [];
        foreach ($raw as $uid => $item) {
            // key 必须是正整数 user id（字符串或整型均可）
            $uidStr = (string) $uid;
            if (!ctype_digit($uidStr)) {
                continue;
            }
            $uidInt = (int) $uidStr;
            if ($uidInt <= 0) {
                continue;
            }
            if (!is_array($item) || count($item) !== 2) {
                continue;
            }
            // 严格要求整数：is_numeric 会放 1e308 这种合法 numeric 浮点
            $u = $item[0];
            $d = $item[1];
            if (!is_int($u) && !(is_string($u) && ctype_digit(ltrim($u, '-')))) {
                continue;
            }
            if (!is_int($d) && !(is_string($d) && ctype_digit(ltrim($d, '-')))) {
                continue;
            }
            $u = (int) $u;
            $d = (int) $d;
            if ($u < 0 || $d < 0 || $u > $maxPerEntry || $d > $maxPerEntry) {
                continue;
            }
            $sanitized[$uidInt] = [$u, $d];
        }
        return $sanitized;
    }

    /**
     * 存节点上报的运行指标（admin getNodes 的 metrics 字段）。
     *
     * 前半是 Xboard-Node 的字段，按原样取值；Rust 节点（gemini）独有的字段和由累计字节
     * 算出的上下行速率见 NodeRuntimeMetrics —— 以前那部分被这里的白名单整个丢掉了。
     */
    public static function updateMetrics(Server $node, array $metrics): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;
        $cacheKey = CacheKey::get('SERVER_' . $nodeType . '_METRICS', $nodeId);
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        $now = now()->timestamp;

        $previous = Cache::get($cacheKey);
        [$inboundSpeed, $outboundSpeed, $trafficSample] = NodeRuntimeMetrics::speeds(
            $metrics,
            is_array($previous) ? $previous : null,
            $now
        );

        $metricsData = [
            'uptime' => (int) ($metrics['uptime'] ?? 0),
            'goroutines' => (int) ($metrics['goroutines'] ?? 0),
            'active_connections' => (int) ($metrics['active_connections'] ?? 0),
            'total_connections' => (int) ($metrics['total_connections'] ?? 0),
            'total_users' => (int) ($metrics['total_users'] ?? 0),
            'active_users' => (int) ($metrics['active_users'] ?? 0),
            // 字节 / 秒；Rust 节点第一次上报或刚重启时还算不出来，为 null
            'inbound_speed' => $inboundSpeed,
            'outbound_speed' => $outboundSpeed,
            'cpu_per_core' => $metrics['cpu_per_core'] ?? [],
            'load' => $metrics['load'] ?? [],
            'speed_limiter' => $metrics['speed_limiter'] ?? [],
            'gc' => $metrics['gc'] ?? [],
            'api' => $metrics['api'] ?? [],
            'ws' => $metrics['ws'] ?? [],
            'limits' => $metrics['limits'] ?? [],
            'updated_at' => $now,
            'kernel_status' => (bool) ($metrics['kernel_status'] ?? false),
        ] + NodeRuntimeMetrics::extras($metrics);
        if ($trafficSample !== null) {
            $metricsData['traffic_sample'] = $trafficSample;
        }

        Cache::put($cacheKey, $metricsData, $cacheTime);
    }

    /**
     * 下发给节点的 REALITY 设置。extra_names 为空时整个键不出现，
     * 未升级的节点（gemini 拒绝未知字段）收到的配置与以前一致。
     */
    private static function realityTlsSettings($reality)
    {
        if (is_array($reality) && empty($reality['extra_names'])) {
            unset($reality['extra_names']);
        }
        return $reality;
    }

    public static function buildNodeConfig(Server $node): array
    {
        $nodeType = $node->type;
        $protocolSettings = $node->protocol_settings;
        $serverPort = $node->server_port;
        $host = $node->host;

        $networkSettings = data_get($protocolSettings, 'network_settings') ?: null;
        // listen 列在 2026-05 之后才引入，旧库或回填失败时落回 0.0.0.0，与历史硬编码一致。
        $listenIp = trim((string) ($node->listen ?? '')) !== ''
            ? trim((string) $node->listen)
            : '0.0.0.0';
        $baseConfig = [
            'protocol' => $nodeType,
            'listen_ip' => $listenIp,
            'server_port' => (int) $serverPort,
            'network' => data_get($protocolSettings, 'network'),
            'networkSettings' => $networkSettings,
            'network_settings' => $networkSettings,
        ];

        $response = match ($nodeType) {
            'shadowsocks' => [
                ...$baseConfig,
                'cipher' => $protocolSettings['cipher'],
                'plugin' => $protocolSettings['plugin'],
                'plugin_opts' => $protocolSettings['plugin_opts'],
                'server_key' => (function () use ($node, $protocolSettings) {
                    $secret = (string) ($node->ss_secret ?? '');
                    $secret = $secret !== '' ? $secret : null;
                    return match ($protocolSettings['cipher']) {
                        '2022-blake3-aes-128-gcm' => Helper::getServerKey($node->created_at, 16, $secret),
                        '2022-blake3-aes-256-gcm' => Helper::getServerKey($node->created_at, 32, $secret),
                        default => null,
                    };
                })(),
            ],
            'vmess' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'trojan' => [
                ...$baseConfig,
                'host' => $host,
                'server_name' => $protocolSettings['server_name'],
                'multiplex' => data_get($protocolSettings, 'multiplex'),
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => match ((int) $protocolSettings['tls']) {
                        2 => self::realityTlsSettings($protocolSettings['reality_settings']),
                        default => null,
                    },
            ],
            'vless' => [
                ...$baseConfig,
                'tls' => (int) $protocolSettings['tls'],
                'flow' => $protocolSettings['flow'],
                'encryption' => data_get($protocolSettings, 'encryption'),
                // Translate frontend field names to V2bX EncSettings JSON keys:
                // frontend: ticket_time / server_padding / private_key
                // V2bX:     ticket      / server_padding / private_key
                // Note: rtt (0rtt/1rtt) and client_padding/password are client-only fields for subscription URIs
                'encryption_settings' => data_get($protocolSettings, 'encryption') === 'mlkem768x25519plus'
                    ? array_filter([
                        'mode'           => data_get($protocolSettings, 'encryption_settings.mode', 'native'),
                        'ticket'         => data_get($protocolSettings, 'encryption_settings.ticket_time', '600s'),
                        'server_padding' => data_get($protocolSettings, 'encryption_settings.server_padding'),
                        'private_key'    => data_get($protocolSettings, 'encryption_settings.private_key'),
                    ], fn($v) => !is_null($v))
                    : null,
                'tls_settings' => match ((int) $protocolSettings['tls']) {
                        2 => self::realityTlsSettings($protocolSettings['reality_settings']),
                        default => $protocolSettings['tls_settings'],
                    },
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'hysteria' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'version' => (int) $protocolSettings['version'],
                'host' => $host,
                'server_name' => $protocolSettings['tls']['server_name'],
                'up_mbps' => (int) $protocolSettings['bandwidth']['up'],
                'down_mbps' => (int) $protocolSettings['bandwidth']['down'],
                ...match ((int) $protocolSettings['version']) {
                        1 => ['obfs' => $protocolSettings['obfs']['password'] ?? null],
                        2 => [
                            'obfs' => $protocolSettings['obfs']['open'] ? $protocolSettings['obfs']['type'] : null,
                            'obfs-password' => $protocolSettings['obfs']['password'] ?? null,
                        ],
                        default => [],
                    },
            ],
            'tuic' => [
                ...$baseConfig,
                'version' => (int) $protocolSettings['version'],
                'server_port' => (int) $serverPort,
                'server_name' => data_get($protocolSettings, 'tls.server_name'),
                // 存量脏值兜底：sing-quic 只认 new_reno，"newreno" 会让 inbound 起不来
                'congestion_control' => $protocolSettings['congestion_control'] === 'newreno'
                    ? 'new_reno'
                    : $protocolSettings['congestion_control'],
                'tls_settings' => data_get($protocolSettings, 'tls_settings'),
                'auth_timeout' => '3s',
                'zero_rtt_handshake' => false,
                'heartbeat' => '3s',
            ],
            'anytls' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'server_name' => data_get($protocolSettings, 'tls.server_name'),
                'padding_scheme' => $protocolSettings['padding_scheme'],
            ],
            'socks' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
            ],
            'naive' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
            ],
            'http' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) $protocolSettings['tls'],
                'tls_settings' => $protocolSettings['tls_settings'],
            ],
            'mieru' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'transport' => data_get($protocolSettings, 'transport', 'TCP'),
                'traffic_pattern' => $protocolSettings['traffic_pattern'],
                // 'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            default => [],
        };

        $response = array_filter(
            $response,
            static fn ($value) => $value !== null
        );

        if (!empty($node['route_ids'])) {
            $response['routes'] = self::getRoutes($node['route_ids']);
        }

        if (!empty($node['custom_outbounds'])) {
            $response['custom_outbounds'] = $node['custom_outbounds'];
        }

        if (!empty($node['custom_routes'])) {
            $response['custom_routes'] = $node['custom_routes'];
        }

        if (!empty($node['cert_config']) && data_get($node['cert_config'], 'cert_mode') !== 'none') {
            $response['cert_config'] = $node['cert_config'];

            // Merge cert fields into tls_settings for v2node compatibility
            // v2node reads cert config from tls_settings (cert_mode, cert_file, key_file, provider, dns_env)
            // V2bX reads cert from local YAML config, so these extra fields are safely ignored
            $certFields = array_filter([
                'cert_mode'          => data_get($node['cert_config'], 'cert_mode'),
                'cert_file'          => data_get($node['cert_config'], 'cert_file'),
                'key_file'           => data_get($node['cert_config'], 'key_file'),
                'provider'           => data_get($node['cert_config'], 'provider'),
                'dns_env'            => data_get($node['cert_config'], 'dns_env'),
                'reject_unknown_sni' => data_get($node['cert_config'], 'reject_unknown_sni'),
                // remote 模式：证书由面板生成并持有，这里把内容下发给节点。
                // 节点（V2bX CertMode=remote / v2node 同名模式）只负责落盘，
                // 指纹则由面板写进订阅供客户端固定。
                'tls_cert'           => data_get($node['cert_config'], 'tls_cert'),
                'tls_key'            => data_get($node['cert_config'], 'tls_key'),
                // 下发指纹只为让节点侧能在日志里核对，节点不用它做校验。
                'pinned_peer_cert_sha256' => data_get($node['cert_config'], 'pinned_peer_cert_sha256'),
            ], fn($v) => !is_null($v));

            if (!empty($certFields) && isset($response['tls_settings'])) {
                $response['tls_settings'] = array_merge(
                    is_array($response['tls_settings']) ? $response['tls_settings'] : [],
                    $certFields
                );
            } elseif (!empty($certFields) && !isset($response['tls_settings'])) {
                $response['tls_settings'] = $certFields;
            }
        }

        return $response;
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType)
    {
        return Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            })
            ->where(function ($query) use ($serverId) {
                $query->where('code', $serverId)
                    ->orWhere('id', $serverId);
            })
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$serverId])
            ->first();
    }
}
