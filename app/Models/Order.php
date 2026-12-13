<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\Order
 *
 * @property int $id
 * @property int $user_id
 * @property int $plan_id
 * @property int|null $payment_id
 * @property string $period
 * @property string $trade_no
 * @property int $total_amount
 * @property int|null $handling_amount
 * @property int|null $balance_amount
 * @property int|null $refund_amount
 * @property int|null $surplus_amount
 * @property int $type
 * @property int $status
 * @property array|null $surplus_order_ids
 * @property int|null $coupon_id
 * @property int $created_at
 * @property int $updated_at
 * @property int|null $commission_status
 * @property int|null $invite_user_id
 * @property int|null $actual_commission_balance
 * @property int|null $commission_rate
 * @property int|null $commission_auto_check
 * @property int|null $commission_balance
 * @property int|null $discount_amount
 * @property int|null $paid_at
 * @property string|null $callback_no
 *
 * @property-read Plan $plan
 * @property-read Payment|null $payment
 * @property-read User $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CommissionLog> $commission_log
 */
class Order extends Model
{
    protected $table = 'v2_order';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'plan_snapshot' => 'array',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'surplus_order_ids' => 'array',
        // 管理员给这张订单放宽的自助退款截止时间（refund:extend），为空就是没延期
        'refund_extended_until' => 'integer',
        // 所有金钱字段都是"分"单位的整数。补全 cast 让读写两端统一：
        // ① 从 DB 取出来始终是 int（驱动有时给 string），前端 JSON 类型稳定；
        // ② 写入时把 string '30' 整数化，避免 admin 前端 form 误传字符串/小数把列写花。
        // 不影响 JSON 字段名/字段数量，对前端透明。
        'total_amount'              => 'integer',
        'handling_amount'           => 'integer',
        'balance_amount'            => 'integer',
        'refund_amount'             => 'integer',
        'surplus_amount'            => 'integer',
        'discount_amount'           => 'integer',
        'commission_balance'        => 'integer',
        'actual_commission_balance' => 'integer',
    ];

    const STATUS_PENDING = 0; // 待支付
    const STATUS_PROCESSING = 1; // 开通中
    const STATUS_CANCELLED = 2; // 已取消
    const STATUS_COMPLETED = 3; // 已完成
    const STATUS_DISCOUNTED = 4; // 已折抵

    public static $statusMap = [
        self::STATUS_PENDING => '待支付',
        self::STATUS_PROCESSING => '开通中',
        self::STATUS_CANCELLED => '已取消',
        self::STATUS_COMPLETED => '已完成',
        self::STATUS_DISCOUNTED => '已折抵',
    ];

    /**
     * 「已折抵」订单也计佣的起点（按订单 created_at，2026-10-29 00:00 +08:00）。
     *
     * 被邀请人在佣金确认期内换套餐，原订单会被 OrderService 标成已折抵（status=4 只有这一个来源，
     * 退款不会走到这里）。以前结算只认已完成（status=3）：这类订单的佣金永远停在待确认，邀请页
     * 「确认中」的金额也随之消失；而同样的钱晚几天换套餐就照常发放。起点之前的存量折抵单暂不自动
     * 补发，由运营逐单处理；要整体补发，把站点设置 commission_discounted_since 设成 0。
     */
    const COMMISSION_DISCOUNTED_SINCE = 1793203200;

    const TYPE_NEW_PURCHASE = 1; // 新购
    const TYPE_RENEWAL = 2; // 续费
    const TYPE_UPGRADE = 3; // 套餐变更
    const TYPE_RESET_TRAFFIC = 4; //流量重置包
    const TYPE_TRAFFIC_TOPUP = 5; // 流量加购包（本周期内追加流量，按 GB 计价）
    public static $typeMap = [
        self::TYPE_NEW_PURCHASE => '新购',
        self::TYPE_RENEWAL => '续费',
        self::TYPE_UPGRADE => '套餐变更',
        self::TYPE_RESET_TRAFFIC => '流量重置',
        self::TYPE_TRAFFIC_TOPUP => '流量加购',
    ];

    public static function commissionDiscountedSince(): int
    {
        return (int) admin_setting('commission_discounted_since', self::COMMISSION_DISCOUNTED_SINCE);
    }

    /**
     * 计佣口径下「已付款、未退款」的订单：已完成，或起点之后创建的已折抵。
     * 先 whereIn 两个状态，让 idx_order_commission_scan(commission_status, status, …) 仍能按状态范围扫描。
     */
    public function scopeCommissionSettleable(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_COMPLETED, self::STATUS_DISCOUNTED])
            ->where(fn (Builder $q) => $q->where('status', self::STATUS_COMPLETED)
                ->orWhere('created_at', '>=', self::commissionDiscountedSince()));
    }

    public function isCommissionSettleable(): bool
    {
        return (int) $this->status === self::STATUS_COMPLETED
            || ((int) $this->status === self::STATUS_DISCOUNTED && (int) $this->created_at >= self::commissionDiscountedSince());
    }

    /**
     * 获取与订单关联的支付方式
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id', 'id');
    }

    /**
     * 获取与订单关联的用户
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * 获取邀请人
     */
    public function invite_user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invite_user_id', 'id');
    }

    /**
     * 获取与订单关联的套餐
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    /**
     * 获取与订单关联的佣金记录
     */
    public function commission_log(): HasMany
    {
        return $this->hasMany(CommissionLog::class, 'trade_no', 'trade_no');
    }
}
