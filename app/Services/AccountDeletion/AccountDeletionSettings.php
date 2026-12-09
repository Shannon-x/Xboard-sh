<?php

namespace App\Services\AccountDeletion;

/**
 * 自助注销的设置（存于 v2_settings，后台「账号注销」页改这里）。
 *
 * 功能默认关闭：后端先上线、用户前端和服务条款跟上之后再打开。
 */
final class AccountDeletionSettings
{
    /** 冷静期：申请后多少天自动执行。期间账号停用，用户登录可以撤回 */
    public const DEFAULT_COOLING_DAYS = 7;
    /** 存档保留期：注销执行后原邮箱、订单、流水等证据保留多久，到期自动清除（默认 3 年） */
    public const DEFAULT_RETENTION_DAYS = 1095;

    public const RULES = [
        'account_deletion_enable' => 'nullable|boolean',
        'account_deletion_cooling_days' => 'nullable|integer|min:0|max:90',
        'account_deletion_retention_days' => 'nullable|integer|min:30|max:3650',
        'account_deletion_rejoin_no_newbie' => 'nullable|boolean',
    ];

    public function __construct(
        public readonly bool $enabled,
        public readonly int $coolingDays,
        public readonly int $retentionDays,
        /** 用同一邮箱重新注册的账号不享受新人福利（试用、被邀请人首单折扣、新人礼品卡、限次优惠券 / 自助退款次数合并计算） */
        public readonly bool $rejoinNoNewbie,
    ) {
    }

    public static function fromSettings(): self
    {
        return new self(
            enabled: (bool) (int) admin_setting('account_deletion_enable', 0),
            coolingDays: max(0, min(90, (int) admin_setting('account_deletion_cooling_days', self::DEFAULT_COOLING_DAYS))),
            retentionDays: max(30, min(3650, (int) admin_setting('account_deletion_retention_days', self::DEFAULT_RETENTION_DAYS))),
            rejoinNoNewbie: (bool) (int) admin_setting('account_deletion_rejoin_no_newbie', 1),
        );
    }

    public function coolingSeconds(): int
    {
        return $this->coolingDays * 86400;
    }

    public function retentionSeconds(): int
    {
        return $this->retentionDays * 86400;
    }

    public function toArray(): array
    {
        return [
            'account_deletion_enable' => $this->enabled,
            'account_deletion_cooling_days' => $this->coolingDays,
            'account_deletion_retention_days' => $this->retentionDays,
            'account_deletion_rejoin_no_newbie' => $this->rejoinNoNewbie,
        ];
    }

    /** 给用户看的规则：注销确认框和服务条款里的数字都从这里取 */
    public function policy(): array
    {
        return [
            'enabled' => $this->enabled,
            'cooling_days' => $this->coolingDays,
            'retention_days' => $this->retentionDays,
            'rejoin_no_newbie' => $this->rejoinNoNewbie,
            'reasons' => \App\Models\AccountDeletion::REASONS,
        ];
    }

    /** 公共配置接口：关着时只给开关，前台就不显示注销入口和条款 */
    public function toGuestArray(): array
    {
        if (!$this->enabled) {
            return ['account_deletion_enable' => 0];
        }
        return [
            'account_deletion_enable' => 1,
            'account_deletion_cooling_days' => $this->coolingDays,
            'account_deletion_retention_days' => $this->retentionDays,
            'account_deletion_rejoin_no_newbie' => $this->rejoinNoNewbie ? 1 : 0,
        ];
    }

    /** @param array<string, mixed> $data 已按 RULES 校验过 */
    public static function save(array $data): void
    {
        foreach ($data as $key => $value) {
            if (!array_key_exists($key, self::RULES) || $value === null) {
                continue;
            }
            if (in_array($key, ['account_deletion_enable', 'account_deletion_rejoin_no_newbie'], true)) {
                $value = $value ? 1 : 0;
            }
            admin_setting([$key => (int) $value]);
        }
    }
}
