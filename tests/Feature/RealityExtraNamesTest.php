<?php

namespace Tests\Feature;

use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * 临时过渡字段 reality_settings.extra_names（换 REALITY 目标站用）。
 *
 *   · 不写时下发给节点的配置里没有这个键，未升级的节点照常工作。
 *   · 写了以后只下发给节点，订阅照旧只用 server_name 和 port。
 *   · reality:transition apply / revert / cleanup 三步，每步旧订阅和新订阅都还能用。
 */
class RealityExtraNamesTest extends TestCase
{
    use RefreshDatabase;

    private function realityNode(array $reality, string $port = '443'): Server
    {
        $server = new Server();
        $server->type = Server::TYPE_VLESS;
        $server->name = 'reality-' . uniqid();
        $server->rate = 1.5;
        $server->host = 'abc123.ai00.test';
        $server->port = $port;
        $server->server_port = 32001;
        $server->protocol_settings = [
            'tls' => 2,
            'flow' => 'xtls-rprx-vision',
            'network' => 'tcp',
            'reality_settings' => array_merge([
                'server_name' => 'abc123.ai00.test',
                'server_port' => '8443',
                'public_key' => 'pub',
                'private_key' => 'priv',
                'short_id' => '1234',
            ], $reality),
        ];
        $server->save();
        return $server->fresh();
    }

    public function test_node_config_omits_extra_names_when_unset(): void
    {
        $config = ServerService::buildNodeConfig($this->realityNode([]));
        $this->assertArrayNotHasKey('extra_names', $config['tls_settings']);
        $this->assertSame('abc123.ai00.test', $config['tls_settings']['server_name']);

        $config = ServerService::buildNodeConfig($this->realityNode(['extra_names' => []]));
        $this->assertArrayNotHasKey('extra_names', $config['tls_settings']);
    }

    public function test_extra_names_are_normalized_and_sent_to_the_node(): void
    {
        $node = $this->realityNode([
            'server_name' => 'd1.awsstatic.test',
            'extra_names' => [
                ['server_name' => ' ABC123.ai00.test ', 'dest' => 'abc123.ai00.test:8443', 'junk' => 1],
                ['server_name' => 'abc123.ai00.test', 'dest' => 'dup.test'],
                ['server_name' => 'D1.awsstatic.test', 'dest' => 'self.test'],
                ['server_name' => 'nodest.test', 'dest' => ''],
                'not-an-object',
            ],
        ]);
        $expected = [['server_name' => 'abc123.ai00.test', 'dest' => 'abc123.ai00.test:8443']];
        $this->assertSame($expected, $node->protocol_settings['reality_settings']['extra_names']);
        $this->assertSame($expected, ServerService::buildNodeConfig($node)['tls_settings']['extra_names']);
    }

    public function test_admin_save_validation_keeps_extra_names(): void
    {
        $payload = [
            'type' => 'vless',
            'name' => 'r',
            'host' => 'abc123.ai00.test',
            'port' => 33001,
            'server_port' => 32001,
            'rate' => 1,
            'protocol_settings' => [
                'tls' => 2,
                'network' => 'tcp',
                'reality_settings' => [
                    'server_name' => 'd1.awsstatic.test',
                    'server_port' => 443,
                    'extra_names' => [['server_name' => 'abc123.ai00.test', 'dest' => 'abc123.ai00.test:8443']],
                ],
            ],
        ];
        $rules = ServerSave::create('/', 'POST', $payload)->rules();
        $validated = Validator::make($payload, $rules)->validated();
        $this->assertSame(
            $payload['protocol_settings']['reality_settings']['extra_names'],
            $validated['protocol_settings']['reality_settings']['extra_names']
        );
    }

    public function test_transition_apply_revert_cleanup(): void
    {
        $node = $this->realityNode([]);
        $other = $this->realityNode(['server_name' => 'other.example.test']);
        $dir = storage_path('framework/testing/reality');
        File::ensureDirectoryExists($dir);
        $ports = "$dir/ports.json";
        file_put_contents($ports, json_encode(['abc123.ai00.test' => 33001]));

        // 预览不写库
        $this->artisan('reality:transition', ['action' => 'apply', '--ports' => $ports, '--new-name' => 'd1.awsstatic.test'])
            ->assertSuccessful();
        $this->assertSame('abc123.ai00.test', $node->fresh()->protocol_settings['reality_settings']['server_name']);

        $this->artisan('reality:transition', ['action' => 'apply', '--ports' => $ports, '--new-name' => 'd1.awsstatic.test', '--apply' => true])
            ->assertSuccessful();
        $n = $node->fresh();
        $r = $n->protocol_settings['reality_settings'];
        $this->assertSame('33001', (string) $n->port);
        $this->assertSame('d1.awsstatic.test', $r['server_name']);
        $this->assertSame('443', (string) $r['server_port']);
        $this->assertSame([['server_name' => 'abc123.ai00.test', 'dest' => 'abc123.ai00.test:8443']], $r['extra_names']);
        $this->assertSame('priv', $r['private_key']);
        $this->assertSame('other.example.test', $other->fresh()->protocol_settings['reality_settings']['server_name']);

        $backup = collect(glob(storage_path('app/reality-transition/apply-*.json')))->last();
        $this->assertNotNull($backup);

        // 已在过渡中的节点不能再 apply
        $this->artisan('reality:transition', ['action' => 'apply', '--ports' => $ports, '--new-name' => 'x.test'])
            ->assertFailed();

        $this->artisan('reality:transition', ['action' => 'revert', '--from' => $backup, '--apply' => true])
            ->assertSuccessful();
        $n = $node->fresh();
        $r = $n->protocol_settings['reality_settings'];
        $this->assertSame('443', (string) $n->port);
        $this->assertSame('abc123.ai00.test', $r['server_name']);
        $this->assertSame('8443', (string) $r['server_port']);
        $this->assertSame([['server_name' => 'd1.awsstatic.test', 'dest' => 'd1.awsstatic.test:443']], $r['extra_names']);

        $this->artisan('reality:transition', ['action' => 'cleanup', '--from' => $backup, '--apply' => true])
            ->assertSuccessful();
        $config = ServerService::buildNodeConfig($node->fresh());
        $this->assertArrayNotHasKey('extra_names', $config['tls_settings']);
        $this->assertSame('abc123.ai00.test', $config['tls_settings']['server_name']);

        File::deleteDirectory(storage_path('app/reality-transition'));
        File::deleteDirectory($dir);
    }
}
