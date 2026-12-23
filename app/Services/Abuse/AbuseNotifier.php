<?php

namespace App\Services\Abuse;

use App\Jobs\SendEmailJob;
use App\Models\AbuseAlert;
use App\Models\User;
use App\Services\TelegramService;
use App\Support\AdminAlert;
use Carbon\Carbon;

/**
 * 预警的两条通知：新预警当场推 Telegram；每天一封邮件，按人汇总（管理员不常看 Telegram，见 PaymentAlertDigest）。
 *
 * 只推给管理员，不带客服：消息里有用户的 IP 和访问目标。
 */
final class AbuseNotifier
{
    /** 一轮检查最多单独推几条，多出来的合成一条，免得阈值没调好时刷屏 */
    public const MAX_PER_RUN = 10;
    /** 同一用户同一规则多久内只推一次 */
    public const QUIET_SECONDS = 86400;
    /** 日报：同一条规则最近几天里至少几天命中算「反复触发」 */
    private const REPEAT_WINDOW = 7;
    private const REPEAT_DAYS = 3;
    /** 反复触发的人里，前多少个带说明；再多的只列编号和天数 */
    private const REPEAT_DETAIL = 60;
    /** 其余的每条规则列几个 */
    private const REST_TOP = 5;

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
        // 一轮只单独推前几条：高危的排在前面，免得被一堆普通预警挤掉
        usort($due, static fn(AbuseAlert $a, AbuseAlert $b) => (int) self::isSerious($b) <=> (int) self::isSerious($a) ?: $a->id <=> $b->id);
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
     * 每日邮件的内容。没有新命中时 alerts 为 0，调用方不发。
     *
     * 按人列，不按预警列，分三段：
     *   1. 高危（AbuseRule::serious）：这段时间里命中过的全部逐个列出，不设上限；
     *   2. 反复触发：同一条规则最近 REPEAT_WINDOW 天里有 REPEAT_DAYS 天以上命中、这段时间还在命中的，全部列出。
     *      前 REPEAT_DETAIL 个带说明，再多的只列编号和天数，但一个不漏；
     *   3. 其余：每条规则一行，给人数和超得最多的几个，并写明有多少人没有列出来。
     * 之前是每条规则按「当天命中的小时数」取前 30 条，一天八百条里只列得出两百条，
     * 反复触发的人和当天才扫了一两个小时的人都会被挤掉（2026-12-23）。
     *
     * 看的是这段时间里还在命中的预警（last_at），不只是新建的：一条预警零点建、一直响到晚上，
     * 只看新建时间的话，早上那封里只有头几个小时，后面再也不提。
     * 已经封号的、预警全部标成已处理或误报的人不列。
     *
     * @return array{subject:string,content:string,alerts:int}
     */
    public function digest(int $since, int $until): array
    {
        $appName = (string) admin_setting('app_name', 'XBoard');
        $zone = config('app.timezone');
        $from = Carbon::createFromTimestamp($until, $zone)->subDays(self::REPEAT_WINDOW - 1)->format('Y-m-d');
        $alerts = AbuseAlert::query()
            ->where('dt', '>=', min($from, Carbon::createFromTimestamp($since, $zone)->format('Y-m-d')))
            ->where('status', '!=', AbuseAlert::STATUS_FALSE_ALARM)
            ->where('first_at', '<=', $until)
            ->orderBy('dt')->orderBy('id')
            ->get();
        $active = $alerts->filter(fn(AbuseAlert $a) => $a->last_at >= $since && $a->status === AbuseAlert::STATUS_NEW);
        $fresh = $active->filter(fn(AbuseAlert $a) => $a->first_at >= $since);
        $users = User::query()->whereIn('id', $active->pluck('user_id')->unique())->get(['id', 'email', 'created_at', 'banned'])->keyBy('id');
        $banned = $users->filter(fn(User $u) => (bool) $u->banned);

        // 每个人：这段时间里还在命中的预警，和每条规则最近一周命中了几天
        $days = [];
        foreach ($alerts as $alert) {
            if ((string) $alert->dt >= $from) {
                $days[$alert->user_id][$alert->rule][(string) $alert->dt] = true;
            }
        }
        $serious = $repeat = $rest = [];
        foreach ($active->groupBy('user_id') as $userId => $group) {
            if (isset($banned[$userId])) {
                continue;
            }
            $counts = array_map('count', $days[$userId] ?? []);
            $person = [
                'id' => (int) $userId,
                'alerts' => $group,
                'days' => $counts,
                'score' => $group->max(fn(AbuseAlert $a) => $a->threshold > 0 ? $a->value / $a->threshold : 0),
            ];
            $again = array_filter($group->pluck('rule')->unique()->all(), static fn(string $rule) => in_array($rule, AbuseRule::REPEATABLE, true) && ($counts[$rule] ?? 0) >= self::REPEAT_DAYS);
            if ($group->contains(fn(AbuseAlert $a) => self::isSerious($a))) {
                $serious[] = $person;
            } elseif ($again !== []) {
                $repeat[] = $person + ['most' => max(array_intersect_key($counts, array_flip($again)))];
            } else {
                $rest[] = $person;
            }
        }
        usort($serious, static fn(array $a, array $b) => max($b['days']) <=> max($a['days']) ?: $b['score'] <=> $a['score']);
        usort($repeat, static fn(array $a, array $b) => $b['most'] <=> $a['most'] ?: $b['score'] <=> $a['score']);

        $open = AbuseAlert::query()->where('status', AbuseAlert::STATUS_NEW)->count();
        $total = count($serious) + count($repeat) + count($rest);
        $lines = [sprintf(
            '%s 到 %s 共 %d 个用户触发预警：高危 %d 个，反复触发 %d 个，其余 %d 个。新增预警 %d 条，未处理的累计 %d 条。',
            date('m-d H:i', $since), date('m-d H:i', $until), $total, count($serious), count($repeat), count($rest), $fresh->count(), $open
        )];
        if ($banned->isNotEmpty()) {
            $lines[] = '另有 ' . $banned->count() . ' 个已经封号，不再列出。';
        }
        if ($serious !== []) {
            $lines[] = '';
            $lines[] = '【高危，先看】' . count($serious) . ' 个，全部列出';
            foreach ($serious as $person) {
                $lines[] = $this->personLine($person, $users, true);
            }
        }
        if ($repeat !== []) {
            $lines[] = '';
            $lines[] = sprintf('【反复触发】%d 个，同一条规则最近 %d 天里至少 %d 天命中', count($repeat), self::REPEAT_WINDOW, self::REPEAT_DAYS);
            foreach (array_slice($repeat, 0, self::REPEAT_DETAIL) as $person) {
                $lines[] = $this->personLine($person, $users, false);
            }
            $more = array_slice($repeat, self::REPEAT_DETAIL);
            if ($more !== []) {
                $lines[] = '另外 ' . count($more) . ' 个：' . implode('、', array_map(static fn(array $p) => "#{$p['id']}（{$p['most']} 天）", $more));
            }
        }
        if ($rest !== []) {
            $lines[] = '';
            $lines[] = '【其余】' . count($rest) . ' 个，偶尔命中一两天，这里只列超出阈值最多的';
            $shown = [];
            foreach (AbuseRule::LABELS as $rule => $label) {
                $group = collect($rest)->flatMap(fn(array $p) => $p['alerts']->where('rule', $rule)->all())
                    ->sortByDesc(fn(AbuseAlert $a) => $a->threshold > 0 ? $a->value / $a->threshold : 0)->unique('user_id');
                if ($group->isEmpty()) {
                    continue;
                }
                $top = $group->take(self::REST_TOP);
                $shown += $top->pluck('user_id', 'user_id')->all();
                $lines[] = "- {$label} " . $group->count() . ' 个：' . $top->map(
                    fn(AbuseAlert $a) => "#{$a->user_id}（" . AbuseRule::format($a->metric, (int) $a->value) . '）'
                )->implode('、');
            }
            $hidden = count($rest) - count($shown);
            if ($hidden > 0) {
                $lines[] = "没有列出来的还有 {$hidden} 个，在后台「滥用预警」。";
            }
        }
        $lines[] = '';
        $lines[] = '系统只预警、不自动处置。证据和处理入口在后台「滥用预警」。';

        return [
            'subject' => sprintf('[%s] 滥用预警日报：高危 %d 个，反复触发 %d 个', $appName, count($serious), count($repeat)),
            'content' => implode("\n", $lines),
            'alerts' => $total === 0 ? 0 : $active->count(),
        ];
    }

    /**
     * 日报里一个人的一行：编号、邮箱、注册时间，然后每条规则一句（最近一周几天命中、最严重的那条判定）。
     *
     * @param array{id:int,alerts:\Illuminate\Support\Collection<int,AbuseAlert>,days:array<string,int>} $person
     * @param \Illuminate\Support\Collection<int,User> $users
     */
    private function personLine(array $person, $users, bool $serious): string
    {
        $user = $users[$person['id']] ?? null;
        $parts = [];
        $nodes = [];
        foreach ($person['alerts']->groupBy('rule') as $rule => $group) {
            // 高危段里只展开高危的规则，其余的一笔带过，一行不至于太长
            $worst = $group->sortByDesc(fn(AbuseAlert $a) => [self::isSerious($a) ? 1 : 0, $a->threshold > 0 ? $a->value / $a->threshold : 0])->first();
            $count = $person['days'][$rule] ?? 1;
            $label = AbuseRule::label($rule) . ($count > 1 ? "（一周 {$count} 天）" : '');
            if ($serious && !self::isSerious($worst)) {
                $parts[] = $label;
                continue;
            }
            $note = (array) $worst->detail;
            $parts[] = $label . '：' . ($rule === AbuseRule::RETURNED && !empty($note['note']) ? $note['note'] : $this->worstLine($worst, $serious));
            $nodes = array_merge($nodes, (array) ($note['nodes'] ?? []));
        }
        $nodes = array_slice($this->presenter->nodes(array_values(array_unique($nodes))), 0, 2);
        return sprintf(
            '- #%d %s%s：%s%s',
            $person['id'],
            $user?->email ?? '（用户已不存在）',
            $user !== null ? '，' . date('Y-m-d', (int) $user->getRawOriginal('created_at')) . ' 注册' : '',
            implode('；', $parts),
            $nodes === [] ? '' : '。节点 ' . implode('、', $nodes)
        );
    }

    /** 一条预警里最该说的那条判定：高危段里挑高危的判定说，不一定是超出倍数最多的那条 */
    private function worstLine(AbuseAlert $alert, bool $serious): string
    {
        $metric = $alert->metric;
        $value = (int) $alert->value;
        $threshold = (int) $alert->threshold;
        if ($serious && !AbuseRule::serious($metric, $value, $threshold)) {
            foreach ((array) (((array) $alert->detail)['metrics'] ?? []) as $name => $m) {
                if (AbuseRule::serious((string) $name, (int) $m['value'], (int) $m['threshold'])) {
                    [$metric, $value, $threshold] = [(string) $name, (int) $m['value'], (int) $m['threshold']];
                    break;
                }
            }
        }
        return AbuseAlertPresenter::metricLine($metric, $value, $threshold);
    }

    /** 这条预警里有没有高危的判定（不只看列表上显示的那一条） */
    public static function isSerious(AbuseAlert $alert): bool
    {
        if (AbuseRule::serious((string) $alert->metric, (int) $alert->value, (int) $alert->threshold)) {
            return true;
        }
        foreach ((array) (((array) $alert->detail)['metrics'] ?? []) as $metric => $m) {
            if (AbuseRule::serious((string) $metric, (int) $m['value'], (int) $m['threshold'])) {
                return true;
            }
        }
        return false;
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
