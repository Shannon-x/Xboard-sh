<?php


namespace App\Http\Requests\Admin;

use App\Models\Server;
use Illuminate\Foundation\Http\FormRequest;

class ServerSave extends FormRequest
{
    private const UTLS_RULES = [
        'utls.enabled' => 'nullable|boolean',
        'utls.fingerprint' => 'nullable|string',
    ];

    private const MULTIPLEX_RULES = [
        'multiplex.enabled' => 'nullable|boolean',
        'multiplex.protocol' => 'nullable|string',
        'multiplex.max_connections' => 'nullable|integer',
        'multiplex.min_streams' => 'nullable|integer',
        'multiplex.max_streams' => 'nullable|integer',
        'multiplex.padding' => 'nullable|boolean',
        'multiplex.brutal.enabled' => 'nullable|boolean',
        'multiplex.brutal.up_mbps' => 'nullable|integer',
        'multiplex.brutal.down_mbps' => 'nullable|integer',
    ];

    private const PROTOCOL_RULES = [
        'shadowsocks' => [
            'cipher' => 'required|string',
            'obfs' => 'nullable|string',
            'obfs_settings.path' => 'nullable|string',
            'obfs_settings.host' => 'nullable|string',
            'plugin' => 'nullable|string',
            'plugin_opts' => 'nullable|string',
        ],
        'vmess' => [
            'tls' => 'required|integer',
            'network' => 'required|string',
            'network_settings' => 'nullable|array',
            // 无此规则时 validated() 会把编辑回传的 rules 静默剥离，模型重建后清成 null
            'rules' => 'nullable|array',
            'tls_settings.server_name' => 'nullable|string',
            'tls_settings.allow_insecure' => 'nullable|boolean',
            'tls_settings.ech' => 'nullable|array',
        ],
        'trojan' => [
            'tls' => 'nullable|integer',
            'network' => 'required|string',
            'network_settings' => 'nullable|array',
            'server_name' => 'nullable|string',
            'allow_insecure' => 'nullable|boolean',
            'tls_settings.server_name' => 'nullable|string',
            'tls_settings.allow_insecure' => 'nullable|boolean',
            'tls_settings.ech' => 'nullable|array',
            'reality_settings.allow_insecure' => 'nullable|boolean',
            'reality_settings.server_name' => 'nullable|string',
            'reality_settings.server_port' => 'nullable|integer',
            'reality_settings.public_key' => 'nullable|string',
            'reality_settings.private_key' => 'nullable|string',
            'reality_settings.short_id' => 'nullable|string',
            // 临时过渡字段（见 Server::REALITY_CONFIGURATION）。必须列出，否则 validated() 会剥掉
            'reality_settings.extra_names' => 'nullable|array|max:16',
            'reality_settings.extra_names.*.server_name' => 'required|string|max:253',
            'reality_settings.extra_names.*.dest' => 'required|string|max:300',
        ],
        'hysteria' => [
            'version' => 'required|integer',
            'alpn' => 'nullable|string',
            'obfs.open' => 'nullable|boolean',
            'obfs.type' => 'string|nullable',
            'obfs.password' => 'string|nullable',
            'tls.server_name' => 'nullable|string',
            'tls.allow_insecure' => 'nullable|boolean',
            'tls.ech' => 'nullable|array',
            'bandwidth.up' => 'nullable|integer',
            'bandwidth.down' => 'nullable|integer',
            'hop_interval' => 'integer|nullable',
        ],
        'vless' => [
            'tls' => 'required|integer',
            'network' => 'required|string',
            'network_settings' => 'nullable|array',
            'flow' => 'nullable|string',
            'encryption' => 'nullable|string',
            'encryption_settings' => 'nullable|array',
            'tls_settings.server_name' => 'nullable|string',
            'tls_settings.allow_insecure' => 'nullable|boolean',
            'tls_settings.ech' => 'nullable|array',
            'reality_settings.allow_insecure' => 'nullable|boolean',
            'reality_settings.server_name' => 'nullable|string',
            'reality_settings.server_port' => 'nullable|integer',
            'reality_settings.public_key' => 'nullable|string',
            'reality_settings.private_key' => 'nullable|string',
            'reality_settings.short_id' => 'nullable|string',
            // 临时过渡字段（见 Server::REALITY_CONFIGURATION）。必须列出，否则 validated() 会剥掉
            'reality_settings.extra_names' => 'nullable|array|max:16',
            'reality_settings.extra_names.*.server_name' => 'required|string|max:253',
            'reality_settings.extra_names.*.dest' => 'required|string|max:300',
        ],
        'socks' => [
        ],
        'naive' => [
            'tls' => 'required|integer',
            'tls_settings' => 'nullable|array',
        ],
        'http' => [
            'tls' => 'required|integer',
            'tls_settings' => 'nullable|array',
        ],
        'tuic' => [
            'version' => 'nullable|integer',
            // sing-quic 只认这三个值；"newreno" 会让节点 TUIC inbound 起不来
            'congestion_control' => 'nullable|string|in:bbr,cubic,new_reno',
            'alpn' => 'nullable|array',
            'udp_relay_mode' => 'nullable|string',
            // tls 带 array 规则且有嵌套规则时，validated() 只收集有规则的子键
            // （excludeUnvalidatedArrayKeys）——server_name/allow_insecure 必须显式列出，
            // 否则被静默剥离入库
            'tls' => 'nullable|array',
            'tls.server_name' => 'nullable|string',
            'tls.allow_insecure' => 'nullable|boolean',
            'tls.ech' => 'nullable|array',
        ],
        'mieru' => [
            'transport' => 'required|string|in:TCP,UDP',
            // ConvertEmptyStringsToNull 会把空串转成 null，无 nullable 则编辑必 422
            'traffic_pattern' => 'nullable|string',
            'multiplexing' => 'nullable|string|in:low,middle,high',
        ],
        'anytls' => [
            // 保留 array 规则：旧前端发整数 tls=2 仍 422 快速失败，而不是静默入脏数据
            'tls' => 'nullable|array',
            // 同 tuic：子键必须显式列出，否则 validated() 把 tls 剥成 {"ech":null}，SNI 静默丢失
            'tls.server_name' => 'nullable|string',
            'tls.allow_insecure' => 'nullable|boolean',
            'tls.ech' => 'nullable|array',
            'alpn' => 'nullable|string',
            'padding_scheme' => 'nullable|array',
            'tls_settings.ech' => 'nullable|array',
            // Xray 内核（V2bX / v2node）可让 AnyTLS 跑在这些传输上。
            // 旧前端不传这两个键；空串经 ConvertEmptyStringsToNull 变成 null，按 tcp 处理
            'network' => 'nullable|string|in:tcp,ws,grpc,httpupgrade,xhttp',
            'network_settings' => 'nullable|array',
        ],
    ];

    private function getBaseRules(): array
    {
        return [
            'type' => 'required|in:' . implode(',', Server::VALID_TYPES),
            'spectific_key' => 'nullable|string',
            'code' => 'nullable|string',
            'show' => '',
            'name' => 'required|string',
            'group_ids' => 'nullable|array',
            'route_ids' => 'nullable|array',
            'parent_id' => 'nullable|integer',
            'host' => 'required',
            'listen' => 'nullable|string|max:64',
            'port' => 'required',
            'server_port' => 'required',
            'tags' => 'nullable|array',
            'excludes' => 'nullable|array',
            'ips' => 'nullable|array',
            'rate' => 'required|numeric',
            'rate_time_enable' => 'nullable|boolean',
            'rate_time_ranges' => 'nullable|array',
            'custom_outbounds' => 'nullable|array',
            'custom_routes' => 'nullable|array',
            'cert_config' => 'nullable|array',
            // ss_secret 用于强化 SS2022 server_key 派生（HMAC-SHA256 替代 md5($timestamp)）。
            // 仅 SS2022 cipher 节点需要；新建节点会自动注入（见 Server::booted creating hook），
            // 历史节点可在 admin 主动设置触发轮换。64 hex（= random_bytes(32)）。
            'ss_secret' => 'nullable|string|min:32|max:64|regex:/^[a-f0-9]+$/i',
            'rate_time_ranges.*.start' => 'required_with:rate_time_ranges|string|date_format:H:i',
            'rate_time_ranges.*.end' => 'required_with:rate_time_ranges|string|date_format:H:i',
            'rate_time_ranges.*.rate' => 'required_with:rate_time_ranges|numeric|min:0',
            'protocol_settings' => 'array',
        ];
    }

    /**
     * 在校验之前归一化 route_ids：
     *   - 元素整型化（前端可能传 "3" 这种字符串）
     *   - 去重但保留顺序（顺序 = 管理员在前端拖拽排定的路由优先级）
     *   - 丢弃非数字 / 空值
     * 已被删除的路由 ID 不在这里清理——交给 ServerService::getRoutes 下发时过滤，
     * 避免在保存阶段额外查库。
     */
    protected function prepareForValidation(): void
    {
        $routeIds = $this->input('route_ids');
        if (!is_array($routeIds)) {
            return;
        }
        $normalized = [];
        foreach ($routeIds as $id) {
            if (!is_numeric($id)) {
                continue;
            }
            $intId = (int) $id;
            if ($intId <= 0 || in_array($intId, $normalized, true)) {
                continue;
            }
            $normalized[] = $intId;
        }
        $this->merge(['route_ids' => $normalized]);
    }

    public function rules(): array
    {
        $type = $this->input('type');
        $rules = $this->getBaseRules();

        $protocolRules = self::PROTOCOL_RULES[$type] ?? [];
        if (in_array($type, ['vmess', 'vless', 'trojan', 'mieru'])) {
            $protocolRules = array_merge($protocolRules, self::MULTIPLEX_RULES, self::UTLS_RULES);
        }

        foreach ($protocolRules as $field => $rule) {
            $rules['protocol_settings.' . $field] = $rule;
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            'protocol_settings.cipher' => '加密方式',
            'protocol_settings.obfs' => '混淆类型',
            'protocol_settings.network' => '传输协议',
            'protocol_settings.port_range' => '端口范围',
            'protocol_settings.traffic_pattern' => 'Traffic Pattern',
            'protocol_settings.transport' => '传输方式',
            'protocol_settings.version' => '协议版本',
            'protocol_settings.password' => '密码',
            'protocol_settings.handshake.server' => '握手服务器',
            'protocol_settings.handshake.server_port' => '握手端口',
            'protocol_settings.multiplex.enabled' => '多路复用',
            'protocol_settings.multiplex.protocol' => '复用协议',
            'protocol_settings.multiplex.max_connections' => '最大连接数',
            'protocol_settings.multiplex.min_streams' => '最小流数',
            'protocol_settings.multiplex.max_streams' => '最大流数',
            'protocol_settings.multiplex.padding' => '复用填充',
            'protocol_settings.multiplex.brutal.enabled' => 'Brutal加速',
            'protocol_settings.multiplex.brutal.up_mbps' => 'Brutal上行速率',
            'protocol_settings.multiplex.brutal.down_mbps' => 'Brutal下行速率',
            'protocol_settings.utls.enabled' => 'uTLS',
            'protocol_settings.utls.fingerprint' => 'uTLS指纹',
        ];
    }

    public function messages()
    {
        return [
            'name.required' => '节点名称不能为空',
            'group_ids.required' => '权限组不能为空',
            'group_ids.array' => '权限组格式不正确',
            'route_ids.array' => '路由组格式不正确',
            'parent_id.integer' => '父ID格式不正确',
            'host.required' => '节点地址不能为空',
            'port.required' => '连接端口不能为空',
            'server_port.required' => '后端服务端口不能为空',
            'tls.required' => 'TLS不能为空',
            'tags.array' => '标签格式不正确',
            'rate.required' => '倍率不能为空',
            'rate.numeric' => '倍率格式不正确',
            'network.required' => '传输协议不能为空',
            'network.in' => '传输协议格式不正确',
            'networkSettings.array' => '传输协议配置有误',
            'ruleSettings.array' => '规则配置有误',
            'tlsSettings.array' => 'tls配置有误',
            'dnsSettings.array' => 'dns配置有误',
            'protocol_settings.*.required' => ':attribute 不能为空',
            'protocol_settings.*.string' => ':attribute 必须是字符串',
            'protocol_settings.*.integer' => ':attribute 必须是整数',
            'protocol_settings.*.in' => ':attribute 的值不合法',
        ];
    }
}
