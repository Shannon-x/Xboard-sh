<?php

/**
 * 给「真实 V2bX 客户端对面板」的核对准备数据、核对入账。由 run.sh 调用，不单独使用。
 *
 *   php panel.php seed     往刚迁移好的空库里放节点、路由规则和用户
 *   php panel.php billed   V2bX 上报之后，核对库里记下的流量
 *
 * 这里的节点设置按后台保存时的样子写（比如 REALITY 的目标端口是整数），
 * 面板下发时要自己把它们变成 V2bX 能读的类型。
 */

use App\Models\Server;
use App\Models\ServerRoute;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

const TOKEN = 'v2bx-contract-token';
const CREATED = 1750000000;

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function seed(): void
{
    if (DB::table('v2_server')->exists() || DB::table('v2_user')->exists()) {
        fail('The database already has nodes or users; this only fills an empty one.');
    }
    admin_setting(['server_token' => TOKEN]);
    foreach ([1 => 'members', 2 => 'others'] as $id => $name) {
        DB::table('v2_server_group')->insert(['id' => $id, 'name' => $name, 'created_at' => CREATED, 'updated_at' => CREATED]);
    }

    $routes = [
        ['remarks' => 'block', 'match' => ['regexp:(^|\.)blocked\.example$', 'protocol:bittorrent'], 'action' => 'block', 'action_value' => null],
        ['remarks' => 'block ip', 'match' => ['10.0.0.0/8', '192.168.0.0/16'], 'action' => 'block_ip', 'action_value' => null],
        ['remarks' => 'block port', 'match' => ['25', '6881-6889'], 'action' => 'block_port', 'action_value' => null],
        ['remarks' => 'dns', 'match' => ['domain:resolved.example'], 'action' => 'dns', 'action_value' => '1.1.1.1'],
        ['remarks' => 'route', 'match' => ['domain:routed.example'], 'action' => 'route',
            'action_value' => '{"tag":"warp","protocol":"socks","settings":{"servers":[{"address":"127.0.0.1","port":40000}]}}'],
        ['remarks' => 'route ip', 'match' => ['203.0.113.0/24'], 'action' => 'route_ip', 'action_value' => 'warp'],
        ['remarks' => 'default', 'match' => [], 'action' => 'default_out', 'action_value' => 'warp'],
    ];
    $routeIds = [];
    foreach ($routes as $route) {
        $routeIds[] = ServerRoute::create($route)->id;
    }

    $reality = [
        'server_name' => 'www.example.com', 'server_port' => 443, 'allow_insecure' => false,
        'public_key' => 'Zr2nN8mQeYh0mXyWm3mX0b8Vn0n1o2p3q4r5s6t7u8v', 'private_key' => 'gKQ1dX9J0y2m3n4b5v6c7x8z9a0s1d2f3g4h5j6k7l8',
        'short_id' => '6ba85179e30d4fc2',
    ];
    $nodes = [
        // 生产上最多的一种：VLESS + REALITY + Vision。规则顺序是后台拖出来的顺序，不是 id 顺序。
        ['type' => 'vless', 'name' => 'vless reality', 'rate' => 2, 'server_port' => 443,
            'route_ids' => array_reverse($routeIds),
            'protocol_settings' => ['tls' => 2, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp', 'reality_settings' => $reality]],
        ['type' => 'vless', 'name' => 'vless ws', 'rate' => 1, 'server_port' => 8443,
            'protocol_settings' => [
                'tls' => 1, 'network' => 'ws', 'tls_settings' => ['server_name' => 'ws.example.com', 'allow_insecure' => false],
                'network_settings' => ['path' => '/ws', 'headers' => ['Host' => 'ws.example.com']],
                'encryption' => 'mlkem768x25519plus',
                'encryption_settings' => ['mode' => 'native', 'ticket_time' => '600s', 'server_padding' => '100-111-1111.75-0-111.50-0-3333',
                    'private_key' => 'oJ7mN2bV5cX8zL1kH4gF6dS9aP0qW3eR5tY7uI8oP1a'],
            ],
            'cert_config' => ['cert_mode' => 'dns', 'provider' => 'cloudflare', 'dns_env' => 'CF_DNS_API_TOKEN=example,CF_ZONE=example.com',
                'reject_unknown_sni' => true]],
        ['type' => 'vmess', 'name' => 'vmess', 'rate' => 1, 'server_port' => 2053,
            'protocol_settings' => ['tls' => 1, 'network' => 'grpc', 'network_settings' => ['serviceName' => 'vm'],
                'tls_settings' => ['server_name' => 'vm.example.com']]],
        ['type' => 'trojan', 'name' => 'trojan', 'rate' => 1.5, 'server_port' => 2083,
            'protocol_settings' => ['tls' => 1, 'network' => 'ws', 'network_settings' => ['path' => '/tj'], 'server_name' => 'tj.example.com']],
        ['type' => 'shadowsocks', 'name' => 'shadowsocks', 'rate' => 1, 'server_port' => 8388, 'ss_secret' => str_repeat('5a', 32),
            'protocol_settings' => ['cipher' => '2022-blake3-aes-128-gcm']],
        ['type' => 'hysteria', 'name' => 'hysteria2', 'rate' => 1, 'server_port' => 8444,
            'protocol_settings' => ['version' => 2, 'bandwidth' => ['up' => 200, 'down' => 1000],
                'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'obfs-secret'], 'tls' => ['server_name' => 'hy.example.com']]],
        ['type' => 'tuic', 'name' => 'tuic', 'rate' => 1, 'server_port' => 8445,
            'protocol_settings' => ['version' => 5, 'congestion_control' => 'bbr', 'tls' => ['server_name' => 'tuic.example.com']]],
        ['type' => 'anytls', 'name' => 'anytls', 'rate' => 1, 'server_port' => 8446,
            'protocol_settings' => ['tls' => ['server_name' => 'any.example.com']]],
    ];
    foreach ($nodes as $node) {
        $server = new Server($node + ['group_ids' => ['1'], 'show' => true, 'host' => 'node.example.com', 'port' => (string) $node['server_port']]);
        $server->created_at = CREATED;
        $server->updated_at = CREATED;
        $server->save();
    }

    $far = time() + 365 * 86400;
    $gib = 1024 ** 3;
    $users = [
        // 名单里该有的三个
        1 => ['speed_limit' => 50, 'device_limit' => 2, 'expired_at' => $far],
        2 => ['expired_at' => $far],
        3 => ['device_limit' => 1, 'expired_at' => null],
        // 不该有的：过期、封禁、流量用完、不在节点的权限组
        4 => ['expired_at' => time() - 86400],
        5 => ['expired_at' => $far, 'banned' => 1],
        6 => ['expired_at' => $far, 'u' => 60 * $gib, 'd' => 40 * $gib],
        7 => ['expired_at' => $far, 'group_id' => 2],
    ];
    foreach ($users as $id => $user) {
        DB::table('v2_user')->insert($user + [
            'id' => $id, 'email' => "u{$id}@example.test", 'password' => 'x', 'token' => sprintf('%032d', $id),
            'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id), 'group_id' => 1, 'transfer_enable' => 100 * $gib,
            'u' => 0, 'd' => 0, 't' => 0, 'created_at' => CREATED, 'updated_at' => CREATED,
        ]);
    }
    echo json_encode(['token' => TOKEN, 'nodes' => Server::orderBy('id')->get(['id', 'type', 'name'])]), "\n";
}

/**
 * client.go 用 V2bX 报了三次流量：1 号节点（倍率 2）两次，4 号节点（倍率 1.5）一次。
 * V2bX 的上报没有批次号，两次内容相同的上报就是两笔流量，都要记。
 */
function billed(): void
{
    $want = [
        1 => [2 * (1000 + 1000) + 1.5 * 10, 2 * (2000 + 2000) + 1.5 * 20],
        2 => [2 * (300 + 300), 2 * (400 + 400)],
        3 => [0, 0],
    ];
    $got = [];
    foreach (DB::table('v2_user')->whereIn('id', array_keys($want))->orderBy('id')->get(['id', 'u', 'd']) as $row) {
        $got[(int) $row->id] = [(int) $row->u, (int) $row->d];
    }
    $want = array_map(fn ($pair) => array_map('intval', $pair), $want);
    if ($got !== $want) {
        fail('v2_user is not what V2bX reported: ' . json_encode($got) . ', expected ' . json_encode($want));
    }
    $nodes = [];
    foreach (DB::table('v2_stat_server')->orderBy('server_id')->get(['server_id', 'u', 'd']) as $row) {
        $nodes[(int) $row->server_id] = [($nodes[(int) $row->server_id][0] ?? 0) + (int) $row->u, ($nodes[(int) $row->server_id][1] ?? 0) + (int) $row->d];
    }
    // 节点自己的统计不乘倍率
    $wantNodes = [1 => [2600, 4800], 4 => [10, 20]];
    if ($nodes !== $wantNodes) {
        fail('v2_stat_server is not what V2bX reported: ' . json_encode($nodes) . ', expected ' . json_encode($wantNodes));
    }
    echo json_encode(['users' => $got, 'nodes' => $nodes]), "\n";
}

match ($argv[1] ?? '') {
    'seed' => seed(),
    'billed' => billed(),
    default => fail('usage: php panel.php seed|billed'),
};
