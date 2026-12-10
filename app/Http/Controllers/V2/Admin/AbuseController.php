<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AbuseAlert;
use App\Models\AbuseExemption;
use App\Models\AccessLogFile;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Services\Abuse\AbuseAlertPresenter;
use App\Services\Abuse\AbuseConfig;
use App\Services\Abuse\AbuseReport;
use App\Services\Abuse\AbuseRule;
use App\Services\AccessLog\AccessLogConfig;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 后台：滥用预警。
 *
 * 系统只预警：这里能做的是看证据、标记已处理或误报、给确认没问题的用户加豁免。
 * 封禁和限速仍然在用户管理里手动做。
 *
 * 和访问记录一样全部用 POST、路径不以 fetch / detail 结尾：预警里有用户的 IP 和访问目标，
 * 只读接口令牌调不到，每次查看和处理都会进后台审计日志（RequestLog）。
 */
class AbuseController extends Controller
{
    /** 功能状态、未处理数量、各规则的判定和阈值、试算 */
    public function overview(AbuseReport $report)
    {
        $config = AbuseConfig::fromSettings();
        $accessLog = AccessLogConfig::fromSettings();
        $open = AbuseAlert::query()
            ->where('status', AbuseAlert::STATUS_NEW)
            ->groupBy('rule')
            ->selectRaw('rule, COUNT(*) as n')
            ->pluck('n', 'rule');
        $since = now()->getTimestamp() - 86400;

        // 套餐单独设的阈值、按节点豁免的规则，带上名字给「规则与试算」直接显示
        $raw = $config->toAdminArray();
        $planNames = Plan::query()->whereIn('id', array_column($raw['abuse_plan_overrides'], 'plan_id'))->pluck('name', 'id');
        $planOverrides = [];
        foreach ($raw['abuse_plan_overrides'] as $row) {
            $unit = AbuseRule::METRICS[$row['metric']][3];
            $planOverrides[$row['metric']][] = [
                'plan_id' => $row['plan_id'],
                'plan_name' => $planNames[$row['plan_id']] ?? null,
                'value' => $row['value'],
                'text' => $row['value'] > 0 ? AbuseRule::format($row['metric'], $unit === 'GB' ? $row['value'] * AbuseConfig::GB : $row['value']) : '不看',
            ];
        }
        $nodeNames = Server::query()->whereIn('id', array_column($raw['abuse_node_exempt'], 'node_id'))->pluck('name', 'id');
        $exemptNodes = [];
        foreach ($raw['abuse_node_exempt'] as $row) {
            foreach ($row['rules'] as $rule) {
                $exemptNodes[$rule][] = ['node_id' => $row['node_id'], 'node_name' => $nodeNames[$row['node_id']] ?? null];
            }
        }

        $rules = [];
        foreach (AbuseRule::LABELS as $rule => $label) {
            $metrics = [];
            foreach (AbuseRule::metricsOf($rule) as $metric) {
                $meta = AbuseRule::METRICS[$metric];
                $metrics[] = [
                    'metric' => $metric,
                    'label' => $meta[2],
                    'window' => $meta[1],
                    'unit' => $meta[3],
                    'threshold' => $config->threshold($metric),
                    'threshold_text' => $config->threshold($metric) > 0 ? AbuseRule::format($metric, $config->threshold($metric)) : null,
                    // 这条判定靠访问记录，只覆盖 Rust 节点
                    'needs_access_log' => AbuseRule::needsAccessLog($metric),
                    'plan_overrides' => $planOverrides[$metric] ?? [],
                ];
            }
            $rules[] = [
                'rule' => $rule,
                'label' => $label,
                'enable' => $config->rules[$rule],
                'open' => (int) ($open[$rule] ?? 0),
                'node_exemptable' => in_array($rule, AbuseRule::NODE_EXEMPTABLE, true),
                'exempt_nodes' => $exemptNodes[$rule] ?? [],
                'metrics' => $metrics,
            ];
        }

        return $this->success([
            'enable' => $config->enable,
            'notify_telegram' => $config->notifyTelegram,
            'notify_email' => $config->notifyEmail,
            // 访问记录没在记时，扫描、垃圾邮件、P2P、高频连接和「一天内的来源网段」没有数据
            'access_log_recording' => $accessLog->recording(),
            'open' => (int) $open->sum(),
            'new_24h' => AbuseAlert::query()->where('first_at', '>=', $since)->count(),
            'users_24h' => AbuseAlert::query()->where('first_at', '>=', $since)->distinct()->count('user_id'),
            'watch_entries' => count($config->watch['domains']) + count($config->watch['keywords']) + count($config->watch['ips']),
            'unscanned_batches' => AccessLogFile::query()->whereNull('abuse_scanned_at')->count(),
            'last_scanned_at' => (int) AccessLogFile::query()->where('abuse_scanned_at', '>', 0)->max('abuse_scanned_at'),
            'rules' => $rules,
            'trial' => ['days' => AbuseReport::MAX_DAYS, 'multiples' => AbuseReport::MULTIPLES, 'metrics' => $report->distribution()],
        ]);
    }

    /** 预警列表，默认只看未处理的 */
    public function alerts(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'handled', 'false_alarm', 'all'])],
            'rule' => ['nullable', Rule::in(array_keys(AbuseRule::LABELS))],
            'user_id' => 'nullable|integer|min:1',
            'email' => 'nullable|string|max:128',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $status = ['open' => AbuseAlert::STATUS_NEW, 'handled' => AbuseAlert::STATUS_HANDLED, 'false_alarm' => AbuseAlert::STATUS_FALSE_ALARM];
        $page = AbuseAlert::query()
            ->with(['user:id,email,banned,plan_id,expired_at,speed_limit,device_limit,online_count', 'handler:id,email'])
            ->when(($data['status'] ?? 'open') !== 'all', fn($q) => $q->where('status', $status[$data['status'] ?? 'open']))
            ->when($data['rule'] ?? null, fn($q, $rule) => $q->where('rule', $rule))
            ->when($data['user_id'] ?? null, fn($q, $uid) => $q->where('user_id', $uid))
            ->when($data['email'] ?? null, fn($q, $email) => $q->whereIn(
                'user_id',
                User::query()->where('email', 'like', '%' . addcslashes($email, '%_\\') . '%')->limit(500)->pluck('id')
            ))
            ->when($data['from'] ?? null, fn($q, $from) => $q->where('dt', '>=', $from))
            ->when($data['to'] ?? null, fn($q, $to) => $q->where('dt', '<=', $to))
            ->orderByDesc('last_at')->orderByDesc('id')
            ->paginate($data['pageSize'] ?? 20, ['*'], 'current', $data['current'] ?? 1);

        $presenter = new AbuseAlertPresenter();
        $exempt = [];
        foreach (AbuseExemption::query()->whereIn('user_id', $page->pluck('user_id')->unique())->get(['user_id', 'rule']) as $row) {
            $exempt[$row->user_id][(string) $row->rule] = true;
        }
        $page->through(function (AbuseAlert $alert) use ($presenter, $exempt) {
            $detail = (array) $alert->detail;
            $metrics = [];
            foreach ((array) ($detail['metrics'] ?? []) as $metric => $m) {
                $metrics[] = [
                    'metric' => $metric,
                    'label' => AbuseRule::metricLabel($metric),
                    'value' => (int) $m['value'],
                    'threshold' => (int) $m['threshold'],
                    'value_text' => AbuseRule::format($metric, (int) $m['value']),
                    'threshold_text' => AbuseRule::format($metric, (int) $m['threshold']),
                    'at' => (int) $m['at'],
                ];
            }
            return [
                'id' => $alert->id,
                'user_id' => $alert->user_id,
                'user' => $alert->user,
                'rule' => $alert->rule,
                'rule_label' => AbuseRule::label($alert->rule),
                'dt' => (string) $alert->dt,
                'summary' => AbuseAlertPresenter::summary($alert),
                'when' => AbuseAlertPresenter::when($alert),
                'hits' => $alert->hits,
                'metrics' => $metrics,
                'nodes' => $presenter->nodes((array) ($detail['nodes'] ?? [])),
                'ports' => (object) ($detail['ports'] ?? []),
                'targets' => (object) ($detail['targets'] ?? []),
                'sources' => array_map('strval', array_keys((array) ($detail['sources'] ?? []))),
                'evidence_note' => $detail['note'] ?? null,
                'status' => $alert->status,
                'first_at' => $alert->first_at,
                'last_at' => $alert->last_at,
                'notified_at' => $alert->notified_at,
                'handled_at' => $alert->handled_at,
                'handler' => $alert->handler,
                'note' => $alert->note,
                'exempt' => isset($exempt[$alert->user_id]['']) || isset($exempt[$alert->user_id][$alert->rule]),
            ];
        });
        return $this->paginate($page);
    }

    /** 标记已处理 / 误报 / 重新打开，可批量 */
    public function handle(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
            'status' => ['required', Rule::in(['open', 'handled', 'false_alarm'])],
            'note' => 'nullable|string|max:255',
        ]);
        $status = ['open' => AbuseAlert::STATUS_NEW, 'handled' => AbuseAlert::STATUS_HANDLED, 'false_alarm' => AbuseAlert::STATUS_FALSE_ALARM][$data['status']];
        $changes = $status === AbuseAlert::STATUS_NEW
            ? ['status' => $status, 'handled_by' => null, 'handled_at' => null]
            : ['status' => $status, 'handled_by' => $request->user()->id, 'handled_at' => now()->getTimestamp()];
        if (array_key_exists('note', $data)) {
            $changes['note'] = $data['note'];
        }
        $updated = AbuseAlert::query()->whereIn('id', $data['ids'])->update($changes + ['updated_at' => now()->getTimestamp()]);
        return $this->success(['updated' => $updated]);
    }

    /** 豁免名单 */
    public function exemptions(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'nullable|integer|min:1',
            'current' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
        ]);
        $page = AbuseExemption::query()
            ->with(['user:id,email', 'admin:id,email'])
            ->when($data['user_id'] ?? null, fn($q, $uid) => $q->where('user_id', $uid))
            ->orderByDesc('created_at')->orderBy('user_id')
            ->paginate($data['pageSize'] ?? 20, ['*'], 'current', $data['current'] ?? 1);
        $page->through(fn(AbuseExemption $row) => [
            'user_id' => $row->user_id,
            'user' => $row->user,
            'rule' => (string) $row->rule,
            'rule_label' => $row->rule === '' ? '全部规则' : AbuseRule::label($row->rule),
            'admin' => $row->admin,
            'note' => $row->note,
            'created_at' => $row->created_at,
        ]);
        return $this->paginate($page);
    }

    /** 对某用户的某条规则（不填 = 全部规则）不再预警，并把该用户这条规则下未处理的预警标成误报 */
    public function exempt(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'rule' => ['nullable', Rule::in(array_keys(AbuseRule::LABELS))],
            'note' => 'nullable|string|max:255',
        ]);
        if (!User::whereKey($data['user_id'])->exists()) {
            return $this->fail([404, '用户不存在']);
        }
        $rule = (string) ($data['rule'] ?? '');
        $now = now()->getTimestamp();
        AbuseExemption::query()->updateOrInsert(
            ['user_id' => (int) $data['user_id'], 'rule' => $rule],
            ['admin_id' => $request->user()->id, 'note' => $data['note'] ?? null, 'created_at' => $now]
        );
        $closed = AbuseAlert::query()
            ->where('user_id', $data['user_id'])
            ->where('status', AbuseAlert::STATUS_NEW)
            ->when($rule !== '', fn($q) => $q->where('rule', $rule))
            ->update([
                'status' => AbuseAlert::STATUS_FALSE_ALARM, 'handled_by' => $request->user()->id,
                'handled_at' => $now, 'updated_at' => $now,
            ]);
        return $this->success(['closed' => $closed]);
    }

    public function unexempt(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'rule' => ['nullable', Rule::in(array_keys(AbuseRule::LABELS))],
        ]);
        $removed = AbuseExemption::query()
            ->where('user_id', $data['user_id'])
            ->where('rule', (string) ($data['rule'] ?? ''))
            ->delete();
        return $this->success(['removed' => $removed]);
    }
}
