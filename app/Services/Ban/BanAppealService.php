<?php

namespace App\Services\Ban;

use App\Exceptions\ApiException;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserBan;
use App\Services\EnforcedUserPurge;
use App\Services\Plugin\HookManager;
use App\Services\TicketAttachmentService;
use App\Services\TicketCategory\TicketCategories;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 封禁申诉。被封的用户可以登录，但中间件 User 只放行查看封禁、提交申诉、在申诉工单里来回沟通这几条
 * （2026-10 被封的渗透小号拿旧 token 开工单、下单，所以不是「能登录就什么都能用」）。
 *
 * 申诉就是一张分类为 appeal 的工单：管理员照常在工单页回复，通过（解封）或驳回后关单。
 * 每次封禁最多申诉 ban_appeal_max 次，同时只能有一张开着。
 */
final class BanAppealService
{
    public const MIN_LENGTH = 10;
    public const MAX_LENGTH = 5000;
    /** 管理员没回复之前，用户最多连着发几条，免得有人往工单里灌消息 */
    public const MAX_UNANSWERED = 5;

    /** 不能申诉的原因 => 兜底文案（前端按代码显示自己语言的） */
    public const MESSAGES = [
        'not_banned' => '账号没有被封禁',
        'disabled' => '暂不支持在线申诉，请联系客服',
        'not_allowed' => '这次封禁不接受在线申诉',
        'open' => '您已有一张申诉工单在处理中，请在工单里继续沟通',
        'limit' => '这次封禁的申诉次数已用完',
        'waiting' => '您的消息已收到，请等客服回复后再补充',
        'message_length' => '申诉说明需要 10 到 5000 个字',
    ];

    /**
     * 被封的用户能不能登录进来看封禁详情。管理员 / 客服账号被封多半是账号出了问题，仍然不让登录。
     */
    public static function mayEnter(User $user): bool
    {
        return !$user->is_admin && !$user->is_staff
            && $user->account_deleted_at === null
            && BanSettings::fromSettings()->appeal;
    }

    /** 现在不能提交申诉的原因，能提交返回 null */
    public static function blocker(User $user, ?UserBan $ban, ?BanSettings $settings = null): ?string
    {
        $settings ??= BanSettings::fromSettings();
        return match (true) {
            !$user->banned || $ban === null || $ban->lifted_at !== null => 'not_banned',
            !$settings->appeal || !self::mayEnter($user) => 'disabled',
            $ban->hasOpenAppeal() => 'open',
            !$ban->allow_appeal => 'not_allowed',
            $ban->appeal_count >= $settings->appealMax => 'limit',
            default => null,
        };
    }

    /** 用户端的封禁详情；没被封返回 banned=false，带上最近一次解封（申诉页据此显示「已恢复」） */
    public static function status(User $user): array
    {
        if (!$user->banned) {
            $last = UserBan::where('user_id', $user->id)->whereNotNull('lifted_at')->orderByDesc('lifted_at')->first();
            return [
                'banned' => false,
                'lifted_at' => $last?->lifted_at,
                'lift_message' => $last?->lift_message,
            ];
        }
        $settings = BanSettings::fromSettings();
        $ban = app(BanService::class)->ensureRecord($user);
        $blocker = self::blocker($user, $ban, $settings);
        return [
            'banned' => true,
            'reason_code' => $ban->reason_code,
            'reason' => $ban->reason,
            'banned_at' => $ban->banned_at,
            // 付款异常自动封禁的账号满 180 天自动删除
            'delete_at' => EnforcedUserPurge::scheduledFor($user, $ban),
            'appeal' => [
                'can_submit' => $blocker === null,
                'blocker' => $blocker,
                'used' => $ban->appeal_count,
                'max' => $settings->appealMax,
                'state' => $ban->appealState(),
                'ticket_id' => $ban->appeal_ticket_id,
                'submitted_at' => $ban->appeal_at,
                'decided_at' => $ban->appealState() === UserBan::APPEAL_REJECTED ? $ban->appeal_decided_at : null,
            ],
        ];
    }

    /**
     * 提交申诉：开一张 appeal 工单。
     *
     * @param int[] $attachmentIds 已上传、待绑定的附件（调用方先经 TicketAttachmentService::validatePendingIds）
     */
    public function submit(User $user, string $message, array $attachmentIds = []): Ticket
    {
        $message = trim($message);
        $length = mb_strlen($message);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw self::refuse('message_length');
        }
        $ticket = DB::transaction(function () use ($user, $message, $attachmentIds) {
            // 锁用户行：连点两次只会开出一张
            $locked = User::lockForUpdate()->find($user->id);
            $ban = $locked && $locked->banned ? app(BanService::class)->ensureRecord($locked) : null;
            $blocker = $locked ? self::blocker($locked, $ban) : 'not_banned';
            if ($blocker !== null || !$ban) {
                throw self::refuse($blocker ?? 'not_banned');
            }
            $ticket = Ticket::create([
                'user_id' => (int) $locked->id,
                'subject' => '封禁申诉：' . BanReason::label($ban->reason_code),
                'level' => 1,
                'category' => TicketCategories::APPEAL,
                'type' => TicketCategories::TYPE_SUPPORT,
                'reply_status' => Ticket::REPLY_STATUS_PENDING,
            ]);
            $ticketMessage = TicketMessage::create([
                'user_id' => (int) $locked->id,
                'ticket_id' => $ticket->id,
                'message' => $message,
            ]);
            if ($attachmentIds) {
                (new TicketAttachmentService())->attachToMessage($attachmentIds, $ticketMessage, (int) $locked->id);
            }
            $ban->fill([
                'appeal_ticket_id' => (int) $ticket->id,
                'appeal_state' => UserBan::APPEAL_PENDING,
                'appeal_count' => $ban->appeal_count + 1,
                'appeal_at' => time(),
                'appeal_decided_at' => null,
                'appeal_decided_by' => null,
            ])->save();
            return $ticket;
        });
        Log::info('[ban] 用户提交申诉', ['user_id' => $user->id, 'ticket_id' => $ticket->id]);
        HookManager::call('ticket.create.after', $ticket);
        return $ticket;
    }

    /**
     * 驳回申诉：在工单里回复并关单，账号继续封着。
     *
     * @param bool $final 不再接受这次封禁的申诉
     */
    public function reject(UserBan $ban, int $operatorId, string $message, bool $final = false, bool $notify = true): UserBan
    {
        $ban = DB::transaction(function () use ($ban, $operatorId, $message, $final) {
            User::lockForUpdate()->find($ban->user_id);
            $locked = UserBan::lockForUpdate()->find($ban->id);
            if (!$locked || $locked->lifted_at !== null) {
                throw new ApiException('这次封禁已经解除');
            }
            if (!$locked->hasOpenAppeal()) {
                throw new ApiException('没有待处理的申诉');
            }
            app(BanService::class)->closeAppeal($locked, $operatorId, $message);
            $locked->appeal_state = UserBan::APPEAL_REJECTED;
            $locked->appeal_decided_at = time();
            $locked->appeal_decided_by = $operatorId;
            if ($final) {
                $locked->allow_appeal = false;
            }
            $locked->save();
            return $locked;
        });
        Log::info('[ban] 申诉已驳回', ['user_id' => $ban->user_id, 'ban_id' => $ban->id, 'operator_id' => $operatorId, 'final' => $final]);
        if ($notify) {
            BanNotifier::appealRejected($ban, $message);
        }
        return $ban;
    }

    /** 被封的用户只能回复自己那张开着的申诉工单 */
    public static function assertCanReply(User $user, Ticket $ticket): void
    {
        $ban = UserBan::activeFor((int) $user->id);
        if (!$ban || $ban->appeal_ticket_id !== (int) $ticket->id) {
            throw new ApiException(__('Your account has been suspended'), 423, ['reason' => 'banned']);
        }
        $answered = (int) TicketMessage::where('ticket_id', $ticket->id)->where('user_id', '!=', $user->id)->max('id');
        $unanswered = TicketMessage::where('ticket_id', $ticket->id)->where('id', '>', $answered)->count();
        if ($unanswered >= self::MAX_UNANSWERED) {
            throw self::refuse('waiting');
        }
    }

    /** 被封的用户只有在写申诉、或申诉工单开着时才能传附件 */
    public static function mayUpload(User $user): bool
    {
        $ban = app(BanService::class)->ensureRecord($user);
        return in_array(self::blocker($user, $ban), [null, 'open'], true);
    }

    /** 这张工单是不是某个还封着的用户当前的申诉 */
    public static function isActiveAppeal(Ticket $ticket): bool
    {
        return UserBan::query()->active()->where('appeal_ticket_id', $ticket->id)->exists();
    }

    public static function refuse(string $reason): ApiException
    {
        return new ApiException(self::MESSAGES[$reason] ?? self::MESSAGES['disabled'], 400, ['reason' => $reason]);
    }
}
