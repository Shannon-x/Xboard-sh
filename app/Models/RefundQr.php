<?php

namespace App\Models;

use App\Services\Refund\RefundQrImage;
use Illuminate\Database\Eloquent\Model;

/**
 * 用户申请退款时上传的支付宝 / 微信收款码（一张退款单一张），随卡片发到支付商的群里。
 * 入库前已由 RefundQrImage 重新编码成 JPEG，data 是 base64。
 *
 * @property int $refund_id
 * @property string $mime
 * @property int $width
 * @property int $height
 * @property int $bytes
 * @property string $data
 * @property int $created_at
 */
class RefundQr extends Model
{
    protected $table = 'v2_refund_qr';
    protected $primaryKey = 'refund_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = [
        'refund_id' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'bytes' => 'integer',
        'created_at' => 'integer',
    ];

    public static function store(int $refundId, RefundQrImage $image): self
    {
        return self::create([
            'refund_id' => $refundId,
            'mime' => $image->mime,
            'width' => $image->width,
            'height' => $image->height,
            'bytes' => strlen($image->bytes),
            'data' => base64_encode($image->bytes),
            'created_at' => time(),
        ]);
    }

    public function binary(): string
    {
        return (string) base64_decode($this->data, true);
    }

    public function dataUrl(): string
    {
        return 'data:' . $this->mime . ';base64,' . $this->data;
    }
}
