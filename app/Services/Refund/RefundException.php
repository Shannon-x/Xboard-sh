<?php

namespace App\Services\Refund;

/**
 * 退款流程里的业务拒绝。reason 是给各端的代码（文案在各端自己那里），message 是中文兜底说明。
 *
 *   not_eligible:<原因>   不符合退款条件（原因见 RefundEligibility）
 *   state_conflict        退款单已不在可以做这个动作的状态（被别人处理了 / 用户撤销了）
 *   claim_first           用户还能撤销的时候就想确认退款：先认领（立刻关掉用户的撤销）再去退
 *   cancel_locked         冷静期已过或已被认领，用户不能再撤销
 *   qr_required           要原路退回网关的申请没有附收款码（支付商要按收款码退款）
 *   qr_invalid            收款码图片打不开 / 格式不对 / 太大或太小
 *   qr_upload_failed      收款码写不进 S3 桶（网络、凭据），申请没有提交，用户稍后重试即可
 *   forbidden             没有权限
 *   not_found             退款单不存在
 *   invalid               参数不对
 */
final class RefundException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public static function notEligible(string $why): self
    {
        return new self('not_eligible:' . $why, '订单不符合退款条件');
    }

    public static function conflict(string $message): self
    {
        return new self('state_conflict', $message);
    }
}
