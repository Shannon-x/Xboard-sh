<?php

namespace App\Services\Ban;

use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserBan;
use App\Services\EnforcedUserPurge;
use App\Services\Mail\DeliveryMonitor;
use App\Services\Mail\MailLane;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

/**
 * 封禁相关的邮件：封禁通知、申诉有回复、申诉驳回、解封。
 *
 * 都是交易类邮件（不带通知类别，用户关了通知也发）。用各邮件主题的 accountStatus 模板；
 * 站长自定义的主题目录里没有这个模板时回落到通用 notify，内容是同一份纯文本。
 */
final class BanNotifier
{
    /** 封禁通知：原因、影响、怎么申诉，付款异常的还写明哪天自动删号 */
    public static function banned(UserBan $ban, string $lane = MailLane::TRANSACTIONAL): void
    {
        $user = User::find($ban->user_id);
        if (!$user || !$user->banned) {
            return;
        }
        $settings = BanSettings::fromSettings();
        $canAppeal = $settings->appeal && $ban->allow_appeal;
        $deleteAt = EnforcedUserPurge::scheduledFor($user, $ban);
        $next = [];
        if ($canAppeal) {
            $next[] = '如果您认为这是误判，可以用原来的邮箱和密码登录网站提交申诉，我们会在申诉工单里答复您。';
        } elseif ($settings->appeal) {
            $next[] = '您可以登录网站查看封禁详情，这次封禁不接受在线申诉。';
        }
        if ($deleteAt !== null) {
            $next[] = '如果没有申诉或申诉未通过，账号将在 ' . date('Y-m-d', $deleteAt) . ' 自动删除。';
        }
        $sent = self::mail($user, '您的账号已被封禁', [
            'tone' => 'warn',
            'intro' => '您的账号已被封禁，封禁期间订阅链接无法使用，也不能下单或使用其他功能。',
            'rows' => array_filter([
                '账号' => (string) $user->email,
                '封禁时间' => $ban->banned_at ? date('Y-m-d H:i', $ban->banned_at) : null,
                '封禁原因' => BanReason::label($ban->reason_code),
            ]),
            'quote' => self::reasonText($ban),
            'paragraphs' => $next,
            'action_label' => $canAppeal ? '查看详情并申诉' : ($settings->appeal ? '查看详情' : null),
        ], $lane);
        if ($sent) {
            $ban->notified_at = time();
            $ban->save();
        }
    }

    /** 管理员在申诉工单里回复了（还没下结论） */
    public static function appealReplied(User $user, Ticket $ticket, string $content): void
    {
        self::mail($user, '您的封禁申诉有新回复', [
            'tone' => 'info',
            'intro' => '我们回复了您的封禁申诉：',
            'quote' => $content,
            'paragraphs' => ['请登录网站查看并继续沟通。长时间没有回复的申诉会自动关闭。'],
            'action_label' => '查看并回复',
        ]);
    }

    public static function appealRejected(UserBan $ban, string $message): void
    {
        $user = User::find($ban->user_id);
        if (!$user) {
            return;
        }
        $blocker = BanAppealService::blocker($user, $ban);
        $next = [$blocker === null ? '如果有新的情况需要说明，您可以登录网站再次提交申诉。' : '这次封禁不再接受新的申诉。'];
        $deleteAt = EnforcedUserPurge::scheduledFor($user, $ban);
        if ($deleteAt !== null) {
            $next[] = '账号将在 ' . date('Y-m-d', $deleteAt) . ' 自动删除。';
        }
        self::mail($user, '您的封禁申诉未通过', [
            'tone' => 'warn',
            'intro' => '我们核实了您的封禁申诉，账号将继续保持封禁：',
            'quote' => $message,
            'paragraphs' => $next,
            'action_label' => '查看详情',
        ]);
    }

    public static function lifted(UserBan $ban, bool $planRestored = false): void
    {
        $user = User::find($ban->user_id);
        if (!$user || $user->banned) {
            return;
        }
        $next = ['您可以正常登录和使用了。'];
        if ($planRestored) {
            $next[] = '原来的套餐已恢复。订阅链接已经更换，请登录网站重新导入到客户端。';
        } elseif ($ban->source === UserBan::SOURCE_PAYMENT) {
            $next[] = '封禁时订阅链接已经更换，请登录网站重新导入到客户端。';
        }
        self::mail($user, '您的账号已恢复正常', [
            'tone' => 'ok',
            'intro' => $ban->appeal_state === UserBan::APPEAL_APPROVED ? '您的封禁申诉已通过，账号已解除封禁。' : '您的账号已解除封禁。',
            'quote' => $ban->lift_message,
            'paragraphs' => $next,
            'action_label' => '登录网站',
        ]);
    }

    /** 给用户看的原因：管理员写了补充说明就用它，没写用该原因的通用说明 */
    public static function reasonText(UserBan $ban): ?string
    {
        return $ban->reason ?: (BanReason::text($ban->reason_code) ?: null);
    }

    /** 申诉页：没登录先登录，封禁中显示原因和申诉，已解封显示恢复正常 */
    public static function appealUrl(): string
    {
        return rtrim((string) admin_setting('app_url'), '/') . '/appeal';
    }

    /**
     * @param array{tone:string, intro:string, quote?:?string, rows?:array<string,string>, paragraphs:list<string>, action_label:?string} $data
     */
    private static function mail(User $user, string $title, array $data, string $lane = MailLane::TRANSACTIONAL): bool
    {
        if (!$user->email || DeliveryMonitor::suppressed($user)) {
            return false;
        }
        $name = (string) admin_setting('app_name', 'XBoard');
        $view = 'mail.' . admin_setting('email_template', 'default') . '.accountStatus';
        try {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'user_id' => (int) $user->id,
                'subject' => $title . ' - ' . $name,
                'template_name' => View::exists($view) ? 'accountStatus' : 'notify',
                'template_value' => $data + [
                    'name' => $name,
                    'url' => admin_setting('app_url'),
                    'title' => $title,
                    'rows' => [],
                    'quote' => null,
                    'action_url' => self::appealUrl(),
                    'content' => self::plain($data),
                ],
            ], $lane);
        } catch (\Throwable $e) {
            Log::warning('[ban] 邮件通知入队失败', ['user_id' => $user->id, 'title' => $title, 'error' => $e->getMessage()]);
            return false;
        }
        return true;
    }

    /** notify 模板用的纯文本版本 */
    private static function plain(array $data): string
    {
        $blocks = [$data['intro']];
        if (!empty($data['rows'])) {
            $blocks[] = implode("\n", array_map(fn ($k, $v) => "{$k}：{$v}", array_keys($data['rows']), $data['rows']));
        }
        if (!empty($data['quote'])) {
            $blocks[] = $data['quote'];
        }
        array_push($blocks, ...$data['paragraphs']);
        if (!empty($data['action_label'])) {
            $blocks[] = $data['action_label'] . '：' . self::appealUrl();
        }
        return implode("\n\n", $blocks);
    }
}
