<?php

namespace App\Services\AccountDeletion;

use App\Models\AccountDeletion;
use App\Models\User;

/**
 * 用注销过的邮箱重新注册的账号。
 *
 * 允许用同一邮箱重新注册（注销后 users 表里的邮箱已换成占位值，唯一约束不再占着），但后台开关
 * account_deletion_rejoin_no_newbie 打开时（默认开）新账号不再享受新人福利，免得「注销 → 重新注册」
 * 变成反复领新人福利的办法：
 *   - 注册不送试用套餐（UserService::createUser）
 *   - 没有被邀请人首单折扣（InviteDiscount::eligible）
 *   - 「仅限新用户」的礼品卡不能兑换（GiftCardTemplate::checkUserConditions）
 *   - 「每人限用 N 次」的优惠券、自助退款的每人次数上限，把以前注销掉的账号一起算
 *
 * 以存档表里的原邮箱为准（保留期内、已执行的注销）。保留期满存档清除后，这个邮箱就和新人一样了。
 */
final class ReturningUser
{
    /** 这个邮箱以前注销过、且开关打开：新账号不享受新人福利 */
    public static function noNewbie(?string $email): bool
    {
        if ($email === null || $email === '') {
            return false;
        }
        if (!AccountDeletionSettings::fromSettings()->rejoinNoNewbie) {
            return false;
        }
        return self::deletedUserIds($email) !== [];
    }

    /**
     * 计算「每人限 N 次」时要一起算的账号：本账号 + 开关打开时同一邮箱以前注销掉的账号。
     *
     * @return list<int>
     */
    public static function lineage(User $user): array
    {
        $ids = [(int) $user->id];
        if (AccountDeletionSettings::fromSettings()->rejoinNoNewbie) {
            foreach (self::deletedUserIds((string) $user->email) as $id) {
                if ($id !== (int) $user->id) {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    /** @return list<int> 用这个邮箱注销掉、存档还在保留期内的账号 */
    public static function deletedUserIds(string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        return AccountDeletion::where('email', $email)
            ->where('status', AccountDeletion::STATUS_COMPLETED)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
