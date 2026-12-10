<?php

namespace Tests\Feature;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Jobs\TrafficReportJob;
use App\Models\Server;
use App\Services\UserService;
use App\Support\JobReceipt;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 节点上报 → 队列任务的形状（一次上报只有一个任务，每块一个事务、一行回执，payload 只带 id/rate），
 * 以及 JobReceipt 让重试恰好一次。
 */
class TrafficPipelineDispatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::shouldReceive('sadd')->andReturn(1)->byDefault();
    }

    private function node(float $rate = 2): Server
    {
        return Server::create([
            'type' => 'vless', 'name' => 'n', 'rate' => $rate, 'group_ids' => ['1'], 'show' => true,
            'host' => 'n.example.test', 'port' => '443', 'server_port' => 443,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'n.example.test']],
            'tags' => ['IEPL', '家宽'], 'route_ids' => [1, 2],
        ]);
    }

    private function report(int $users): array
    {
        $data = [];
        for ($uid = 1; $uid <= $users; $uid++) {
            $data[$uid] = [$uid, $uid * 2];
        }
        return $data;
    }

    private function userRow(int $uid): array
    {
        return ['id' => $uid, 'email' => "u{$uid}@example.test", 'password' => 'x', 'uuid' => "uuid-{$uid}", 'token' => "token-{$uid}",
            'u' => 0, 'd' => 0, 't' => 0, 'created_at' => time(), 'updated_at' => time()];
    }

    /** 读任务的 protected 属性 */
    private function prop(object $job, string $name): mixed
    {
        return (fn () => $this->{$name})->call($job);
    }

    private function seedUsers(array $data): void
    {
        foreach (array_chunk(array_keys($data), 500) as $ids) {
            DB::table('v2_user')->insert(array_map(fn ($uid) => $this->userRow($uid), $ids));
        }
    }

    /** 请求里只入队一个任务（整份上报）；它在 worker 里自己落库，不再派子任务 */
    private function queuedReport(Server $node, array $data, ?string $parentKey = null): TrafficReportJob
    {
        (new UserService())->trafficFetch($node, 'vless', $data, $parentKey);
        Queue::assertPushedOn('traffic_fetch', TrafficReportJob::class);
        Queue::assertPushed(TrafficReportJob::class, 1);
        $report = Queue::pushed(TrafficReportJob::class)->sole();
        $this->assertSame($data, $this->prop($report, 'data'));
        return $report;
    }

    private function runReport(TrafficReportJob $report, string $uuid = '66666666-6666-6666-6666-666666666666'): void
    {
        $report->setJob($this->queuedJob($uuid));
        $report->handle();
    }

    #[Test]
    public function one_report_is_one_queued_job_that_writes_every_chunk_itself(): void
    {
        Queue::fake();
        $node = $this->node(2);
        $data = $this->report(2500);
        $this->seedUsers($data);

        $report = $this->queuedReport($node, $data);
        $this->assertSame(['id', 'rate'], array_keys($this->prop($report, 'server')));
        $this->assertSame($node->id, $this->prop($report, 'server')['id']);
        $this->assertEquals(2, $this->prop($report, 'server')['rate']);

        $this->runReport($report);

        // 原先这里会再派 3 + 3 + 1 个子任务；现在队列里自始至终只有这一个
        Queue::assertPushed(TrafficReportJob::class, 1);
        Queue::assertNotPushed(TrafficFetchJob::class);
        Queue::assertNotPushed(StatUserJob::class);
        Queue::assertNotPushed(StatServerJob::class);

        $expectU = array_sum(array_column($data, 0));
        $expectD = array_sum(array_column($data, 1));
        $this->assertSame([$expectU * 2, $expectD * 2], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
        $this->assertSame(2500, DB::table('v2_user')->where('t', '>', 0)->count());
        $this->assertSame(2500, DB::table('v2_stat_user')->count());
        $this->assertSame([$expectU * 2, $expectD * 2], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        // 按节点的统计不乘倍率，整次上报只有一行
        $stat = DB::table('v2_stat_server')->where('server_id', $node->id)->sole();
        $this->assertSame([$expectU, $expectD], [(int) $stat->u, (int) $stat->d]);

        // 三块 = 三行回执（原先是七行），键就是原先 TrafficFetchJob 那三块的键
        $parent = '66666666-6666-6666-6666-666666666666';
        $expectKeys = array_map(fn ($i) => TrafficReportJob::receiptKey($parent, 'traffic_fetch', $i), [0, 1, 2]);
        sort($expectKeys);
        $keys = DB::table(JobReceipt::TABLE)->pluck('job_uuid')->all();
        sort($keys);
        $this->assertSame($expectKeys, $keys);
    }

    #[Test]
    public function users_of_every_chunk_are_flagged_for_the_over_quota_and_reminder_checks(): void
    {
        Queue::fake();
        $node = $this->node(1);
        $data = $this->report(1200);
        $this->seedUsers($data);
        $flagged = [];
        Redis::shouldReceive('sadd')->andReturnUsing(function (string $key, ...$ids) use (&$flagged) {
            $flagged[$key] = array_merge($flagged[$key] ?? [], $ids);
            return count($ids);
        });

        $this->runReport($this->queuedReport($node, $data));

        $this->assertSame(range(1, 1200), $flagged['traffic:pending_check']);
        $this->assertSame(range(1, 1200), $flagged['traffic:remind_pending']);
    }

    #[Test]
    public function a_failure_while_queueing_the_report_queues_none_of_it(): void
    {
        // 原先派到第几块失败，前面几块已经入队；现在请求里只有一次入队，失败就整份不入账
        $node = $this->node(2);
        Queue::swap(new class(app()) extends \Illuminate\Support\Testing\Fakes\QueueFake {
            public int $attempts = 0;
            public function push($job, $data = '', $queue = null)
            {
                $this->attempts++;
                throw new \RuntimeException('redis went away');
            }
        });
        try {
            (new UserService())->trafficFetch($node, 'vless', $this->report(2500));
            $this->fail('the queue failure should reach the node as an error');
        } catch (\RuntimeException) {
        }
        $this->assertSame(1, Queue::getFacadeRoot()->attempts);
    }

    #[Test]
    public function rate_rewritten_by_the_traffic_hook_reaches_the_job(): void
    {
        Queue::fake();
        \App\Services\Plugin\HookManager::registerFilter('traffic.process.before', function (array $payload) {
            [$server, $protocol, $data] = $payload;
            $server['rate'] = 7.5;
            return [$server, $protocol, $data];
        });
        try {
            $data = $this->report(3);
            $this->seedUsers($data);
            $report = $this->queuedReport($this->node(2), $data);
            $this->assertSame(7.5, $this->prop($report, 'server')['rate']);
            $this->runReport($report);
            // 1+2+3 = 6 上行、12 下行，乘 7.5 后逐用户取整：7 + 15 + 22、15 + 30 + 45
            $this->assertSame([44, 90], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
            $this->assertSame([44, 90], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        } finally {
            \App\Services\Plugin\HookManager::reset();
        }
    }

    #[Test]
    public function empty_report_dispatches_nothing(): void
    {
        Queue::fake();
        (new UserService())->trafficFetch($this->node(), 'vless', []);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function sync_run_writes_the_same_totals_as_the_old_per_chunk_server_jobs(): void
    {
        // QUEUE_CONNECTION=sync：dispatch 立即执行，三张表真的落库
        $node = $this->node(2);
        $data = $this->report(1200);
        $this->seedUsers($data);

        (new UserService())->trafficFetch($node, 'vless', $data);

        $expectU = array_sum(array_column($data, 0));
        $expectD = array_sum(array_column($data, 1));
        $server = DB::table('v2_stat_server')->where('server_id', $node->id)->sole();
        $this->assertSame([$expectU, $expectD], [(int) $server->u, (int) $server->d]);
        $this->assertSame(1, DB::table('v2_stat_server')->count());
        $this->assertSame([$expectU * 2, $expectD * 2], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
        $this->assertSame(1200, DB::table('v2_stat_user')->count());
        $this->assertSame([$expectU * 2, $expectD * 2], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        // sync 任务也有 uuid：每块一行回执
        $this->assertSame(2, DB::table(JobReceipt::TABLE)->count());
    }

    private function queuedJob(string $uuid): Job
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('uuid')->andReturn($uuid);
        $job->shouldIgnoreMissing();
        return $job;
    }

    #[Test]
    public function a_retry_of_a_committed_traffic_job_does_not_count_the_traffic_twice(): void
    {
        DB::table('v2_user')->insert($this->userRow(1));
        $server = ['id' => 1, 'rate' => 1];
        $ts = strtotime(date('Y-m-d'));

        $first = new TrafficFetchJob($server, [1 => [100, 200]], 'vless', $ts);
        $first->setJob($this->queuedJob('11111111-1111-1111-1111-111111111111'));
        $first->handle();
        // Horizon 按 retry_after 重新投递的是同一份 payload：uuid 相同
        $retry = new TrafficFetchJob($server, [1 => [100, 200]], 'vless', $ts);
        $retry->setJob($this->queuedJob('11111111-1111-1111-1111-111111111111'));
        $retry->handle();
        // 另一次上报（新 uuid）照常累加
        $next = new TrafficFetchJob($server, [1 => [1, 1]], 'vless', $ts);
        $next->setJob($this->queuedJob('22222222-2222-2222-2222-222222222222'));
        $next->handle();

        $user = DB::table('v2_user')->where('id', 1)->sole();
        $this->assertSame([101, 201], [(int) $user->u, (int) $user->d]);
        $this->assertSame(2, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function a_report_that_fails_part_way_and_is_retried_counts_every_chunk_once(): void
    {
        // 第一块提交之后 Redis 出错，本任务失败；重试时第一块的回执已在，不会再记一遍，其余几块照常入账。
        $node = $this->node(2);
        $data = $this->report(2500);
        $this->seedUsers($data);
        $calls = 0;
        Redis::shouldReceive('sadd')->andReturnUsing(function () use (&$calls) {
            if ($calls++ === 0) {
                throw new \RuntimeException('redis went away');
            }
            return 1;
        });
        $server = ['id' => $node->id, 'rate' => 2];
        $attempt = function () use ($server, $data) {
            $report = new TrafficReportJob($server, $data, 'vless', strtotime(date('Y-m-d')));
            // Horizon 重试的是同一份 payload：uuid 不变
            $this->runReport($report, '77777777-7777-7777-7777-777777777777');
        };
        try {
            $attempt();
            $this->fail('the first attempt should fail part way');
        } catch (\RuntimeException) {
        }
        $this->assertSame(1000, DB::table('v2_user')->where('u', '>', 0)->count());
        $this->assertSame(1000, DB::table('v2_stat_user')->count());
        $this->assertSame(1, DB::table('v2_stat_server')->count());
        $attempt();
        // 重试成功之后 Horizon 不会再投递；即便再投一次也什么都不加
        $attempt();

        $expectU = array_sum(array_column($data, 0));
        $expectD = array_sum(array_column($data, 1));
        $this->assertSame([$expectU * 2, $expectD * 2], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
        $this->assertSame([$expectU * 2, $expectD * 2], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        $stat = DB::table('v2_stat_server')->where('server_id', $node->id)->sole();
        $this->assertSame([$expectU, $expectD], [(int) $stat->u, (int) $stat->d]);
        $this->assertSame(3, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function a_failure_in_the_stat_step_rolls_back_the_balance_update_of_the_same_chunk(): void
    {
        // 余额（v2_user）和统计（v2_stat_user）现在同一个事务：统计写不进去时余额也不能先记上，
        // 否则重试会把这一块流量扣两遍。
        $node = $this->node(1);
        $data = $this->report(3);
        $this->seedUsers($data);
        $server = ['id' => $node->id, 'rate' => 1];
        $attempt = fn () => $this->runReport(new TrafficReportJob($server, $data, 'vless', strtotime(date('Y-m-d'))), '12121212-1212-1212-1212-121212121212');

        // 让统计表的任何语句在执行前报错（模拟死锁、锁等待超时），余额那条 UPDATE 这时已经执行过了
        $broken = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$broken): void {
            if ($broken && str_contains($query, 'v2_stat_user')) {
                throw new \RuntimeException('lock wait timeout');
            }
        });
        try {
            $attempt();
            $this->fail('the stat step should fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('lock wait timeout', $e->getMessage());
        } finally {
            $broken = false;
        }
        $this->assertSame(0, (int) DB::table('v2_user')->sum('u'));
        $this->assertSame(0, DB::table(JobReceipt::TABLE)->count());

        $attempt();
        $this->assertSame([6, 12], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
        $this->assertSame([6, 12], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        $this->assertSame(1, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function a_batch_the_previous_release_already_counted_is_skipped_when_the_node_resends_it(): void
    {
        // 升级前：父任务把一块派成 TrafficFetchJob + StatUserJob，再派 StatServerJob，各记各的回执。
        // 节点没拿到确认，升级后原样重发同一批（父键相同）：新代码凭 TrafficFetchJob 那行回执认出来，三张表都不再加。
        $node = $this->node(1);
        $data = $this->report(3);
        $this->seedUsers($data);
        $server = ['id' => $node->id, 'rate' => 1];
        $parent = 'abababab-abab-abab-abab-abababababab';

        $fetch = (new TrafficFetchJob($server, $data, 'vless', strtotime(date('Y-m-d'))))
            ->withReceiptKey(TrafficReportJob::receiptKey($parent, 'traffic_fetch', 0));
        $fetch->handle();
        $userStat = (new StatUserJob($server, $data, 'vless'))
            ->withReceiptKey(TrafficReportJob::receiptKey($parent, 'stat_user', 0));
        $userStat->handle();
        $serverStat = (new StatServerJob($server, [[6, 12]], 'vless'))
            ->withReceiptKey(TrafficReportJob::receiptKey($parent, 'stat_server', 0));
        $serverStat->handle();
        $this->assertSame(3, DB::table(JobReceipt::TABLE)->count());

        $this->runReport(new TrafficReportJob($server, $data, 'vless', strtotime(date('Y-m-d')), $parent), 'cdcdcdcd-cdcd-cdcd-cdcd-cdcdcdcdcdcd');

        $this->assertSame([6, 12], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
        $this->assertSame([6, 12], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        $this->assertSame([6, 12], [(int) DB::table('v2_stat_server')->sum('u'), (int) DB::table('v2_stat_server')->sum('d')]);
        $this->assertSame(3, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function a_resent_batch_is_counted_once_even_though_it_arrives_as_a_new_queue_job(): void
    {
        $node = $this->node(1);
        $data = $this->report(3);
        $this->seedUsers($data);
        $server = ['id' => $node->id, 'rate' => 1];
        $parent = 'efefefef-efef-efef-efef-efefefefefef';

        $this->runReport(new TrafficReportJob($server, $data, 'vless', strtotime(date('Y-m-d')), $parent), '10101010-1010-1010-1010-101010101010');
        $this->runReport(new TrafficReportJob($server, $data, 'vless', strtotime(date('Y-m-d')), $parent), '20202020-2020-2020-2020-202020202020');

        $this->assertSame([6, 12], [(int) DB::table('v2_user')->sum('u'), (int) DB::table('v2_user')->sum('d')]);
        $this->assertSame([6, 12], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        $this->assertSame([6, 12], [(int) DB::table('v2_stat_server')->sum('u'), (int) DB::table('v2_stat_server')->sum('d')]);
        $this->assertSame(1, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function separate_reports_never_share_a_receipt(): void
    {
        $a = TrafficReportJob::receiptKey('88888888-8888-8888-8888-888888888888', 'traffic_fetch', 0);
        $this->assertSame($a, TrafficReportJob::receiptKey('88888888-8888-8888-8888-888888888888', 'traffic_fetch', 0));
        $this->assertNotSame($a, TrafficReportJob::receiptKey('99999999-9999-9999-9999-999999999999', 'traffic_fetch', 0));
        $this->assertNotSame($a, TrafficReportJob::receiptKey('88888888-8888-8888-8888-888888888888', 'stat_user', 0));
        $this->assertNotSame($a, TrafficReportJob::receiptKey('88888888-8888-8888-8888-888888888888', 'traffic_fetch', 1));
        $this->assertSame(36, strlen($a));
    }

    #[Test]
    public function jobs_queued_by_the_previous_release_still_use_their_own_uuid(): void
    {
        // 升级时队列里还有旧版直接派发的子任务：反序列化后没有回执键，按原来的队列 uuid 记回执
        DB::table('v2_user')->insert($this->userRow(1));
        $data = (new TrafficFetchJob(['id' => 1, 'rate' => 1], [1 => [100, 200]], 'vless', 0))->__serialize();
        unset($data["\0*\0receiptKey"]);
        $legacy = (new \ReflectionClass(TrafficFetchJob::class))->newInstanceWithoutConstructor();
        $legacy->__unserialize($data);
        $legacy = unserialize(serialize($legacy));
        $this->assertNull($legacy->receiptKey());
        $legacy->setJob($this->queuedJob('aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'));
        $legacy->handle();
        $this->assertSame(['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'], DB::table(JobReceipt::TABLE)->pluck('job_uuid')->all());
        $this->assertSame(100, (int) DB::table('v2_user')->where('id', 1)->value('u'));
    }

    #[Test]
    public function stat_jobs_are_also_applied_exactly_once_per_payload(): void
    {
        $server = ['id' => 3, 'rate' => 1];
        for ($i = 0; $i < 2; $i++) {
            $job = new StatUserJob($server, [5 => [10, 20]], 'vless');
            $job->setJob($this->queuedJob('33333333-3333-3333-3333-333333333333'));
            $job->handle();
            $job = new StatServerJob($server, [[10, 20]], 'vless');
            $job->setJob($this->queuedJob('44444444-4444-4444-4444-444444444444'));
            $job->handle();
        }
        $this->assertSame([10, 20], [(int) DB::table('v2_stat_user')->sum('u'), (int) DB::table('v2_stat_user')->sum('d')]);
        $this->assertSame([10, 20], [(int) DB::table('v2_stat_server')->sum('u'), (int) DB::table('v2_stat_server')->sum('d')]);
    }

    #[Test]
    public function a_failed_attempt_leaves_no_receipt_so_the_retry_runs(): void
    {
        $job = $this->queuedJob('55555555-5555-5555-5555-555555555555');
        $calls = 0;
        try {
            JobReceipt::applyOnce($job, 'test', function () use (&$calls) {
                $calls++;
                throw new \RuntimeException('deadlock');
            });
            $this->fail('exception should propagate');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, DB::table(JobReceipt::TABLE)->count());
        $this->assertTrue(JobReceipt::applyOnce($job, 'test', function () use (&$calls) { $calls++; }));
        $this->assertFalse(JobReceipt::applyOnce($job, 'test', function () use (&$calls) { $calls++; }));
        $this->assertSame(2, $calls);
        $this->assertSame(1, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function without_a_queue_context_the_work_simply_runs(): void
    {
        $calls = 0;
        $this->assertTrue(JobReceipt::applyOnce(null, 'test', function () use (&$calls) { $calls++; }));
        $this->assertTrue(JobReceipt::applyOnce(null, 'test', function () use (&$calls) { $calls++; }));
        $this->assertSame(2, $calls);
        $this->assertSame(0, DB::table(JobReceipt::TABLE)->count());
    }

    #[Test]
    public function prune_keeps_recent_receipts_and_drops_old_ones(): void
    {
        DB::table(JobReceipt::TABLE)->insert([
            ['job_uuid' => 'old', 'job' => 't', 'created_at' => time() - (JobReceipt::RETENTION_DAYS + 1) * 86400],
            ['job_uuid' => 'new', 'job' => 't', 'created_at' => time() - 60],
        ]);
        $this->assertSame(1, JobReceipt::prune());
        $this->assertSame(['new'], DB::table(JobReceipt::TABLE)->pluck('job_uuid')->all());
    }
}
