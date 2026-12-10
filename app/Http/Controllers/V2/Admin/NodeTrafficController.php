<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\AccessStat\NodeTrafficQuery;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * 后台「节点流量」：全部节点的流量排行、走势，和单个节点上流量最大的用户（只给管理员，用户端没有任何节点流量）。
 * 节点详情里有用户邮箱，所以和访问记录一样用 POST，只读令牌调不到。
 */
class NodeTrafficController extends Controller
{
    public function overview(Request $request)
    {
        [$from, $to] = $this->range($request);
        return $this->success(NodeTrafficQuery::overview($from, $to));
    }

    public function node(Request $request)
    {
        [$from, $to] = $this->range($request);
        $id = (int) $request->validate(['id' => 'required|integer|min:1'])['id'];
        return $this->success(NodeTrafficQuery::node($id, $from, $to));
    }

    /** @return array{0:string,1:string} 默认最近 7 天（含今天），最多 62 天（按天统计只留两个月） */
    private function range(Request $request): array
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $to = isset($data['to']) ? Carbon::parse($data['to']) : today();
        $from = isset($data['from']) ? Carbon::parse($data['from']) : $to->copy()->subDays(6);
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) >= NodeTrafficQuery::MAX_DAYS) {
            $from = $to->copy()->subDays(NodeTrafficQuery::MAX_DAYS - 1);
        }
        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }
}
