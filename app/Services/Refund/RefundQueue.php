<?php

namespace App\Services\Refund;

use App\Models\RefundRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * 退款单的查询：后台列表、机器人的待办 / 查单 / 统计都从这里取，口径只有一份。
 * 给机器人（也就是给支付商的群）的查询一律套 RefundRequest::forGroup()。
 */
final class RefundQueue
{
    /** 一张单最多催办多少次（按 refund_remind_hours 的间隔），再往后只在统计里体现，不再刷群 */
    public const MAX_REMINDERS = 12;

    /** 每日汇总最近一次发出的日期（面板时区的 Y-m-d），存在站点设置里，机器人重启、换机器都不会重发 */
    public const DIGEST_SETTING = 'refund_digest_date';

    /**
     * 每日汇总（每天 0 点在群里提醒一次还没处理完的单）。今天还没发过、群里有没处理完的单时返回要发的内容；
     * 机器人发出后调 /digested 记下日期。没有要提醒的单时直接记成今天已发，不打扰群。
     * 第一次（还没有记录）只记下今天，从明天 0 点开始发：刚上线那一刻不要突然冒一条。
     *
     * @return array{date: string, total: int, amount: int, cards: list<array<string, mixed>>}|null
     */
    public static function dueDigest(int $limit = 10): ?array
    {
        $today = date('Y-m-d');
        $last = (string) admin_setting(self::DIGEST_SETTING, '');
        if ($last === '' || $last > $today) {
            // 没有记录，或记录在「未来」（改过服务器时间）：从今天重新算起
            if ($last !== $today) {
                admin_setting([self::DIGEST_SETTING => $today]);
            }
            return null;
        }
        if ($last === $today) {
            return null;
        }
        $query = RefundRequest::forGroup()->whereIn('status', RefundRequest::OPEN);
        $total = (int) (clone $query)->count();
        if ($total === 0) {
            admin_setting([self::DIGEST_SETTING => $today]);
            return null;
        }
        return [
            'date' => $today,
            'total' => $total,
            // 全部没处理完的单要原路退回的合计（分），机器人写在汇总的标题下面
            'amount' => (int) (clone $query)->sum('amount_cash'),
            'cards' => RefundPresenter::groupCards(self::ordered($query)->limit($limit)->get()),
        ];
    }

    /** 机器人发出了某天的汇总；只往后记，旧日期的回报（比如重试晚到）不会把日期改回去 */
    public static function markDigest(string $date): void
    {
        if ($date > (string) admin_setting(self::DIGEST_SETTING, '')) {
            admin_setting([self::DIGEST_SETTING => $date]);
        }
    }

    /** 撤回待确认最前（用户的套餐一直停着，等支付商点一下），然后待处理（越早申请越靠前），处理完的按时间倒序 */
    public static function ordered(?Builder $query = null): Builder
    {
        return ($query ?? RefundRequest::query())
            ->orderByRaw("CASE status WHEN 'withdrawing' THEN 0 WHEN 'pending' THEN 1 WHEN 'processing' THEN 2 ELSE 3 END")
            // 没处理完的那组按 id 正序；处理完的那组这一项全是 NULL，落到下一项按 id 倒序（id 是无符号列，不能写 -id）
            ->orderByRaw("CASE WHEN status IN ('pending','processing','withdrawing') THEN id END")
            ->orderByDesc('id');
    }

    /**
     * 列表筛选。status：open（待处理 + 处理中 + 撤回待确认）/ 某个具体状态 / 空（全部）；
     * keyword：退款单号、订单号、邮箱片段或用户 ID。
     */
    public static function filter(?string $status, ?string $keyword): Builder
    {
        $query = RefundRequest::query();
        if ($status === 'open') {
            $query->whereIn('status', RefundRequest::OPEN);
        } elseif ($status !== null && $status !== '' && isset(RefundRequest::LABELS[$status])) {
            $query->where('status', $status);
        }
        $keyword = trim((string) $keyword);
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $userIds = User::where('email', 'like', $like)->limit(200)->pluck('id')->all();
            $query->where(function (Builder $q) use ($keyword, $like, $userIds) {
                $q->where('refund_no', 'like', $like)->orWhere('trade_no', 'like', $like)
                    // 支付商报过来的系统单号 / 接口单号，精确匹配
                    ->orWhere('callback_no', $keyword)->orWhere('api_trade_no', $keyword);
                if ($userIds !== []) {
                    $q->orWhereIn('user_id', $userIds);
                }
                if (ctype_digit($keyword)) {
                    $q->orWhere('user_id', (int) $keyword)->orWhere('id', (int) $keyword);
                }
            });
        }
        return $query;
    }

    /**
     * 机器人查单：退款单号 / 订单号 / 系统单号（网关交易号）/ 接口单号 / 退款单 ID，精确匹配，最多 5 张（同一订单可能有旧单）。
     * 只查群里看得到的单（见 RefundRequest::scopeForGroup）：冷静期里的申请不能被群里的人提前调出来。
     */
    public static function lookup(string $term): \Illuminate\Support\Collection
    {
        $term = trim($term);
        if ($term === '') {
            return collect();
        }
        return RefundRequest::forGroup()->where(function (Builder $q) use ($term) {
            $q->where('refund_no', $term)->orWhere('trade_no', $term)->orWhere('callback_no', $term)->orWhere('api_trade_no', $term);
            if (ctype_digit($term) && strlen($term) <= 18) {
                $q->orWhere('id', (int) $term);
            }
        })->orderByDesc('id')->limit(5)->get();
    }

    /**
     * 群里的卡片落后于退款单现状的（刚交出来还没发过 / 状态变了没改过），机器人逐张补齐。
     * 冷静期内就被撤销或拒绝的单从没交给过群，不会出现在这里。
     */
    public static function outOfSync(int $limit = 20): \Illuminate\Support\Collection
    {
        return RefundRequest::forGroup()->whereColumn('card_version', '>', 'card_synced_version')
            ->orderBy('id')->limit($limit)->get();
    }

    /** 该催办的：发过卡片、仍没处理完、距交到群里（或上次催办）已满 remindHours */
    public static function dueReminders(RefundSettings $settings, int $limit = 10): \Illuminate\Support\Collection
    {
        if ($settings->remindHours <= 0) {
            return collect();
        }
        $before = time() - $settings->remindHours * 3600;
        return RefundRequest::forGroup()->whereIn('status', RefundRequest::OPEN)
            ->whereNotNull('tg_message_id')
            ->where('remind_count', '<', self::MAX_REMINDERS)
            ->where(function (Builder $q) use ($before) {
                $q->where(fn (Builder $w) => $w->whereNull('reminded_at')->where('locked_at', '<=', $before))
                    ->orWhere(fn (Builder $w) => $w->whereNotNull('reminded_at')->where('reminded_at', '<=', $before));
            })
            ->orderBy('id')->limit($limit)->get();
    }

    /** 概览数字：后台页头用；机器人的 /stats 只对面板管理员开放（见 BotController::stats） */
    public static function stats(): array
    {
        $now = time();
        $since = $now - 30 * 86400;
        $pending = RefundRequest::where('status', RefundRequest::STATUS_PENDING);
        $processing = RefundRequest::where('status', RefundRequest::STATUS_PROCESSING);
        $withdrawing = RefundRequest::where('status', RefundRequest::STATUS_WITHDRAWING);
        $refunded = RefundRequest::where('status', RefundRequest::STATUS_REFUNDED)->where('resolved_at', '>=', $since);
        $oldest = RefundRequest::whereIn('status', RefundRequest::OPEN)->min('created_at');
        $requested = (int) RefundRequest::where('created_at', '>=', $since)->count();
        $refundedCount = (int) (clone $refunded)->count();

        return [
            'pending_count' => (int) (clone $pending)->count(),
            'pending_amount' => (int) (clone $pending)->sum('amount_total'),
            'processing_count' => (int) (clone $processing)->count(),
            'processing_amount' => (int) (clone $processing)->sum('amount_total'),
            'withdrawing_count' => (int) (clone $withdrawing)->count(),
            'oldest_open_at' => $oldest !== null ? (int) $oldest : null,
            'requested_30d' => $requested,
            'refunded_30d_count' => $refundedCount,
            'refunded_30d_amount' => (int) (clone $refunded)->sum('amount_total'),
            'refunded_30d_cash' => (int) (clone $refunded)->sum('amount_cash'),
            'rejected_30d_count' => (int) RefundRequest::where('status', RefundRequest::STATUS_REJECTED)->where('resolved_at', '>=', $since)->count(),
            'cancelled_30d_count' => (int) RefundRequest::where('status', RefundRequest::STATUS_CANCELLED)->where('resolved_at', '>=', $since)->count(),
            'today_requested' => (int) RefundRequest::where('created_at', '>=', strtotime('today'))->count(),
            'currency_symbol' => (string) admin_setting('currency_symbol', '¥'),
            'server_time' => $now,
        ];
    }
}
