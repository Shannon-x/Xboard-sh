<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AbuseAlert;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserBan;
use App\Services\Abuse\AbuseAlertPresenter;
use App\Services\Abuse\AbuseRule;
use App\Services\Ban\BanAppealService;
use App\Services\Ban\BanReason;
use App\Services\Ban\BanService;
use App\Services\Ban\BanSettings;
use App\Services\EnforcedUserPurge;
use App\Services\PaymentEnforcement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 后台「封禁与申诉」：封禁记录、待处理的申诉、解封、驳回和设置。封禁本身在 user/ban。
 * 申诉的来回沟通就在工单页，这里只下结论。
 */
class BanController extends Controller
{
    public function fetch(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'appealing', 'lifted', 'all'])],
            'reason_code' => ['nullable', Rule::in(array_keys(BanReason::ALL))],
            'source' => ['nullable', Rule::in(array_keys(UserBan::SOURCES))],
            'keyword' => 'nullable|string|max:128',
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $status = $data['status'] ?? 'active';
        $keyword = trim((string) ($data['keyword'] ?? ''));
        $page = UserBan::query()
            ->with(['user', 'operator:id,email', 'lifter:id,email', 'appealTicket'])
            ->when(in_array($status, ['active', 'appealing'], true), fn ($q) => $q->active())
            ->when($status === 'appealing', fn ($q) => $q->whereHas('appealTicket', fn ($t) => $t->where('status', Ticket::STATUS_OPENING)))
            ->when($status === 'lifted', fn ($q) => $q->whereNotNull('lifted_at'))
            ->when($data['reason_code'] ?? null, fn ($q, $code) => $q->where('reason_code', $code))
            ->when($data['source'] ?? null, fn ($q, $source) => $q->where('source', $source))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $ids = User::query()->where('email', 'like', '%' . addcslashes($keyword, '%_\\') . '%')->limit(500)->pluck('id');
                $q->where(fn ($w) => $w->whereIn('user_id', $ids)->when(ctype_digit($keyword), fn ($o) => $o->orWhere('user_id', (int) $keyword)));
            })
            // 申诉：等管理员回复的在前，同类里先来的在前；其余按时间倒序
            ->when($status === 'appealing', fn ($q) => $q
                ->orderBy(Ticket::select('reply_status')->whereColumn('v2_ticket.id', 'v2_user_ban.appeal_ticket_id')->limit(1))
                ->orderBy('appeal_at'))
            ->when($status === 'lifted', fn ($q) => $q->orderByDesc('lifted_at'))
            ->orderByDesc('banned_at')->orderByDesc('id')
            ->paginate($data['pageSize'] ?? 20, ['*'], 'current', $data['current'] ?? 1);
        $page->through(fn (UserBan $ban) => self::row($ban));
        return $this->paginate($page);
    }

    /** 列表顶上的计数、原因字典和设置 */
    public function overview()
    {
        $open = UserBan::query()->active()->whereHas('appealTicket', fn ($q) => $q->where('status', Ticket::STATUS_OPENING));
        return $this->success([
            'active' => UserBan::query()->active()->count(),
            'appealing' => (clone $open)->count(),
            'waiting_reply' => (clone $open)->whereHas('appealTicket', fn ($q) => $q->where('reply_status', Ticket::REPLY_STATUS_PENDING))->count(),
            'lifted_30d' => UserBan::query()->where('lifted_at', '>=', time() - 30 * 86400)->count(),
            'reasons' => BanReason::toArray(),
            'settings' => BanSettings::fromSettings()->toArray(),
        ]);
    }

    /**
     * 处理申诉要看的东西：当前封禁、以前的封禁、解封时能恢复的套餐、最近的滥用预警。按用户查；没封过返回 ban = null。
     */
    public function detail(Request $request)
    {
        $request->validate(['user_id' => 'required|integer|min:1']);
        $user = User::find((int) $request->input('user_id'));
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        $current = $user->banned && $user->account_deleted_at === null ? app(BanService::class)->ensureRecord($user) : null;
        $history = UserBan::query()->with(['user', 'operator:id,email', 'lifter:id,email', 'appealTicket'])
            ->where('user_id', $user->id)->whereNotNull('lifted_at')->orderByDesc('id')->limit(20)->get();
        $alerts = AbuseAlert::query()->where('user_id', $user->id)->where('status', '!=', AbuseAlert::STATUS_FALSE_ALARM)
            ->where('last_at', '>=', time() - 30 * 86400)->orderByDesc('last_at')->limit(5)->get();
        return $this->success([
            'ban' => $current ? self::row($current) + [
                'delete_at' => EnforcedUserPurge::scheduledFor($user, $current),
                'restorable_plan' => PaymentEnforcement::restorablePlan($user),
                'appeal_max' => BanSettings::fromSettings()->appealMax,
            ] : null,
            'history' => $history->map(fn (UserBan $ban) => self::row($ban))->all(),
            'abuse_alerts' => $alerts->map(fn (AbuseAlert $alert) => [
                'id' => $alert->id,
                'rule_label' => AbuseRule::label($alert->rule),
                'summary' => AbuseAlertPresenter::summary($alert),
                'last_at' => $alert->last_at,
            ])->all(),
        ]);
    }

    /** 解封（通过申诉也是这一条） */
    public function lift(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'message' => 'nullable|string|max:1000',
            'notify' => 'nullable|boolean',
            'restore_plan' => 'nullable|boolean',
        ]);
        $user = User::find($data['user_id']);
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        $ban = app(BanService::class)->lift(
            $user,
            (int) $request->user()->id,
            $data['message'] ?? null,
            (bool) ($data['notify'] ?? BanSettings::fromSettings()->notify),
            (bool) ($data['restore_plan'] ?? false),
        );
        return $ban ? $this->success(self::row($ban->refresh())) : $this->fail([400, '该用户没有被封禁']);
    }

    /** 驳回申诉，账号继续封着。final = 这次封禁不再接受申诉 */
    public function reject(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'message' => 'required|string|max:1000',
            'final' => 'nullable|boolean',
            'notify' => 'nullable|boolean',
        ], ['message.required' => '请填写驳回说明，用户会看到']);
        $ban = UserBan::find($data['id']);
        if (!$ban) {
            return $this->fail([400202, '封禁记录不存在']);
        }
        $ban = (new BanAppealService())->reject(
            $ban, (int) $request->user()->id, $data['message'],
            (bool) ($data['final'] ?? false), (bool) ($data['notify'] ?? true)
        );
        return $this->success(self::row($ban->refresh()));
    }

    public function saveConfig(Request $request)
    {
        BanSettings::save($request->validate(BanSettings::RULES));
        return $this->success(BanSettings::fromSettings()->toArray());
    }

    private static function row(UserBan $ban): array
    {
        $user = $ban->user;
        return [
            'id' => $ban->id,
            'user_id' => $ban->user_id,
            'user' => $user ? [
                'id' => (int) $user->id, 'email' => $user->email, 'banned' => (bool) $user->banned,
                'plan_id' => $user->plan_id, 'expired_at' => $user->expired_at,
            ] : null,
            'source' => $ban->source,
            'source_label' => UserBan::SOURCES[$ban->source] ?? $ban->source,
            'reason_code' => $ban->reason_code,
            'reason_label' => BanReason::label($ban->reason_code),
            'reason' => $ban->reason,
            'note' => $ban->note,
            'operator' => $ban->operator?->email,
            'banned_at' => $ban->banned_at,
            'notified_at' => $ban->notified_at,
            'allow_appeal' => $ban->allow_appeal,
            'appeal_count' => $ban->appeal_count,
            'appeal_ticket_id' => $ban->appeal_ticket_id,
            'appeal_state' => $ban->appealState(),
            // 申诉工单里轮到谁：true = 等管理员回复
            'appeal_waiting' => $ban->hasOpenAppeal() && (int) $ban->appealTicket->reply_status === Ticket::REPLY_STATUS_PENDING,
            'appeal_at' => $ban->appeal_at,
            'appeal_decided_at' => $ban->appeal_decided_at,
            'lifted_at' => $ban->lifted_at,
            'lifted_by' => $ban->lifter?->email,
            'lift_message' => $ban->lift_message,
        ];
    }
}
