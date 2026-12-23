<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\User as UserModel;
use App\Services\AuthService;
use App\Services\Ban\BanAppealService;
use Auth;
use Closure;
use Illuminate\Support\Facades\Cache;

class User
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user instanceof UserModel) {
            throw new ApiException('未登录或登陆已过期', 403);
        }
        // 封禁只在登录时检查不够：封号前签发的 token 仍然有效（直接改库不吊销会话），
        // 2026-10 被封的渗透小号拿旧 token 照样能开工单、下单。每个请求按库里的 banned 再拦一次。
        // 允许申诉时放行看封禁详情、提交申诉、在申诉工单里沟通这几条，其余 423（前端遇到 401 / 403 会清掉登录态）。
        if ($user->banned) {
            if (!BanAppealService::mayEnter($user) || AuthService::isMcpToken($user->currentAccessToken())) {
                throw new ApiException(__('Your account has been suspended'), 403);
            }
            if (!self::pathIn($request, self::BANNED_ALLOWED)) {
                throw new ApiException(__('Your account has been suspended'), 423, ['reason' => 'banned']);
            }
            return $next($request);
        }
        // 注销冷静期：账号已停用，只放行看注销进度、撤回和退出登录等几条（见 AccountDeletionService）。
        // 用 423 而不是 401 / 403：前端遇到 401 / 403 会清掉登录态跳登录页，用户就没法撤回了。
        if ($user->deletion_due_at !== null && !self::pathIn($request, self::PENDING_DELETION_ALLOWED)) {
            throw new ApiException(__('Your account is scheduled for deletion. Log in and cancel the request to keep using it.'), 423);
        }
        // AI 助手（MCP）令牌只认 /mcp：面板接口能改密码、提现、看订阅链接，绝不能被它调用。
        // 只看令牌能力，现有会话令牌（user / 两步验证上线前的 *）行为不变。
        if (AuthService::isMcpToken($user->currentAccessToken())) {
            throw new ApiException(__('This token can only be used by the AI assistant'), 403);
        }
        return $next($request);
    }

    /** 注销冷静期里还能调的用户接口（路径相对 /api/v1/user/） */
    private const PENDING_DELETION_ALLOWED = [
        'info', 'checkLogin', 'logout', 'comm/config', 'getActiveSession', 'removeActiveSession',
        'account-deletion/status', 'account-deletion/cancel',
    ];

    /**
     * 被封禁时还能调的用户接口。ticket/reply 只能回自己那张申诉工单、ticket/attachment/upload 只在写申诉时能传，
     * 由控制器按 BanAppealService 再查一道；开新工单只能走 ban/appeal。
     */
    private const BANNED_ALLOWED = [
        'info', 'checkLogin', 'logout', 'comm/config', 'ban/status', 'ban/appeal',
        'ticket/fetch', 'ticket/reply', 'ticket/attachment/upload', 'ticket/attachment/delete',
    ];

    /** @param list<string> $allowedPaths */
    private static function pathIn($request, array $allowedPaths): bool
    {
        $path = trim((string) $request->path(), '/');
        foreach ($allowedPaths as $allowed) {
            if (preg_match('#(^|/)user/' . preg_quote($allowed, '#') . '$#', $path)) {
                return true;
            }
        }
        return false;
    }
}
