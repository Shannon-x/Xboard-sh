<?php

namespace App\Http\Controllers\V2\RefundBot;

use App\Http\Controllers\Controller;
use App\Models\RefundRequest;
use App\Services\Refund\RefundException;
use App\Services\Refund\RefundOperator;
use App\Services\Refund\RefundPresenter;
use App\Services\Refund\RefundQueue;
use App\Services\Refund\RefundService;
use App\Services\Refund\RefundSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * 退款机器人（AirsufeRefundBot）用的接口，鉴权见 RefundBot 中间件。
 *
 * 机器人自己不存任何状态：该发哪些卡片、谁有权限点按钮、退款单现在是什么样，全部问这里。
 * 所以机器人重启、换机器、甚至同时跑两个，都不会丢单或重复处理（重复只会多编辑一次同一条消息）。
 *
 * 返回格式与面板其余接口不同，刻意做得让 Rust 那边好解析：
 *   成功  200 {"data": ...}
 *   失败  4xx {"error": {"reason": "...", "message": "..."}, "card": {...}?}
 * reason：unauthorized（密钥）/ forbidden（这个人不是工作人员或不是管理员）/ not_found /
 *         state_conflict（单子已被别人处理，card 是它现在的样子）/ invalid（参数）。
 */
class BotController extends Controller
{
    /**
     * 轮询入口：该补发 / 该改的卡片、该催办的单、以及机器人要用的设置。
     * 没绑定通知群时不下发卡片（机器人没地方发），绑定后积压的会一次补齐。
     */
    public function sync(): JsonResponse
    {
        $settings = RefundSettings::fromSettings();
        $ready = $settings->chatId !== null;
        return $this->ok([
            'settings' => $this->botSettings($settings),
            'cards' => $ready ? RefundPresenter::cards(RefundQueue::outOfSync()) : [],
            'reminders' => $ready ? RefundPresenter::cards(RefundQueue::dueReminders($settings)) : [],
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

    /** 这个 Telegram 账号是不是工作人员（私聊 /start、/help 时用来说人话） */
    public function operator(Request $request): JsonResponse
    {
        $operator = RefundOperator::fromTelegram((int) $request->input('tg_id'), (string) $request->input('tg_name', ''));
        return $this->ok([
            'authorized' => $operator !== null,
            'is_admin' => (bool) $operator?->isAdmin,
        ]);
    }

    /** 群里点按钮：认领 / 释放 / 完成 / 拒绝 */
    public function action(Request $request): JsonResponse
    {
        $data = $this->validated($request, [
            'id' => 'required|integer|min:1',
            'action' => 'required|string|in:claim,release,complete,reject',
            'tg_id' => 'required|integer|min:1',
            'tg_name' => 'nullable|string|max:128',
            'reject_code' => 'nullable|string|max:32',
            'reject_text' => 'nullable|string|max:500',
            'gateway_refund_no' => 'nullable|string|max:128',
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $operator = RefundOperator::fromTelegram((int) $data['tg_id'], (string) ($data['tg_name'] ?? ''));
        if (!$operator) {
            return $this->error('forbidden', '你不在退款处理人员名单里', 403);
        }
        $refund = RefundRequest::find((int) $data['id']);
        if (!$refund) {
            return $this->error('not_found', '退款单不存在', 404);
        }
        $service = new RefundService();
        try {
            $refund = match ($data['action']) {
                'claim' => $service->claim($refund, $operator),
                'release' => $service->release($refund, $operator),
                'complete' => $service->complete($refund, $operator, $data['gateway_refund_no'] ?? null),
                'reject' => $service->reject($refund, $operator, (string) ($data['reject_code'] ?? ''), $data['reject_text'] ?? null),
            };
        } catch (RefundException $e) {
            $fresh = RefundRequest::find($refund->id);
            return $this->error($e->reason, $e->getMessage(), match ($e->reason) {
                'forbidden' => 403,
                'not_found' => 404,
                'state_conflict' => 409,
                default => 422,
            }, $fresh ? RefundPresenter::card($fresh) : null);
        }
        return $this->ok(['card' => RefundPresenter::card($refund)]);
    }

    /** /pending：还没处理完的单（最早申请的在前） */
    public function pending(Request $request): JsonResponse
    {
        if ($denied = $this->requireOperator($request)) {
            return $denied;
        }
        $query = RefundRequest::whereIn('status', RefundRequest::OPEN);
        return $this->ok([
            'total' => (int) (clone $query)->count(),
            'cards' => RefundPresenter::cards(RefundQueue::ordered($query)->limit(10)->get()),
        ]);
    }

    /**
     * 查单。`q`：退款单号 / 订单号（/refund 命令）；`id`：退款单 ID（按钮回调里只带 ID，
     * 机器人每次点按钮都按 ID 取一遍最新的卡片，顺带也就验了点击者的权限）。
     */
    public function lookup(Request $request): JsonResponse
    {
        if ($denied = $this->requireOperator($request)) {
            return $denied;
        }
        if ($request->filled('id')) {
            $refund = ctype_digit((string) $request->input('id')) ? RefundRequest::find((int) $request->input('id')) : null;
            return $this->ok(['cards' => $refund ? [RefundPresenter::card($refund)] : []]);
        }
        return $this->ok(['cards' => RefundPresenter::cards(RefundQueue::lookup((string) $request->input('q', '')))]);
    }

    public function stats(Request $request): JsonResponse
    {
        if ($denied = $this->requireOperator($request)) {
            return $denied;
        }
        return $this->ok(RefundQueue::stats());
    }

    /** /settings：工作人员都能看，只有管理员能改 */
    public function settings(Request $request): JsonResponse
    {
        $operator = RefundOperator::fromTelegram((int) $request->input('tg_id'), '');
        if (!$operator) {
            return $this->error('forbidden', '你不在退款处理人员名单里', 403);
        }
        return $this->ok([
            'settings' => RefundSettings::fromSettings()->toArray(),
            'can_edit' => $operator->isAdmin,
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        if ($denied = $this->requireAdmin($request)) {
            return $denied;
        }
        // 机器人只开放退款规则本身；通知群走 /bind，处理人员名单和密钥只在后台改
        $rules = array_intersect_key(RefundSettings::RULES, array_flip([
            'refund_enable', 'refund_window_hours', 'refund_traffic_limit_mb',
            'refund_order_types', 'refund_order_types.*', 'refund_max_per_user',
            'refund_fee_refundable', 'refund_remind_hours',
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
        return $this->ok([
            'settings' => $this->botSettings($settings),
            // 绑定前积压、还没发过卡片的单数：机器人回一句「接下来会补发 N 张」
            'backlog' => (int) RefundRequest::whereColumn('card_version', '>', 'card_synced_version')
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
            'reject_codes' => collect(RefundRequest::REJECT_CODES)
                ->map(fn ($text, $code) => ['code' => $code, 'text' => $text])->values()->all(),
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
        return $operator->isAdmin ? null : $this->error('forbidden', '只有面板管理员可以改退款设置', 403);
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
