<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountDeletion;
use App\Services\AccountDeletion\AccountDeletionService;
use App\Services\AccountDeletion\AccountDeletionSettings;
use Illuminate\Http\Request;

/**
 * 后台「账号注销」页：注销申请与存档（只读，可按原邮箱 / 用户 ID 搜），以及冷静期、保留期等设置。
 *
 * 这里没有「执行」「撤回」按钮：冷静期满由 account:process-deletions 自动执行，撤回只能用户自己登录操作。
 */
class AccountDeletionController extends Controller
{
    public function fetch(Request $request)
    {
        $query = AccountDeletion::query();
        $status = (string) $request->input('status', '');
        if (in_array($status, AccountDeletion::STATUSES, true)) {
            $query->where('status', $status);
        }
        $keyword = trim((string) $request->input('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                if (ctype_digit($keyword)) {
                    $q->orWhere('user_id', (int) $keyword)->orWhere('id', (int) $keyword);
                }
                $q->orWhere('email', 'like', '%' . addcslashes(strtolower($keyword), '%_\\') . '%');
            });
        }
        $page = $query->orderByDesc('id')->paginate(
            perPage: max(1, min(100, $request->integer('pageSize', 15))),
            page: max(1, $request->integer('current', 1)),
        );
        return response([
            'data' => collect($page->items())->map(fn (AccountDeletion $d) => self::row($d))->values(),
            'total' => $page->total(),
        ]);
    }

    public function stats()
    {
        $counts = AccountDeletion::query()->groupBy('status')->selectRaw('status, COUNT(*) AS c')->pluck('c', 'status');
        $next = AccountDeletion::where('status', AccountDeletion::STATUS_PENDING)->min('due_at');
        return $this->success([
            'pending' => (int) ($counts[AccountDeletion::STATUS_PENDING] ?? 0),
            'cancelled' => (int) ($counts[AccountDeletion::STATUS_CANCELLED] ?? 0),
            'completed' => (int) ($counts[AccountDeletion::STATUS_COMPLETED] ?? 0),
            'purged' => (int) ($counts[AccountDeletion::STATUS_PURGED] ?? 0),
            'next_due_at' => $next ? (int) $next : null,
        ]);
    }

    /** 一条注销记录的全部内容，含执行时整理的证据存档 */
    public function detail(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $deletion = AccountDeletion::find((int) $request->input('id'));
        if (!$deletion) {
            return $this->fail([400, '注销记录不存在']);
        }
        return $this->success(self::row($deletion) + [
            'request_ua' => $deletion->request_ua,
            'reason_text' => $deletion->reason_text,
            'freeze_snapshot' => $deletion->freeze_snapshot,
            'evidence' => $deletion->evidence,
            'meta' => $deletion->meta,
        ]);
    }

    public function config()
    {
        return $this->success(['settings' => AccountDeletionSettings::fromSettings()->toArray()]);
    }

    public function saveConfig(Request $request)
    {
        $data = $request->validate(AccountDeletionSettings::RULES);
        AccountDeletionSettings::save($data);
        return $this->success(['settings' => AccountDeletionSettings::fromSettings()->toArray()]);
    }

    private static function row(AccountDeletion $d): array
    {
        $meta = (array) ($d->meta ?? []);
        $evidence = (array) ($d->evidence ?? []);
        return [
            'id' => (int) $d->id,
            'user_id' => (int) $d->user_id,
            'email' => $d->email,
            'status' => $d->status,
            'status_label' => AccountDeletion::LABELS[$d->status] ?? $d->status,
            'requested_at' => (int) $d->requested_at,
            'due_at' => (int) $d->due_at,
            'cancelled_at' => $d->cancelled_at,
            'completed_at' => $d->completed_at,
            'purge_at' => $d->purge_at,
            'purged_at' => $d->purged_at,
            'verify_method' => $d->verify_method,
            'request_ip' => $d->request_ip,
            'terms_version' => $d->terms_version,
            'reason' => $d->reason,
            'forfeited_balance' => (int) $d->forfeited_balance,
            'forfeited_commission' => (int) $d->forfeited_commission,
            'paid_total' => (int) (((array) ($evidence['orders_summary'] ?? []))['paid_total'] ?? 0),
            'paid_count' => (int) (((array) ($evidence['orders_summary'] ?? []))['paid_count'] ?? 0),
            'last_skip' => $d->status === AccountDeletion::STATUS_PENDING ? ($meta['last_skip'] ?? null) : null,
            'rules' => $meta['rules'] ?? null,
            'retention_label' => isset($meta['rules']['retention_days'])
                ? AccountDeletionService::retentionLabel((int) $meta['rules']['retention_days']) : null,
        ];
    }
}
