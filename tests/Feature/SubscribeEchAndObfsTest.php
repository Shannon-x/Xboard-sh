<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use App\Utils\Helper;
use Tests\TestCase;

/**
 * 自定义 ECH 和 Shadowsocks simple-obfs 在订阅里的写法。
 *
 *   · 客户端要的是 ECHConfigList（最前面两个字节是总长度）；面板以前生成并存下的是单个
 *     ECHConfig，Xray 和 mihomo 都会拒绝。
 *   · 后台表单把插件存成 simple-obfs，生成器只认 obfs。
 */
class SubscribeEchAndObfsTest extends TestCase
{
    /** 以前的 generateEchKeyPair 存下的写法：没有总长度的单个 ECHConfig */
    private function storedConfig(string $list): string
    {
        return base64_encode(substr(base64_decode($list), 2));
    }

    private function vless(array $ech): array
    {
        return [
            'id' => 1, 'name' => 'ech', 'host' => 'node.example.com', 'port' => 443,
            'type' => Server::TYPE_VLESS, 'password' => 'uuid-1',
            'protocol_settings' => [
                'network' => 'tcp', 'tls' => 1,
                'tls_settings' => ['server_name' => 'node.example.com', 'ech' => ['enabled' => true] + $ech],
            ],
        ];
    }

    private function shadowsocks(string $plugin, ?string $options): array
    {
        return [
            'id' => 1, 'name' => 'obfs', 'host' => 'node.example.com', 'port' => 443,
            'type' => Server::TYPE_SHADOWSOCKS, 'password' => 'uuid-1',
            'protocol_settings' => ['cipher' => 'aes-128-gcm', 'plugin' => $plugin, 'plugin_opts' => $options],
        ];
    }

    private function singBox(string $method, array $server): array
    {
        $build = new \ReflectionMethod(SingBox::class, $method);
        return $build->invoke(new SingBox(['uuid' => 'uuid-1'], []), 'uuid-1', $server);
    }

    public function test_generated_pair_is_what_go_implementations_read(): void
    {
        $pair = Helper::generateEchKeyPair('cover.example.com');

        $list = base64_decode($pair['ech_config'], true);
        $this->assertSame(strlen($list) - 2, unpack('n', $list)[1]);
        $config = substr($list, 2);
        $this->assertSame(['version' => 0xfe0d, 'length' => strlen($config) - 4], unpack('nversion/nlength', $config));
        $this->assertStringContainsString('cover.example.com', $config);

        // 私钥在前，后面是它的 ECHConfig，各带两个字节的长度
        $keys = base64_decode($pair['ech_key'], true);
        $this->assertSame(32, unpack('n', $keys)[1]);
        $private = substr($keys, 2, 32);
        $this->assertSame(pack('n', strlen($config)) . $config, substr($keys, 34));
        // version(2) length(2) config_id(1) kem_id(2) 公钥长度(2) 公钥(32)
        $this->assertSame(sodium_crypto_scalarmult_base($private), substr($config, 9, 32));
    }

    public function test_custom_ech_reaches_clients_as_a_list(): void
    {
        $list = Helper::generateEchKeyPair('cover.example.com')['ech_config'];
        $pem = "-----BEGIN ECH CONFIGS-----\n" . chunk_split($list, 64, "\n") . "-----END ECH CONFIGS-----\n";

        foreach ([$list, $this->storedConfig($list), $pem] as $stored) {
            $server = $this->vless(['type' => 'custom', 'config' => $stored, 'query_server_name' => 'cover.example.com']);

            $this->assertSame($list, ClashMeta::buildVless('uuid-1', $server)['ech-opts']['config']);

            parse_str(parse_url(trim(General::buildVless('uuid-1', $server)), PHP_URL_QUERY), $query);
            $this->assertSame($list, $query['ech']);

            $lines = $this->singBox('buildVless', $server)['tls']['ech']['config'];
            $this->assertSame('-----BEGIN ECH CONFIGS-----', array_shift($lines));
            $this->assertSame('-----END ECH CONFIGS-----', array_pop($lines));
            $this->assertSame($list, implode('', $lines));
        }
    }

    public function test_config_that_is_not_a_list_is_left_to_dns(): void
    {
        foreach ([['type' => 'cloudflare'], ['type' => 'custom', 'config' => 'cover.example.com+https://dns.example/q']] as $ech) {
            $this->assertArrayNotHasKey('config', $this->singBox('buildVless', $this->vless($ech))['tls']['ech']);
        }
        $this->assertArrayNotHasKey('config', ClashMeta::buildVless('uuid-1', $this->vless(['type' => 'cloudflare']))['ech-opts']);
    }

    public function test_simple_obfs_is_written_the_way_each_client_names_it(): void
    {
        $options = 'obfs=tls;obfs-host=www.example.com';
        foreach (['simple-obfs', 'obfs', 'obfs-local'] as $stored) {
            $server = $this->shadowsocks($stored, $options);

            foreach ([Clash::class, ClashMeta::class, Stash::class] as $protocol) {
                $proxy = $protocol::buildShadowsocks('uuid-1', $server);
                $this->assertSame('obfs', $proxy['plugin'], $protocol);
                $this->assertSame(['mode' => 'tls', 'host' => 'www.example.com'], $proxy['plugin-opts'], $protocol);
            }
            foreach ([Surge::class, Surfboard::class, QuantumultX::class] as $protocol) {
                $this->assertStringContainsString(
                    'obfs=tls,obfs-host=www.example.com',
                    $protocol::buildShadowsocks('uuid-1', $server),
                    $protocol
                );
            }
            $this->assertStringContainsString(
                'obfs-name=tls,obfs-host=www.example.com',
                Loon::buildShadowsocks('uuid-1', $server)
            );
            foreach ([General::class, Shadowrocket::class] as $protocol) {
                $this->assertStringContainsString(
                    'plugin=obfs-local;' . $options,
                    rawurldecode($protocol::buildShadowsocks('uuid-1', $server)),
                    $protocol
                );
            }
            $outbound = $this->singBox('buildShadowsocks', $server);
            $this->assertSame(['obfs-local', $options], [$outbound['plugin'], $outbound['plugin_opts']]);
        }
    }

    public function test_options_without_a_mode_do_not_break_the_subscription(): void
    {
        $server = $this->shadowsocks('simple-obfs', 'obfs-host=www.example.com');
        $this->assertSame('http', Stash::buildShadowsocks('uuid-1', $server)['plugin-opts']['mode']);
        foreach ([Surge::class, Surfboard::class, Loon::class] as $protocol) {
            $this->assertMatchesRegularExpression('/obfs(-name)?=http/', $protocol::buildShadowsocks('uuid-1', $server));
        }
    }

    public function test_other_plugins_and_none_are_as_before(): void
    {
        $server = $this->shadowsocks('v2ray-plugin', 'mode=websocket;host=www.example.com');
        $this->assertSame('v2ray-plugin', ClashMeta::buildShadowsocks('uuid-1', $server)['plugin']);
        $this->assertSame('v2ray-plugin', $this->singBox('buildShadowsocks', $server)['plugin']);

        foreach (['', 'None'] as $plugin) {
            $server = $this->shadowsocks($plugin, 'left=over');
            $this->assertArrayNotHasKey('plugin', ClashMeta::buildShadowsocks('uuid-1', $server));
            $this->assertStringNotContainsString('plugin', General::buildShadowsocks('uuid-1', $server));
        }
    }
}
