<?php

namespace App\Models;

use App\Services\Refund\RefundQrImage;
use App\Services\Refund\RefundQrStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * 用户申请退款时上传的支付宝 / 微信收款码（一张退款单一张），随卡片发到支付商的群里。
 * 入库前已由 RefundQrImage 重新编码成 JPEG。
 *
 * 图本身放在私有 S3 桶里（object_key，见 RefundQrStorage）；没配 S3 时、或还没跑
 * `refund:qr-storage --migrate` 的老记录，图是 data 里的 base64。
 * 退款结束过了保留期由 refund:prune-qr 删图（purged_at），这一行留着当记录。
 *
 * @property int $refund_id
 * @property string $mime
 * @property int $width
 * @property int $height
 * @property int $bytes
 * @property string|null $data
 * @property string|null $object_key
 * @property int $created_at
 * @property int|null $purged_at
 */
class RefundQr extends Model
{
    protected $table = 'v2_refund_qr';
    protected $primaryKey = 'refund_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];
    protected $hidden = ['data'];
    protected $casts = [
        'refund_id' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'bytes' => 'integer',
        'created_at' => 'integer',
        'purged_at' => 'integer',
    ];

    /**
     * @param string|null $objectKey 已经写进桶的对象 key（RefundQrStorage::put）；null 表示存库里
     */
    public static function store(int $refundId, RefundQrImage $image, ?string $objectKey = null): self
    {
        return self::create([
            'refund_id' => $refundId,
            'mime' => $image->mime,
            'width' => $image->width,
            'height' => $image->height,
            'bytes' => strlen($image->bytes),
            'object_key' => $objectKey,
            'data' => $objectKey === null ? base64_encode($image->bytes) : null,
            'created_at' => time(),
        ]);
    }

    /** 图还在（没按保留期删掉）的 */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->whereNull('purged_at');
    }

    public static function availableFor(int $refundId): bool
    {
        return self::whereKey($refundId)->available()->exists();
    }

    public function isPurged(): bool
    {
        return $this->purged_at !== null;
    }

    public function inObjectStorage(): bool
    {
        return $this->object_key !== null && $this->object_key !== '';
    }

    /**
     * 图的原始字节。
     *
     * @throws RuntimeException 已删除，或桶里取不到（网络、凭据、对象丢了）
     */
    public function binary(?RefundQrStorage $storage = null): string
    {
        if ($this->isPurged()) {
            throw new RuntimeException('收款码已按保留期删除');
        }
        if ($this->inObjectStorage()) {
            return ($storage ?? RefundQrStorage::make())->get((string) $this->object_key);
        }
        $binary = base64_decode((string) $this->data, true);
        if ($binary === false || $binary === '') {
            throw new RuntimeException('收款码数据损坏');
        }
        return $binary;
    }

    /** @throws RuntimeException 同 binary() */
    public function dataUrl(?RefundQrStorage $storage = null): string
    {
        return 'data:' . $this->mime . ';base64,' . base64_encode($this->binary($storage));
    }

    /**
     * 删图：先删桶里的对象（删不掉就抛出去，下次再删），再清掉库里的 base64、记下删除时间。
     */
    public function purge(int $now, ?RefundQrStorage $storage = null): void
    {
        if ($this->isPurged()) {
            return;
        }
        if ($this->inObjectStorage()) {
            ($storage ?? RefundQrStorage::make())->delete((string) $this->object_key);
        }
        $this->data = null;
        $this->purged_at = $now;
        $this->save();
    }
}
