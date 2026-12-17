<?php

namespace App\Services\Monitor;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 每条定时任务的「上次开始 / 结束 / 退出码」，以及它现在算不算正常。
 *
 * 2026-11-23 的停摆就是某条命令卡住、后面全停，却没有任何地方看得到「哪条命令最后一次是什么时候跑的」。
 * Kernel::schedule() 末尾调用 attach()，给每条 artisan 命令挂 before / after 回调：
 * before 在 schedule:run 里命令真正启动时执行（被 withoutOverlapping 的锁挡住、没启动就不会执行），
 * after 在 runInBackground 命令结束后的 schedule:finish 里执行，那时退出码已经写进 $event->exitCode。
 *
 * 判定（status()）：
 *   overdue —— 到点 grace 秒后还没开始（上一次还卡着占着锁、或调度根本没派它）；带时间窗的任务不判断。
 *              允许长跑的命令（monitor.schedule_long_running）上一轮还在跑、没超过它的上限时不算，见 longRunLimit()；
 *              它刚跑完、跑的时候被锁挡住的那个点也不算，等下一个点
 *   failed  —— 最近一次退出码非 0
 *   running —— 已开始、还没结束；跑得比调度间隔还长时 long_run = true（只有允许长跑的命令会出现）
 *   ok / never（从开始记录以来还没到过点）
 */
final class ScheduleTracker
{
    private const PREFIX = 'monitor:schedule:';
    /** 第一次开始记录的时间：之前没有记录的命令从这一刻起算，刚上线不会全标成「没按时跑」 */
    public const SINCE = 'monitor:schedule:since';
    /** 某条命令第一次出现在调度里的时间（还没跑过的新命令从这一刻起算，不拿上线前那个整点判它「没按时跑」） */
    private const SEEN = 'monitor:schedule:seen:';

    /** 仪表盘上显示的中文名；没列的显示命令名 */
    public const LABELS = [
        'xboard:statistics' => '每日统计',
        'check:order' => '订单超时取消 / 补开通',
        'check:commission' => '佣金确认与结算',
        'check:ticket' => '工单超时自动关闭',
        'check:auto-increment' => '自增主键余量检查',
        'check:traffic-exceeded' => '超流量用户踢下线',
        'renew:auto' => '余额自动续费',
        'payg:auto-topup' => '按量自动补充',
        'payg:settle-floor' => '按量月度保底结算',
        'plan:restock-notify' => '到货提醒',
        'reset:traffic' => '流量重置',
        'reset:log' => '日志清理',
        'payment:verify' => '付款事后核验',
        'payment:verify-report' => '付款核验日报',
        'payment:link-health' => '支付通道巡检',
        'payment:epay-complaints' => '易支付投诉巡检',
        'payment:refund-watch' => '退款回查封号',
        'payment:purge-banned' => '封号满 180 天删号',
        'account:process-deletions' => '自助注销执行与存档清除',
        'payment:alert-digest' => '支付异常日报',
        'commission:refresh-usdt-rate' => 'USDT 汇率刷新',
        'ticket:clean-attachments' => '工单附件清理',
        'billing:prune-documents' => '收据 / 账单归档清理',
        'refund:prune-qr' => '退款收款码清理',
        'queue:prune-failed' => '失败任务表清理',
        'sanctum:prune-expired' => '过期令牌清理',
        'mcp:prune' => 'AI 助手记录清理',
        'commission:period-sweep' => '周期返佣资格巡检',
        'device:reconcile-online-counts' => '在线设备数回写',
        'send:remindMail' => '到期提醒邮件',
        'traffic:remind' => '流量提醒邮件',
        'email-verify:remind' => '邮箱验证提醒',
        'commission:notify-digest' => '佣金入账汇总',
        'mail:relay-results' => '邮件投递结果回写',
        'mail:delivery-digest' => '邮件投递日报',
        'horizon:snapshot' => '队列指标快照',
        'monitor:check' => '面板巡检',
        'access-log:rollup' => '访问分析汇总',
        'access-log:rollup-shadow' => '访问分析增量汇总（影子）',
        'access-log:flush' => '访问记录小计入库',
        'access-log:prune' => '访问记录清理',
        'abuse:check' => '滥用预警扫描',
        'abuse:digest' => '滥用预警日报',
        'backup:database' => '数据库备份',
        'node:push-expired' => '到期用户推给节点',
    ];

    public static function attach(Schedule $schedule): void
    {
        foreach ($schedule->events() as $event) {
            $name = self::commandName($event);
            if ($name === null) {
                continue;
            }
            $event->before(static function () use ($name) {
                self::started($name);
            });
            $event->after(static function () use ($event, $name) {
                self::finished($name, (int) ($event->exitCode ?? 0));
            });
        }
    }

    /** `'/usr/bin/php' 'artisan' payment:verify --limit=300` → payment:verify；闭包事件返回 null */
    public static function commandName(Event $event): ?string
    {
        $parsed = self::parseCommand($event);
        return $parsed[0] ?? null;
    }

    /** @return array{0: string, 1: string}|null [命令名, 参数] */
    private static function parseCommand(Event $event): ?array
    {
        $command = (string) ($event->command ?? '');
        if ($command === '' || !preg_match("/artisan['\"]?\\s+(\\S+)\\s*(.*)$/", $command, $m)) {
            return null;
        }
        return [trim($m[1], "'\""), trim($m[2])];
    }

    public static function started(string $name, ?int $now = null): void
    {
        $now ??= time();
        self::update($name, function (array $r) use ($now) {
            $r['started_at'] = $now;
            return $r;
        });
    }

    public static function finished(string $name, int $exitCode, ?int $now = null): void
    {
        $now ??= time();
        self::update($name, function (array $r) use ($now, $exitCode) {
            $r['finished_at'] = $now;
            $r['exit_code'] = $exitCode;
            $r['duration'] = isset($r['started_at']) ? max(0, $now - (int) $r['started_at']) : null;
            if ($exitCode === 0) {
                $r['last_success_at'] = $now;
                $r['failures'] = 0;
            } else {
                $r['failures'] = (int) ($r['failures'] ?? 0) + 1;
            }
            return $r;
        });
    }

    public static function record(string $name): ?array
    {
        $r = Cache::get(self::PREFIX . $name);
        return is_array($r) ? $r : null;
    }

    /**
     * 调度里每条命令的现状（仪表盘和巡检共用）。
     *
     * @return list<array<string, mixed>>
     */
    public static function statuses(Schedule $schedule, int $now): array
    {
        $grace = max(60, (int) config('monitor.schedule_grace_seconds', 150));
        $since = (int) (Cache::get(self::SINCE) ?: $now);
        $rows = [];
        foreach ($schedule->events() as $event) {
            $parsed = self::parseCommand($event);
            if ($parsed === null) {
                continue;
            }
            [$name, $args] = $parsed;
            $record = self::record($name);
            $rows[] = self::status($event, $name, $args, $record, $record === null ? self::firstSeen($name, $since, $now) : $since, $now, $grace);
        }
        return $rows;
    }

    /**
     * 还没有任何运行记录的命令从哪一刻起算。全局的 SINCE 是巡检第一次运行的时间，新版本里新加的定时任务
     * 拿它算的话，上线前那个整点就会被判成「到点没启动」（2026-12-08 account:process-deletions 刚上线就报了一次）。
     * 第一次在调度里看到它时记下时间，之后照常判断：到下一个点还没启动才算没按时跑。
     */
    private static function firstSeen(string $name, int $since, int $now): int
    {
        try {
            Cache::add(self::SEEN . $name, $now);
            return max($since, (int) (Cache::get(self::SEEN . $name) ?: $now));
        } catch (\Throwable) {
            return $since;
        }
    }

    /** @param array<string, mixed>|null $record */
    public static function status(Event $event, string $name, string $args, ?array $record, int $since, int $now, int $grace): array
    {
        [$previousDue, $interval] = self::previousDue($event, $now);
        // 已经过了宽限期的那次「该跑」：每分钟的任务看 grace 秒之前那一分钟，每天的任务看今天（或昨天）那个点
        [$judgedDue] = self::previousDue($event, $now - $grace);
        $startedAt = (int) ($record['started_at'] ?? 0);
        $finishedAt = (int) ($record['finished_at'] ?? 0);
        $running = $startedAt > 0 && $startedAt > $finishedAt;
        $runningFor = $running ? max(0, $now - $startedAt) : 0;
        $exitCode = isset($record['exit_code']) ? (int) $record['exit_code'] : null;
        // 允许长跑的命令，这一轮还在它的上限之内：到点的几轮被 withoutOverlapping 的锁挡住是正常的
        $maxSeconds = self::longRunLimit($name);
        $withinLongRun = $running && $maxSeconds > 0 && $runningFor < $maxSeconds;
        // 允许长跑的命令上一轮刚跑完：它跑的时候到点的那几轮被锁挡住了，最近那个点算它顶过，等下一个点启动。
        // 不这样的话，一轮跑完到下一个点启动之间（最长一个调度间隔）会被报成没按时跑（2026-12-16 线上就报了 12 分钟）。
        // 下一个点过了宽限还没启动，judgedDue 往后挪，结束时间早于它，照常报
        $coveredByLastRun = !$running && $maxSeconds > 0 && $judgedDue !== null
            && $startedAt > 0 && $startedAt < $judgedDue && $finishedAt >= $judgedDue;

        // 该跑的时间过了 grace 秒还没开始：上一次开始（没有记录就从开始记录那一刻算）早于那次该跑的时间
        $overdue = !$withinLongRun
            && !$coveredByLastRun
            && $judgedDue !== null
            && max($startedAt, $since) < $judgedDue - 30
            && !self::hasTimeWindow($event);

        $status = match (true) {
            $overdue => 'overdue',
            !$running && $exitCode !== null && $exitCode !== 0 => 'failed',
            $running => 'running',
            $record === null => 'never',
            default => 'ok',
        };

        return [
            'command' => $name,
            'args' => $args,
            'label' => self::LABELS[$name] ?? $name,
            'expression' => $event->expression,
            'interval' => $interval,
            'previous_due_at' => $previousDue,
            'started_at' => $startedAt ?: null,
            'finished_at' => $finishedAt ?: null,
            'duration' => $running ? $runningFor : ($record['duration'] ?? null),
            'running' => $running,
            // 这一轮已经跑得比调度间隔还长（只有允许长跑、还没超上限的命令会是 true；超了就是 overdue）
            'long_run' => $withinLongRun && $interval !== null && $runningFor > $interval,
            'max_seconds' => $maxSeconds > 0 ? $maxSeconds : null,
            'exit_code' => $exitCode,
            'failures' => (int) ($record['failures'] ?? 0),
            'last_success_at' => isset($record['last_success_at']) ? (int) $record['last_success_at'] : null,
            'status' => $status,
        ];
    }

    /**
     * 允许长跑的命令一轮最多跑多少秒（0 = 不在表里，照常判断）。
     *
     * 访问分析汇总（access-log:rollup）在数据多的晚上一轮要一个多小时，比 15 分钟的间隔长得多：上一轮还在跑，
     * 后面到点的几轮被 withoutOverlapping 的锁挡住、不会触发「开始」回调，原来的判断就把它报成「没按时跑」，
     * 级别 critical，外部心跳跟着变红（2026-12-15 起几乎每晚都这样）。表里的命令这一轮还在跑、没超过上限时
     * 不算没按时跑；超过了照旧按卡死报。上限应等于调度里 withoutOverlapping(分钟) 的锁时长：过了它锁会自动释放，
     * 那时还没结束就是真卡住了。不在表里的命令（例如 check:order）判断方式完全不变。
     *
     * 配置 monitor.schedule_long_running 可以是数组（命令 => 秒），也可以是环境变量那样的字符串
     * "access-log:rollup=10800,foo:bar=600"；空字符串 / 空数组 = 空表，恢复原来的判断。
     */
    public static function longRunLimit(string $name): int
    {
        return self::longRunLimits()[$name] ?? 0;
    }

    /** @return array<string, int> */
    public static function longRunLimits(): array
    {
        $raw = config('monitor.schedule_long_running', []);
        if (is_string($raw)) {
            $parsed = [];
            foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
                [$command, $seconds] = array_pad(explode('=', $pair, 2), 2, '');
                $parsed[trim($command)] = (int) $seconds;
            }
            $raw = $parsed;
        }
        $limits = [];
        foreach (is_array($raw) ? $raw : [] as $command => $seconds) {
            if (is_string($command) && $command !== '' && (int) $seconds > 0) {
                $limits[$command] = (int) $seconds;
            }
        }
        return $limits;
    }

    /**
     * 按 cron 表达式算「最近一次该跑的时间」和间隔（秒）。
     *
     * @return array{0: ?int, 1: ?int}
     */
    private static function previousDue(Event $event, int $now): array
    {
        try {
            $cron = new CronExpression($event->expression);
            $tz = $event->timezone ?: config('app.timezone', 'UTC');
            $at = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(is_string($tz) ? $tz : $tz->getName()));
            $previous = $cron->getPreviousRunDate($at, 0, true)->getTimestamp();
            $before = $cron->getPreviousRunDate($at, 1, true)->getTimestamp();
            return [$previous, max(60, $previous - $before)];
        } catch (\Throwable $e) {
            Log::notice('[monitor] 解析定时任务表达式失败', ['expression' => $event->expression, 'error' => $e->getMessage()]);
            return [null, null];
        }
    }

    /**
     * 带 between() / when() 时间窗的任务不判断「没按时跑」：Laravel 的 between() 在定义调度时就把「现在」
     * 冻结进了闭包（ManagesFrequencies::inTimeInterval），常驻的网页进程里拿它判断窗口会一直用旧时间。
     * 现在带时间窗的只有支付通道巡检和两份日报，日报自己会补发。
     * 只看 filters：withoutOverlapping 的「锁还在就跳过」挂在 rejects 上，那正是要抓的卡死情形。
     */
    private static function hasTimeWindow(Event $event): bool
    {
        try {
            return (fn () => $this->filters)->call($event) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    private static function update(string $name, callable $change): void
    {
        try {
            $record = self::record($name) ?? [];
            Cache::forever(self::PREFIX . $name, $change($record));
        } catch (\Throwable $e) {
            // 记录失败不能影响命令本身
            try {
                Log::notice('[monitor] 记录定时任务状态失败', ['command' => $name, 'error' => $e->getMessage()]);
            } catch (\Throwable) {
            }
        }
    }
}
