<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 后台的一次访问明细查询，兼作查询审计记录
 *
 * @property int $id
 * @property int $admin_id
 * @property int $user_id
 * @property string $date_from
 * @property string $date_to
 * @property array<string,mixed>|null $filter
 * @property int $status
 * @property int $files
 * @property int $missing
 * @property int $bytes
 * @property int $rows
 * @property bool $truncated
 * @property array<string,mixed>|null $summary
 * @property string|null $export_key
 * @property string|null $error
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read User|null $admin 发起查询的管理员
 */
class AccessLogQuery extends Model
{
    public const STATUS_PENDING = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE = 2;
    public const STATUS_FAILED = 3;

    protected $table = 'v2_access_log_query';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'admin_id' => 'integer',
        'user_id' => 'integer',
        'filter' => 'array',
        'status' => 'integer',
        'files' => 'integer',
        'missing' => 'integer',
        'bytes' => 'integer',
        'rows' => 'integer',
        'truncated' => 'boolean',
        'summary' => 'array',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
    protected $hidden = ['export_key'];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
