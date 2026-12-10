<?php

namespace App\Services\AccessStat;

use App\Models\Server;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 后台「节点流量」：全部节点（Go 版 V2bX 和 Rust 节点都算）每天的上下行。
 *
 * 数据是节点流量上报累计出来的 v2_stat_server（实际流量，不乘倍率），reset:log 只留两个月。
 * Rust 节点另有访问记录，能多给「日均用户」「这个节点上流量最大的用户和站点」「各小时走势」。
 */
final class NodeTrafficQuery
{
    /** v2_stat_server 只留两个月 */
    public const MAX_DAYS = 62;

    /** 每个节点在一段日期里的流量、占比、和上一段同样长的日期比，以及每天的走势 */
    public static function overview(string $from, string $to): array
    {
        [$fromAt, $toAt, $days] = self::window($from, $to);
        $span = $toAt - $fromAt + 86400;

        $stats = DB::table('v2_stat_server')
            ->where('record_type', 'd')
            ->whereBetween('record_at', [$fromAt, $toAt])
            ->groupBy('server_id', 'record_at')
            ->get(['server_id', 'record_at', DB::raw('SUM(u) as u'), DB::raw('SUM(d) as d')]);
        $previous = DB::table('v2_stat_server')
            ->where('record_type', 'd')
            ->whereBetween('record_at', [$fromAt - $span, $fromAt - 1])
            ->groupBy('server_id')
            ->selectRaw('server_id, SUM(u + d) as total')
            ->pluck('total', 'server_id');

        $dayIndex = array_flip($days);
        $perNode = [];
        $daily = array_fill(0, count($days), 0);
        foreach ($stats as $row) {
            $id = (int) $row->server_id;
            $dt = Carbon::createFromTimestamp((int) $row->record_at, config('app.timezone'))->format('Y-m-d');
            $i = $dayIndex[$dt] ?? null;
            $n = $perNode[$id] ?? ['u' => 0, 'd' => 0, 'series' => array_fill(0, count($days), 0)];
            $n['u'] += (int) $row->u;
            $n['d'] += (int) $row->d;
            if ($i !== null) {
                $n['series'][$i] += (int) $row->u + (int) $row->d;
                $daily[$i] += (int) $row->u + (int) $row->d;
            }
            $perNode[$id] = $n;
        }

        $access = DB::table('v2_access_stat_day')
            ->whereBetween('dt', [$from, $to])
            ->where('node_type', '!=', '')
            ->groupBy('node_id')
            ->get(['node_id', DB::raw('SUM(users) as user_days'), DB::raw('COUNT(*) as days'), DB::raw('SUM(conns) as conns')])
            ->keyBy('node_id');

        $total = array_sum(array_map(fn($n) => $n['u'] + $n['d'], $perNode));
        $servers = Server::query()->orderBy('sort')->orderBy('id')->get();
        $seen = [];
        $nodes = [];
        foreach ($servers as $server) {
            $seen[$server->id] = true;
            $nodes[] = self::row((int) $server->id, $server, $perNode[$server->id] ?? null, $previous[$server->id] ?? null, $access[$server->id] ?? null, $total, count($days));
        }
        // 已经删掉的节点，这段时间里还有流量的也列出来，不然合计对不上
        foreach ($perNode as $id => $n) {
            if (!isset($seen[$id])) {
                $nodes[] = self::row((int) $id, null, $n, $previous[$id] ?? null, $access[$id] ?? null, $total, count($days));
            }
        }
        usort($nodes, fn($a, $b) => $b['total'] <=> $a['total'] ?: $a['id'] <=> $b['id']);

        $totalU = array_sum(array_map(fn($n) => $n['u'], $perNode));
        return [
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'daily' => $daily,
            'total' => ['u' => $totalU, 'd' => $total - $totalU, 'total' => $total, 'previous' => (int) $previous->sum()],
            'nodes' => $nodes,
        ];
    }

    /** 一个节点：每天的上下行；Rust 节点再加流量最大的用户、站点和各小时走势 */
    public static function node(int $id, string $from, string $to): array
    {
        [$fromAt, $toAt, $days] = self::window($from, $to);
        $server = Server::query()->find($id);
        $rows = DB::table('v2_stat_server')
            ->where('record_type', 'd')
            ->where('server_id', $id)
            ->whereBetween('record_at', [$fromAt, $toAt])
            ->groupBy('record_at')
            ->get(['record_at', DB::raw('SUM(u) as u'), DB::raw('SUM(d) as d')]);
        $series = array_fill_keys($days, ['u' => 0, 'd' => 0]);
        foreach ($rows as $row) {
            $dt = Carbon::createFromTimestamp((int) $row->record_at, config('app.timezone'))->format('Y-m-d');
            if (isset($series[$dt])) {
                $series[$dt] = ['u' => (int) $row->u, 'd' => (int) $row->d];
            }
        }

        $users = DB::table('v2_access_log_user_day')
            ->where('node_id', $id)
            ->whereBetween('dt', [$from, $to])
            ->groupBy('user_id')
            ->orderByDesc('bytes')
            ->limit(20)
            ->get(['user_id', DB::raw('SUM(up) as up'), DB::raw('SUM(down) as down'), DB::raw('SUM(up + down) as bytes'), DB::raw('SUM(records) as records'), DB::raw('COUNT(DISTINCT dt) as days')]);
        $emails = User::query()->whereIn('id', $users->pluck('user_id'))->pluck('email', 'id');

        $key = $server ? "{$server->type}-{$id}" : null;
        $hasAccess = $key !== null && DB::table('v2_access_stat_day')->whereBetween('dt', [$from, $to])->where('node_id', $id)->where('node_type', '!=', '')->exists();
        $quality = null;
        if ($hasAccess) {
            foreach (AccessStatQuery::nodes($from, $to) as $n) {
                if ($n['node_id'] === $id) {
                    $quality = $n;
                }
            }
        }

        return [
            'from' => $from,
            'to' => $to,
            'server' => $server ? [
                'id' => $server->id, 'name' => $server->name, 'type' => $server->type, 'rate' => (string) $server->rate,
                'show' => (bool) $server->show, 'is_online' => (int) $server->is_online, 'online' => (int) $server->online,
            ] : null,
            'days' => array_map(fn($dt, $v) => ['dt' => $dt, 'u' => $v['u'], 'd' => $v['d']], array_keys($series), array_values($series)),
            'access_log' => $hasAccess,
            'quality' => $quality,
            'users' => $users->map(fn($r) => [
                'user_id' => (int) $r->user_id,
                'email' => $emails[$r->user_id] ?? null,
                'up' => (int) $r->up,
                'down' => (int) $r->down,
                'records' => (int) $r->records,
                'days' => (int) $r->days,
            ])->values(),
            'sites' => $hasAccess ? AccessStatQuery::rank('site', $from, $to, $key, 'traffic', 15)['items'] : [],
            'hours' => $hasAccess ? AccessStatQuery::hours($from, $to, $key) : [],
        ];
    }

    /** @return array{0:int,1:int,2:string[]} 起止日零点的时间戳和其间每一天 */
    private static function window(string $from, string $to): array
    {
        $tz = config('app.timezone');
        $start = Carbon::parse($from, $tz)->startOfDay();
        $end = Carbon::parse($to, $tz)->startOfDay();
        $days = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $days[] = $d->format('Y-m-d');
        }
        return [$start->getTimestamp(), $end->getTimestamp(), $days];
    }

    private static function row(int $id, ?Server $server, ?array $n, mixed $previous, ?object $access, int $total, int $dayCount): array
    {
        $u = (int) ($n['u'] ?? 0);
        $d = (int) ($n['d'] ?? 0);
        $prev = $previous === null ? null : (int) $previous;
        return [
            'id' => $id,
            'name' => $server ? (string) $server->name : null,
            'type' => $server ? (string) $server->type : null,
            'rate' => $server ? (string) $server->rate : null,
            'show' => $server ? (bool) $server->show : false,
            'deleted' => $server === null,
            'parent_id' => $server?->parent_id,
            'is_online' => $server ? (int) $server->is_online : 0,
            'online' => $server ? (int) $server->online : 0,
            'u' => $u,
            'd' => $d,
            'total' => $u + $d,
            'share' => $total > 0 ? round(($u + $d) / $total, 4) : 0,
            'previous' => $prev,
            'change' => $prev !== null && $prev > 0 ? round(($u + $d - $prev) / $prev, 4) : null,
            'avg_daily' => $dayCount > 0 ? (int) round(($u + $d) / $dayCount) : 0,
            'series' => $n['series'] ?? array_fill(0, $dayCount, 0),
            'avg_users' => $access ? round((int) $access->user_days / max(1, (int) $access->days), 1) : null,
            'conns' => $access ? (int) $access->conns : null,
        ];
    }
}
