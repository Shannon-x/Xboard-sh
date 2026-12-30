<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 订单开通那一刻的记录：开通前的用户状态快照 + 开通后的已用流量基线。
 * 自助退款靠它把账户恢复到下单前，并精确算出「付款之后用了多少流量」，见 App\Services\Refund。
 *
 * @property int $order_id
 * @property int $user_id
 * @property array $before          开通前的用户状态（OrderOpenRecorder::STATE_FIELDS）
 * @property array|null $after      开通后那一刻的用户状态（同上；2026-12-31 起才记）
 * @property int $traffic_baseline  开通后那一刻的 u + d（字节）
 * @property int $reset_log_id      开通后那一刻该用户最大的流量重置记录 id
 * @property int $opened_at
 */
class OrderOpenState extends Model
{
    protected $table = 'v2_order_open_state';
    protected $primaryKey = 'order_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = [
        'order_id' => 'integer',
        'user_id' => 'integer',
        'before' => 'array',
        'after' => 'array',
        'traffic_baseline' => 'integer',
        'reset_log_id' => 'integer',
        'opened_at' => 'integer',
    ];
}
