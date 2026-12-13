<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * 自助退款单，见 App\Services\Refund\RefundService。
 *
 * 账务模型：申请时立刻把账户恢复到这张订单开通前的状态（套餐停用、用量冻结），申请前的状态存进
 * freeze_snapshot；拒绝 / 用户撤销时照它恢复。完成（已退款）时订单改为已取消、余额抵扣的部分退回余额、
 * 邀请佣金作废或扣回；网关实付的部分由工作人员在网关后台原路退回，本系统不调网关退款接口。
 *
 * @property int $id
 * @property string $refund_no
 * @property int $user_id
 * @property int $order_id
 * @property string $trade_no
 * @property string $status
 * @property int $amount_total
 * @property int $amount_cash
 * @property int $amount_handling
 * @property int $amount_balance
 * @property int|null $payment_id
 * @property string|null $payment_name
 * @property string|null $callback_no
 * @property string|null $api_trade_no
 * @property int $order_type
 * @property string|null $period
 * @property int|null $plan_id
 * @property string|null $plan_name
 * @property int $paid_at
 * @property int $traffic_used
 * @property int $traffic_limit
 * @property int $window_hours
 * @property string|null $reason
 * @property string|null $reason_text
 * @property array|null $freeze_snapshot
 * @property array|null $meta
 * @property array|null $timeline
 * @property int|null $handler_user_id
 * @property int|null $handler_tg_id
 * @property string|null $handler_name
 * @property int|null $claimed_at
 * @property string|null $reject_code
 * @property string|null $reject_reason
 * @property string|null $gateway_refund_no
 * @property int|null $resolved_at
 * @property int|null $cancel_until
 * @property int|null $locked_at
 * @property int $card_version
 * @property int $card_synced_version
 * @property int|null $tg_chat_id
 * @property int|null $tg_message_id
 * @property int|null $reminded_at
 * @property int $remind_count
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read User|null $user
 * @property-read Order|null $order
 */
class RefundRequest extends Model
{
    public const STATUS_PENDING = 'pending';         // 已申请：冷静期内只在后台可见，之后发到群里等支付商退款
    public const STATUS_PROCESSING = 'processing';   // 已认领，正在退款
    public const STATUS_WITHDRAWING = 'withdrawing'; // 商户在后台拒绝了已交给群的单：等支付商在群里确认没退过（期间仍冻结）
    public const STATUS_REFUNDED = 'refunded';       // 已退款（终态）
    public const STATUS_REJECTED = 'rejected';       // 已拒绝（终态，套餐已恢复）。支付商在群里退回的也是它（meta.bounce 记着是谁）
    public const STATUS_CANCELLED = 'cancelled';     // 用户撤销（终态，套餐已恢复）

    public const STATUSES = [
        self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_WITHDRAWING,
        self::STATUS_REFUNDED, self::STATUS_REJECTED, self::STATUS_CANCELLED,
    ];

    /** 还在走流程的状态：期间账户处于冻结，用户不能下新单 */
    public const OPEN = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_WITHDRAWING];

    /**
     * 这些状态下网关上出现退款属于官方流程，不能按「用户绕过我们退款」封号。
     * 撤回待确认也算：支付商可能在撤回之前就已经照卡片退了。
     */
    public const OFFICIAL = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_WITHDRAWING, self::STATUS_REFUNDED];

    public const LABELS = [
        self::STATUS_PENDING => '待处理',
        self::STATUS_PROCESSING => '处理中',
        self::STATUS_WITHDRAWING => '撤回待确认',
        self::STATUS_REFUNDED => '已退款',
        self::STATUS_REJECTED => '已拒绝',
        self::STATUS_CANCELLED => '已撤销',
    ];

    /** 用户申请时可选的原因（文案在前端 / 机器人里） */
    public const REASONS = ['not_working', 'too_slow', 'wrong_plan', 'no_longer_needed', 'other'];

    /** 工作人员拒绝时的预设理由；custom = 自己写 */
    public const REJECT_CODES = [
        'traffic_exceeded' => '已用流量超过退款条件',
        'abuse' => '账户存在异常使用，不符合退款条件',
        'duplicate' => '重复申请',
        'not_eligible' => '订单不符合退款条件',
        self::REJECT_QR_INVALID => '您上传的不是收款码（比如付款记录或账单截图），支付渠道没法按它给您转账',
        'custom' => '',
    ];

    /**
     * 收款码无效：用户传的不是收款码（多是付款记录、账单截图），支付商没法转账。
     * 用它拒绝的单不算「拒绝过」：用户可以在订单页重新申请、重新上传，
     * 但仍要在原来的时间窗内（付款后 48 小时，见 resubmitUntil），不另外放宽。
     */
    public const REJECT_QR_INVALID = 'qr_invalid';

    /**
     * 群里退回时自己写的理由：支付商（或群里别的处理人员）这笔退不了，在卡片上点「退回」写明为什么。
     * 只从机器人进来（RefundService::bounce），后台拒绝时没有这一项。
     */
    public const REJECT_BOUNCED = 'bounced';

    /**
     * 群里点「退回」时可选的理由 => 给用户看的文案；bounced = 自己写（必填）。
     * 群里退回的都是「这笔钱打不出去」，用户换一张收款码就能再申请，所以这几个理由都在 RESUBMIT_CODES 里。
     */
    public const BOUNCE_CODES = [
        self::REJECT_QR_INVALID => self::REJECT_CODES[self::REJECT_QR_INVALID],
        'qr_unpayable' => '支付渠道按您上传的收款码转账没有成功（收款码可能已经失效，或收款账户暂时收不了款）',
        self::REJECT_BOUNCED => '',
    ];

    /** 拒绝后允许用户就同一张订单重新申请的理由（后台的「收款码无效」，以及群里退回的全部理由） */
    public const RESUBMIT_CODES = [self::REJECT_QR_INVALID, 'qr_unpayable', self::REJECT_BOUNCED];

    /** 后台拒绝时可以改写预设文案的理由（custom 本来就是自己写）：收款码无效时常要说清楚传的是什么图 */
    public const EDITABLE_REJECT_CODES = [self::REJECT_QR_INVALID];

    /** 后台选项上的短名字；没列的直接用预设文案（本来就短） */
    public const REJECT_LABELS = [self::REJECT_QR_INVALID => '收款码无效（传的不是收款码，用户可重新申请）'];

    protected $table = 'v2_refund_request';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'user_id' => 'integer',
        'order_id' => 'integer',
        'amount_total' => 'integer',
        'amount_cash' => 'integer',
        'amount_handling' => 'integer',
        'amount_balance' => 'integer',
        'payment_id' => 'integer',
        'order_type' => 'integer',
        'plan_id' => 'integer',
        'paid_at' => 'integer',
        'traffic_used' => 'integer',
        'traffic_limit' => 'integer',
        'window_hours' => 'integer',
        'freeze_snapshot' => 'array',
        'meta' => 'array',
        'timeline' => 'array',
        'handler_user_id' => 'integer',
        'handler_tg_id' => 'integer',
        'claimed_at' => 'integer',
        'resolved_at' => 'integer',
        'cancel_until' => 'integer',
        'locked_at' => 'integer',
        'card_version' => 'integer',
        'card_synced_version' => 'integer',
        'tg_chat_id' => 'integer',
        'tg_message_id' => 'integer',
        'reminded_at' => 'integer',
        'remind_count' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** 用户申请时上传的收款码 */
    public function qr(): HasOne
    {
        return $this->hasOne(RefundQr::class, 'refund_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /**
     * 撤销通道是否已关闭：冷静期过了（cancel_until），或者在那之前就被认领 / 交给了群（locked_at）。
     * 只有关闭之后才允许「确认已退款」，所以不会出现钱退了、用户又撤销把套餐拿回去。
     * 判断要在锁住这一行之后做（RefundService 里都是这样），撤销和退款才分得出先后。
     */
    public function isLocked(): bool
    {
        return $this->locked_at !== null || time() >= (int) $this->cancel_until;
    }

    /** 这张单被拒绝了、但拒绝理由允许用户就同一张订单重新申请（收款码无效、支付商在群里退回） */
    public function allowsResubmit(): bool
    {
        return $this->status === self::STATUS_REJECTED && in_array($this->reject_code, self::RESUBMIT_CODES, true);
    }

    /**
     * 允许重新申请时，重新申请的截止时间：和第一次申请同一个时间窗（付款时间 + 时间窗），不因被拒绝而延长；
     * 管理员用 refund:extend 给这张订单延期过的，按延期后的时间（见 RefundEligibility::deadlineFor）。
     * 不允许重新申请的返回 null；返回的时间可能已经过了（那就不能再申请了）。
     */
    public function resubmitUntil(int $windowSeconds): ?int
    {
        if (!$this->allowsResubmit() || (int) $this->paid_at <= 0) {
            return null;
        }
        return max((int) $this->paid_at + $windowSeconds, $this->orderExtendedUntil());
    }

    /** 订单上管理员放宽的申请截止时间（refund:extend），没延期是 0 */
    public function orderExtendedUntil(): int
    {
        return (int) (Order::whereKey($this->order_id)->value('refund_extended_until') ?? 0);
    }

    /** 用户现在还能不能自己撤销 */
    public function canCancel(): bool
    {
        return $this->status === self::STATUS_PENDING && !$this->isLocked();
    }

    /**
     * 群里（支付商）看得到的单：有网关实付要原路退回，并且已经正式交出去（locked_at 是在锁行之后写的，
     * 不单看时间：卡在最后一秒的撤销先拿到锁的话，这张单就不会再交给群）。
     * 纯余额支付的单没有支付商的事，只在后台处理；冷静期里的单还可能被用户撤销，不能让支付商看到。
     */
    public function scopeForGroup(Builder $query): Builder
    {
        return $query->where('amount_cash', '>', 0)->whereNotNull('locked_at');
    }

    public function visibleToGroup(): bool
    {
        return (int) $this->amount_cash > 0 && $this->locked_at !== null;
    }

    /** 这张单是不是在群里被退回的（不是商户在后台拒绝的）：卡片上可以把理由写出来，那本来就是群里的人写的 */
    public function bouncedInGroup(): bool
    {
        return $this->status === self::STATUS_REJECTED && is_array(((array) ($this->meta ?? []))['bounce'] ?? null);
    }

    /** 该用户有没有还在处理中的退款单（期间不能下新单） */
    public static function hasOpenFor(int $userId): bool
    {
        return self::where('user_id', $userId)->whereIn('status', self::OPEN)->exists();
    }

    /** 这张订单有没有走官方退款流程（进行中或已完成）：网关上的退款不该触发封号 */
    public static function isOfficialFor(int $orderId): bool
    {
        return self::where('order_id', $orderId)->whereIn('status', self::OFFICIAL)->exists();
    }

    /** 往时间线上记一笔（不保存，由调用方 save） */
    public function log(string $action, ?string $actor = null, ?string $note = null): void
    {
        $timeline = (array) ($this->timeline ?? []);
        $timeline[] = array_filter([
            'at' => time(),
            'action' => $action,
            'actor' => $actor,
            'note' => $note,
        ], fn ($v) => $v !== null && $v !== '');
        $this->timeline = $timeline;
    }

    /** 卡片内容变了：版本加一，机器人下一轮同步时会编辑群里的消息 */
    public function touchCard(): void
    {
        $this->card_version = (int) $this->card_version + 1;
    }
}
