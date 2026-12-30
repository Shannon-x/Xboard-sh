<?php

namespace App\Services\Unpaid;

use App\Jobs\SendEmailJob;
use App\Models\Order;
use App\Models\PaymentVerification;
use App\Models\Plan;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Services\Mail\DeliveryMonitor;
use App\Services\Mail\MailLane;
use App\Services\PaymentEnforcement;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

/**
 * 没收到钱的单退回开通前、以及之后钱到了重新开通时，发给用户的邮件。
 *
 * 交易类邮件（用户关了通知也发），走面板自己的邮件通道。版式借用各邮件主题的 accountStatus 模板，
 * 站长自定义的主题里没有它时回落到通用 notify，内容是同一份纯文本。发不出去只记日志，不影响处置。
 */
final class UnpaidNotifier
{
    private const PERIODS = [
        Plan::PERIOD_MONTHLY => '月付', Plan::PERIOD_QUARTERLY => '季付', Plan::PERIOD_HALF_YEARLY => '半年付',
        Plan::PERIOD_YEARLY => '年付', Plan::PERIOD_TWO_YEARLY => '两年付', Plan::PERIOD_THREE_YEARLY => '三年付',
        Plan::PERIOD_ONETIME => '一次性',
    ];

    public static function reverted(PaymentVerification $row): bool
    {
        $user = User::find($row->user_id);
        if (!$user) {
            return false;
        }
        $snapshot = (array) $row->revert_snapshot;
        if ($row->subject_type === PaymentVerification::SUBJECT_RECHARGE) {
            return self::mail($user, '您的充值没有付款成功', [
                'tone' => 'warn',
                'intro' => '您的这笔充值没有付款成功。',
                'rows' => self::rows($row) + ['现在的余额' => '¥' . PaymentEnforcement::yuan((int) $user->balance)],
                'paragraphs' => [
                    '当时支付渠道误报了付款成功，系统提前给您加了余额。我们先后核对了两次，都没有收到这笔付款，所以把这笔余额撤回了。之前发给您的收据请忽略。',
                    '想继续充值的话，请登录官网重新下单付款。',
                    ...self::closing(),
                ],
                'action_label' => '登录官网',
            ]);
        }

        $paragraphs = ['当时支付渠道误报了付款成功，系统提前给您开通了。我们先后核对了两次，都没有收到这笔付款，所以' . match ($snapshot['kind'] ?? null) {
            'topup', 'wallet' => '把这笔订单加的流量收回了，您原来的套餐不受影响',
            'reset' => '把已用流量恢复到了重置之前，您原来的套餐不受影响',
            default => '把您的套餐恢复到了下单前的样子',
        } . '。之前发给您的收据请忽略。'];
        if ((int) ($snapshot['balance_returned'] ?? 0) > 0) {
            $paragraphs[] = '下单时用余额抵扣的 ¥' . PaymentEnforcement::yuan((int) $snapshot['balance_returned']) . ' 已经退回您的余额。';
        }
        return self::mail($user, '您的订单没有付款成功', [
            'tone' => 'warn',
            'intro' => '您的这笔订单没有付款成功。',
            'rows' => self::rows($row) + ['现在的套餐' => self::planLine($user)],
            'paragraphs' => [...$paragraphs, '想继续用的话，请登录官网重新下单付款。', ...self::closing()],
            'action_label' => '登录官网',
        ]);
    }

    public static function reopened(PaymentVerification $row): bool
    {
        $user = User::find($row->user_id);
        if (!$user) {
            return false;
        }
        $recharge = $row->subject_type === PaymentVerification::SUBJECT_RECHARGE;
        return self::mail($user, $recharge ? '您的充值已经到账' : '您的订单已经开通', [
            'tone' => 'ok',
            'intro' => $recharge ? '您这笔充值的付款已经到账，余额已经加上了。' : '您这笔订单的付款已经到账，已经给您开通了。',
            'rows' => self::rows($row) + ($recharge
                ? ['现在的余额' => '¥' . PaymentEnforcement::yuan((int) $user->balance)]
                : ['现在的套餐' => self::planLine($user)]),
            'paragraphs' => ['之前通知您没有付款成功，是因为当时还查不到这笔钱。不需要再付一次。', '给您添麻烦了，非常抱歉。'],
            'action_label' => '登录官网',
        ]);
    }

    /** @return list<string> */
    private static function closing(): array
    {
        return [
            '如果您的账单里确实有这笔扣款，请提交工单并附上账单截图，我们马上核对。钱到账以后，系统也会自动处理。',
            '给您添麻烦了，非常抱歉。',
        ];
    }

    /** @return array<string, string> */
    private static function rows(PaymentVerification $row): array
    {
        if ($row->subject_type === PaymentVerification::SUBJECT_RECHARGE) {
            $subject = RechargeOrder::find($row->subject_id);
            $name = '余额充值';
        } else {
            $subject = Order::find($row->subject_id);
            $name = $subject ? self::orderName($subject) : '';
        }
        return array_filter([
            '订单' => $name,
            '金额' => '¥' . PaymentEnforcement::yuan((int) $row->expected_amount),
            '下单时间' => $subject ? date('Y-m-d H:i', (int) $subject->created_at) : '',
            '订单号' => $subject ? (string) $subject->trade_no : '',
        ]);
    }

    private static function orderName(Order $order): string
    {
        $plan = (string) (((array) ($order->plan_snapshot ?? []))['name'] ?? Plan::whereKey($order->plan_id)->value('name'));
        $plan = $plan !== '' ? "「{$plan}」" : '';
        return match (true) {
            (string) $order->period === Plan::PERIOD_TRAFFIC_TOPUP => $plan . '流量加购',
            (string) $order->period === Plan::PERIOD_RESET_TRAFFIC => $plan . '流量重置',
            default => $plan . (Order::$typeMap[(int) $order->type] ?? '')
                . (isset(self::PERIODS[$order->period]) ? '（' . self::PERIODS[$order->period] . '）' : ''),
        };
    }

    private static function planLine(User $user): string
    {
        $plan = $user->plan_id ? Plan::find($user->plan_id) : null;
        if (!$plan) {
            return '没有套餐';
        }
        if ($user->expired_at === null) {
            return $plan->name . '，长期有效';
        }
        $expiredAt = (int) $user->expired_at;
        return $plan->name . '，' . date('Y-m-d H:i', $expiredAt) . ($expiredAt <= time() ? ' 已到期' : ' 到期');
    }

    /** @param array{tone: string, intro: string, rows: array<string, string>, paragraphs: list<string>, action_label: string} $data */
    private static function mail(User $user, string $title, array $data): bool
    {
        if (!$user->email || DeliveryMonitor::suppressed($user)) {
            return false;
        }
        $name = (string) admin_setting('app_name', 'XBoard');
        $url = (string) admin_setting('app_url');
        $view = 'mail.' . admin_setting('email_template', 'default') . '.accountStatus';
        try {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'user_id' => (int) $user->id,
                'subject' => $title . ' - ' . $name,
                'template_name' => View::exists($view) ? 'accountStatus' : 'notify',
                'template_value' => $data + [
                    'name' => $name,
                    'url' => $url,
                    'title' => $title,
                    'quote' => null,
                    'action_url' => $url,
                    'content' => implode("\n\n", [
                        $data['intro'],
                        implode("\n", array_map(fn ($k, $v) => "{$k}：{$v}", array_keys($data['rows']), $data['rows'])),
                        ...$data['paragraphs'],
                    ]),
                ],
            ], MailLane::TRANSACTIONAL);
        } catch (\Throwable $e) {
            Log::warning('[unpaid] 邮件通知入队失败', ['user_id' => $user->id, 'title' => $title, 'error' => $e->getMessage()]);
            return false;
        }
        return true;
    }
}
