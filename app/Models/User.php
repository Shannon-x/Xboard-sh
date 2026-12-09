<?php

namespace App\Models;

use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\User
 *
 * @property int $id 用户ID
 * @property string $email 邮箱
 * @property string $password 密码
 * @property string|null $password_algo 加密方式
 * @property string|null $password_salt 加密盐
 * @property string $token 邀请码
 * @property string $uuid
 * @property int|null $invite_user_id 邀请人
 * @property int|null $plan_id 订阅ID
 * @property int|null $group_id 权限组ID
 * @property int|null $transfer_enable 流量(KB)
 * @property int|null $speed_limit 限速Mbps
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $banned 是否封禁
 * @property int|null $remind_expire 到期提醒
 * @property int|null $remind_traffic 流量提醒
 * @property int|null $expired_at 过期时间
 * @property int|null $balance 余额
 * @property int|null $commission_balance 佣金余额
 * @property float $commission_rate 返佣比例
 * @property int|null $commission_type 返佣类型
 * @property int|null $device_limit 设备限制数量
 * @property int|null $discount 折扣
 * @property int|null $last_login_at 最后登录时间
 * @property int|null $parent_id 父账户ID
 * @property int|null $is_admin 是否管理员
 * @property int|null $next_reset_at 下次流量重置时间
 * @property int|null $last_reset_at 上次流量重置时间
 * @property int|null $telegram_id Telegram ID
 * @property int $reset_count 流量重置次数
 * @property int $created_at
 * @property int $updated_at
 * @property bool $commission_auto_check 是否自动计算佣金
 * @property int|null $deletion_due_at 注销冷静期：预定执行注销的时间（见 AccountDeletionService）
 * @property int|null $account_deleted_at 已自助注销（匿名化）的时间
 *
 * @property-read User|null $invite_user 邀请人信息
 * @property-read \App\Models\Plan|null $plan 用户订阅计划
 * @property-read ServerGroup|null $group 权限组
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InviteCode> $codes 邀请码列表
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Order> $orders 订单列表
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StatUser> $stat 统计信息
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Ticket> $tickets 工单列表
 * @property-read \Illuminate\Database\Eloquent\Collection<int, TrafficResetLog> $trafficResetLogs 流量重置记录
 * @property-read User|null $parent 父账户
 * @property-read string $subscribe_url 订阅链接（动态生成）
 */
class User extends Authenticatable
{
    use HasApiTokens;
    protected $table = 'v2_user';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'plan_options' => 'array',
        'admin_group_ids' => 'array',
        'subscribe_prefs' => 'array',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'banned' => 'boolean',
        'is_admin' => 'boolean',
        'is_staff' => 'boolean',
        'remind_expire' => 'boolean',
        'remind_traffic' => 'boolean',
        'commission_auto_check' => 'boolean',
        'commission_rate' => 'float',
        'next_reset_at' => 'timestamp',
        'last_reset_at' => 'timestamp',
        'deletion_due_at' => 'integer',
        'account_deleted_at' => 'integer',
    ];
    protected $hidden = ['password'];

    public const COMMISSION_TYPE_SYSTEM = 0;
    public const COMMISSION_TYPE_PERIOD = 1;
    public const COMMISSION_TYPE_ONETIME = 2;
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower(trim($value)),
        );
    }

    /**
     * 按邮箱查询（大小写不敏感，兼容所有数据库）
     */
    public function scopeByEmail(Builder $query, string $email): Builder
    {
        return $query->where('email', strtolower(trim($email)));
    }

    /**
     * 按邮箱精确查找用户：数据库查询只用来缩小范围，最终以字节完全一致为准，
     * 避免不同数据库排序规则（大小写、重音等）带来的匹配差异。
     */
    public static function findByExactEmail(string $email): ?self
    {
        $normalized = strtolower(trim($email));
        foreach (static::byEmail($normalized)->get() as $candidate) {
            if (hash_equals(strtolower((string) $candidate->email), $normalized)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * 是否存在排序规则下匹配、但字节不一致的已有账号邮箱。
     */
    public static function hasCollationVariantEmail(string $email): bool
    {
        $normalized = strtolower(trim($email));
        foreach (static::byEmail($normalized)->get(['id', 'email']) as $candidate) {
            if (!hash_equals(strtolower((string) $candidate->email), $normalized)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 新地址（注册 / 发注册验证码）只收可打印 ASCII 邮箱。换邮箱用 FILTER_VALIDATE_EMAIL，本来就只收 ASCII，
     * 这里让注册与之一致；ASCII 地址在常见排序规则下除大小写外不会和别的地址相同。
     */
    public static function isAsciiEmail(string $email): bool
    {
        return preg_match('/^[\x21-\x7E]+$/', $email) === 1;
    }

    // 获取邀请人信息
    public function invite_user(): BelongsTo
    {
        return $this->belongsTo(self::class, 'invite_user_id', 'id');
    }

    /**
     * 获取用户订阅计划
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class, 'group_id', 'id');
    }

    /**
     * 此刻生效的增值节点组（不含基础组）：套餐实时包含 ∪ 客户已购 optional ∪ 管理员手动授予。
     *
     * 「套餐包含」按 plan_id 查 60 秒缓存表（PlanObserver 保存即失效），管理员改套餐
     * 立刻影响全部订阅者；已购与手动授予是用户自己的字段。三者都空 = 旧用户或套餐
     * 未配置增值组，返回空数组，可见节点与本功能上线前一致。
     */
    public function addonGroupIds(): array
    {
        return \App\Services\PlanCustomizationService::effectiveAddonGroupIds(
            $this->plan_id ? (int) $this->plan_id : null, $this->plan_options, $this->admin_group_ids
        );
    }

    /** 客户勾选并付费的 optional 增值组（plan_options.addon_groups）。 */
    public function purchasedAddonGroupIds(): array
    {
        $ids = $this->plan_options['addon_groups'] ?? [];
        return is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
    }

    /** 管理员手动授予的增值组。 */
    public function adminGroupIds(): array
    {
        $ids = $this->admin_group_ids ?? [];
        return is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric')))) : [];
    }

    /** 基础组 + 已生效增值组。空数组表示用户当前不属于任何组。 */
    public function effectiveGroupIds(): array
    {
        $ids = $this->addonGroupIds();
        if ($this->group_id) {
            array_unshift($ids, (int) $this->group_id);
        }
        return array_values(array_unique($ids));
    }

    // 获取用户邀请码列表
    public function codes(): HasMany
    {
        return $this->hasMany(InviteCode::class, 'user_id', 'id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'user_id', 'id');
    }

    public function stat(): HasMany
    {
        return $this->hasMany(StatUser::class, 'user_id', 'id');
    }

    // 关联工单列表
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'user_id', 'id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'id');
    }

    /**
     * 关联流量重置记录
     */
    public function trafficResetLogs(): HasMany
    {
        return $this->hasMany(TrafficResetLog::class, 'user_id', 'id');
    }

    /**
     * 检查用户是否处于活跃状态
     */
    public function isActive(): bool
    {
        return !$this->banned && 
               ($this->expired_at === null || $this->expired_at > time()) &&
               $this->plan_id !== null;
    }

    /** 
     * 检查用户是否可用节点流量且充足
     */
    public function isAvailable(): bool
    {     
        return $this->isActive() && $this->getRemainingTraffic() > 0;   
    }

    /**
     * 检查是否需要重置流量
     */
    public function shouldResetTraffic(): bool
    {
        return $this->isActive() &&
               $this->next_reset_at !== null &&
               $this->next_reset_at <= time();
    }

    /**
     * 获取总使用流量
     */
    public function getTotalUsedTraffic(): int
    {
        return ($this->u ?? 0) + ($this->d ?? 0);
    }

    /**
     * 获取剩余流量
     */
    public function getRemainingTraffic(): int
    {
        $used = $this->getTotalUsedTraffic();
        $total = $this->transfer_enable ?? 0;
        return max(0, $total - $used);
    }

    /**
     * 获取流量使用百分比
     */
    public function getTrafficUsagePercentage(): float
    {
        $total = $this->transfer_enable ?? 0;
        if ($total <= 0) {
            return 0;
        }
        
        $used = $this->getTotalUsedTraffic();
        return min(100, ($used / $total) * 100);
    }
}
