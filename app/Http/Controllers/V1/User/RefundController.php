<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Refund\RefundEligibility;
use App\Services\Refund\RefundException;
use App\Services\Refund\RefundPresenter;
use App\Services\Refund\RefundQrImage;
use App\Services\Refund\RefundService;
use App\Services\Refund\RefundSettings;
use Illuminate\Http\Request;

/**
 * 用户端自助退款：查资格、申请、撤销、我的退款单。
 *
 * 申请成功那一刻套餐就停用（账户恢复到这张订单开通前），前端在确认框里必须把这一点说清楚。
 * 有钱要原路退回时必须上传支付宝 / 微信收款码（check 返回的 qr_required），图会随卡片发给支付商。
 * 图里认不出二维码的（付款记录、账单截图）直接拒收，reason = qr_no_code。
 * 撤销只在冷静期内有效（policy.cancel_minutes；退款单的 can_cancel / cancel_until）：过了就交给支付渠道，不能撤销。
 */
class RefundController extends Controller
{
    /** 不符合条件 / 状态冲突时给用户看的兜底文案（前端按 reason 代码显示自己语言的文案，这里只是没改过的面板的退路） */
    private const MESSAGES = [
        'disabled' => '暂未开放自助退款',
        'in_progress' => '这张订单已有一笔退款正在处理',
        'already_refunded' => '这张订单已经退过款',
        'rejected' => '这张订单的退款申请未通过，不能再次申请',
        'not_completed' => '这张订单当前的状态不能退款',
        'type_unsupported' => '这类订单不支持自助退款，请联系客服',
        'manual_order' => '这张订单不支持自助退款，请联系客服',
        'free_order' => '这张订单没有实际付款',
        'window_passed' => '已超过可申请退款的时间',
        'account_restricted' => '账户状态异常，不能申请退款',
        'other_in_progress' => '您有另一笔退款正在处理',
        'quota_reached' => '已达到可自助退款的次数上限',
        'no_snapshot' => '这张订单不支持自助退款，请联系客服',
        'pending_order' => '请先取消还没支付的订单，再申请退款',
        'superseded' => '这张订单之后已有新的订单生效，不能自助退款，请联系客服',
        'payment_abnormal' => '这笔付款正在核对中，暂时不能退款，请联系客服',
        'traffic_exceeded' => '付款后使用的流量已超过可退款的上限',
        'cancel_locked' => '这笔退款已经提交给支付渠道处理，不能撤销了',
        'qr_required' => '请上传您的支付宝或微信收款码',
        'qr_invalid' => '收款码图片无法识别，请换一张清晰的截图',
        'qr_no_code' => RefundQrImage::NO_CODE_MESSAGE,
        'qr_upload_failed' => '收款码暂时没能保存，请稍后再试',
    ];

    /**
     * 一张订单的退款资格 + 它最近的一张退款单。订单详情页用：
     * 没有退款单时看 eligibility 决定显不显示「申请退款」，有退款单时显示进度。
     */
    public function check(Request $request)
    {
        $request->validate(['trade_no' => 'required|string|max:64']);
        $user = User::findOrFail($request->user()->id);
        $order = Order::where('trade_no', (string) $request->input('trade_no'))->where('user_id', $user->id)->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        $settings = RefundSettings::fromSettings();
        $refund = RefundRequest::where('order_id', $order->id)->orderByDesc('id')->first();
        $eligibility = RefundEligibility::check($user, $order, $settings);
        return $this->success([
            'policy' => $settings->policy(),
            'eligibility' => $eligibility,
            // 有钱要原路退回时，申请必须附支付宝 / 微信收款码（apply 的 qr_code）；纯余额支付的不用
            'qr_required' => (int) $eligibility['amount_cash'] > 0,
            'refund' => $refund ? RefundPresenter::forUser($refund) : null,
        ]);
    }

    /** 我的退款单：最近 50 张，新的在前。订单列表据此给订单打「退款处理中 / 已退款」的标 */
    public function fetch(Request $request)
    {
        $list = RefundRequest::where('user_id', $request->user()->id)->orderByDesc('id')->limit(50)->get();
        return $this->success($list->map(fn (RefundRequest $r) => RefundPresenter::forUser($r))->values());
    }

    public function apply(Request $request)
    {
        $request->validate([
            'trade_no' => 'required|string|max:64',
            'reason' => 'nullable|string|in:' . implode(',', RefundRequest::REASONS),
            'reason_text' => 'nullable|string|max:500',
            // 收款码：data URL（data:image/jpeg;base64,…）。前端先压缩到几百 KB 以内再传
            'qr_code' => 'nullable|string|max:' . (intdiv(RefundQrImage::MAX_INPUT_BYTES, 3) * 4 + 64),
        ]);
        $user = User::findOrFail($request->user()->id);
        $order = Order::where('trade_no', (string) $request->input('trade_no'))->where('user_id', $user->id)->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        try {
            // 解码、找二维码、重新编码图片在事务外做，不占着订单和用户的行锁
            $qr = RefundQrImage::fromInput($request->input('qr_code'), requireCode: RefundSettings::fromSettings()->qrScan);
            $refund = (new RefundService())->request($user, $order, $request->input('reason'), $request->input('reason_text'), $qr);
        } catch (RefundException $e) {
            return $this->refused($e);
        }
        return $this->success(RefundPresenter::forUser($refund));
    }

    public function cancel(Request $request)
    {
        $request->validate(['id' => 'required|integer']);
        $user = User::findOrFail($request->user()->id);
        $refund = RefundRequest::where('id', (int) $request->input('id'))->where('user_id', $user->id)->first();
        if (!$refund) {
            return $this->fail([400, '退款单不存在']);
        }
        try {
            $refund = (new RefundService())->cancel($user, $refund);
        } catch (RefundException $e) {
            return $this->refused($e);
        }
        return $this->success(RefundPresenter::forUser($refund));
    }

    private function refused(RefundException $e)
    {
        $reason = $e->reason;
        $code = str_starts_with($reason, 'not_eligible:') ? substr($reason, strlen('not_eligible:')) : $reason;
        $message = self::MESSAGES[$code] ?? $e->getMessage();
        if ($code === 'quota_reached' && ($days = RefundSettings::fromSettings()->quotaDays) > 0) {
            $message = "距上次自助退款不满 {$days} 天，暂时不能再申请";
        }
        return $this->fail([400, $message], ['reason' => $code]);
    }
}
