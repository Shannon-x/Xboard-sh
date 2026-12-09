<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一条滥用预警：一个用户、一条规则、一天最多一行。见 App\Services\Abuse
 *
 * @property int $id
 * @property int $user_id
 * @property string $rule
 * @property string $dt 面板时区的日期
 * @property string $metric
 * @property int $value
 * @property int $threshold
 * @property int $hits
 * @property array<string,mixed>|null $detail
 * @property int $status
 * @property int $first_at
 * @property int $last_at
 * @property int|null $notified_at
 * @property int|null $handled_by
 * @property int|null $handled_at
 * @property string|null $note
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read User|null $user 被预警的用户
 * @property-read User|null $handler 处理这条预警的管理员
 */
class AbuseAlert extends Model
{
    public const STATUS_NEW = 0;
    public const STATUS_HANDLED = 1;
    public const STATUS_FALSE_ALARM = 2;

    protected $table = 'v2_abuse_alert';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'user_id' => 'integer',
        'value' => 'integer',
        'threshold' => 'integer',
        'hits' => 'integer',
        'detail' => 'array',
        'status' => 'integer',
        'first_at' => 'integer',
        'last_at' => 'integer',
        'notified_at' => 'integer',
        'handled_by' => 'integer',
        'handled_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
