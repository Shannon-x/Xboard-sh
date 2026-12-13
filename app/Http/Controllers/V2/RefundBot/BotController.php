<?php

namespace App\Http\Controllers\V2\RefundBot;

use App\Http\Controllers\Controller;
use App\Models\RefundQr;
use App\Models\RefundRequest;
use App\Services\Refund\RefundException;
use App\Services\Refund\RefundOperator;
use App\Services\Refund\RefundPresenter;
use App\Services\Refund\RefundQueue;
use App\Services\Refund\RefundService;
use App\Services\Refund\RefundSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * 退款机器人（AirsufeRefundBot）用的接口，鉴权见 RefundBot 中间件。
 *
 * 机器人自己不存任何状态：该发哪些卡片、谁有权限点按钮、退款单现在是什么样，全部问这里。
 * 所以机器人重启、换机器、甚至同时跑两个，都不会丢单或重复处理（重复只会多编辑一次同一条消息）。
 *
 * 群是发给支付商的，所以这里有两条硬规矩：
 *   1. 卡片只给付款信息（RefundPresenter::groupCard）：交易号、金额、用户的收款码。套餐、用量、用户、原因都不下发。
 *   2. 只给群里看得到的单（RefundRequest::forGroup）：冷静期里用户还能撤销的申请，群里查不到也点不了。
 * 群里的人能做的有认领 / 释放 / 确认已退款、商户撤回时确认没退过，以及退回（这笔钱打不出去，写明理由直接驳回，
 * 用户可以重新申请）。出于业务原因的拒绝是商户自己的决定，只在后台发起。
 * 退款规则和统计属于业务信息，只有面板管理员能通过机器人查看和修改。
 *
 * 返回格式与面板其余接口不同，刻意做得让 Rust 那边好解析：
 *   成功  200 {"data": ...}
 *   失败  4xx {"error": {"reason": "...", "message": "..."}, "card": {...}?}
 * reason：unauthorized（密钥）/ forbidden（这个人不在处理人员名单里或不是管理员）/ not_found /
 *         state_conflict（单子已被别人处理，card 是它现在的样子）/ invalid（参数）。
 */
class BotController extends Controller
{
    /** /pending 一页最多几张（老机器人不带 per_page，一次拿这么多） */
    private const PENDING_PAGE_MAX = 10;

    /**
     * 轮询入口：该补发 / 该改的卡片、该催办的单、以及机器人要用的设置。
     * 没绑定通知群时不下发卡片（机器人没地方发），也不把冷静期到点的申请交出去；绑定后积压的会一次补齐。
     */
    public function sync(): JsonResponse
    {
        $settings = RefundSettings::fromSettings();
        $ready = $settings->chatId !== null;
        if ($ready) {
            // 冷静期到点的申请在这里正式交给群（同时关掉用户的撤销），下面的 outOfSync 才会带上它们
            (new RefundService())->lockDue();
        }
        return $this->ok([
            'settings' => $this->botSettings($settings),
            'cards' => $ready ? RefundPresenter::groupCards(RefundQueue::outOfSync()) : [],
            'reminders' => $ready ? RefundPresenter::groupCards(RefundQueue::dueReminders($settings)) : [],
            // 每天 0 点（面板时区）一条汇总：还有哪些单没处理完。没有要提醒的、今天已经发过时为 null
            'digest' => $ready ? RefundQueue::dueDigest() : null,
            'server_time' => time(),
        ]);
    }

    /** 卡片已经发出 / 改好：记下消息位置和已同步到的版本 */
    public function ack(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'id' => 'required|integer|min:1',
            'version' => 'required|integer|min:0',
            'chat_id' => 'nullable|integer',
            'message_id' => 'nullable|integer',
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        (new RefundService())->ackCard(
            (int) $data['id'],
            (int) $data['version'],
            isset($data['chat_id']) ? (int) $data['chat_id'] : null,
            isset($data['message_id']) ? (int) $data['message_id'] : null,
        );
        return $this->ok(['acked' => true]);
    }

    /** 催办消息已发出 */
    public function reminded(Request $request): JsonResponse
    {
        $data = $this->validated($request, ['ids' => 'required|array|max:50', 'ids.*' => 'integer|min:1']);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        RefundRequest::whereIn('id', $data['ids'])->whereIn('status', RefundRequest::OPEN)
            ->update(['reminded_at' => time(), 'remind_count' => DB::raw('remind_count + 1')]);
        return $this->ok(['reminded' => count($data['ids'])]);
    }

    /** 每日汇总已发出（date 是 /sync 里 digest.date 原样带回来的） */
    public function digested(Request $request): JsonResponse
    {
        $data = $this->validated($request, ['date' => 'required|date_format:Y-m-d']);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        RefundQueue::markDigest($data['date']);
        return $this->ok(['date' => $data['date']]);
    }

    /** 这个 Telegram 账号是不是工作人员（私聊 /start、/help 时用来说人话） */
    public function operator(Request $request): JsonResponse
    {
        $operator = RefundOperator::fromTelegram((int) $request->input('tg_id'), (string) $request->input('tg_name', ''));
        return $this->ok([
            'authorized' => $operator !== null,
            'is_admin' => (bool) $operator?->isAdmin,
        ]);
    }

    /**
     * 群里点按钮：认领 / 释放 / 确认已退款 / 确认撤回（withdraw：商户在后台撤回了已交给群的单，支付商确认没退过，
     * 这时才算拒绝）/ 退回（bounce：这笔退不了，code 是 RefundRequest::BOUNCE_CODES 的键，bounced 时 text 是
     * 群里的人写的理由）。出于业务原因的拒绝不在这里：那是商户的决定，只在后台发起。
     */
    public function action(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'id' => 'required|integer|min:1',
            'action' => 'required|string|in:claim,release,complete,withdraw,bounce',
            'tg_id' => 'required|integer|min:1',
            'tg_name' => 'nullable|string|max:128',
            'gateway_refund_no' => 'nullable|string|max:128',
            'code' => 'required_if:action,bounce|nullable|string|in:' . implode(',', array_keys(RefundRequest::BOUNCE_CODES)),
            'text' => 'nullable|string|max:500',
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $operator = RefundOperator::fromTelegram((int) $data['tg_id'], (string) ($data['tg_name'] ?? ''));
        if (!$operator) {
            return $this->error('forbidden', '你不在退款处理人员名单里', 403);
        }
        $refund = RefundRequest::forGroup()->find((int) $data['id']);
        if (!$refund) {
            return $this->error('not_found', '退款单不存在', 404);
        }
        $service = new RefundService();
        try {
            $refund = match ($data['action']) {
                'claim' => $service->claim($refund, $operator),
                'release' => $service->release($refund, $operator),
                'complete' => $service->complete($refund, $operator, $data['gateway_refund_no'] ?? null),
                'withdraw' => $service->confirmWithdraw($refund, $operator),
                'bounce' => $service->bounce($refund, $operator, (string) $data['code'], $data['text'] ?? null),
            };
        } catch (RefundException $e) {
            $fresh = RefundRequest::find($refund->id);
            return $this->error($e->reason, $e->getMessage(), match ($e->reason) {
                'forbidden' => 403,
                'not_found' => 404,
                // 卡片上的按钮和单子现在的状态对不上：机器人拿带回来的 card 把卡片刷成现状
                'state_conflict' => 409,
                default => 422,
            }, $fresh ? RefundPresenter::groupCard($fresh) : null);
        }
        return $this->ok(['card' => RefundPresenter::groupCard($refund)]);
    }

    /**
     * /pending：群里还没处理完的单（撤回待确认最前，其余最早的在前），按页取，机器人用上一页 / 下一页翻。
     * `page` 从 1 起，超过最后一页按最后一页给（翻页期间有单处理完了，页数会变少）；
     * `per_page` 1–10，默认 10（老机器人不带这两项，拿到的和以前一样是前 10 张）。
     * `amount` 是全部没处理完的单要原路退回的合计（分），不只是这一页。
     */
    public function pending(Request $request): JsonResponse
    {
        if ($denied = $this->requireOperator($request)) {
            return $denied;
        }
        $query = RefundRequest::forGroup()->whereIn('status', RefundRequest::OPEN);
        $total = (int) (clone $query)->count();
        $perPage = max(1, min(self::PENDING_PAGE_MAX, (int) $request->input('per_page', self::PENDING_PAGE_MAX)));
        $page = max(1, min((int) ceil(max($total, 1) / $perPage), (int) $request->input('page', 1)));
        return $this->ok([
            'total' => $total,
            'amount' => (int) (clone $query)->sum('amount_cash'),
            'page' => $page,
            'per_page' => $perPage,
            'cards' => RefundPresenter::groupCards(RefundQueue::ordered($query)->forPage($page, $perPage)->get()),
        ]);
    }

    /**
     * 查单。`q`：退款单号 / 订单号 / 网关交易号（/refund 命令）；`id`：退款单 ID（按钮回调里只带 ID，
     * 机器人每次点按钮都按 ID 取一遍最新的卡片，顺带也就验了点击者的权限）。
     */
    public function lookup(Request $request): JsonResponse
    {
        if ($denied = $this->requireOperator($request)) {
            return $denied;
        }
        if ($request->filled('id')) {
            $refund = ctype_digit((string) $request->input('id')) ? RefundRequest::forGroup()->find((int) $request->input('id')) : null;
            return $this->ok(['cards' => $refund ? [RefundPresenter::groupCard($refund)] : []]);
        }
        return $this->ok(['cards' => RefundPresenter::groupCards(RefundQueue::lookup((string) $request->input('q', '')))]);
    }

    /**
     * 卡片上的收款码图片（JPEG 原始字节）。只给群里看得到的单，和卡片同一道门槛。
     * 机器人发卡片时取一次，以图片 + 说明文字的形式发进群。
     */
    public function qr(Request $request): Response|JsonResponse
    {
        $id = (string) $request->input('id', '');
        $refund = ctype_digit($id) ? RefundRequest::forGroup()->find((int) $id) : null;
        $qr = $refund ? RefundQr::whereKey($refund->id)->available()->first() : null;
        if (!$qr) {
            return $this->error('not_found', '这笔退款没有收款码', 404);
        }
        try {
            $binary = $qr->binary();
        } catch (\RuntimeException $e) {
            // 桶暂时取不到：机器人会改发纯文字卡片，下次重画卡片时再取
            Log::warning('[refund] 机器人取收款码失败', ['refund_id' => $qr->refund_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            return $this->error('unavailable', '收款码暂时取不到', 503);
        }
        return response($binary, 200, [
            'Content-Type' => $qr->mime,
            'Cache-Control' => 'no-store',
        ]);
    }

    /** /stats：含拒绝、撤销等业务数字，只给面板管理员（机器人只在私聊里回） */
    public function stats(Request $request): JsonResponse
    {
        if ($denied = $this->requireAdmin($request)) {
            return $denied;
        }
        return $this->ok(RefundQueue::stats());
    }

    /** /settings：退款规则只给面板管理员看和改（机器人只在私聊里回） */
    public function settings(Request $request): JsonResponse
    {
        if ($denied = $this->requireAdmin($request)) {
            return $denied;
        }
        return $this->ok([
            'settings' => RefundSettings::fromSettings()->toArray(),
            'can_edit' => true,
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        if ($denied = $this->requireAdmin($request)) {
            return $denied;
        }
        // 机器人只开放退款规则本身；通知群走 /bind，处理人员名单和密钥只在后台改
        $rules = array_intersect_key(RefundSettings::RULES, array_flip([
            'refund_enable', 'refund_window_hours', 'refund_traffic_limit_mb', 'refund_traffic_percent',
            'refund_order_types', 'refund_order_types.*', 'refund_upgrade', 'refund_max_per_user',
            'refund_quota_days', 'refund_fee_refundable', 'refund_remind_hours', 'refund_cancel_minutes',
        ]));
        $data = $this->validated($request, ['changes' => 'required|array'] + collect($rules)
            ->mapWithKeys(fn ($rule, $key) => ['changes.' . $key => $rule])->all());
        if ($data instanceof JsonResponse) {
            return $data;
        }
        // 不在可改范围里的键校验时已被丢掉；一个都不剩也算成功（什么都不改）
        RefundSettings::save((array) ($data['changes'] ?? []));
        return $this->ok(['settings' => RefundSettings::fromSettings()->toArray(), 'can_edit' => true]);
    }

    /** /bind：把当前群（和话题）设为退款通知群。只有管理员能做 */
    public function bind(Request $request): JsonResponse
    {
        if ($denied = $this->requireAdmin($request)) {
            return $denied;
        }
        $data = $this->validated($request, [
            'chat_id' => 'required|integer',
            'thread_id' => 'nullable|integer|min:0',
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        RefundSettings::save([
            'refund_tg_chat_id' => (string) $data['chat_id'],
            'refund_tg_thread_id' => (int) ($data['thread_id'] ?? 0),
        ]);
        $settings = RefundSettings::fromSettings();
        // 绑定前冷静期就到点的申请现在交出来，回一句「接下来会补发 N 张」
        (new RefundService())->lockDue();
        return $this->ok([
            'settings' => $this->botSettings($settings),
            'backlog' => (int) RefundRequest::forGroup()->whereColumn('card_version', '>', 'card_synced_version')
                ->whereIn('status', RefundRequest::OPEN)->count(),
        ]);
    }

    // ───────────────────────── 内部 ─────────────────────────

    private function botSettings(RefundSettings $settings): array
    {
        return [
            'enabled' => $settings->enabled,
            'chat_id' => $settings->chatId,
            'thread_id' => $settings->threadId,
            'poll_seconds' => $settings->pollSeconds,
            'remind_hours' => $settings->remindHours,
        ];
    }

    private function requireOperator(Request $request): ?JsonResponse
    {
        return RefundOperator::fromTelegram((int) $request->input('tg_id'), '')
            ? null
            : $this->error('forbidden', '你不在退款处理人员名单里', 403);
    }

    private function requireAdmin(Request $request): ?JsonResponse
    {
        $operator = RefundOperator::fromTelegram((int) $request->input('tg_id'), '');
        if (!$operator) {
            return $this->error('forbidden', '你不在退款处理人员名单里', 403);
        }
        return $operator->isAdmin ? null : $this->error('forbidden', '只有面板管理员可以使用这个功能', 403);
    }

    /** @return array<string, mixed>|JsonResponse */
    private function validated(Request $request, array $rules): array|JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->error('invalid', (string) $validator->errors()->first(), 422);
        }
        return $validator->validated();
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['data' => $data]);
    }

    private function error(string $reason, string $message, int $status, ?array $card = null): JsonResponse
    {
        $body = ['error' => ['reason' => $reason, 'message' => $message]];
        if ($card !== null) {
            $body['card'] = $card;
        }
        return response()->json($body, $status);
    }
}
