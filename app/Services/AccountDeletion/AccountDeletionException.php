<?php

namespace App\Services\AccountDeletion;

/**
 * 注销流程里的业务拒绝。reason 是给前端的代码（文案在前端），message 是中文兜底说明。
 *
 *   blocked:<原因>        现在不能申请（原因见 AccountDeletionEligibility）
 *   verify_required       没给密码也没给邮箱验证码
 *   password_wrong        密码不对
 *   password_locked       密码错太多次，稍后再试
 *   code_wrong            邮箱验证码不对或已过期
 *   code_cooldown         验证码刚发过
 *   code_daily_limit      今天发验证码的次数到上限了
 *   forfeit_unconfirmed   有余额 / 佣金会作废，但用户没勾选确认
 *   terms_unconfirmed     没勾选同意注销须知
 *   not_found             没有可撤回的注销申请
 */
final class AccountDeletionException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public static function blocked(string $why): self
    {
        return new self('blocked:' . $why, AccountDeletionEligibility::MESSAGES[$why] ?? '现在不能注销账号');
    }
}
