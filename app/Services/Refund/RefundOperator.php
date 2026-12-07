<?php

namespace App\Services\Refund;

use App\Models\User;

/**
 * 处理退款单的人：后台管理员，或 Telegram 群里点按钮的工作人员。
 *
 * Telegram 侧的权限由后端判断，机器人只把点击者的 Telegram ID 原样交过来：
 *   - 面板里绑定了这个 Telegram 的管理员 / 客服账号（没被封禁）；
 *   - 或设置 refund_operator_tg_ids 里额外列出的 Telegram ID（没有面板账号的外包客服）。
 * 改设置、绑定通知群只有管理员能做。
 */
final class RefundOperator
{
    public function __construct(
        public readonly ?int $userId,
        public readonly ?int $tgId,
        public readonly string $name,
        public readonly bool $isAdmin,
    ) {
    }

    public static function fromAdmin(User $admin): self
    {
        return new self((int) $admin->id, $admin->telegram_id ? (int) $admin->telegram_id : null, (string) $admin->email, true);
    }

    /** 不是工作人员返回 null */
    public static function fromTelegram(int $tgId, string $name, ?RefundSettings $settings = null): ?self
    {
        if ($tgId <= 0) {
            return null;
        }
        $settings ??= RefundSettings::fromSettings();
        $name = mb_substr(trim($name) !== '' ? trim($name) : (string) $tgId, 0, 64);
        $staff = User::where('telegram_id', $tgId)
            ->where('banned', 0)
            ->where(fn ($q) => $q->where('is_admin', 1)->orWhere('is_staff', 1))
            ->orderByDesc('is_admin')
            ->first(['id', 'is_admin']);
        if ($staff) {
            return new self((int) $staff->id, $tgId, $name, (bool) $staff->is_admin);
        }
        if (in_array($tgId, $settings->operatorTgIds, true)) {
            return new self(null, $tgId, $name, false);
        }
        return null;
    }

    /** 是不是同一个人（认领后「释放」只允许认领人自己或管理员） */
    public function is(?int $userId, ?int $tgId): bool
    {
        return ($this->userId !== null && $userId !== null && $this->userId === $userId)
            || ($this->tgId !== null && $tgId !== null && $this->tgId === $tgId);
    }
}
