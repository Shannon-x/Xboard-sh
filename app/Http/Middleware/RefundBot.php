<?php

namespace App\Http\Middleware;

use App\Services\Refund\RefundSettings;
use Closure;
use Illuminate\Http\Request;

/**
 * 退款机器人（AirsufeRefundBot）接口的鉴权：Authorization: Bearer <后台生成的接口密钥>。
 * 没设置密钥时整组接口 404，看起来和不存在一样；密钥不对 401。
 */
class RefundBot
{
    public function handle(Request $request, Closure $next)
    {
        $expected = RefundSettings::botToken();
        if ($expected === '') {
            abort(404);
        }
        $given = (string) $request->bearerToken();
        if ($given === '' || !hash_equals($expected, $given)) {
            return response()->json(['error' => ['reason' => 'unauthorized', 'message' => '接口密钥不正确']], 401);
        }
        return $next($request);
    }
}
