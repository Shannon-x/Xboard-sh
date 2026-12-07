<?php

namespace App\Services\Abuse;

use App\Jobs\SendEmailJob;
use App\Models\AbuseAlert;
use App\Models\User;
use App\Services\TelegramService;
use App\Support\AdminAlert;

/**
 * 预警的两条通知：新预警当场推 Telegram；每天一封邮件汇总（管理员不常看 Telegram，见 PaymentAlertDigest）。
 *
 * 只推给管理员，不带客服：消息里有用户的 IP 和访问目标。
 */
final class AbuseNotifier
{
    /** 一轮检查最多单独推几条，多出来的合成一条，免得阈值没调好时刷屏 */
    public const MAX_PER_RUN = 10;
    /** 同一用户同一规则多久内只推一次 */
    public const QUIET_SECONDS = 86400;
    private const DIGEST_LIST = 30;

    private AbuseAlertPresenter $presenter;

    public function __construct(?AbuseAlertPresenter $presenter = null)
    {
        $this->presenter = $presenter ?? new AbuseAlertPresenter();
    }

    /**
     * @param AbuseAlert[] $created 这一轮新建的预警
     * @return int 推出去几条消息
     */
    public function telegram(array $created, AbuseConfig $config, ?int $now = null): int
    {
        $now ??= now()->getTimestamp();
        if (!$config->notifyTelegram || $created === []) {
            return 0;
        }
        $due = [];
        foreach ($created as $alert) {
            $recent = AbuseAlert::query()
                ->where('user_id', $alert->user_id)
                ->where('rule', $alert->rule)
                ->where('notified_at', '>=', $now - self::QUIET_SECONDS)
                ->exists();
            if (!$recent) {
                $due[] = $alert;
            }
        }
        if ($due === []) {
            return 0;
        }
        $emails = User::query()->whereIn('id', array_map(static fn(AbuseAlert $a) => $a->user_id, $due))->pluck('email', 'id');
        $sent = 0;
        foreach (array_slice($due, 0, self::MAX_PER_RUN) as $alert) {
            AdminAlert::send($this->message($alert, (string) ($emails[$alert->user_id] ?? '')), 'html');
            $sent++;
        }
        $rest = count($due) - $sent;
        if ($rest > 0) {
            AdminAlert::send("⚠️ <b>滥用预警</b>\n这一轮另有 {$rest} 条新预警没有单独推送，请到后台「滥用预警」查看。", 'html');
            $sent++;
        }
        AbuseAlert::query()->whereIn('id', array_map(static fn(AbuseAlert $a) => $a->id, $due))->update(['notified_at' => $now]);
        return $sent;
    }

    public function message(AbuseAlert $alert, string $email): string
    {
        $escape = static fn(string $text) => TelegramService::escapeHtml($text);
        $lines = ['⚠️ <b>滥用预警：' . $escape(AbuseRule::label($alert->rule)) . '</b>'];
        $lines[] = "用户 #{$alert->user_id} " . $escape($email);
        foreach ($this->presenter->lines($alert) as $line) {
            $lines[] = $escape($line);
        }
        return implode("\n", $lines);
    }

    /** @return string[] */
    public function recipients(AbuseConfig $config): array
    {
        $configured = [];
        foreach (preg_split('/[\s,，;]+/u', $config->alertEmails) ?: [] as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $configured[strtolower($email)] = true;
            }
        }
        if ($configured !== []) {
            return array_keys($configured);
        }
        return User::where('is_admin', 1)->whereNotNull('email')->pluck('email')
            ->filter(fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()->values()->all();
    }

    /**
     * 每日邮件的内容：这段时间里新增的预警，按规则分组。没有新增时 alerts 为 0，调用方不发。
     *
     * @return array{subject:string,content:string,alerts:int}
     */
    public function digest(int $since, int $until): array
    {
        $appName = (string) admin_setting('app_name', 'XBoard');
        $alerts = AbuseAlert::query()
            ->whereBetween('first_at', [$since, $until])
            ->where('status', '!=', AbuseAlert::STATUS_FALSE_ALARM)
            ->orderByDesc('hits')->orderByDesc('id')
            ->get();
        $open = AbuseAlert::query()->where('status', AbuseAlert::STATUS_NEW)->count();
        $emails = User::query()->whereIn('id', $alerts->pluck('user_id')->unique())->pluck('email', 'id');

        $lines = [sprintf(
            '%s 到 %s 新增滥用预警 %d 条，涉及 %d 个用户；未处理的累计 %d 条。',
            date('m-d H:i', $since), date('m-d H:i', $until), $alerts->count(), $alerts->pluck('user_id')->unique()->count(), $open
        )];
        foreach (array_keys(AbuseRule::LABELS) as $rule) {
            $group = $alerts->where('rule', $rule);
            if ($group->isEmpty()) {
                continue;
            }
            $lines[] = '';
            $lines[] = '【' . AbuseRule::label($rule) . '】' . $group->count() . ' 条';
            foreach ($group->take(self::DIGEST_LIST) as $alert) {
                $detail = (array) $alert->detail;
                $nodes = $this->presenter->nodes((array) ($detail['nodes'] ?? []));
                $lines[] = sprintf(
                    '- #%d %s：%s，%s%s',
                    $alert->user_id,
                    $emails[$alert->user_id] ?? '（用户已不存在）',
                    AbuseAlertPresenter::summary($alert),
                    AbuseAlertPresenter::when($alert),
                    $nodes === [] ? '' : '，节点 ' . implode('、', array_slice($nodes, 0, 3))
                );
            }
            if ($group->count() > self::DIGEST_LIST) {
                $lines[] = '  …其余 ' . ($group->count() - self::DIGEST_LIST) . ' 条见后台';
            }
        }
        $lines[] = '';
        $lines[] = '系统只预警、不自动处置。证据和处理入口在后台「滥用预警」。';

        return [
            'subject' => "[{$appName}] 滥用预警日报：新增 {$alerts->count()} 条",
            'content' => implode("\n", $lines),
            'alerts' => $alerts->count(),
        ];
    }

    /** @return int 发给了几个收件人；这段时间没有新预警时不发，返回 0 */
    public function sendDigest(AbuseConfig $config, int $since, int $until): int
    {
        if (!$config->notifyEmail) {
            return 0;
        }
        $digest = $this->digest($since, $until);
        if ($digest['alerts'] === 0) {
            return 0;
        }
        $recipients = $this->recipients($config);
        foreach ($recipients as $email) {
            SendEmailJob::dispatch([
                'email' => $email,
                'subject' => $digest['subject'],
                'template_name' => 'notify',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => admin_setting('app_url'),
                    'content' => $digest['content'],
                ],
            ]);
        }
        return count($recipients);
    }
}
