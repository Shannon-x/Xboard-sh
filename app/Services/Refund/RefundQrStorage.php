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
 * 照旧把 base64 存在库里。读图一律经后端：后台详情拿 data URL，机器人拿原始字节，都不给桶的直链。
 *
 * **进桶前先加密**（AES-256-GCM，钥匙由 .env 的 APP_KEY 派生，附加数据绑定对象 key）：附件桶是公开的，
 * 桶里只放密文，拿到地址也只能下到乱码；密钥和 key 都在数据库里，库泄露了也缺 APP_KEY 解不开。
 * 代价是 APP_KEY 换了以后桶里的老收款码就解不开了（它们最多留到退款结束后 30 天）。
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
    /** 密文格式：MAGIC(4) + nonce(12) + tag(16) + 密文 */
    private const MAGIC = 'XQR1';
    private const CIPHER = 'aes-256-gcm';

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
     * 把图加密后写进桶，返回对象 key。key 是随机的（前缀/年/月/uuid.enc），不含退款单号、用户等任何信息。
     *
     * @throws RuntimeException 没配 S3，或重试一次后仍写不进去
     */
    public function put(string $bytes): string
    {
        $s3 = $this->s3();
        $key = $s3->newKey('enc');
        $sealed = self::seal($bytes, $key);
        $this->retry('PUT', fn () => $s3->putContents($key, $sealed, 'application/octet-stream'));
        return $key;
    }

    /**
     * 取回并解密。
     *
     * @throws RuntimeException 取不到（不存在、网络、凭据），或解不开（被改过、APP_KEY 换过）
     */
    public function get(string $key): string
    {
        $s3 = $this->s3();
        return self::open($this->retry('GET', fn () => $s3->get($key)), $key);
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
        $key = $this->put($payload);
        try {
            if ($this->get($key) !== $payload) {
                throw new RuntimeException('写入后读回的内容不一致');
            }
        } finally {
            $this->delete($key);
        }
    }

    private static function seal(string $plain, string $objectKey): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, self::dataKey((string) app('encrypter')->getKey()), OPENSSL_RAW_DATA, $nonce, $tag, self::aad($objectKey), 16);
        if ($cipher === false || strlen($tag) !== 16) {
            throw new RuntimeException('收款码加密失败');
        }
        return self::MAGIC . $nonce . $tag . $cipher;
    }

    private static function open(string $sealed, string $objectKey): string
    {
        if (strlen($sealed) < 32 || !str_starts_with($sealed, self::MAGIC)) {
            throw new RuntimeException('桶里的这个对象不是面板加密过的收款码');
        }
        $nonce = substr($sealed, 4, 12);
        $tag = substr($sealed, 16, 16);
        $cipher = substr($sealed, 32);
        foreach (app('encrypter')->getAllKeys() as $appKey) {
            $plain = openssl_decrypt($cipher, self::CIPHER, self::dataKey((string) $appKey), OPENSSL_RAW_DATA, $nonce, $tag, self::aad($objectKey));
            if ($plain !== false) {
                return $plain;
            }
        }
        throw new RuntimeException('收款码解不开（对象被改过，或面板的 APP_KEY 换过）');
    }

    /** 不直接拿 APP_KEY 当钥匙：派生一把只给收款码用的 */
    private static function dataKey(string $appKey): string
    {
        return hash_hmac('sha256', 'xboard refund-qr v1', $appKey, true);
    }

    /** 密文绑定对象 key：把别的对象挪到这个 key 下解不开 */
    private static function aad(string $objectKey): string
    {
        return 'refund-qr:' . $objectKey;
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
