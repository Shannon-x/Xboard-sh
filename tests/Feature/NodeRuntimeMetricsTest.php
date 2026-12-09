<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Services\NodeWsProtocol;
use App\Services\ServerService;
use App\Support\NodeRuntimeMetrics;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 节点 metrics 落缓存：Rust 节点（gemini）的运行计数不再被字段白名单丢掉，上下行速率由累计字节算出。
 *
 * gemini 的上报形状见 sufe-node-rust crates/node-runtime/src/lib.rs `status_metrics`：
 * metrics = { rust_runtime: RuntimeMetrics, active_connections, active_users, tracked_users,
 *             active_source_ips, user_source_ip_pairs, reused_source_ip_pairs, account_sessions_max,
 *             pressure, pressure_source, kernel_status }，
 * 没有 inbound_speed / outbound_speed / uptime。
 *
 * tests/Fixtures/gemini-status-metrics.json 是节点仓库 contracts/node-status-metrics.json 的副本，
 * 由生成上报的代码导出（节点那边 UPDATE_CONTRACT=1 cargo test -p node-runtime contract）。
 * 节点加了字段就更新这份副本：面板存不下的字段会让下面的契约测试失败。
 */
class NodeRuntimeMetricsTest extends TestCase
{
    use RefreshDatabase;

    private const STATUS = ['cpu' => 12.5, 'mem' => ['total' => 100, 'used' => 50], 'swap' => ['total' => 0, 'used' => 0], 'disk' => ['total' => 10, 'used' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
    }

    private function node(): Server
    {
        return Server::create([
            'type' => 'vless', 'name' => 'n', 'rate' => 2, 'group_ids' => ['1'], 'show' => true,
            'host' => 'n.example.test', 'port' => '443', 'server_port' => 443,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'n.example.test']],
        ]);
    }

    /** 一份照着 gemini 实际上报写的 metrics */
    private function geminiMetrics(int $up, int $down, array $runtime = []): array
    {
        return [
            'rust_runtime' => $runtime + [
                'data_plane_failures' => ['timeout' => 3, 'dns' => 1],
                'sync_attempts' => 120,
                'applied' => 4,
                'unchanged' => 115,
                'failed' => 1,
                'push_resyncs' => 0,
                'recovered' => 0,
                'cache_recoveries' => 0,
                'cache_write_failures' => 0,
                'traffic_collected' => 60,
                'traffic_reports' => 60,
                'traffic_uncertain' => 2,
                'traffic_bytes_collected' => [$up, $down],
                'traffic_bytes_acknowledged' => [$up, $down],
                'last_traffic_batch_id' => 59,
                'last_traffic_outcome' => 'acknowledged',
                'ws_pushes_applied' => 7,
            ],
            'active_connections' => 640,
            'active_users' => 37,
            'tracked_users' => 41,
            'active_source_ips' => 52,
            'user_source_ip_pairs' => 55,
            'reused_source_ip_pairs' => 3,
            'kernel_status' => true,
        ];
    }

    private function cached(Server $node): array
    {
        return Cache::get(CacheKey::get('SERVER_VLESS_METRICS', $node->id));
    }

    #[Test]
    public function every_field_of_the_gemini_contract_sample_is_kept(): void
    {
        $sample = json_decode(
            file_get_contents(base_path('tests/Fixtures/gemini-status-metrics.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $node = $this->node();
        NodeWsProtocol::handle($node->id, 'report.status', [
            'seq' => 1, 'status' => self::STATUS, 'metrics' => $sample,
        ]);

        $metrics = $this->cached($node);
        foreach ($sample as $key => $value) {
            $this->assertArrayHasKey($key, $metrics, "面板丢掉了 gemini 上报的 {$key}");
            $this->assertSame($value, $metrics[$key], $key);
        }
    }

    #[Test]
    public function gemini_runtime_counters_are_kept_instead_of_dropped(): void
    {
        $node = $this->node();
        $frames = NodeWsProtocol::handle($node->id, 'report.status', [
            'seq' => 1, 'status' => self::STATUS, 'metrics' => $this->geminiMetrics(1000, 9000),
        ]);
        $this->assertSame([NodeWsProtocol::ack(1, NodeWsProtocol::OK)], $frames);

        $metrics = $this->cached($node);
        $this->assertSame(640, $metrics['active_connections']);
        $this->assertSame(37, $metrics['active_users']);
        $this->assertSame(41, $metrics['tracked_users']);
        $this->assertSame(52, $metrics['active_source_ips']);
        $this->assertSame(55, $metrics['user_source_ip_pairs']);
        $this->assertSame(3, $metrics['reused_source_ip_pairs']);
        $this->assertTrue($metrics['kernel_status']);
        $this->assertSame(2, $metrics['rust_runtime']['traffic_uncertain']);
        $this->assertSame(1, $metrics['rust_runtime']['failed']);
        $this->assertSame(['timeout' => 3, 'dns' => 1], $metrics['rust_runtime']['data_plane_failures']);
        $this->assertSame([1000, 9000], $metrics['rust_runtime']['traffic_bytes_collected']);
        $this->assertSame('acknowledged', $metrics['rust_runtime']['last_traffic_outcome']);

        // 第一次上报只有一个样本，速率还算不出来
        $this->assertNull($metrics['inbound_speed']);
        $this->assertNull($metrics['outbound_speed']);

        // 管理端节点列表（getNodes）拿到的就是这份
        $this->assertSame(2, ServerService::getAllServers()->firstWhere('id', $node->id)->metrics['rust_runtime']['traffic_uncertain']);
    }

    #[Test]
    public function speeds_come_from_the_byte_counters_between_two_reports(): void
    {
        $node = $this->node();
        $this->freezeTime();
        ServerService::updateMetrics($node, $this->geminiMetrics(1_000, 10_000));

        $this->travel(60)->seconds();
        ServerService::updateMetrics($node, $this->geminiMetrics(61_000, 610_000));
        $metrics = $this->cached($node);
        $this->assertSame(1_000, $metrics['inbound_speed'], '上行 60000 字节 / 60 秒');
        $this->assertSame(10_000, $metrics['outbound_speed'], '下行 600000 字节 / 60 秒');

        // 隔得太近的一次（WS 和 HTTP 同时报）沿用上次的速率，样本也不换
        $this->travel(2)->seconds();
        ServerService::updateMetrics($node, $this->geminiMetrics(61_500, 610_500));
        $metrics = $this->cached($node);
        $this->assertSame(1_000, $metrics['inbound_speed']);
        $this->assertSame(10_000, $metrics['outbound_speed']);
        $this->assertSame([61_000, 610_000], $metrics['traffic_sample']['bytes']);

        // 下一次正常间隔从保留的样本算起：62 秒内 +124000 / +1240000
        $this->travel(60)->seconds();
        ServerService::updateMetrics($node, $this->geminiMetrics(185_000, 1_850_000));
        $metrics = $this->cached($node);
        $this->assertSame(2_000, $metrics['inbound_speed']);
        $this->assertSame(20_000, $metrics['outbound_speed']);
    }

    #[Test]
    public function a_restarted_node_starts_over_instead_of_reporting_a_negative_speed(): void
    {
        $node = $this->node();
        $this->freezeTime();
        ServerService::updateMetrics($node, $this->geminiMetrics(5_000_000, 50_000_000));
        $this->travel(60)->seconds();
        ServerService::updateMetrics($node, $this->geminiMetrics(2_000, 3_000));
        $metrics = $this->cached($node);
        $this->assertNull($metrics['inbound_speed']);
        $this->assertNull($metrics['outbound_speed']);

        $this->travel(60)->seconds();
        ServerService::updateMetrics($node, $this->geminiMetrics(62_000, 63_000));
        $this->assertSame(1_000, $this->cached($node)['inbound_speed']);
    }

    #[Test]
    public function an_idle_node_that_omits_the_zero_counter_reads_as_zero_speed(): void
    {
        // gemini 在还没采到流量时不序列化 traffic_bytes_collected
        $node = $this->node();
        $this->freezeTime();
        $idle = $this->geminiMetrics(0, 0);
        unset($idle['rust_runtime']['traffic_bytes_collected'], $idle['rust_runtime']['traffic_bytes_acknowledged']);
        ServerService::updateMetrics($node, $idle);
        $this->travel(60)->seconds();
        ServerService::updateMetrics($node, $idle);
        $metrics = $this->cached($node);
        $this->assertSame(0, $metrics['inbound_speed']);
        $this->assertSame(0, $metrics['outbound_speed']);
    }

    #[Test]
    public function xboard_node_metrics_are_stored_as_before(): void
    {
        $node = $this->node();
        ServerService::updateMetrics($node, [
            'uptime' => 123, 'active_connections' => 5, 'total_users' => 2, 'active_users' => 1,
            'inbound_speed' => 321, 'outbound_speed' => 654, 'kernel_status' => true,
        ]);
        $metrics = $this->cached($node);
        $this->assertSame(321, $metrics['inbound_speed']);
        $this->assertSame(654, $metrics['outbound_speed']);
        $this->assertSame(123, $metrics['uptime']);
        $this->assertArrayNotHasKey('rust_runtime', $metrics);
        $this->assertArrayNotHasKey('traffic_sample', $metrics);

        // 既没有速率也没有 rust_runtime 的上报，速率仍然是 0（与以前一致）
        ServerService::updateMetrics($node, ['active_connections' => 7]);
        $this->assertSame(0, $this->cached($node)['inbound_speed']);
    }

    #[Test]
    public function runtime_payload_is_bounded_by_shape(): void
    {
        $extras = NodeRuntimeMetrics::extras([
            'tracked_users' => -1,
            'active_source_ips' => '52',
            'rust_runtime' => [
                'future_counter' => 9,                         // gemini 以后加的计数照样保留
                'Bad-Key' => 1,
                'negative' => -5,
                'fraction' => 1.5,
                'triple' => [1, 2, 3],
                'pair_with_negative' => [1, -2],
                'long_text' => str_repeat('a', 65),
                'html' => '<script>',
                'nested' => ['deeper' => ['x' => 1], 'ok' => 2],
                'big_map' => array_combine(
                    array_map(fn ($i) => "k{$i}", range(1, 40)),
                    range(1, 40)
                ),
            ] + array_combine(array_map(fn ($i) => "c{$i}", range(1, 80)), range(1, 80)),
        ]);

        $this->assertArrayNotHasKey('tracked_users', $extras);
        $this->assertArrayNotHasKey('active_source_ips', $extras);
        $runtime = $extras['rust_runtime'];
        $this->assertSame(9, $runtime['future_counter']);
        $this->assertSame(['ok' => 2], $runtime['nested']);
        $this->assertCount(32, $runtime['big_map']);
        foreach (['Bad-Key', 'negative', 'fraction', 'triple', 'pair_with_negative', 'long_text', 'html'] as $dropped) {
            $this->assertArrayNotHasKey($dropped, $runtime, $dropped);
        }
        $this->assertCount(64, $runtime, '键数有上限');
    }

    #[Test]
    public function pressure_is_kept_when_it_is_a_sane_number(): void
    {
        $node = $this->node();
        ServerService::updateMetrics($node, $this->geminiMetrics(1, 1) + ['pressure' => 0.8734, 'pressure_source' => 'sessions']);
        $metrics = $this->cached($node);
        $this->assertSame(0.873, $metrics['pressure']);
        $this->assertSame('sessions', $metrics['pressure_source']);

        ServerService::updateMetrics($node, $this->geminiMetrics(1, 1) + ['pressure' => 1, 'pressure_source' => 'disk']);
        $metrics = $this->cached($node);
        $this->assertSame(1.0, $metrics['pressure']);
        $this->assertArrayNotHasKey('pressure_source', $metrics, '不认识的来源不存');

        $this->assertSame(4.0, NodeRuntimeMetrics::pressure(9.5));
        foreach (['high', -0.1, NAN, INF, null, [0.5]] as $junk) {
            $this->assertNull(NodeRuntimeMetrics::pressure($junk));
        }
        ServerService::updateMetrics($node, $this->geminiMetrics(1, 1) + ['pressure' => 'high']);
        $this->assertArrayNotHasKey('pressure', $this->cached($node));
    }
}
