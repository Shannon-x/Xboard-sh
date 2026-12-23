<?php

namespace App\Services\Ban;

/** 封禁通知与申诉的设置（存于 v2_settings，后台「封禁与申诉」页改这里） */
final class BanSettings
{
    public const DEFAULT_APPEAL_MAX = 2;

    public const RULES = [
        'ban_notify_enable' => 'nullable|boolean',
        'ban_appeal_enable' => 'nullable|boolean',
        'ban_appeal_max' => 'nullable|integer|min:1|max:20',
    ];

    public function __construct(
        /** 封禁、解封时给用户发邮件（封禁时可以单次不发） */
        public readonly bool $notify,
        /** 被封的用户可以登录查看原因、提交申诉；关掉后被封的账号不能登录，与以前一样 */
        public readonly bool $appeal,
        /** 每次封禁最多能提交几次申诉（驳回后可以再提） */
        public readonly int $appealMax,
    ) {
    }

    public static function fromSettings(): self
    {
        return new self(
            notify: (bool) (int) admin_setting('ban_notify_enable', 1),
            appeal: (bool) (int) admin_setting('ban_appeal_enable', 1),
            appealMax: max(1, min(20, (int) admin_setting('ban_appeal_max', self::DEFAULT_APPEAL_MAX))),
        );
    }

    /** @return array{ban_notify_enable:bool,ban_appeal_enable:bool,ban_appeal_max:int} */
    public function toArray(): array
    {
        return [
            'ban_notify_enable' => $this->notify,
            'ban_appeal_enable' => $this->appeal,
            'ban_appeal_max' => $this->appealMax,
        ];
    }

    /** @param array<string, mixed> $data 已按 RULES 校验过 */
    public static function save(array $data): void
    {
        foreach ($data as $key => $value) {
            if (!array_key_exists($key, self::RULES) || $value === null) {
                continue;
            }
            admin_setting([$key => (int) $value]);
        }
    }
}
