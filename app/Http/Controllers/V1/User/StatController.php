<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\TrafficLogResource;
use App\Models\StatUser;
use App\Services\StatisticalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StatController extends Controller
{
    /** 按天统计只留两个月（reset:log），再往前要不到 */
    private const MAX_DAYS = 62;

    /**
     * 自己每天在各倍率节点上用了多少（计费流量 = 实际流量 × 倍率）。
     *
     * 不带参数：本月 1 号起（老前端的口径，月初那几天几乎是空的）。
     * days=N：最近 N 天（含今天），最多 62 天，前端的「近 7 天 / 30 天 / 60 天」用它。
     */
    public function getTrafficLog(Request $request)
    {
        $days = (int) $request->input('days', 0);
        $startDate = $days > 0
            ? now()->startOfDay()->subDays(min(self::MAX_DAYS, $days) - 1)->timestamp
            : now()->startOfMonth()->timestamp;
        $records = StatUser::query()
            ->where('user_id', $request->user()->id)
            ->where('record_at', '>=', $startDate)
            ->orderBy('record_at', 'DESC')
            ->get();

        $data = TrafficLogResource::collection(collect($records));
        return $this->success($data);
    }
}
