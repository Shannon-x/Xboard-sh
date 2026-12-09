<?php

namespace App\Services\Refund;

use App\Services\TicketAttachment\AttachmentConfig;
use App\Services\TicketAttachment\Storage\S3AttachmentStorage;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 收款码图片放在哪：和工单附件共用同一个 S3 桶（后台「工单附件 → 存储」里的那套设置），
 * 放在桶里单独的前缀下（config('refund.qr.prefix')，默认 refund-qr/），和附件的前缀分开。
 *
 * 工单附件用的是 S3 时，收款码进桶，库里（v2_refund_qr）只留对象 key；工单附件存本地（或 S3 没填全）时
 * 照旧把 base64 存在库里。读图一律经后端：后台详情拿 data URL，机器人拿原始字节，都不给桶的直链，
 * 所以不需要桶公开读；附件那边若配了公开访问地址（public_url），refund:qr-storage 会提示桶是公开的。
 *
 * 工单附件的清理（ticket:clean-attachments）按库里的附件记录删，不会扫桶，碰不到收款码。
 * S3 调用复用工单附件的 SigV4 客户端（S3AttachmentStorage），不另外引 SDK。
 * 超时比附件短：机器人取图自己只等 20 秒，过了就退回发纯文字卡片。
 */
class RefundQrStorage
{
    public const DRIVER_DB = 'db';
    public const DRIVER_S3 = 's3';

    private const TIMEOUT = 8;
    private const CONNECT_TIMEOUT = 4;

    /** @var array{endpoint:string,region:string,bucket:string,access_key:string,secret_key:string,path_style:bool,prefix:string,public_url:string} */
    private readonly array $config;
    private ?S3AttachmentStorage $s3 = null;

    /**
     * @param array<string,mixed>|null $config 不传就用工单附件的 S3 设置（见 fromTicketAttachments）
     */
    public function __construct(?array $config = null, private readonly ?ClientInterface $http = null)
    {
        $config ??= self::fromTicketAttachments();
        $this->config = [
            'endpoint' => rtrim(trim((string) ($config['endpoint'] ?? '')), '/'),
            'region' => trim((string) ($config['region'] ?? '')) ?: 'auto',
            'bucket' => trim((string) ($config['bucket'] ?? '')),
            'access_key' => trim((string) ($config['access_key'] ?? '')),
            'secret_key' => trim((string) ($config['secret_key'] ?? '')),
            'path_style' => (bool) ($config['path_style'] ?? true),
            'prefix' => trim((string) ($config['prefix'] ?? 'refund-qr'), " /\t\n\r"),
            'public_url' => rtrim(trim((string) ($config['public_url'] ?? '')), '/'),
        ];
    }

    /**
     * 工单附件的桶：附件驱动是 S3 时取它的 endpoint / 桶 / 密钥，前缀换成收款码自己的；
     * 附件存本地时返回空配置（收款码存库里）。
     *
     * @return array<string,mixed>
     */
    public static function fromTicketAttachments(): array
    {
        $attachments = AttachmentConfig::fromSettings();
        if ($attachments->driver !== AttachmentConfig::DRIVER_S3) {
            return [];
        }
        return ['prefix' => (string) config('refund.qr.prefix', 'refund-qr')] + $attachments->s3;
    }

    public static function make(): self
    {
        return app(self::class);
    }

    public function driver(): string
    {
        // endpoint 可以空着：S3AttachmentStorage 会用 AWS 的 s3.<region>.amazonaws.com
        foreach (['bucket', 'access_key', 'secret_key'] as $required) {
            if ($this->config[$required] === '') {
                return self::DRIVER_DB;
            }
        }
        return self::DRIVER_S3;
    }

    public function usesS3(): bool
    {
        return $this->driver() === self::DRIVER_S3;
    }

    /**
     * 给 refund:qr-storage 显示用：不含密钥。
     *
     * @return array{driver:string,endpoint:string,bucket:string,prefix:string,region:string,public:bool}
     */
    public function describe(): array
    {
        $endpoint = $this->config['endpoint'] !== '' ? $this->config['endpoint'] : "https://s3.{$this->config['region']}.amazonaws.com";
        return [
            'driver' => $this->driver(),
            'endpoint' => (string) (parse_url($endpoint, PHP_URL_HOST) ?: $endpoint),
            'bucket' => $this->config['bucket'],
            'prefix' => $this->config['prefix'],
            'region' => $this->config['region'],
            // 工单附件配了公开访问地址，说明这个桶对外可读（收款码 key 是随机的、不列目录，但知道 key 就能看）
            'public' => $this->config['public_url'] !== '',
        ];
    }

    /**
     * 把图写进桶，返回对象 key。key 是随机的（前缀/年/月/uuid.jpg），不含退款单号、用户等任何信息。
     *
     * @throws RuntimeException 没配 S3，或重试一次后仍写不进去
     */
    public function put(string $bytes, string $mime = 'image/jpeg'): string
    {
        $s3 = $this->s3();
        $key = $s3->newKey($mime === 'image/jpeg' ? 'jpg' : 'bin');
        $this->retry('PUT', fn () => $s3->putContents($key, $bytes, $mime));
        return $key;
    }

    /** @throws RuntimeException 取不到（不存在、网络、凭据） */
    public function get(string $key): string
    {
        $s3 = $this->s3();
        return $this->retry('GET', fn () => $s3->get($key));
    }

    /** 对象不存在也算成功 */
    public function delete(string $key): void
    {
        $s3 = $this->s3();
        $this->retry('DELETE', fn () => $s3->delete($key));
    }

    /**
     * 写一个探针对象、读回来比对、再删掉。检查凭据、桶名、权限（要能读写删）。
     *
     * @throws RuntimeException 哪一步不行就说哪一步
     */
    public function probe(): void
    {
        $payload = 'xboard refund qr storage probe ' . bin2hex(random_bytes(8));
        $key = $this->put($payload, 'text/plain');
        try {
            if ($this->get($key) !== $payload) {
                throw new RuntimeException('写入后读回的内容不一致');
            }
        } finally {
            $this->delete($key);
        }
    }

    private function s3(): S3AttachmentStorage
    {
        if (!$this->usesS3()) {
            throw new RuntimeException('工单附件没有用 S3 存储（后台「工单附件 → 存储」），收款码没有桶可放');
        }
        // public_url 不传给客户端：收款码从不生成直链，一律经后端读
        return $this->s3 ??= new S3AttachmentStorage(['public_url' => ''] + $this->config, $this->http ?? new Client([
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'http_errors' => false,
            'allow_redirects' => false,
        ]));
    }

    /**
     * 网络抖动、5xx 重试一次。凭据错、桶不存在这类 4xx 重试也没用，但区分起来要解析报错，
     * 只多一次请求，统一重试。
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function retry(string $operation, callable $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable $first) {
            Log::warning('[refund-qr] S3 ' . $operation . ' 失败，重试一次', ['error' => mb_substr($first->getMessage(), 0, 300)]);
            usleep(300_000);
            try {
                return $call();
            } catch (\Throwable $second) {
                throw new RuntimeException($second->getMessage(), 0, $second);
            }
        }
    }
}
