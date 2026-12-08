<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一次自助注销申请（见 AccountDeletionService、docs/account-deletion.md）。
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $email 申请时账号的邮箱（明文）。保留期满清除后为 null
 * @property string $status self::STATUS_*
 * @property int $requested_at
 * @property int $due_at 冷静期结束、自动执行的时间
 * @property int|null $cancelled_at
 * @property int|null $completed_at
 * @property int|null $purge_at 存档保留到什么时候
 * @property int|null $purged_at
 * @property string $verify_method password / email_code
 * @property string|null $request_ip
 * @property string|null $request_ua
 * @property string|null $terms_version
 * @property string|null $reason
 * @property string|null $reason_text
 * @property array|null $freeze_snapshot
 * @property array|null $evidence
 * @property int $forfeited_balance
 * @property int $forfeited_commission
 * @property array|null $meta
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read User|null $user
 */
class AccountDeletion extends Model
{
    public const STATUS_PENDING = 'pending';       // 冷静期：账号停用，用户登录后可以撤回
    public const STATUS_CANCELLED = 'cancelled';   // 用户撤回（终态，套餐已恢复）
    public const STATUS_COMPLETED = 'completed';   // 已注销：账号已匿名化，存档保留中
    public const STATUS_PURGED = 'purged';         // 保留期满：存档与匿名账号都已清除，只剩这行的日期

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_CANCELLED, self::STATUS_COMPLETED, self::STATUS_PURGED];

    public const LABELS = [
        self::STATUS_PENDING => '冷静期',
        self::STATUS_CANCELLED => '已撤回',
        self::STATUS_COMPLETED => '已注销',
        self::STATUS_PURGED => '存档已清除',
    ];

    public const VERIFY_PASSWORD = 'password';
    public const VERIFY_EMAIL_CODE = 'email_code';

    /** 用户申请时可选的原因（文案在前端） */
    public const REASONS = ['not_needed', 'too_expensive', 'quality', 'privacy', 'switching', 'other'];

    protected $table = 'v2_account_deletion';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'user_id' => 'integer',
        'requested_at' => 'integer',
        'due_at' => 'integer',
        'cancelled_at' => 'integer',
        'completed_at' => 'integer',
        'purge_at' => 'integer',
        'purged_at' => 'integer',
        'freeze_snapshot' => 'array',
        'evidence' => 'array',
        'forfeited_balance' => 'integer',
        'forfeited_commission' => 'integer',
        'meta' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** 处理记录：申请、撤回、执行、清除，以及没能自动执行的原因 */
    public function log(string $action, ?string $note = null): void
    {
        $meta = (array) ($this->meta ?? []);
        $meta['timeline'][] = array_filter([
            'at' => time(),
            'action' => $action,
            'note' => $note,
        ], fn ($v) => $v !== null && $v !== '');
        $this->meta = $meta;
    }
}
