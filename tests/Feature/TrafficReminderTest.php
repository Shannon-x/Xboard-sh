<?php

namespace Tests\Feature;

use App\Jobs\SendBillingMailJob;
use App\Jobs\SendEmailJob;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\StatUser;
use App\Models\User;
use App\Services\Billing\BillingArchive;
use App\Services\Billing\BillingDocumentService;
use App\Services\MailService;
use App\Services\Notification\NotificationPreference;
use App\Services\Traffic\TrafficReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 流量提醒（TrafficReminderService）：
 *   - 按最近日均预测，撑得到重置日的人不发（原来 80% 一到就发，月底才用完的人也收）；
 *   - 三档（快用完 / 仅剩一点 / 已用完），同一周期每档最多一封，剩余变多（重置 / 加购 / 升级）后重新武装；
 *   - 单日用量异常，并进档位邮件里，冷却期内不重复；
 *   - 按量钱包会自动补上的不发，一次性套餐按百分比；
 *   - 收据 / 账单邮件关掉时也走新模板（原来回落到标题写死 80% 的老模板）。
 */
class TrafficReminderTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private const HALF_GB = 536870912;

    private Plan $plan;
    private int $now;
    private int $today;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        $group = new ServerGroup();
        $group->name = '基础';
        $group->save();
        $this->plan = Plan::create([
            'name' => '静态家宽拼车', 'group_id' => $group->id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 2, 'speed_limit' => null, 'reset_traffic_method' => 1,
            'prices' => ['monthly' => 20],
        ]);
        $this->now = time();
        $this->today = (int) strtotime(date('Y-m-d', $this->now));
    }

    private function user(array $attributes = []): User
    {
        return User::create($attributes + [
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => $this->plan->id, 'group_id' => $this->plan->group_id, 'balance' => 0,
            'transfer_enable' => 100 * self::GB, 'u' => 0, 'd' => 0, 'device_limit' => 2,
            'remind_expire' => 0, 'remind_traffic' => 1, 'expired_at' => time() + 30 * 86400,
            'next_reset_at' => time() + 10 * 86400, 't' => time(),
        ]);
    }

    /** 每日统计：$priorGb[0] 是昨天，[1] 是前天……；$todayGb 是今天 */
    private function history(User $user, array $priorGb, float $todayGb): void
    {
        $days = [$this->today => $todayGb];
        foreach ($priorGb as $i => $gb) {
            $days[$this->today - ($i + 1) * 86400] = $gb;
        }
        foreach ($days as $day => $gb) {
            StatUser::create([
                'user_id' => $user->id, 'server_rate' => 1, 'u' => 0, 'd' => (int) ($gb * self::GB),
                'record_type' => 'd', 'record_at' => $day,
            ]);
        }
    }

    /** 最近一周每天 10 GB（今天也 10 GB），日均 10–11.7 GB 看现在是几点 */
    private function steady(User $user, float $perDay = 10): void
    {
        $this->history($user, array_fill(0, 6, $perDay), $perDay);
    }

    private function sweep(): array
    {
        return (new TrafficReminderService())->sweep($this->now, true);
    }

    /** @return list<SendBillingMailJob> */
    private function trafficJobs(): array
    {
        $jobs = [];
        Bus::assertDispatched(SendBillingMailJob::class, function (SendBillingMailJob $job) use (&$jobs) {
            if ($job->kind === SendBillingMailJob::KIND_TRAFFIC) {
                $jobs[] = $job;
            }
            return true;
        });
        return $jobs;
    }

    private function stages(): array
    {
        return array_map(fn (SendBillingMailJob $j) => $j->stage, $this->trafficJobs());
    }

    private function level(User $user): int
    {
        return (int) $user->fresh()->traffic_notified_level;
    }

    private function send(User $user, string $stage, array $context = []): SendBillingMailJob
    {
        $job = new SendBillingMailJob(SendBillingMailJob::KIND_TRAFFIC, (int) $user->id, $stage, null, false, $context);
        $job->handle(app(BillingDocumentService::class), app(BillingArchive::class));
        return $job;
    }

    private function lastMail()
    {
        $messages = app('mailer')->getSymfonyTransport()->messages()->all();
        return end($messages)->getOriginalMessage();
    }

    public function test_forecast_warns_heavy_users_and_leaves_users_who_will_last_alone(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        // 每天 10 GB、还剩 20 GB、10 天后才重置：两天内用完 → 快用完
        $heavy = $this->user(['u' => 80 * self::GB]);
        $this->steady($heavy);
        // 85% 了，但每天只用 1 GB、两天后就重置：原来会收一封「已使用 85%」，现在不发
        $light = $this->user(['u' => 85 * self::GB, 'next_reset_at' => time() + 2 * 86400]);
        $this->steady($light, 1);
        // 还剩 40 GB、每天 10 GB：4 天才用完，先不发
        $later = $this->user(['u' => 60 * self::GB]);
        $this->steady($later);

        $stats = $this->sweep();
        $this->assertSame(3, $stats['checked']);
        $this->assertSame(1, $stats['warn']);
        $this->assertSame(1, $this->level($heavy));
        $this->assertSame(0, $this->level($light));
        $this->assertSame(0, $this->level($later));

        $jobs = $this->trafficJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame((int) $heavy->id, $jobs[0]->id);
        $this->assertSame(BillingDocumentService::TRAFFIC_WARN, $jobs[0]->stage);
        $this->assertTrue($jobs[0]->context['forecast']);
        $this->assertSame(20 * self::GB, $jobs[0]->context['remaining']);
        $this->assertSame((int) $heavy->next_reset_at, $jobs[0]->context['period_end']);
        $this->assertGreaterThan(10 * self::GB - 1, $jobs[0]->context['rate']);
    }

    public function test_three_stages_go_out_once_each_and_rearm_after_reset(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $user = $this->user(['u' => 80 * self::GB]);
        $this->steady($user);

        $this->sweep();
        $this->assertSame(1, $this->level($user));
        $this->assertSame(20 * self::GB, (int) $user->fresh()->traffic_notified_remaining);
        $this->assertSame(0, $this->sweep()['warn'], '同一周期不重复发');

        $user->update(['u' => 95 * self::GB]);   // 剩 5 GB、半天就用完
        $this->sweep();
        $this->assertSame(2, $this->level($user));
        $this->sweep();

        $user->update(['u' => 100 * self::GB]);
        $this->sweep();
        $this->assertSame(3, $this->level($user));
        $user->update(['d' => 5 * self::GB]);    // 用完以后还在跑（超出部分）：不再发
        $this->sweep();

        // 月初重置：剩余变多 → 重新武装，但不补发；之后再用到快用完才发
        $user->update(['u' => 0, 'd' => 0, 'next_reset_at' => time() + 30 * 86400]);
        $stats = $this->sweep();
        $this->assertSame(1, $stats['rearmed']);
        $this->assertSame(0, $this->level($user));
        $user->update(['u' => 80 * self::GB]);
        $this->sweep();
        $this->assertSame(1, $this->level($user));

        $this->assertSame(['warn', 'low', 'exhausted', 'warn'], $this->stages());
    }

    public function test_jumping_straight_to_a_later_stage_sends_only_that_stage(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $low = $this->user(['u' => 95 * self::GB]);
        $this->steady($low);
        $full = $this->user(['u' => 100 * self::GB]);

        $this->sweep();
        $this->sweep();
        $this->assertSame(2, $this->level($low));
        $this->assertSame(3, $this->level($full));
        $this->assertEqualsCanonicalizing(['low', 'exhausted'], $this->stages());
    }

    public function test_topup_mid_cycle_rearms_without_sending_and_lower_stage_can_fire_again(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $user = $this->user(['u' => 95 * self::GB]);
        $this->steady($user);
        $this->sweep();
        $this->assertSame(2, $this->level($user));

        // 加购 50 GB：剩 55 GB，每天 10 GB 撑 5 天多 → 不在任何一档，降回 0，什么都不发
        $user->update(['transfer_enable' => 150 * self::GB]);
        $stats = $this->sweep();
        $this->assertSame(1, $stats['rearmed']);
        $this->assertSame(0, $this->level($user));

        // 再用掉 30 GB：剩 25 GB 两天多用完 → 又是一封「快用完」
        $user->update(['u' => 125 * self::GB]);
        $this->sweep();
        $this->assertSame(1, $this->level($user));
        $this->assertSame(['low', 'warn'], $this->stages());
    }

    public function test_without_usage_stats_or_for_onetime_plans_falls_back_to_percent(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        // 没有每日统计（刚开始用 / 统计没跟上）：按百分比
        $noStats85 = $this->user(['u' => 85 * self::GB]);
        $noStats96 = $this->user(['u' => 96 * self::GB]);
        // 一次性套餐（没有重置日也没有到期日）：有统计也不预测，按百分比
        $onetime70 = $this->user(['u' => 70 * self::GB, 'expired_at' => null, 'next_reset_at' => null]);
        $this->steady($onetime70, 20);
        $onetime85 = $this->user(['u' => 85 * self::GB, 'expired_at' => null, 'next_reset_at' => null]);
        $this->steady($onetime85, 1);

        $this->sweep();
        $this->assertSame(1, $this->level($noStats85));
        $this->assertSame(2, $this->level($noStats96));
        $this->assertSame(0, $this->level($onetime70));
        $this->assertSame(1, $this->level($onetime85));
        $onetimeJob = collect($this->trafficJobs())->firstWhere('id', (int) $onetime85->id);
        $this->assertSame('onetime', $onetimeJob->context['kind']);
        $this->assertFalse($onetimeJob->context['forecast']);
    }

    public function test_thresholds_and_switches_are_configurable(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        config([
            'v2board.remind_traffic_percent' => 90,
            'v2board.remind_traffic_exhausted_enable' => 0,
            'v2board.remind_traffic_low_enable' => 0,
        ]);
        $at85 = $this->user(['u' => 85 * self::GB]);
        $at97 = $this->user(['u' => 97 * self::GB]);
        $full = $this->user(['u' => 100 * self::GB]);

        $this->sweep();
        $this->assertSame(0, $this->level($at85));
        $this->assertSame(1, $this->level($at97), '关掉「仅剩一点」后，97% 收的是「快用完」');
        $this->assertSame(0, $this->level($full), '关掉「已用完」后 100% 的用户什么都不收');
        $this->assertSame(['warn'], $this->stages());
    }

    public function test_usage_anomaly_alert_and_its_cooldown(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        // 平时每天 2 GB，今天 40 GB；总量还够，不到任何一档
        $user = $this->user(['u' => 50 * self::GB]);
        $this->history($user, array_fill(0, 6, 2), 40);
        // 历史不够 3 天：没有「平时」可比，不判
        $fresh = $this->user(['u' => 50 * self::GB, 'transfer_enable' => 1000 * self::GB]);
        $this->history($fresh, [2, 2], 40);
        // 平时就用得多（每天 20 GB）：今天 60 GB 只是 3 倍，不算
        $heavy = $this->user(['u' => 50 * self::GB, 'transfer_enable' => 2000 * self::GB]);
        $this->history($heavy, array_fill(0, 6, 20), 60);

        $stats = $this->sweep();
        $this->assertSame(1, $stats['anomaly']);
        $this->assertNotNull($user->fresh()->traffic_anomaly_notified_at);
        $this->assertNull($fresh->fresh()->traffic_anomaly_notified_at);
        $this->assertNull($heavy->fresh()->traffic_anomaly_notified_at);
        $this->assertSame(0, $this->level($user), '异常提醒不占档位');

        $jobs = $this->trafficJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(BillingDocumentService::TRAFFIC_ANOMALY, $jobs[0]->stage);
        $this->assertSame(40 * self::GB, $jobs[0]->context['today_bytes']);
        $this->assertSame(2 * self::GB, $jobs[0]->context['baseline']);

        // 冷却期（默认 7 天）内不再发；过了冷却期还异常再发
        $this->assertSame(0, $this->sweep()['anomaly']);
        $user->update(['traffic_anomaly_notified_at' => $this->now - 8 * 86400]);
        $this->assertSame(1, $this->sweep()['anomaly']);
    }

    public function test_anomaly_and_stage_due_together_make_one_mail(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $user = $this->user(['u' => 95 * self::GB]);
        $this->history($user, array_fill(0, 6, 2), 40);

        $stats = $this->sweep();
        $this->assertSame(1, $stats['low']);
        $this->assertSame(1, $stats['anomaly']);
        $jobs = $this->trafficJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(BillingDocumentService::TRAFFIC_LOW, $jobs[0]->stage);
        $this->assertTrue($jobs[0]->context['anomaly']);
    }

    public function test_payg_wallet_uses_remaining_gb_and_skips_when_auto_topup_covers_it(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $payg = Plan::create([
            'name' => '上网按量', 'group_id' => $this->plan->group_id, 'show' => true, 'sell' => true, 'renew' => true,
            'transfer_enable' => 100, 'device_limit' => 3, 'speed_limit' => null,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER, 'prices' => ['onetime' => 15],
        ]);
        config(['v2board.payg_plan_ids' => [$payg->id], 'v2board.payg_auto_topup_enable' => 1]);
        $wallet = ['plan_id' => $payg->id, 'expired_at' => null, 'next_reset_at' => null];

        $big = $this->user($wallet + ['transfer_enable' => 1000 * self::GB, 'u' => 900 * self::GB]);   // 90% 但还剩 100 GB
        $warn = $this->user($wallet + ['u' => 96 * self::GB]);                                            // 剩 4 GB
        $low = $this->user($wallet + ['u' => self::HALF_GB * 199]);                                         // 剩 0.5 GB
        $covered = $this->user($wallet + ['u' => self::HALF_GB * 199, 'payg_auto_topup' => 1, 'balance' => 2000]);
        $poor = $this->user($wallet + ['u' => self::HALF_GB * 199, 'payg_auto_topup' => 1, 'balance' => 1000]);   // 不够补一份

        $this->sweep();
        $this->assertSame(0, $this->level($big), '按量钱包不看百分比');
        $this->assertSame(1, $this->level($warn));
        $this->assertSame(2, $this->level($low));
        $this->assertSame(0, $this->level($covered), '会自动补上，不用提醒');
        $this->assertSame(2, $this->level($poor));
        foreach ($this->trafficJobs() as $job) {
            $this->assertSame('wallet', $job->context['kind']);
        }
    }

    public function test_only_active_reachable_users_are_judged(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $this->user(['u' => 100 * self::GB, 'remind_traffic' => 0]);
        $prefOff = $this->user(['u' => 100 * self::GB]);
        NotificationPreference::set($prefOff, NotificationPreference::USAGE, false, \App\Models\UserNotificationPref::SOURCE_PANEL);
        $this->assertSame(0, (int) $prefOff->fresh()->remind_traffic);
        // 早已过期、流量停在 100% 的老用户 / 没套餐的：不判
        $expired = $this->user(['u' => 100 * self::GB, 'expired_at' => time() - 40 * 86400]);
        $this->user(['u' => 100 * self::GB, 'plan_id' => null, 'expired_at' => null]);
        $this->user(['u' => 100 * self::GB, 'banned' => 1]);
        // 一天多没上报流量的人，每日兜底不看（他们的用量没变）
        $idle = $this->user(['u' => 100 * self::GB, 't' => time() - 3 * 86400]);
        // 长期套餐（expired_at 为空）照常
        $lifetime = $this->user(['u' => 100 * self::GB, 'expired_at' => null]);

        $stats = $this->sweep();
        $this->assertSame(1, $stats['checked']);
        $this->assertSame(0, $this->level($expired));
        $this->assertSame(0, $this->level($idle));
        $this->assertSame(3, $this->level($lifetime));
        $this->assertCount(1, $this->trafficJobs());

        // 续费后恢复有效：照常提醒
        $expired->update(['expired_at' => time() + 30 * 86400]);
        $this->sweep();
        $this->assertSame(3, $this->level($expired));
    }

    public function test_reports_queue_users_for_the_five_minute_run(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $reported = $this->user(['u' => 100 * self::GB]);
        $other = $this->user(['u' => 100 * self::GB]);
        Redis::shouldReceive('spop')->with(TrafficReminderService::PENDING_KEY, 500)
            ->andReturn([(string) $reported->id, (string) $reported->id], []);

        $stats = (new TrafficReminderService())->runPending($this->now);
        $this->assertSame(1, $stats['checked']);
        $this->assertSame(3, $this->level($reported));
        $this->assertSame(0, $this->level($other), '没上报过的人等每日兜底');
    }

    public function test_command_runs_pending_and_forced_sweep_and_stays_idle_when_mails_are_off(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $user = $this->user(['u' => 100 * self::GB]);

        Redis::shouldReceive('del')->once()->with(TrafficReminderService::PENDING_KEY)->andReturn(0);
        config(['v2board.remind_mail_enable' => 0]);
        $this->artisan('traffic:remind', ['--sweep' => true])->assertSuccessful()->run();
        $this->assertSame(0, $this->level($user));

        config(['v2board.remind_mail_enable' => 1]);
        Redis::shouldReceive('spop')->andReturn([]);
        $this->artisan('traffic:remind', ['--sweep' => true])->assertSuccessful()->run();
        $this->assertSame(3, $this->level($user));
    }

    public function test_daily_reminder_scan_no_longer_sends_traffic_mails(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        $this->user(['u' => 85 * self::GB]);
        $this->user(['u' => 100 * self::GB]);
        (new MailService())->processUsersInChunks(100);
        Bus::assertNotDispatched(SendBillingMailJob::class, fn (SendBillingMailJob $j) => $j->kind === SendBillingMailJob::KIND_TRAFFIC);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_receipts_off_still_uses_the_new_mail_not_the_old_80_percent_template(): void
    {
        Bus::fake([SendBillingMailJob::class, SendEmailJob::class]);
        config(['v2board.billing_receipt_enable' => 0]);
        $this->user(['u' => 85 * self::GB]);
        $this->user(['u' => 100 * self::GB]);
        $this->sweep();
        Bus::assertNotDispatched(SendEmailJob::class);
        $this->assertEqualsCanonicalizing(['warn', 'exhausted'], $this->stages());
    }

    public function test_job_renders_each_kind_of_mail(): void
    {
        // 预测型「快用完」：主题写预计几天用完，正文带日均和重置日
        $user = $this->user(['u' => 80 * self::GB]);
        $job = $this->send($user, BillingDocumentService::TRAFFIC_WARN, [
            'remaining' => 20 * self::GB, 'rate' => 10 * self::GB, 'period_end' => (int) $user->next_reset_at,
            'forecast' => true, 'kind' => 'periodic',
        ]);
        $this->assertSame(SendBillingMailJob::RESULT_EMAIL, $job->result);
        $mail = $this->lastMail();
        $this->assertStringContainsString('预计约 2 天后用完', $mail->getSubject());
        $html = $mail->getHtmlBody();
        $this->assertStringContainsString('10 GB', $html);
        $this->assertStringContainsString(date('Y-m-d', (int) $user->next_reset_at), $html);
        $this->assertStringContainsString('/traffic', $html);
        $this->assertStringContainsString('/notify/', $html, '页脚带免登录偏好链接');
        $this->assertFalse($mail->getHeaders()->has('List-Unsubscribe'), '用量提醒不是批量邮件，不带一键退订头');

        // 升级前派发、没有 context 的老任务：按百分比的「快用完」
        $old = $this->user(['u' => 60 * self::GB, 'd' => 25 * self::GB]);
        $this->assertSame(SendBillingMailJob::RESULT_EMAIL, $this->send($old, BillingDocumentService::TRAFFIC_WARN)->result);
        $mail = $this->lastMail();
        $this->assertStringContainsString('85%', $mail->getSubject());
        $this->assertStringContainsString('85 GB / 100 GB', $mail->getHtmlBody());
        $this->assertStringContainsString('15 GB', $mail->getHtmlBody());

        // 仅剩一点
        $low = $this->user(['u' => 99 * self::GB]);
        $this->send($low, BillingDocumentService::TRAFFIC_LOW, ['remaining' => self::GB, 'kind' => 'periodic']);
        $mail = $this->lastMail();
        $this->assertStringContainsString('仅剩 1 GB', $mail->getSubject());
        $this->assertStringContainsString('/plans', $mail->getHtmlBody());

        // 已用完：带套餐推荐入口
        $full = $this->user(['u' => 100 * self::GB]);
        $this->send($full, BillingDocumentService::TRAFFIC_EXHAUSTED, ['kind' => 'periodic']);
        $mail = $this->lastMail();
        $this->assertStringContainsString('用完', $mail->getSubject());
        $this->assertStringContainsString('/plans', $mail->getHtmlBody());

        // 单日用量异常：今天 / 平时的用量，去重置订阅链接
        $odd = $this->user(['u' => 50 * self::GB]);
        $this->send($odd, BillingDocumentService::TRAFFIC_ANOMALY, [
            'today_bytes' => 40 * self::GB, 'baseline' => 2 * self::GB, 'anomaly' => true, 'kind' => 'periodic',
        ]);
        $mail = $this->lastMail();
        $this->assertStringContainsString('异常', $mail->getSubject());
        $html = $mail->getHtmlBody();
        $this->assertStringContainsString('40 GB', $html);
        $this->assertStringContainsString('2 GB', $html);
        $this->assertStringContainsString('/settings', $html);
        $this->assertCount(5, app('mailer')->getSymfonyTransport()->messages()->all());
    }

    public function test_job_rechecks_usage_at_send_time(): void
    {
        $user = $this->user(['u' => 80 * self::GB]);
        $context = ['remaining' => 20 * self::GB, 'kind' => 'periodic'];

        // 派发后流量重置了：剩余比判定时多 → 不发
        $user->update(['u' => 0]);
        $this->assertSame(SendBillingMailJob::RESULT_SKIPPED, $this->send($user, BillingDocumentService::TRAFFIC_WARN, $context)->result);
        // 剩余比判定时还少（又用了一些）：照发
        $user->update(['u' => 85 * self::GB]);
        $this->assertSame(SendBillingMailJob::RESULT_EMAIL, $this->send($user, BillingDocumentService::TRAFFIC_WARN, $context)->result);

        // 档位那封失效了，但同一封里带的异常提醒还成立：改发异常那封
        $user->update(['u' => 0]);
        $job = $this->send($user, BillingDocumentService::TRAFFIC_LOW, $context + [
            'anomaly' => true, 'today_bytes' => 40 * self::GB, 'baseline' => 2 * self::GB,
        ]);
        $this->assertSame(SendBillingMailJob::RESULT_EMAIL, $job->result);
        $this->assertStringContainsString('异常', $this->lastMail()->getSubject());

        // 派发后到期了：不发
        $user->update(['u' => 100 * self::GB, 'expired_at' => time() - 60]);
        $this->assertSame(SendBillingMailJob::RESULT_SKIPPED, $this->send($user, BillingDocumentService::TRAFFIC_EXHAUSTED)->result);
        $this->assertCount(2, app('mailer')->getSymfonyTransport()->messages()->all());
    }

    public function test_migration_moves_old_exhausted_level_and_records_remaining(): void
    {
        $this->assertTrue(Schema::hasColumn('v2_user', 'traffic_notified_remaining'));
        $this->assertTrue(Schema::hasColumn('v2_user', 'traffic_anomaly_notified_at'));

        $oldFull = $this->user(['u' => 100 * self::GB]);
        $oldWarn = $this->user(['u' => 85 * self::GB]);
        DB::table('v2_user')->where('id', $oldFull->id)->update(['traffic_notified_level' => 2, 'traffic_notified_remaining' => null]);
        DB::table('v2_user')->where('id', $oldWarn->id)->update(['traffic_notified_level' => 1, 'traffic_notified_remaining' => null]);
        // 新代码打的「仅剩一点」（带 remaining）：迁移重跑不能改掉
        $newLow = $this->user(['u' => 99 * self::GB]);
        DB::table('v2_user')->where('id', $newLow->id)->update(['traffic_notified_level' => 2, 'traffic_notified_remaining' => self::GB]);

        $migration = require database_path('migrations/2026_12_04_000001_add_traffic_reminder_snapshot_to_users.php');
        $migration->up();

        $this->assertSame(3, $this->level($oldFull));
        $this->assertSame(0, (int) $oldFull->fresh()->traffic_notified_remaining);
        $this->assertSame(1, $this->level($oldWarn));
        $this->assertSame(15 * self::GB, (int) $oldWarn->fresh()->traffic_notified_remaining);
        $this->assertSame(2, $this->level($newLow));
    }
}
