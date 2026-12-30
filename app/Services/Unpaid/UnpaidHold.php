<?php

namespace App\Services\Unpaid;

/**
 * 这张没收到钱的单现在不能自动退回。在退回事务里抛出，事务整体回滚、什么都不动。
 *
 * wait = true：过一会儿条件自己会变（之后还有没付完的单、后一张单也在核对），静默重试；
 * wait = false：自动处理有风险（之后又有付了款的单、账户被改过…），告警给人处理。
 */
final class UnpaidHold extends \RuntimeException
{
    private function __construct(string $reason, public readonly bool $wait)
    {
        parent::__construct($reason);
    }

    public static function wait(string $reason): self
    {
        return new self($reason, true);
    }

    public static function manual(string $reason): self
    {
        return new self($reason, false);
    }
}
