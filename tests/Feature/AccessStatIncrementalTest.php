<?php

namespace Tests\Feature;

use App\Console\Kernel as ConsoleKernel;
use App\Models\AccessLogFile;
use App\Models\Server;
use App\Services\AccessStat\AccessStatAccumulator;
use App\Services\AccessStat\AccessStatCompare;
use App\Services\AccessStat\AccessStatIncremental;
use App\Services\AccessStat\AccessStatRollup;
use App\Services\AccessStat\AccessStatStateStore;
use App\Services\AccessStat\SiteClassifier;
use App\Services\Monitor\ScheduleTracker;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessLogHarness;
use Tests\TestCase;

/**
 * 访问分析的增量汇总（ACCESS_STAT_MODE = shadow / incremental）：分几轮喂新批次的结果要和整天重算一模一样，
 * 每个批次只下载一次，乱序提交的批次不漏，读不到的重试，状态坏了自动整天重算，影子结果能和生产表逐表对比。
 */
class AccessStatIncrementalTest extends TestCase
{
    use RefreshDatabase;
    use AccessLogHarness;

    private const DT = '2026-12-07';
    private Server $second;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAccessLog();
        $this->second = $this->makeNode('洛杉矶 2', 2);
        foreach ([7, 8, 39, 40] as $uid) {
            $this->makeUser($uid);
        }
        $this->dir = sys_get_temp_dir() . '/access-stat-test-' . bin2hex(random_bytes(6));
        config(['access_stat.state_dir' => $this->dir, 'access_stat.mode' => 'shadow']);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    private function engine(): AccessStatIncremental
    {
        return app(AccessStatIncremental::class);
    }

    /** 第一轮之前到的批次：两个节点 */
    private function morning(): void
    {
        $this->upload([
            $this->row(7, 'r1---sn-abc.googlevideo.com', 443, ['up' => 1000, 'down' => 5_000_000, 'seconds' => '120']),
            $this->row(7, 'www.youtube.com', 443, ['up' => 500, 'down' => 20_000]),
            $this->row(7, '203.0.113.9', 22, ['up' => 60, 'down' => 0, 'seconds' => '0.3']),
            $this->row(8, 'www.youtube.com', 443, ['up' => 200, 'down' => 8000, 'outbound' => 'warp']),
        ]);
        $this->upload([
            $this->row(39, 'github.com', 443, ['src' => '2001:db8:aa:1::5', 'up' => 100, 'down' => 900]),
            $this->row(8, 'api.github.com', 443, ['src' => '192.0.2.99', 'up' => 100, 'down' => 1100]),
        ], $this->hour + 3600, $this->second);
    }

    /** 第一轮之后才到的：同一个节点又来了批次（以前「节点要连着喂」做不到的情形）、新用户、新的小时 */
    private function evening(): void
    {
        $this->upload([
            $this->row(7, 'www.youtube.com', 443, ['up' => 10, 'down' => 90, 'seconds' => '3.25']),
            $this->row(40, 'music.youtube.com', 443, ['src' => '198.51.100.8', 'up' => 70, 'down' => 700]),
            $this->row(8, '8.8.8.8', 53, ['net' => 'udp', 'up' => 40, 'down' => 0]),
        ], $this->hour + 3600);
        $this->upload([
            $this->row(39, 'www.youtube.com', 443, ['src' => '2001:db8:aa:1::5', 'up' => 10, 'down' => 90]),
            $this->row(40, 'github.com', 443, ['src' => '198.51.100.8', 'up' => 5, 'down' => 50, 'finished' => 0]),
        ], $this->hour + 3600, $this->second);
    }

    /** 整天重算写生产表，再和影子结果逐表对比：五张表都要一行不差 */
    private function assertSameAsFullRollup(): void
    {
        app(AccessStatRollup::class)->rollDay(self::DT);
        $shadow = AccessStatStateStore::readShadowFile($this->engine()->store()->shadowPath(self::DT));
        $this->assertNotNull($shadow);
        $production = [];
        foreach (AccessStatRollup::TABLES as $key => $table) {
            $production[$key] = DB::table($table)->where('dt', self::DT)->get()->map(fn($r) => (array) $r)->all();
        }
        $result = AccessStatCompare::compare($production, $shadow['tables']);
        foreach ($result['tables'] as $table => $r) {
            $this->assertSame([0, 0, 0], [$r['only_a'], $r['only_b'], $r['differ']], "{$table}：" . json_encode($r['samples'], JSON_UNESCAPED_UNICODE));
            $this->assertGreaterThan(0, $r['rows_a'], $table);
        }
        $this->assertTrue($result['pass']);
        $state = DB::table('v2_access_stat_rollup')->where('dt', self::DT)->sole();
        $this->assertSame([(int) $state->files, (int) $state->max_file_id, (int) $state->records], [$shadow['files'], $shadow['max_file_id'], $shadow['records']]);
    }

    public function test_rounds_of_new_batches_add_up_to_exactly_the_full_rollup(): void
    {
        $this->morning();
        $first = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW);
        $this->assertSame([2, 2, 6], [$first[self::DT]['new_files'], $first[self::DT]['files'], $first[self::DT]['records']]);

        $this->travel(15)->minutes();
        $this->evening();
        $this->assertSame([self::DT], $this->engine()->pending(AccessStatIncremental::TARGET_SHADOW));
        $second = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertSame([2, 4, 11], [$second['new_files'], $second['files'], $second['records']], '第二轮只下载、只喂新来的两个批次');
        $this->assertGreaterThan(0, $second['state_bytes']);

        $this->assertSameAsFullRollup();
        $this->assertSame([], $this->engine()->pending(AccessStatIncremental::TARGET_SHADOW), '没有新批次就不再算');
    }

    public function test_incremental_mode_writes_the_production_tables_and_downloads_each_batch_once(): void
    {
        config(['access_stat.mode' => 'incremental']);
        $this->morning();
        $out = $this->artisan_('access-log:rollup');
        $this->assertStringContainsString(self::DT . '：新批次 2 个（共 2 个），6 行，读不到 0 段，待重试 0 个', $out);
        $this->assertTrue(AccessStatRollup::isCurrent(self::DT));
        $this->assertSame(6, (int) DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->value('records'));
        $this->assertStringContainsString('没有要算的日期', $this->artisan_('access-log:rollup'));

        $this->travel(15)->minutes();
        $this->evening();
        $this->assertFalse(AccessStatRollup::isCurrent(self::DT));
        $this->assertStringContainsString(self::DT . '：新批次 2 个（共 4 个），11 行', $this->artisan_('access-log:rollup'));
        $this->assertTrue(AccessStatRollup::isCurrent(self::DT));
        $all = DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->sole();
        $this->assertSame([11, 10, 4], [(int) $all->records, (int) $all->conns, (int) $all->users], '中途上报不算连接；去重人数跨轮也准');
        $youtube = DB::table('v2_access_stat_rank')->where(['dt' => self::DT, 'kind' => 'site', 'name' => 'youtube.com', 'node_type' => ''])->sole();
        $this->assertSame(4, (int) $youtube->users);

        // 整天重算（--date）照旧可用，结果一样
        $before = DB::table('v2_access_stat_rank')->where('dt', self::DT)->orderBy('kind')->orderBy('node_id')->orderBy('name')->get(['kind', 'node_id', 'name', 'users', 'up', 'down'])->all();
        $this->assertStringContainsString(self::DT . '：4 个批次，11 行', $this->artisan_('access-log:rollup', ['--date' => self::DT]));
        $after = DB::table('v2_access_stat_rank')->where('dt', self::DT)->orderBy('kind')->orderBy('node_id')->orderBy('name')->get(['kind', 'node_id', 'name', 'users', 'up', 'down'])->all();
        $this->assertEquals($before, $after);
    }

    public function test_a_batch_committed_after_a_larger_id_is_not_missed(): void
    {
        $this->morning();
        $this->upload([$this->row(40, 'github.com', 443, ['src' => '198.51.100.8'])], $this->hour, $this->second);
        // 节点并发上传：ID 小的这一行还没提交，ID 大的已经能看到了
        $late = AccessLogFile::query()->where('dt', self::DT)->orderBy('id')->skip(1)->first();
        $row = (array) DB::table('v2_access_log_file')->where('id', $late->id)->first();
        DB::table('v2_access_log_file')->where('id', $late->id)->delete();
        $first = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertSame(2, $first['new_files']);

        DB::table('v2_access_log_file')->insert($row);
        $this->travel(15)->minutes();
        $second = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertSame([1, 3], [$second['new_files'], $second['files']], '比已处理的最大 ID 还小，照样补上');

        $manifest = $this->engine()->store()->current(self::DT);
        $this->assertSame((int) AccessLogFile::query()->max('id'), $manifest['low'], '都处理了、也都入库超过 10 分钟：低水位推到底，集合清空');
        $this->assertSame([], $manifest['done']);
        $this->assertSameAsFullRollup();
    }

    public function test_unreadable_batches_are_retried_before_they_count_as_unreadable(): void
    {
        $this->morning();
        $this->failReads = true;
        $r = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertSame([0, 0, 2, 0], [$r['new_files'], $r['records'], $r['retry'], $r['unreadable']]);
        $this->assertSame([self::DT], $this->engine()->pending(AccessStatIncremental::TARGET_SHADOW), '有要重试的，下一轮还算');

        // 存储恢复了：补上，结果和整天重算一样
        $this->failReads = false;
        $r = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertSame([2, 6, 0, 0], [$r['new_files'], $r['records'], $r['retry'], $r['unreadable']]);
        $this->assertSameAsFullRollup();

        // 一直读不到：连着 MAX_ATTEMPTS 轮才计入读不到，这一天算处理完
        $this->evening();
        $this->failReads = true;
        for ($round = 1; $round < AccessStatIncremental::MAX_ATTEMPTS; $round++) {
            $r = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
            $this->assertSame([2, 0], [$r['retry'], $r['unreadable']], "第 {$round} 轮");
        }
        $r = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertSame([0, 2, 4, 2], [$r['retry'], $r['new_files'], $r['files'], $r['unreadable']]);
        $this->assertSame([], $this->engine()->pending(AccessStatIncremental::TARGET_SHADOW));
    }

    public function test_a_damaged_state_rebuilds_the_day_and_only_one_generation_is_kept(): void
    {
        $this->morning();
        $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW);
        $this->travel(15)->minutes();
        $this->upload([$this->row(39, 'www.youtube.com', 443)], $this->hour + 3600, $this->second);
        $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW);
        $day = $this->dir . '/' . self::DT;
        $this->assertSame(['gen-2'], array_map('basename', glob($day . '/gen-*')), '新一代写完、切了指针，旧的删掉');
        $this->assertSame('2', file_get_contents($day . '/current'));
        $this->assertFileExists($day . '/gen-2/nodes/vless-' . $this->node->id . '.bin', '这一轮没喂到的节点从上一代带过来');

        // 状态文件坏了：校验和对不上就整天重算，之后恢复增量
        file_put_contents($day . '/gen-2/global.bin', 'broken');
        $this->evening();
        $r = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertTrue($r['rebuilt']);
        $this->assertSame([5, 5], [$r['new_files'], $r['files']]);
        $this->assertSameAsFullRollup();

        // 节点文件丢了也一样
        $manifest = $this->engine()->store()->current(self::DT);
        unlink($day . '/gen-' . $manifest['gen'] . '/nodes/vless-' . $this->second->id . '.bin');
        $this->upload([$this->row(8, 'github.com', 443)], $this->hour + 3600, $this->second);
        $r = $this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW)[self::DT];
        $this->assertTrue($r['rebuilt']);
        $this->assertSameAsFullRollup();
    }

    public function test_rebuild_and_compare_commands(): void
    {
        $this->morning();
        $this->evening();
        $this->artisan_('access-log:rollup');
        $out = $this->artisan_('access-log:rollup', ['--date' => self::DT, '--rebuild' => true]);
        $this->assertStringContainsString(self::DT . '：新批次 4 个（共 4 个），11 行', $out);
        $this->assertStringContainsString('影子：' . $this->dir . '/shadow/' . self::DT . '.json.gz', $out);

        $this->assertSame(0, Artisan::call('access-log:compare', ['--date' => self::DT]));
        $out = Artisan::output();
        $this->assertStringContainsString('✓ day：生产 3 行 / 影子 3 行；只在生产 0、只在影子 0、数值不同 0', $out);
        $this->assertStringContainsString('结论：通过', $out);

        // 对不上的要列出来、以失败退出
        $path = $this->engine()->store()->shadowPath(self::DT);
        $shadow = AccessStatStateStore::readShadowFile($path);
        $shadow['tables']['user'][0]['up'] += 5;
        array_pop($shadow['tables']['hour']);
        file_put_contents($path, gzencode(json_encode($shadow)));
        $this->assertSame(1, Artisan::call('access-log:compare', ['--date' => self::DT]));
        $out = Artisan::output();
        $this->assertStringContainsString('✗ user：', $out);
        $this->assertMatchesRegularExpression('/· \d+：up \d+ → \d+/', $out);
        $this->assertStringContainsString('合计 up：', $out);
        $this->assertStringContainsString('✗ hour：', $out);
        $this->assertStringContainsString('结论：没通过', $out);

        $this->assertSame(1, Artisan::call('access-log:rollup', ['--rebuild' => true]), '--rebuild 要指定日期');
    }

    public function test_shadow_mode_schedules_its_own_run_and_other_modes_do_not(): void
    {
        $commands = function (): array {
            $schedule = new Schedule();
            (fn() => $this->schedule($schedule))->call(app(ConsoleKernel::class));
            return array_filter(array_map(fn($e) => ScheduleTracker::commandName($e), $schedule->events()));
        };
        $this->assertContains('access-log:rollup-shadow', $commands());
        config(['access_stat.mode' => 'incremental']);
        $this->assertNotContains('access-log:rollup-shadow', $commands());
        $this->assertContains('access-log:rollup', $commands());

        // 影子命令在别的模式下什么都不做
        $this->morning();
        $this->assertStringContainsString('不是 shadow，跳过', $this->artisan_('access-log:rollup-shadow'));
        config(['access_stat.mode' => 'shadow']);
        $this->assertStringContainsString(self::DT . '：新批次 2 个', $this->artisan_('access-log:rollup-shadow'));
        $this->assertSame(0, DB::table('v2_access_stat_day')->count(), '影子不碰生产表');
        config(['access_stat.mode' => 'nonsense']);
        $this->assertSame('full', AccessStatRollup::mode());
    }

    public function test_incremental_mode_falls_back_to_the_full_rollup_when_the_state_dir_is_unusable(): void
    {
        config(['access_stat.mode' => 'incremental', 'access_stat.state_dir' => '/proc/no-such-dir/access-stat']);
        $this->morning();
        $this->assertSame(1, Artisan::call('access-log:rollup'));
        $out = Artisan::output();
        $this->assertStringContainsString('用不了，这一轮退回整天重算', $out);
        $this->assertStringContainsString(self::DT . '：2 个批次，6 行', $out);
        $this->assertTrue(AccessStatRollup::isCurrent(self::DT));
    }

    public function test_only_one_process_changes_the_state_at_a_time_and_old_days_are_pruned(): void
    {
        $this->morning();
        $store = new AccessStatStateStore($this->dir);
        $this->assertTrue($store->lock());
        $this->assertNull($this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW), '拿不到锁就跳过');
        $store->unlock();
        $this->assertNotNull($this->engine()->run([self::DT], AccessStatIncremental::TARGET_SHADOW));

        // 过了 9 天的回看窗口：状态和影子结果都删掉
        mkdir($this->dir . '/2026-11-20/gen-1', 0775, true);
        $this->travel(9)->days();
        $this->engine()->run([], AccessStatIncremental::TARGET_SHADOW);
        $this->assertSame([], $store->dates());
        $this->assertFileDoesNotExist($store->shadowPath(self::DT));
    }

    public function test_a_node_can_be_resumed_from_its_state_and_ends_up_the_same_as_feeding_it_in_one_go(): void
    {
        $line = fn(int $uid, string $host, int $up) => implode("\t", [$uid, 1, '1.5', 'tcp', $host, 443, 'direct', '198.51.100.7', $up, 200, 1]);
        $once = new AccessStatAccumulator(new SiteClassifier());
        $once->feed($line(7, 'a.example.com', 1), 'vless-1', 1);
        $once->feed($line(8, 'b.example.com', 2), 'vless-1', 2);
        $once->feed($line(8, 'a.example.com', 3), 'vless-2', 2);

        $split = new AccessStatAccumulator(new SiteClassifier());
        $split->feed($line(7, 'a.example.com', 1), 'vless-1', 1);
        $one = $split->closeNode();
        $split->feed($line(8, 'a.example.com', 3), 'vless-2', 2);
        $two = $split->closeNode();
        // 存盘再读回来，接着喂 vless-1
        $split = AccessStatAccumulator::fromState(new SiteClassifier(), unserialize(serialize($split->exportState())));
        $split->openNode('vless-1', unserialize(serialize($one)));
        $split->feed($line(8, 'b.example.com', 2), 'vless-1', 2);
        $split->closeNode();
        $this->assertTrue($split->hasNode('vless-2'));
        $this->assertNotNull($two);

        $sort = function (array $rows): array {
            foreach ($rows as &$table) {
                usort($table, fn($a, $b) => json_encode($a) <=> json_encode($b));
            }
            return $rows;
        };
        $this->assertEquals($sort($once->rows()), $sort($split->rows()));

        // 正在喂的节点状态不在导出里：要先 closeNode() 拿走
        $split->openNode('vless-3');
        $this->expectException(\LogicException::class);
        $split->exportState();
    }
}
