<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingDocument;
use App\Models\RefundQr;
use App\Models\RefundRequest;
use App\Services\Refund\RefundException;
use App\Services\Refund\RefundOperator;
use App\Services\Refund\RefundPresenter;
use App\Services\Refund\RefundQueue;
use App\Services\Refund\RefundService;
use App\Services\Refund\RefundSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 后台「退款」页：退款单列表 / 详情 / 认领、释放、完成、拒绝，以及退款规则和机器人的设置。
 *
 * 这里和 Telegram 群里的按钮走的是同一套 RefundService，谁先点谁生效；
 * 后台处理完之后群里的卡片由机器人下一轮同步自动改掉。
 */
class RefundController extends Controller
{
    public function fetch(Request $request)
    {
        $query = RefundQueue::ordered(RefundQueue::filter(
            $request->filled('status') ? (string) $request->input('status') : null,
            $request->filled('keyword') ? (string) $request->input('keyword') : null,
        ));
        $page = $query->paginate(
            perPage: max(1, min(100, $request->integer('pageSize', 15))),
            page: max(1, $request->integer('current', 1)),
        );

        return response([
            'data' => RefundPresenter::cards($page->items()),
            'total' => $page->total(),
        ]);
    }

    /** 页头的概览数字，也给侧栏角标用 */
    public function stats()
    {
        return $this->success(RefundQueue::stats());
    }

    public function detail(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $refund = RefundRequest::find((int) $request->input('id'));
        if (!$refund) {
            return $this->fail([400, '退款单不存在']);
        }
        return $this->success($this->present($refund));
    }

    /**
     * 用户上传的收款码。单独一个接口按需取（一张一两百 KB），详情和操作结果里只带 has_qr。
     * 图在私有 S3 桶里，由这里取出来转成 data URL，不给桶的直链。
     */
    public function qr(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $qr = RefundQr::find((int) $request->input('id'));
        if (!$qr) {
            return $this->fail([400, '这笔退款没有收款码']);
        }
        if ($qr->isPurged()) {
            return $this->fail([400, '收款码已在 ' . date('Y-m-d', (int) $qr->purged_at) . ' 按保留期删除']);
        }
        try {
            $dataUrl = $qr->dataUrl();
        } catch (\RuntimeException $e) {
            Log::warning('[refund] 后台取收款码失败', ['refund_id' => $qr->refund_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            return $this->fail([500, '收款码暂时取不到，请稍后再试']);
        }
        return $this->success([
            'data_url' => $dataUrl,
            'width' => (int) $qr->width,
            'height' => (int) $qr->height,
            'uploaded_at' => (int) $qr->created_at,
        ]);
    }

    public function claim(Request $request)
    {
        return $this->act($request, fn (RefundService $s, RefundRequest $r, RefundOperator $op) => $s->claim($r, $op));
    }

    public function release(Request $request)
    {
        return $this->act($request, fn (RefundService $s, RefundRequest $r, RefundOperator $op) => $s->release($r, $op));
    }

    /** 确认已退款。gateway_refund_no 选填：网关后台的退款流水号，方便日后对账 */
    public function complete(Request $request)
    {
        $request->validate(['gateway_refund_no' => 'nullable|string|max:128']);
        return $this->act($request, fn (RefundService $s, RefundRequest $r, RefundOperator $op) => $s->complete($r, $op, $request->input('gateway_refund_no')));
    }

    public function reject(Request $request)
    {
        $request->validate([
            'code' => 'required|string|in:' . implode(',', array_keys(RefundRequest::REJECT_CODES)),
            'text' => 'nullable|string|max:500',
        ]);
        return $this->act($request, fn (RefundService $s, RefundRequest $r, RefundOperator $op) => $s->reject($r, $op, (string) $request->input('code'), $request->input('text')));
    }

    /** 撤回拒绝：把误拒的退款单放回待处理（账户重新冻结）。只有后台有这个入口，群里没有 */
    public function reopen(Request $request)
    {
        return $this->act($request, fn (RefundService $s, RefundRequest $r, RefundOperator $op) => $s->reopen($r, $op));
    }

    /** 退款规则 + 机器人设置（不含密钥本身），以及拒绝理由的可选项 */
    public function config()
    {
        return $this->success($this->configPayload());
    }

    public function saveConfig(Request $request)
    {
        $data = $request->validate(RefundSettings::RULES);
        RefundSettings::save($data);
        return $this->success($this->configPayload());
    }

    /**
     * 生成（或重新生成）机器人接口密钥。明文只在这一次返回，之后后台只显示「已设置」；
     * 重新生成后旧密钥立刻失效，机器人要换上新的才能继续工作。
     */
    public function rotateToken()
    {
        $token = Str::random(48);
        admin_setting(['refund_bot_token' => $token]);
        return $this->success(['token' => $token] + $this->configPayload());
    }

    private function configPayload(): array
    {
        $rejects = [];
        foreach (RefundRequest::REJECT_CODES as $code => $text) {
            $rejects[] = [
                'code' => $code,
                'text' => $text,
                'label' => RefundRequest::REJECT_LABELS[$code] ?? $text,
                // 拒绝时能不能改写这段话（custom 必须写；收款码无效可以把预设改成「您上传的是支付宝账单截图…」）
                'editable' => $code === 'custom' || in_array($code, RefundRequest::EDITABLE_REJECT_CODES, true),
                // 用这个理由拒绝后，用户能在订单页就同一张订单重新申请
                'resubmit' => in_array($code, RefundRequest::RESUBMIT_CODES, true),
            ];
        }
        return [
            'settings' => RefundSettings::fromSettings()->toArray(),
            'reject_codes' => $rejects,
            'reasons' => RefundRequest::REASONS,
            // 机器人的 PANEL_URL 填后台自己访问接口用的这个地址即可（同机部署时换成内网地址更好），
            // 接口都在它下面的 /api/v2/refund-bot
            'panel_url' => request()->getSchemeAndHttpHost(),
        ];
    }

    private function act(Request $request, callable $do)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        $refund = RefundRequest::find((int) $request->input('id'));
        if (!$refund) {
            return $this->fail([400, '退款单不存在']);
        }
        try {
            $refund = $do(new RefundService(), $refund, RefundOperator::fromAdmin($request->user()));
        } catch (RefundException $e) {
            // 状态冲突时把退款单现在的样子一并带回去，前端直接刷新这一行
            $fresh = RefundRequest::find($refund->id);
            return $this->fail([400, $e->getMessage()], ['reason' => $e->reason, 'refund' => $fresh ? $this->present($fresh) : null]);
        }
        return $this->success($this->present($refund));
    }

    private function present(RefundRequest $refund): array
    {
        $card = RefundPresenter::card($refund);
        $doc = BillingDocument::where('refund_id', $refund->id)->first();
        $card['document'] = $doc ? [
            'id' => (int) $doc->id,
            'doc_no' => (string) $doc->doc_no,
            'download_path' => $doc->downloadPath(time() + BillingDocument::ADMIN_LINK_TTL),
            'sent_at' => $doc->sent_at ? (int) $doc->sent_at : null,
            'channel' => $doc->channel,
        ] : null;
        return $card;
    }
}
