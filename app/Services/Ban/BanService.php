<?php

namespace App\Services\Ban;

use App\Exceptions\ApiException;
use App\Jobs\NodeUserSyncJob;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserBan;
use App\Services\Mail\MailLane;
use App\Services\PaymentEnforcement;
use App\Support\NodeUserListCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * 封禁与解封的唯一入口：改 v2_user.banned、记封禁记录、吊销会话、通知节点、给用户发邮件。
 *
 * 后台单个 / 批量封禁、编辑用户时改状态、工单里通过申诉都走这里；付款异常自动封禁（PaymentEnforcement::suspend）
 * 在自己的事务里处置账号，只用 record() 记一笔。直接改库封的没有记录，用户来申诉时由 ensureRecord() 补一条。
 */
final class BanService
{
    private const CHUNK = 200;
    /** 一次封这么多人以上，通知邮件走批量通道，不挤占收据、验证码 */
    private const BULK_MAIL = 20;

    /**
     * 封禁一批用户。已经封着的默认跳过；$updateExisting 时改用新填的原因（用来补填早期封禁的原因、补发通知）。
     *
     * @param int[] $userIds
     * @return array{banned: list<int>, updated: list<int>, skipped: list<int>}
     */
    public function ban(array $userIds, BanInput $input, bool $updateExisting = false): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $lane = count($userIds) > self::BULK_MAIL ? MailLane::BULK : MailLane::TRANSACTIONAL;
        $result = ['banned' => [], 'updated' => [], 'skipped' => []];
        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            $done = DB::transaction(fn () => $this->banChunk($chunk, $input, $updateExisting));
            foreach ($done as $key => $ids) {
                $result[$key] = array_merge($result[$key], $ids);
            }
            if ($input->notify) {
                $changed = array_merge($done['banned'], $done['updated']);
                foreach (UserBan::query()->active()->with('user')->whereIn('user_id', $changed)->get() as $ban) {
                    BanNotifier::banned($ban, $lane);
                }
            }
        }
        return $result;
    }

    /**
     * 解封。有没处理完的申诉就一并记为通过、回复并关掉工单。
     *
     * @param string|null $message 给用户的说明，写进邮件和申诉工单
     * @param bool $restorePlan 付款异常自动封禁收回了套餐，解封时按处置前的状态恢复
     * @return UserBan|null 本来就没封着返回 null
     */
    public function lift(User $user, ?int $operatorId, ?string $message = null, bool $notify = true, bool $restorePlan = false): ?UserBan
    {
        $message = trim((string) $message) ?: null;
        $restored = false;
        $ban = DB::transaction(function () use ($user, $operatorId, $message, $restorePlan, &$restored) {
            $locked = User::lockForUpdate()->find($user->id);
            if (!$locked || !$locked->banned) {
                return null;
            }
            if ($locked->account_deleted_at !== null) {
                throw new ApiException('该账号已注销，不能解封');
            }
            $ban = $this->ensureRecord($locked);
            if ($restorePlan) {
                $restored = PaymentEnforcement::restorePlan($locked);
            }
            $locked->banned = 0;
            $locked->save();

            $now = time();
            if ($ban->hasOpenAppeal()) {
                $this->closeAppeal($ban, $operatorId, $message ?? '申诉已通过，账号已恢复正常使用。');
                $ban->appeal_state = UserBan::APPEAL_APPROVED;
                $ban->appeal_decided_at = $now;
                $ban->appeal_decided_by = $operatorId;
            }
            $ban->lifted_at = $now;
            $ban->lifted_by = $operatorId;
            $ban->lift_message = $message;
            $ban->save();
            $user->setRawAttributes($locked->getAttributes(), true);
            return $ban;
        });
        if ($ban) {
            Log::info('[ban] 已解封', ['user_id' => $ban->user_id, 'ban_id' => $ban->id, 'operator_id' => $operatorId, 'plan_restored' => $restored]);
            if ($notify) {
                BanNotifier::lifted($ban, $restored);
            }
        }
        return $ban;
    }

    /**
     * 给一个封禁记一笔（须在事务里、已锁住用户行）。已有生效中的记录就在那一条上改。
     */
    public function record(User $user, BanInput $input): UserBan
    {
        $ban = UserBan::activeFor((int) $user->id);
        if (!$ban) {
            return UserBan::create(['user_id' => (int) $user->id, 'banned_at' => time()] + $input->columns());
        }
        $columns = $input->columns();
        if ($input->source !== UserBan::SOURCE_PAYMENT) {
            // 来源决定会不会满 180 天自动删号：管理员改原因、补发通知不改来源
            unset($columns['source']);
            $columns['operator_id'] = $ban->operator_id ?? $input->operatorId;
        } elseif ($ban->source !== UserBan::SOURCE_PAYMENT) {
            // 管理员先封的，后来又查出付款异常：原来的原因留在备注里
            $columns['note'] = mb_substr(trim(implode("\n", array_filter([
                $ban->note,
                '此前已因「' . BanReason::label($ban->reason_code) . '」封禁' . ($ban->reason ? '：' . $ban->reason : ''),
                $input->note,
            ]))), 0, 1000);
        }
        $ban->fill($columns)->save();
        return $ban;
    }

    /** 当前封禁的记录；没有就补一条「早期封禁」（直接改库封的、上线这张表的同时封的） */
    public function ensureRecord(User $user): UserBan
    {
        return UserBan::activeFor((int) $user->id) ?? UserBan::create([
            'user_id' => (int) $user->id,
            'source' => UserBan::SOURCE_LEGACY,
            'reason_code' => BanReason::OTHER,
            'banned_at' => null,
        ])->refresh();
    }

    /**
     * 在申诉工单里回复结论并关单。不走 TicketService::replyByAdmin：它会再发一封「工单有新回复」，
     * 与解封 / 驳回自己的邮件重复。须在事务里调用。
     */
    public function closeAppeal(UserBan $ban, ?int $operatorId, string $message): void
    {
        $ticket = $ban->appealTicket;
        if (!$ticket) {
            return;
        }
        if ($operatorId !== null && $operatorId !== (int) $ticket->user_id) {
            TicketMessage::create(['user_id' => $operatorId, 'ticket_id' => $ticket->id, 'message' => $message]);
            $ticket->reply_status = Ticket::REPLY_STATUS_REPLIED;
        }
        $ticket->status = Ticket::STATUS_CLOSED;
        $ticket->save();
    }

    /**
     * @param int[] $ids
     * @return array{banned: list<int>, updated: list<int>, skipped: list<int>}
     */
    private function banChunk(array $ids, BanInput $input, bool $updateExisting): array
    {
        $result = ['banned' => [], 'updated' => [], 'skipped' => []];
        $users = User::query()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
        $onNodes = [];
        foreach ($ids as $id) {
            $user = $users[$id] ?? null;
            // 已注销的账号本来就停着；管理员把自己封了就没人能解封，批量操作里带到自己时跳过
            if (!$user || $user->account_deleted_at !== null || $id === $input->operatorId) {
                $result['skipped'][] = $id;
            } elseif (!$user->banned) {
                $result['banned'][] = $id;
                // 没流量、过期的本来就不在节点名单里
                if ((int) $user->transfer_enable > 0 && ($user->expired_at === null || (int) $user->expired_at > time())) {
                    $onNodes[] = $id;
                }
            } else {
                $result[$updateExisting ? 'updated' : 'skipped'][] = $id;
            }
        }
        if ($result['banned'] !== []) {
            User::query()->whereIn('id', $result['banned'])->update(['banned' => 1]);
            PersonalAccessToken::where('tokenable_type', User::class)->whereIn('tokenable_id', $result['banned'])->delete();
            // 批量更新不走模型事件，节点名单要自己通知
            NodeUserListCache::invalidateAfterCommit();
            foreach ($onNodes as $id) {
                NodeUserSyncJob::dispatch($id, 'updated')->afterCommit();
            }
        }
        foreach (array_merge($result['banned'], $result['updated']) as $id) {
            $this->record($users[$id], $input);
        }
        return $result;
    }
}
