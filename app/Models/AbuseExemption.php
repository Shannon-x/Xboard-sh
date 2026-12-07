<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 不再对某用户的某条规则预警（rule 为空 = 全部规则）。主键是 (user_id, rule)，只增删、不改 */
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

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
