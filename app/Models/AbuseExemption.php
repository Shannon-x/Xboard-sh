<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 不再对某用户的某条规则预警（rule 为空 = 全部规则）。主键是 (user_id, rule)，只增删、不改
 *
 * @property int $user_id
 * @property string $rule
 * @property int $admin_id
 * @property string|null $note
 * @property int $created_at
 *
 * @property-read User|null $user 被豁免的用户
 * @property-read User|null $admin 加这条豁免的管理员
 */
class AbuseExemption extends Model
{
    protected $table = 'v2_abuse_exemption';
    public $timestamps = false;
    public $incrementing = false;
    protected $primaryKey = null;
    protected $guarded = [];
    protected $casts = [
        'user_id' => 'integer',
        'admin_id' => 'integer',
        'created_at' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
