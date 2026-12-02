<?php

namespace Tests\Feature;

use App\Models\TicketAttachment;
use App\Services\TicketAttachment\AttachmentConfig;
use App\Services\TicketAttachment\Storage\AttachmentStorage;
use App\Services\TicketAttachment\Storage\S3AttachmentStorage;
use App\Services\TicketAttachmentService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * S3 附件「后端中转」开关：国内用户直连境外桶极慢，且主题 CSP 不放行桶域名，302 过去的图全是破图。
 */
class TicketAttachmentProxyDownloadTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\nfake-png-bytes";

    private function config(bool $proxy): AttachmentConfig
    {
        return new AttachmentConfig(
            enable: true,
            driver: AttachmentConfig::DRIVER_S3,
            maxSizeMb: 5,
            maxCount: 5,
            allowedExtensions: ['png'],
            dailyQuotaMb: 30,
            retentionDays: 365,
            s3: [
                'endpoint' => 'https://s3.example.test', 'region' => 'auto', 'bucket' => 'b',
                'access_key' => 'ak', 'secret_key' => 'sk', 'path_style' => true, 'prefix' => 'p', 'public_url' => '',
            ],
            proxyDownload: $proxy,
        );
    }

    private function service(AttachmentConfig $config, S3AttachmentStorage $storage): TicketAttachmentService
    {
        return new class($config, $storage) extends TicketAttachmentService {
            public function __construct(AttachmentConfig $config, private readonly S3AttachmentStorage $fake)
            {
                parent::__construct($config);
            }

            public function storage(?string $driver = null): AttachmentStorage
            {
                return $this->fake;
            }
        };
    }

    private function attachment(): TicketAttachment
    {
        return (new TicketAttachment())->forceFill([
            'driver' => 's3', 'path' => 'p/2026/12/a.png', 'original_name' => 'image.png',
            'mime' => 'image/png', 'size' => strlen(self::PNG), 'is_image' => true,
        ]);
    }

    public function test_s3_download_redirects_to_presigned_url_by_default(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $storage = new S3AttachmentStorage($this->config(false)->s3, new Client(['handler' => $stack, 'http_errors' => false]));

        $resp = $this->service($this->config(false), $storage)->downloadResponse($this->attachment());

        $this->assertInstanceOf(RedirectResponse::class, $resp);
        $this->assertStringStartsWith('https://s3.example.test/b/p/2026/12/a.png?', $resp->headers->get('Location'));
        $this->assertCount(0, $history, '默认模式只签名，不应向桶发请求');
    }

    public function test_s3_download_is_streamed_by_backend_when_proxy_enabled(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Length' => (string) strlen(self::PNG)], self::PNG),
        ]));
        $stack->push(Middleware::history($history));
        $storage = new S3AttachmentStorage($this->config(true)->s3, new Client(['handler' => $stack, 'http_errors' => false]));

        $resp = $this->service($this->config(true), $storage)->downloadResponse($this->attachment());

        $this->assertInstanceOf(StreamedResponse::class, $resp);
        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame('image/png', $resp->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $resp->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $resp->headers->get('X-Content-Type-Options'));
        $this->assertCount(1, $history);
        $this->assertSame('GET', $history[0]['request']->getMethod());

        ob_start();
        $resp->sendContent();
        $this->assertSame(self::PNG, ob_get_clean());
    }

    public function test_proxy_setting_is_read_from_admin_settings(): void
    {
        $this->assertSame(0, AttachmentConfig::DEFAULTS['ticket_attachment_s3_proxy_download']);
        $this->assertArrayHasKey('ticket_attachment_s3_proxy_download', $this->config(true)->toAdminArray());
        $this->assertTrue($this->config(true)->toAdminArray()['ticket_attachment_s3_proxy_download']);
    }
}
