<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Ban\BanAppealService;
use App\Services\TicketAttachmentService;
use Illuminate\Http\Request;

/**
 * 用户端封禁详情与申诉。被封的账号登录后只能用这两条，加上在申诉工单里来回沟通用的工单接口
 * （见中间件 User::BANNED_ALLOWED）。两条都登记在 sufe-middleware-rs 的 pathname.rs。
 */
class BanController extends Controller
{
    /** 为什么被封、能不能申诉、申诉进行到哪一步 */
    public function status(Request $request)
    {
        return $this->success(BanAppealService::status(User::findOrFail($request->user()->id)));
    }

    /** 提交申诉；沟通和补充截图走 /ticket/reply */
    public function appeal(Request $request)
    {
        $data = $request->validate([
            'message' => 'required|string|max:10000',
            'attachment_ids' => 'nullable|array|max:10',
            'attachment_ids.*' => 'integer|min:1',
        ]);
        $user = User::findOrFail($request->user()->id);
        $attachmentIds = (new TicketAttachmentService())->validatePendingIds($data['attachment_ids'] ?? [], $user->id);
        (new BanAppealService())->submit($user, $data['message'], $attachmentIds);
        return $this->success(BanAppealService::status($user->refresh()));
    }
}
