<?php

namespace App\Services\AccessStat;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 后台「访问分析」的查询：只读 access-log:rollup 算好的汇总表，不碰 S3。
 *
 * 跨天合计时，连接数、流量直接相加；用户数是每天去重后的数，跨天不能相加，
 * 所以给「日均用户」（每天的用户数之和 ÷ 有数据的天数）和「单日最多」。
 */
final class AccessStatQuery
{
    public const KINDS = ['site', 'service', 'outbound', 'port', 'net'];
    public const SORTS = ['traffic', 'conns', 'users', 'silent'];
    public const MAX_LIMIT = 500;

    /** 节点参数 "vless-12" → [类型, ID]；空 = 全站 */
    public static function node(?string $node): array
    {
        if ($node === null || $node === '') {
            return ['', 0];
        }
        $at = strrpos($node, '-');
        return $at === false ? [$node, 0] : [substr($node, 0, $at), (int) substr($node, $at + 1)];
    }

    /** 每天的全站（或某节点）合计，外加汇总进度和可选的节点 */
    public static function overview(string $from, string $to, ?string $node = null): array
    {
        [$type, $id] = self::node($node);
        $days = DB::table('v2_access_stat_day')
            ->whereBetween('dt', [$from, $to])
            ->where('node_type', $type)
            ->where('node_id', $id)
            ->orderBy('dt')
            ->get()
            ->map(fn($r) => [
                'dt' => substr((string) $r->dt, 0, 10),
                'users' => (int) $r->users,
                'conns' => (int) $r->conns,
                'udp_conns' => (int) $r->udp_conns,
                'silent' => (int) $r->silent,
                'up' => (int) $r->up,
                'down' => (int) $r->down,
                'sites' => (int) $r->sites,
                'source_nets' => (int) $r->source_nets,
                'avg_seconds' => (int) $r->conns > 0 ? round((int) $r->seconds / (int) $r->conns, 1) : null,
                'p50_seconds' => AccessStatAccumulator::quantile(self::histogram($r->durations), 0.5),
            ])->values();

        $total = ['conns' => 0, 'up' => 0, 'down' => 0, 'silent' => 0, 'user_days' => 0, 'max_users' => 0];
        foreach ($days as $d) {
            $total['conns'] += $d['conns'];
            $total['up'] += $d['up'];
            $total['down'] += $d['down'];
            $total['silent'] += $d['silent'];
            $total['user_days'] += $d['users'];
            $total['max_users'] = max($total['max_users'], $d['users']);
        }
        $count = count($days);
        $total['avg_users'] = $count > 0 ? (int) round($total['user_days'] / $count) : 0;
        $total['days'] = $count;

        $nodes = DB::table('v2_access_stat_day')
            ->whereBetween('dt', [$from, $to])
            ->where('node_type', '!=', '')
            ->groupBy('node_type', 'node_id')
            ->get(['node_type', 'node_id', DB::raw('SUM(up + down) as bytes')])
            ->sortByDesc('bytes');
        $names = self::nodeNames($nodes->map(fn($n) => (int) $n->node_id)->all());

        $state = DB::table('v2_access_stat_rollup')->orderByDesc('dt')->first();
        return [
            'from' => $from,
            'to' => $to,
            'node' => $node ?: null,
            'days' => $days,
            'total' => $total,
            'nodes' => $nodes->map(fn($n) => [
                'node' => "{$n->node_type}-{$n->node_id}",
                'name' => $names[(int) $n->node_id] ?? null,
            ])->values(),
            'rollup' => [
                'last_rolled_at' => $state ? (int) $state->rolled_at : null,
                'latest_day' => $state ? substr((string) $state->dt, 0, 10) : null,
                'first_day' => ($first = DB::table('v2_access_stat_rollup')->min('dt')) ? substr((string) $first, 0, 10) : null,
            ],
        ];
    }

    /**
     * 排行：站点、服务、出站、端口、来源网段（有两个以上账号的）。
     *
     * @return array{total:array<string,int>,days:int,items:array<int,array<string,mixed>>}
     */
    public static function rank(string $kind, string $from, string $to, ?string $node, string $sort, int $limit, ?string $search = null): array
    {
        [$type, $id] = self::node($kind === 'service' || $kind === 'port' || $kind === 'net' ? null : $node);
        $base = fn() => DB::table('v2_access_stat_rank')
            ->where('kind', $kind)
            ->whereBetween('dt', [$from, $to])
            ->where('node_type', $type)
            ->where('node_id', $id);

        $order = match ($sort) {
            'conns' => 'conns',
            'users' => 'user_days',
            'silent' => 'silent',
            default => 'bytes',
        };
        $query = $base()
            ->when($search !== null && $search !== '', function ($q) use ($search) {
                $like = '%' . addcslashes((string) $search, '%_\\') . '%';
                $q->where(fn($w) => $w->where('name', 'like', $like)->orWhere('label', 'like', $like));
            })
            ->groupBy('name')
            ->select([
                'name',
                DB::raw('MAX(label) as label'),
                DB::raw('SUM(users) as user_days'),
                DB::raw('MAX(users) as max_users'),
                DB::raw('SUM(conns) as conns'),
                DB::raw('SUM(udp_conns) as udp_conns'),
                DB::raw('SUM(silent) as silent'),
                DB::raw('SUM(up) as up'),
                DB::raw('SUM(down) as down'),
                DB::raw('SUM(up + down) as bytes'),
                DB::raw('COUNT(*) as days'),
            ])
            ->orderByDesc($order)
            ->orderBy('name')
            ->limit(max(1, min(self::MAX_LIMIT, $limit)));
        $rows = $query->get();

        $totalRow = $base()->selectRaw('SUM(conns) as conns, SUM(up) as up, SUM(down) as down, SUM(silent) as silent')->first();
        $total = [
            'conns' => (int) ($totalRow->conns ?? 0),
            'up' => (int) ($totalRow->up ?? 0),
            'down' => (int) ($totalRow->down ?? 0),
            'silent' => (int) ($totalRow->silent ?? 0),
        ];
        $days = max(1, (int) DB::table('v2_access_stat_day')->whereBetween('dt', [$from, $to])->where('node_type', '')->count());

        $extras = [];
        if (in_array($kind, ['net', 'site', 'port', 'service'], true) && $rows->isNotEmpty()) {
            foreach ($base()->whereIn('name', $rows->pluck('name'))->whereNotNull('extra')->orderBy('dt')->get(['name', 'extra']) as $row) {
                $extra = json_decode((string) $row->extra, true) ?: [];
                $known = $extras[$row->name] ?? [];
                foreach ($extra as $k => $v) {
                    $known[$k] = is_array($v) ? array_values(array_unique(array_merge($known[$k] ?? [], $v))) : max((int) ($known[$k] ?? 0), (int) $v);
                }
                $extras[$row->name] = $known;
            }
        }
        $emails = [];
        if ($kind === 'net') {
            $ids = [];
            foreach ($extras as $extra) {
                array_push($ids, ...array_slice($extra['user_ids'] ?? [], 0, 20));
            }
            $emails = User::query()->whereIn('id', array_unique($ids))->pluck('email', 'id')->all();
        }

        $bytesTotal = max(1, $total['up'] + $total['down']);
        $items = $rows->map(function ($r) use ($days, $bytesTotal, $extras, $emails, $kind) {
            $item = [
                'name' => (string) $r->name,
                'label' => $r->label,
                'avg_users' => round((int) $r->user_days / $days, 1),
                'max_users' => (int) $r->max_users,
                'conns' => (int) $r->conns,
                'udp_conns' => (int) $r->udp_conns,
                'silent' => (int) $r->silent,
                'silent_ratio' => (int) $r->conns > 0 ? round((int) $r->silent / (int) $r->conns, 4) : 0,
                'up' => (int) $r->up,
                'down' => (int) $r->down,
                'share' => round(((int) $r->up + (int) $r->down) / $bytesTotal, 4),
                'days' => (int) $r->days,
            ];
            $extra = $extras[$r->name] ?? [];
            if (isset($extra['sites'])) {
                $item['sites'] = (int) $extra['sites'];
            }
            if (isset($extra['ports'])) {
                $item['ports'] = (int) $extra['ports'];
            }
            if ($kind === 'net') {
                $item['users'] = array_map(
                    fn($uid) => ['id' => (int) $uid, 'email' => $emails[$uid] ?? null],
                    array_slice($extra['user_ids'] ?? [], 0, 20)
                );
            }
            return $item;
        })->values()->all();

        return ['total' => $total, 'days' => $days, 'items' => $items];
    }

    /** 某个站点上流量最大的用户（只记每天流量最大的 500 个站点的前 20 名） */
    public static function siteUsers(string $site, string $from, string $to, int $limit = 50): array
    {
        $rows = DB::table('v2_access_stat_site_user')
            ->where('site', $site)
            ->whereBetween('dt', [$from, $to])
            ->groupBy('user_id')
            ->orderByDesc('bytes')
            ->limit(max(1, min(200, $limit)))
            ->get(['user_id', DB::raw('SUM(conns) as conns'), DB::raw('SUM(bytes) as bytes'), DB::raw('COUNT(*) as days')]);
        $emails = User::query()->whereIn('id', $rows->pluck('user_id'))->pluck('email', 'id');
        return $rows->map(fn($r) => [
            'user_id' => (int) $r->user_id,
            'email' => $emails[$r->user_id] ?? null,
            'conns' => (int) $r->conns,
            'bytes' => (int) $r->bytes,
            'days' => (int) $r->days,
        ])->values()->all();
    }

    /** 各节点：连接、流量、日均用户、无回应比例、UDP 占比、连接时长 */
    public static function nodes(string $from, string $to): array
    {
        $rows = DB::table('v2_access_stat_day')
            ->whereBetween('dt', [$from, $to])
            ->where('node_type', '!=', '')
            ->get();
        $nodes = [];
        foreach ($rows as $r) {
            $key = "{$r->node_type}-{$r->node_id}";
            $n = $nodes[$key] ?? [
                'node' => $key, 'node_type' => (string) $r->node_type, 'node_id' => (int) $r->node_id,
                'user_days' => 0, 'max_users' => 0, 'days' => 0, 'conns' => 0, 'udp_conns' => 0, 'silent' => 0,
                'up' => 0, 'down' => 0, 'seconds' => 0, 'hist' => [],
            ];
            $n['days']++;
            $n['user_days'] += (int) $r->users;
            $n['max_users'] = max($n['max_users'], (int) $r->users);
            foreach (['conns', 'udp_conns', 'silent', 'up', 'down', 'seconds'] as $k) {
                $n[$k] += (int) $r->{$k};
            }
            foreach (self::histogram($r->durations) as $bucket => $count) {
                $n['hist'][$bucket] = ($n['hist'][$bucket] ?? 0) + $count;
            }
            $nodes[$key] = $n;
        }
        $names = self::nodeNames(array_map(fn($n) => $n['node_id'], $nodes));
        $total = max(1, array_sum(array_map(fn($n) => $n['up'] + $n['down'], $nodes)));
        $out = [];
        foreach ($nodes as $n) {
            $out[] = [
                'node' => $n['node'],
                'node_type' => $n['node_type'],
                'node_id' => $n['node_id'],
                'name' => $names[$n['node_id']] ?? null,
                'avg_users' => round($n['user_days'] / max(1, $n['days']), 1),
                'max_users' => $n['max_users'],
                'conns' => $n['conns'],
                'udp_ratio' => $n['conns'] > 0 ? round($n['udp_conns'] / $n['conns'], 4) : 0,
                'silent' => $n['silent'],
                'silent_ratio' => $n['conns'] - $n['udp_conns'] > 0 ? round($n['silent'] / ($n['conns'] - $n['udp_conns']), 4) : 0,
                'up' => $n['up'],
                'down' => $n['down'],
                'share' => round(($n['up'] + $n['down']) / $total, 4),
                'avg_seconds' => $n['conns'] > 0 ? round($n['seconds'] / $n['conns'], 1) : null,
                'p50_seconds' => AccessStatAccumulator::quantile($n['hist'], 0.5),
                'p90_seconds' => AccessStatAccumulator::quantile($n['hist'], 0.9),
                'days' => $n['days'],
            ];
        }
        usort($out, fn($a, $b) => ($b['up'] + $b['down']) <=> ($a['up'] + $a['down']));
        return $out;
    }

    /** 一天里各小时的平均：用户、连接、流量 */
    public static function hours(string $from, string $to, ?string $node = null): array
    {
        [$type, $id] = self::node($node);
        $rows = DB::table('v2_access_stat_hour')
            ->whereBetween('dt', [$from, $to])
            ->where('node_type', $type)
            ->where('node_id', $id)
            ->groupBy('hour')
            ->get(['hour', DB::raw('SUM(users) as users'), DB::raw('MAX(users) as max_users'), DB::raw('SUM(conns) as conns'),
                DB::raw('SUM(up) as up'), DB::raw('SUM(down) as down'), DB::raw('COUNT(*) as days')])
            ->keyBy('hour');
        $out = [];
        for ($h = 0; $h < 24; $h++) {
            $r = $rows[$h] ?? null;
            $days = max(1, (int) ($r->days ?? 1));
            $out[] = [
                'hour' => $h,
                'avg_users' => $r ? round((int) $r->users / $days, 1) : 0,
                'max_users' => $r ? (int) $r->max_users : 0,
                'avg_conns' => $r ? (int) round((int) $r->conns / $days) : 0,
                'avg_up' => $r ? (int) round((int) $r->up / $days) : 0,
                'avg_down' => $r ? (int) round((int) $r->down / $days) : 0,
            ];
        }
        return $out;
    }

    /** 用户排行：流量、连接、站点数、来源网段数、无回应的连接 */
    public static function users(string $from, string $to, string $sort, int $limit, ?int $userId = null): array
    {
        $order = match ($sort) {
            'conns' => 'conns',
            'sites' => 'max_sites',
            'sources' => 'max_nets',
            'silent' => 'silent',
            default => 'bytes',
        };
        $rows = DB::table('v2_access_stat_user')
            ->whereBetween('dt', [$from, $to])
            ->when($userId, fn($q) => $q->where('user_id', $userId))
            ->groupBy('user_id')
            ->orderByDesc($order)
            ->orderBy('user_id')
            ->limit(max(1, min(self::MAX_LIMIT, $limit)))
            ->get([
                'user_id',
                DB::raw('SUM(conns) as conns'),
                DB::raw('SUM(udp_conns) as udp_conns'),
                DB::raw('SUM(silent) as silent'),
                DB::raw('SUM(up) as up'),
                DB::raw('SUM(down) as down'),
                DB::raw('SUM(up + down) as bytes'),
                DB::raw('MAX(sites) as max_sites'),
                DB::raw('MAX(source_ips) as max_ips'),
                DB::raw('MAX(source_nets) as max_nets'),
                DB::raw('MAX(nodes) as max_nodes'),
                DB::raw('MAX(ports) as max_ports'),
                DB::raw('COUNT(*) as days'),
            ]);
        $users = User::query()->whereIn('id', $rows->pluck('user_id'))->get(['id', 'email', 'plan_id', 'banned'])->keyBy('id');
        return $rows->map(fn($r) => [
            'user_id' => (int) $r->user_id,
            'email' => $users[$r->user_id]->email ?? null,
            'banned' => (bool) ($users[$r->user_id]->banned ?? false),
            'conns' => (int) $r->conns,
            'udp_conns' => (int) $r->udp_conns,
            'silent' => (int) $r->silent,
            'up' => (int) $r->up,
            'down' => (int) $r->down,
            'max_sites' => (int) $r->max_sites,
            'max_ips' => (int) $r->max_ips,
            'max_nets' => (int) $r->max_nets,
            'max_nodes' => (int) $r->max_nodes,
            'max_ports' => (int) $r->max_ports,
            'days' => (int) $r->days,
        ])->values()->all();
    }

    /** @return array<int,int> */
    public static function histogram(mixed $json): array
    {
        $out = [];
        foreach ((array) (json_decode((string) $json, true) ?: []) as $bucket => $count) {
            $out[(int) $bucket] = (int) $count;
        }
        return $out;
    }

    /**
     * @param int[] $ids
     * @return array<int,string>
     */
    public static function nodeNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        return Server::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn($n) => (string) $n)->all();
    }
}
