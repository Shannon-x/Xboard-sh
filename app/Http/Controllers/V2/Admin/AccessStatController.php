<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\AccessStat\AccessStatQuery;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 后台「访问分析」：全站的站点、服务、节点、出站、端口、时段、用户和来源网段排行。
 *
 * 只读 access-log:rollup 算好的按天汇总表，不碰 S3。和访问记录一样全部用 POST、路径不以 fetch / detail 结尾：
 * 结果里有用户 ID 和来源网段，只读接口令牌调不到，每次查看都进后台审计日志（RequestLog）。
 */
class AccessStatController extends Controller
{
    private const MAX_DAYS = 400;

    public function overview(Request $request)
    {
        [$from, $to] = $this->range($request);
        $node = $request->validate(['node' => 'nullable|string|max:64'])['node'] ?? null;
        return $this->success(AccessStatQuery::overview($from, $to, $node));
    }

    public function rank(Request $request)
    {
        [$from, $to] = $this->range($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in(AccessStatQuery::KINDS)],
            'node' => 'nullable|string|max:64',
            'sort' => ['nullable', Rule::in(AccessStatQuery::SORTS)],
            'limit' => 'nullable|integer|min:1|max:' . AccessStatQuery::MAX_LIMIT,
            'search' => 'nullable|string|max:191',
        ]);
        return $this->success(AccessStatQuery::rank(
            $data['kind'],
            $from,
            $to,
            $data['node'] ?? null,
            $data['sort'] ?? 'traffic',
            (int) ($data['limit'] ?? 100),
            $data['search'] ?? null,
        ));
    }

    public function siteUsers(Request $request)
    {
        [$from, $to] = $this->range($request);
        $data = $request->validate(['site' => 'required|string|max:191', 'limit' => 'nullable|integer|min:1|max:200']);
        return $this->success(AccessStatQuery::siteUsers($data['site'], $from, $to, (int) ($data['limit'] ?? 50)));
    }

    public function nodes(Request $request)
    {
        [$from, $to] = $this->range($request);
        return $this->success(AccessStatQuery::nodes($from, $to));
    }

    public function hours(Request $request)
    {
        [$from, $to] = $this->range($request);
        $node = $request->validate(['node' => 'nullable|string|max:64'])['node'] ?? null;
        return $this->success(AccessStatQuery::hours($from, $to, $node));
    }

    public function users(Request $request)
    {
        [$from, $to] = $this->range($request);
        $data = $request->validate([
            'sort' => ['nullable', Rule::in(['traffic', 'conns', 'sites', 'sources', 'silent'])],
            'limit' => 'nullable|integer|min:1|max:' . AccessStatQuery::MAX_LIMIT,
            'user_id' => 'nullable|integer|min:1',
        ]);
        return $this->success(AccessStatQuery::users(
            $from,
            $to,
            $data['sort'] ?? 'traffic',
            (int) ($data['limit'] ?? 100),
            isset($data['user_id']) ? (int) $data['user_id'] : null,
        ));
    }

    /** @return array{0:string,1:string} 默认最近 7 天（含今天） */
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
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->copy()->subDays(self::MAX_DAYS - 1);
        }
        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }
}
