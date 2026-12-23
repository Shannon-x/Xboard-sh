<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一次封禁一行，lifted_at 为空的是还在生效的那一次。见 App\Services\Ban 与 docs/ban-appeal.md
 *
 * @property int $id
 * @property int $user_id
 * @property string $source
 * @property string $reason_code
 * @property string|null $reason 给用户看的补充说明
 * @property string|null $note 内部备注，用户看不到
 * @property int|null $operator_id
 * @property int|null $banned_at 空 = 有记录之前封的，时间不明
 * @property int|null $notified_at
 * @property bool $allow_appeal
 * @property int $appeal_count
 * @property int|null $appeal_ticket_id
 * @property string|null $appeal_state
 * @property int|null $appeal_at
 * @property int|null $appeal_decided_at
 * @property int|null $appeal_decided_by
 * @property int|null $lifted_at
 * @property int|null $lifted_by
 * @property string|null $lift_message
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read User|null $user
 * @property-read User|null $operator
 * @property-read User|null $lifter
 * @property-read Ticket|null $appealTicket
 *
 * @method static Builder<static> active()
 */
class UserBan extends Model
{
    /** 管理员在后台封的 */
    public const SOURCE_ADMIN = 'admin';
    /** 付款异常自动封的（PaymentEnforcement），满 180 天自动删号 */
    public const SOURCE_PAYMENT = 'payment';
    /** 有封禁记录之前就封着的，或者直接改库封的 */
    public const SOURCE_LEGACY = 'legacy';

    public const SOURCES = [
        self::SOURCE_ADMIN => '管理员封禁',
        self::SOURCE_PAYMENT => '付款异常自动封禁',
        self::SOURCE_LEGACY => '早期封禁（无记录）',
    ];

    public const APPEAL_PENDING = 'pending';
    public const APPEAL_REJECTED = 'rejected';
    public const APPEAL_APPROVED = 'approved';
    /** 只在 appealState() 里出现：工单关了但没有给出结论（管理员直接关单，或用户太久没回复自动关闭） */
    public const APPEAL_CLOSED = 'closed';

    protected $table = 'v2_user_ban';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'user_id' => 'integer',
        'operator_id' => 'integer',
        'banned_at' => 'integer',
        'notified_at' => 'integer',
        'allow_appeal' => 'boolean',
        'appeal_count' => 'integer',
        'appeal_ticket_id' => 'integer',
        'appeal_at' => 'integer',
        'appeal_decided_at' => 'integer',
        'appeal_decided_by' => 'integer',
        'lifted_at' => 'integer',
        'lifted_by' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function lifter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by');
    }

    public function appealTicket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'appeal_ticket_id');
    }

    /** 还在生效的封禁 */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('lifted_at');
    }

    /** 这个用户当前生效的封禁记录 */
    public static function activeFor(int $userId): ?self
    {
        return self::query()->active()->where('user_id', $userId)->orderByDesc('id')->first();
    }

    /** 申诉工单还开着：等管理员处理，或管理员在等用户补充 */
    public function hasOpenAppeal(): bool
    {
        return $this->appealTicket !== null && (int) $this->appealTicket->status === Ticket::STATUS_OPENING;
    }

    /**
     * 申诉进行到哪一步，以工单为准：管理员驳回后又在工单里回复（工单会重新打开），就还是处理中。
     */
    public function appealState(): ?string
    {
        if ($this->appeal_ticket_id === null) {
            return null;
        }
        if ($this->hasOpenAppeal()) {
            return self::APPEAL_PENDING;
        }
        return in_array($this->appeal_state, [self::APPEAL_REJECTED, self::APPEAL_APPROVED], true)
            ? $this->appeal_state
            : self::APPEAL_CLOSED;
    }
}
