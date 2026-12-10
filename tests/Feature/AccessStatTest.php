<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Models\User;
use App\Services\AccessStat\AccessStatAccumulator;
use App\Services\AccessStat\AccessStatRollup;
use App\Services\AccessStat\SiteClassifier;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AccessLogHarness;
use Tests\TestCase;

/**
 * 访问分析：访问记录批次 → access-log:rollup 按天汇总 → 后台的站点、服务、节点、出站、端口、时段、用户、来源排行。
 * 另有后台「节点流量」（全部节点，来自流量上报）和用户端按天数取自己的流量。S3 用进程内的替身。
 */
class AccessStatTest extends TestCase
{
    use RefreshDatabase;
    use AccessLogHarness;

    private const DT = '2026-12-07';
    private Server $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAccessLog();
        $this->second = $this->makeNode('洛杉矶 2', 2);
        foreach ([7, 8, 39] as $uid) {
            $this->makeUser($uid);
        }
    }

    /** 一天的样本：两个节点、三个用户，视频、通讯、扫描、UDP、长连接的中途上报各有一点 */
    private function sample(): void
    {
        $this->upload([
            $this->row(7, 'r1---sn-abc.googlevideo.com', 443, ['up' => 1000, 'down' => 5_000_000, 'seconds' => '120']),
            $this->row(7, 'www.youtube.com', 443, ['up' => 500, 'down' => 20_000]),
            $this->row(7, '149.154.167.51', 443, ['up' => 700, 'down' => 3000]),
            // 长连接的中途上报：流量算，连接数不算
            $this->row(7, 'stream.example.org', 443, ['finished' => 0, 'up' => 0, 'down' => 9000, 'seconds' => '600']),
            // 连上了却没有任何返回
            $this->row(7, '203.0.113.9', 22, ['up' => 60, 'down' => 0, 'seconds' => '0.3']),
            // UDP 没有回包不算「无回应」
            $this->row(7, '8.8.8.8', 53, ['net' => 'udp', 'up' => 40, 'down' => 0]),
            $this->row(8, 'www.youtube.com', 443, ['up' => 200, 'down' => 8000, 'outbound' => 'warp']),
        ]);
        $this->upload([
            $this->row(39, 'github.com', 443, ['src' => '2001:db8:aa:1::5', 'up' => 100, 'down' => 900]),
            $this->row(8, 'api.github.com', 443, ['src' => '192.0.2.99', 'up' => 100, 'down' => 1100]),
            $this->row(39, 'www.youtube.com', 443, ['src' => '2001:db8:aa:1::5', 'up' => 10, 'down' => 90]),
        ], $this->hour + 3600, $this->second);
    }

    private function rank(string $kind, string $name, string $nodeType = '', int $nodeId = 0): ?object
    {
        return DB::table('v2_access_stat_rank')
            ->where(['dt' => self::DT, 'kind' => $kind, 'name' => $name, 'node_type' => $nodeType, 'node_id' => $nodeId])
            ->first();
    }

    public function test_targets_are_folded_into_sites_and_matched_to_services(): void
    {
        $c = new SiteClassifier();
        $this->assertSame('youtube.com', $c->site('www.YouTube.com'));
        $this->assertSame('googlevideo.com', $c->site('r1---sn-abc.googlevideo.com'));
        $this->assertSame('bbc.co.uk', $c->site('a.b.bbc.co.uk'), '国家域名下的通用二级域按三段');
        $this->assertSame('localhost', $c->site('localhost'));
        $this->assertSame('203.0.113.0/24', $c->site('203.0.113.9'));
        $this->assertSame('2001:db8:aa::/48', $c->site('2001:db8:aa:1::5'));
        $this->assertSame([SiteClassifier::REDACTED, SiteClassifier::EMPTY], [$c->site('[redacted]'), $c->site('')]);

        $this->assertSame(['YouTube', '视频'], $c->service('googlevideo.com'));
        $this->assertSame('Telegram', $c->service('149.154.167.0/24')[0], 'IPv4 网段展开成它覆盖的各个 /24');
        $this->assertNull($c->service('example.org'));

        $rows = SiteClassifier::parseServices("pattern,service,category\n# 注释\nfoo.com,Foo\nbad line with no comma\n10.1.0.0/23,Lan,内网\n10.0.0.0/8,TooBig\n,Empty\n");
        $this->assertSame(['foo.com' => ['Foo', ''], '10.1.0.0/24' => ['Lan', '内网'], '10.1.1.0/24' => ['Lan', '内网']], $rows, '写错的行和太大的网段跳过');
    }

    public function test_the_long_tail_is_folded_early_when_there_are_too_many_sites_and_totals_still_add_up(): void
    {
        $line = fn(int $uid, string $host, int $down) => implode("\t", [$uid, 1, '1.5', 'tcp', $host, 443, 'direct', '198.51.100.7', 100, $down, 1]);
        $feed = function (AccessStatAccumulator $acc) use ($line): void {
            // 7 扫了 300 个零散的站点（各一条、流量很小）；7 和 8 都看 youtube；8 在 big.example 上用了 20 MB
            $rows = [];
            for ($i = 0; $i < 300; $i++) {
                $rows[] = $line(7, "host{$i}.example{$i}.net", 50);
            }
            $rows[] = $line(7, 'www.youtube.com', 5000);
            $rows[] = $line(8, 'www.youtube.com', 7000);
            $rows[] = $line(8, 'big.example', 20 * 1024 * 1024);
            foreach (array_chunk($rows, 50) as $chunk) {
                $acc->feed(implode("\n", $chunk), 'vless-1', 18);
            }
            // 换了节点：零散站点里的一个又出现了，这回是另一个用户
            $acc->feed($line(8, 'host5.example5.net', 60), 'vless-2', 19);
        };
        $normal = new AccessStatAccumulator(new SiteClassifier());
        $tight = new AccessStatAccumulator(new SiteClassifier(), 100);
        $feed($normal);
        $feed($tight);

        foreach ([$normal, $tight] as $acc) {
            $out = $acc->rows();
            $all = $out['day'][0];
            $sites = array_values(array_filter($out['rank'], fn(array $r) => $r['kind'] === 'site' && $r['node_type'] === ''));
            $this->assertSame([304, 304, 2], [$all['records'], $all['conns'], $all['users']]);
            $this->assertSame($all['up'], array_sum(array_column($sites, 'up')), '站点各行加起来等于全站');
            $this->assertSame($all['down'], array_sum(array_column($sites, 'down')));
            $this->assertSame($all['conns'], array_sum(array_column($sites, 'conns')));
            $names = array_column($sites, null, 'name');
            $this->assertSame([2, 2, 12000], [$names['youtube.com']['users'], $names['youtube.com']['conns'], $names['youtube.com']['down']]);
            $this->assertSame(20 * 1024 * 1024, $names['big.example']['down'], '只有一个用户但流量够大，单列');
            $services = array_values(array_filter($out['rank'], fn(array $r) => $r['kind'] === 'service'));
            $this->assertSame($all['down'], array_sum(array_column($services, 'down')));
            $this->assertSame($all['conns'], array_sum(array_column($services, 'conns')));
            $perNode = array_values(array_filter($out['rank'], fn(array $r) => $r['kind'] === 'site' && $r['node_type'] === 'vless' && $r['node_id'] === 1));
            $this->assertSame(303, array_sum(array_column($perNode, 'conns')));
            // 每个节点留前 200 个站点，其余并成一行；提前并掉的站点在节点这里也算进「其余」
            $acc === $normal
                ? $this->assertCount(AccessStatAccumulator::SITES_PER_NODE + 1, $perNode)
                : $this->assertLessThan(AccessStatAccumulator::SITES_PER_NODE, count($perNode));
        }
        // 正常情况：host5 后来有了第二个用户，单列一行；其余 299 个零散站点并成 (other)
        $names = array_column(array_filter($normal->rows()['rank'], fn(array $r) => $r['kind'] === 'site' && $r['node_type'] === ''), null, 'name');
        $this->assertSame(2, $names['example5.net']['users']);
        $this->assertSame([299, 1], [json_decode($names[AccessStatAccumulator::OTHER]['extra'], true)['sites'], $names[AccessStatAccumulator::OTHER]['users']]);
        $this->assertSame(302, $normal->rows()['day'][0]['sites']);
    }

    public function test_one_node_must_be_fed_in_one_run(): void
    {
        $acc = new AccessStatAccumulator(new SiteClassifier());
        $line = implode("\t", [7, 1, '1.5', 'tcp', 'example.com', 443, 'direct', '198.51.100.7', 100, 200, 1]);
        $acc->feed($line, 'vless-1', 1);
        $acc->feed($line, 'vless-2', 1);
        $this->expectException(\LogicException::class);
        $acc->feed($line, 'vless-1', 2);
    }

    public function test_a_day_of_batches_is_rolled_up_into_the_stat_tables(): void
    {
        $this->sample();
        $out = $this->artisan_('access-log:rollup');
        $this->assertStringContainsString(self::DT . '：2 个批次，10 行', $out);

        $all = DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->sole();
        $this->assertSame(
            [10, 9, 1, 1, 3],
            [(int) $all->records, (int) $all->conns, (int) $all->udp_conns, (int) $all->silent, (int) $all->users],
            '连接数不算中途上报；无回应只算 TCP'
        );
        $this->assertSame([2710, 5_042_090], [(int) $all->up, (int) $all->down]);
        $this->assertSame(7, (int) $all->sites, 'googlevideo、youtube、Telegram 网段、example.org、203.0.113.0/24、8.8.8.0/24、github');
        $this->assertSame(3, (int) $all->source_nets);
        $first = DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => 'vless', 'node_id' => $this->node->id])->sole();
        $this->assertSame([7, 6, 2], [(int) $first->records, (int) $first->conns, (int) $first->users]);
        $durations = json_decode($first->durations, true);
        $this->assertEqualsWithDelta(121.8, AccessStatAccumulator::quantile($durations, 0.99), 0.05, '最长的那条 120 秒，所在格的上沿是 121.8 秒');
        $this->assertEqualsWithDelta(1.6, AccessStatAccumulator::quantile($durations, 0.5), 0.05, '多数连接 1.5 秒');

        // 站点：两个以上用户或流量够大的各一行，其余并成 (other)
        $youtube = $this->rank('site', 'youtube.com');
        $this->assertSame([3, 3, 'YouTube'], [(int) $youtube->users, (int) $youtube->conns, $youtube->label]);
        $github = $this->rank('site', 'github.com');
        $this->assertSame([2, 2000], [(int) $github->users, (int) $github->down]);
        $other = $this->rank('site', AccessStatAccumulator::OTHER);
        $this->assertSame(5, json_decode($other->extra, true)['sites'], '只有一个用户、流量又小的五个站点并成一行');
        $this->assertNull($this->rank('site', 'googlevideo.com'));
        // 节点自己的站点排行不并长尾（只留前 200 个）
        $this->assertSame(5_000_000, (int) $this->rank('site', 'googlevideo.com', 'vless', $this->node->id)->down);

        $service = $this->rank('service', 'YouTube');
        $this->assertSame([3, 4, 2, '视频'], [(int) $service->users, (int) $service->conns, json_decode($service->extra, true)['sites'], $service->label]);
        $this->assertSame(1, (int) $this->rank('service', 'Telegram')->users);
        $this->assertNotNull($this->rank('service', AccessStatAccumulator::UNSORTED));

        $this->assertSame([3, 7], [(int) $this->rank('port', '443')->users, (int) $this->rank('port', '443')->conns]);
        $this->assertSame(1, (int) $this->rank('port', '22')->silent);
        $this->assertSame(1, (int) $this->rank('port', '53')->udp_conns);
        $this->assertSame([1, 1], [(int) $this->rank('outbound', 'warp')->users, (int) $this->rank('outbound', 'warp', 'vless', $this->node->id)->conns]);
        $this->assertSame(8, (int) $this->rank('outbound', 'direct')->conns);

        // 两个账号从同一个 IP 来
        $ip = $this->rank('ip', '198.51.100.7');
        $this->assertSame([2, [7, 8]], [(int) $ip->users, json_decode($ip->extra, true)['user_ids']], '流量大的账号在前');
        $this->assertSame(2, (int) $this->rank('net', '198.51.100.0/24')->users);
        $this->assertNull($this->rank('ip', '192.0.2.99'), '只有一个账号的 IP 不记');

        $hours = DB::table('v2_access_stat_hour')->where(['dt' => self::DT, 'node_type' => ''])->orderBy('hour')->get();
        $this->assertSame([[18, 2, 6], [19, 2, 3]], $hours->map(fn($h) => [(int) $h->hour, (int) $h->users, (int) $h->conns])->all());

        $u7 = DB::table('v2_access_stat_user')->where(['dt' => self::DT, 'user_id' => 7])->sole();
        $this->assertSame([5, 1, 1, 6, 1, 1, 1], [
            (int) $u7->conns, (int) $u7->udp_conns, (int) $u7->silent, (int) $u7->sites, (int) $u7->source_ips, (int) $u7->source_nets, (int) $u7->nodes,
        ]);
        $this->assertSame(2300 + 5_032_000, json_decode($u7->hour_bytes, true)[18]);
        $u8 = DB::table('v2_access_stat_user')->where(['dt' => self::DT, 'user_id' => 8])->sole();
        $this->assertSame([2, 2, 2, 2], [(int) $u8->source_ips, (int) $u8->source_nets, (int) $u8->nodes, (int) $u8->sites]);

        $watchers = DB::table('v2_access_stat_site_user')->where(['dt' => self::DT, 'site' => 'youtube.com'])->orderByDesc('bytes')->pluck('bytes', 'user_id')->all();
        $this->assertSame([7 => 20_500, 8 => 8200, 39 => 100], $watchers);

        $state = DB::table('v2_access_stat_rollup')->where('dt', self::DT)->sole();
        $this->assertSame([2, 10, 0, AccessStatRollup::VERSION], [(int) $state->files, (int) $state->records, (int) $state->unreadable, (int) $state->version]);
        $this->assertTrue(AccessStatRollup::isCurrent(self::DT));
    }

    public function test_a_day_is_only_recomputed_when_new_batches_arrive_and_never_double_counts(): void
    {
        $this->sample();
        $this->artisan_('access-log:rollup');
        $this->assertStringContainsString('没有要重算的日期', $this->artisan_('access-log:rollup'));

        // 迟到的一批：那一天整天重算，不是在旧数上再加一遍
        $this->upload([$this->row(39, 'music.youtube.com', 443, ['up' => 10, 'down' => 90])]);
        $this->assertFalse(AccessStatRollup::isCurrent(self::DT));
        $this->artisan_('access-log:rollup');
        $all = DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->sole();
        $this->assertSame([11, 10, 3], [(int) $all->records, (int) $all->conns, (int) $all->users]);
        $this->assertSame([3, 4], [(int) $this->rank('site', 'youtube.com')->users, (int) $this->rank('site', 'youtube.com')->conns]);
        $this->assertSame(1, DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->count());

        // 指定日期补算：没有新批次也重算，结果不变
        $this->assertStringContainsString(self::DT . '：3 个批次，11 行', $this->artisan_('access-log:rollup', ['--date' => self::DT]));
        $this->assertSame(10, (int) DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->value('conns'));
    }

    public function test_a_slow_day_is_recomputed_less_often_the_longer_it_takes(): void
    {
        $this->sample();
        $this->artisan_('access-log:rollup');
        // 当天的数据多了：上一次重算用了 5 分钟。之后又来了新批次
        DB::table('v2_access_stat_rollup')->where('dt', self::DT)->update(['took_ms' => 300_000]);
        $this->upload([$this->row(39, 'music.youtube.com', 443, ['up' => 10, 'down' => 90])]);
        $rollup = app(AccessStatRollup::class);

        // 要隔上次耗时的 4 倍（20 分钟）才再算，中间这几轮跳过
        $this->assertSame(1200, AccessStatRollup::REFRESH_FACTOR * 300);
        $this->assertSame([], $rollup->pending());
        $this->travel(19)->minutes();
        $this->assertStringContainsString('没有要重算的日期', $this->artisan_('access-log:rollup'));
        $this->assertFalse(AccessStatRollup::isCurrent(self::DT), '跳过的这几轮里，这一天不算汇总到最新');
        $this->assertSame(10, (int) DB::table('v2_access_stat_day')->where(['dt' => self::DT, 'node_type' => ''])->value('records'));

        $this->travel(2)->minutes();
        $this->assertSame([self::DT], $rollup->pending());
        $this->assertStringContainsString(self::DT . '：3 个批次，11 行', $this->artisan_('access-log:rollup'));
        $this->assertTrue(AccessStatRollup::isCurrent(self::DT));

        // 口径版本变了的、手动指定日期的，不用等
        DB::table('v2_access_stat_rollup')->where('dt', self::DT)->update(['took_ms' => 3_600_000, 'version' => AccessStatRollup::VERSION - 1]);
        $this->assertSame([self::DT], $rollup->pending());
        DB::table('v2_access_stat_rollup')->where('dt', self::DT)->update(['took_ms' => 3_600_000, 'version' => AccessStatRollup::VERSION]);
        $this->upload([$this->row(39, 'music.youtube.com', 443, ['up' => 10, 'down' => 90])]);
        $this->assertSame([], $rollup->pending());
        $output = $this->artisan_('access-log:rollup', ['--date' => self::DT]);
        $this->assertStringContainsString(self::DT . '：4 个批次，12 行', $output);
        $this->assertMatchesRegularExpression('/内存峰值 \d+ MB/', $output);
    }

    public function test_the_service_table_ships_with_the_app_and_a_missing_one_is_reported(): void
    {
        // 仓库里的对照表读得到；镜像里有没有由 CI 的 scripts/assert-bundled-data.php 在构建出的镜像里核对
        $this->assertGreaterThan(50, (new SiteClassifier())->knownServices());
        $this->assertSame(['YouTube', '视频'], (new SiteClassifier())->service('youtube.com'));
        $ignore = (string) file_get_contents(base_path('.dockerignore'));
        $this->assertStringContainsString("\n!/tools/access-lake/services.csv\n", $ignore);
        $this->assertStringNotContainsString("\n/tools/access-lake\n", $ignore, '整个目录被排除的话，后面的放行不起作用');

        $this->sample();
        $this->assertStringNotContainsString('服务对照表', $this->artisan_('access-log:rollup'));

        // 对照表没读到（以前线上就是这样）：照常汇总，但要说出来
        $this->app->bind(SiteClassifier::class, fn() => new SiteClassifier([]));
        Log::spy();
        $output = $this->artisan_('access-log:rollup', ['--date' => self::DT]);
        $this->assertStringContainsString('没有读到，「服务」排行会全部是未归类', $output);
        $this->assertStringContainsString(self::DT . '：2 个批次，10 行', $output);
        Log::shouldHaveReceived('warning')->once();
        $this->assertSame([AccessStatAccumulator::UNSORTED], DB::table('v2_access_stat_rank')->where(['dt' => self::DT, 'kind' => 'service'])->pluck('name')->all());
    }

    public function test_unreadable_batches_are_counted_and_old_stats_are_pruned_with_the_logs(): void
    {
        $this->sample();
        $this->failReads = true;
        $this->artisan_('access-log:rollup');
        $state = DB::table('v2_access_stat_rollup')->where('dt', self::DT)->sole();
        $this->assertSame([2, 0, 2], [(int) $state->files, (int) $state->records, (int) $state->unreadable], '存储读不到：这一天照记，缺了几个批次看得见');
        $this->failReads = false;
        $this->artisan_('access-log:rollup', ['--date' => self::DT]);
        $this->assertSame(10, (int) DB::table('v2_access_stat_rollup')->where('dt', self::DT)->value('records'));

        // 过了保留期：汇总跟着明细一起删
        admin_setting(['access_log_retention_days' => 30]);
        $this->travelTo(Carbon::parse('2027-01-05 04:00:00', 'Asia/Shanghai'));
        $this->assertStringContainsString('"stats":', $this->artisan_('access-log:prune', ['--dry-run' => true]));
        $this->assertSame(1, DB::table('v2_access_stat_rollup')->count());
        $this->travelTo(Carbon::parse('2027-01-06 04:00:00', 'Asia/Shanghai'));
        $this->artisan_('access-log:prune');
        foreach ([...array_values(AccessStatRollup::TABLES), 'v2_access_stat_rollup'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_admins_read_the_analysis_from_the_backend_and_nobody_else_can(): void
    {
        $this->sample();
        $this->artisan_('access-log:rollup');
        $range = ['from' => '2026-12-01', 'to' => self::DT];
        $this->postJson($this->adminPath('/accessStat/overview'), $range)->assertStatus(403);

        $this->admin();
        $overview = $this->postJson($this->adminPath('/accessStat/overview'), $range)->assertOk()->json('data');
        $this->assertSame([9, 3, 3, 1], [$overview['total']['conns'], $overview['total']['avg_users'], $overview['total']['max_users'], $overview['total']['days']]);
        $this->assertSame(self::DT, $overview['days'][0]['dt']);
        $this->assertSame(['vless-' . $this->node->id, '东京 1'], [$overview['nodes'][0]['node'], $overview['nodes'][0]['name']]);
        $this->assertSame(self::DT, $overview['rollup']['latest_day']);
        $one = $this->postJson($this->adminPath('/accessStat/overview'), $range + ['node' => 'vless-' . $this->second->id])->json('data');
        $this->assertSame(3, $one['total']['conns']);

        $sites = $this->postJson($this->adminPath('/accessStat/rank'), $range + ['kind' => 'site', 'sort' => 'users'])->assertOk()->json('data');
        $this->assertSame(['youtube.com', 'github.com'], array_slice(array_column($sites['items'], 'name'), 0, 2));
        $this->assertSame([3.0, 3, 'YouTube'], [(float) $sites['items'][0]['avg_users'], $sites['items'][0]['max_users'], $sites['items'][0]['label']]);
        $this->assertSame(9, $sites['total']['conns']);
        $this->assertSame([AccessStatAccumulator::OTHER, 5], [$sites['items'][2]['name'], $sites['items'][2]['sites']], '小站点并成一行，带着个数');
        $searched = $this->postJson($this->adminPath('/accessStat/rank'), $range + ['kind' => 'site', 'search' => 'tube'])->json('data.items');
        $this->assertSame(['youtube.com'], array_column($searched, 'name'));
        $onNode = $this->postJson($this->adminPath('/accessStat/rank'), $range + ['kind' => 'site', 'node' => 'vless-' . $this->node->id])->json('data.items');
        $this->assertSame('googlevideo.com', $onNode[0]['name'], '节点自己的排行按流量');
        $services = $this->postJson($this->adminPath('/accessStat/rank'), $range + ['kind' => 'service'])->json('data.items');
        $this->assertSame(['YouTube', 2, '视频'], [$services[0]['name'], $services[0]['sites'], $services[0]['label']]);
        $this->assertGreaterThan(0.99, $services[0]['share']);
        $nets = $this->postJson($this->adminPath('/accessStat/rank'), $range + ['kind' => 'net'])->json('data.items');
        $this->assertSame(['198.51.100.0/24', [7, 8], 'u7@example.test'], [$nets[0]['name'], array_column($nets[0]['users'], 'id'), $nets[0]['users'][0]['email']]);
        $this->postJson($this->adminPath('/accessStat/rank'), $range + ['kind' => 'nope'])->assertStatus(422);

        $users = $this->postJson($this->adminPath('/accessStat/siteUsers'), $range + ['site' => 'youtube.com'])->assertOk()->json('data');
        $this->assertSame([[7, 'u7@example.test', 20_500], [8, 'u8@example.test', 8200], [39, 'u39@example.test', 100]], array_map(fn($u) => [$u['user_id'], $u['email'], $u['bytes']], $users));

        $nodes = $this->postJson($this->adminPath('/accessStat/nodes'), $range)->assertOk()->json('data');
        $this->assertSame(['东京 1', 6, 2.0, 1], [$nodes[0]['name'], $nodes[0]['conns'], (float) $nodes[0]['avg_users'], $nodes[0]['silent']]);
        $this->assertSame(0.2, $nodes[0]['silent_ratio'], '5 条 TCP 连接里 1 条没有回应');
        $this->assertNotNull($nodes[0]['p90_seconds']);

        $hours = $this->postJson($this->adminPath('/accessStat/hours'), $range)->assertOk()->json('data');
        $this->assertCount(24, $hours);
        $this->assertSame([6, 3, 0], [$hours[18]['avg_conns'], $hours[19]['avg_conns'], $hours[3]['avg_conns']]);

        $top = $this->postJson($this->adminPath('/accessStat/users'), $range + ['sort' => 'traffic'])->assertOk()->json('data');
        $this->assertSame([7, 'u7@example.test', 6], [$top[0]['user_id'], $top[0]['email'], $top[0]['max_sites']]);
        $bySources = $this->postJson($this->adminPath('/accessStat/users'), $range + ['sort' => 'sources'])->json('data');
        $this->assertSame(8, $bySources[0]['user_id'], '用户 8 从两个网段来');

        // 普通用户调不到
        Sanctum::actingAs(User::find(7));
        $this->postJson($this->adminPath('/accessStat/overview'), $range)->assertStatus(403);
        $this->postJson($this->adminPath('/nodeTraffic/overview'), $range)->assertStatus(403);
    }

    public function test_node_traffic_covers_every_node_from_the_traffic_reports(): void
    {
        $today = Carbon::parse(self::DT, 'Asia/Shanghai')->getTimestamp();
        $stat = fn(int $serverId, int $daysAgo, int $u, int $d) => DB::table('v2_stat_server')->insert([
            'server_id' => $serverId, 'server_type' => 'vless', 'u' => $u, 'd' => $d, 'record_type' => 'd',
            'record_at' => $today - $daysAgo * 86400, 'created_at' => $today, 'updated_at' => $today,
        ]);
        // Go 版 V2bX 节点没有访问记录，但流量上报照样进 v2_stat_server
        $go = $this->makeNode('香港 V2bX');
        $stat($this->node->id, 0, 100, 900);
        $stat($this->node->id, 1, 100, 400);
        $stat($this->node->id, 7, 50, 200);
        $stat($go->id, 0, 300, 2700);
        $stat(9999, 2, 10, 90);
        $this->sample();
        $this->artisan_('access-log:flush');
        $this->artisan_('access-log:rollup');

        $this->admin();
        $data = $this->postJson($this->adminPath('/nodeTraffic/overview'), ['from' => '2026-12-01', 'to' => self::DT])->assertOk()->json('data');
        $this->assertCount(7, $data['days']);
        $this->assertSame([510, 4090, 4600, 250], [$data['total']['u'], $data['total']['d'], $data['total']['total'], $data['total']['previous']]);
        $this->assertSame([0, 0, 0, 0, 100, 500, 4000], $data['daily']);
        $byName = array_column($data['nodes'], null, 'name');
        $this->assertSame(['香港 V2bX', '东京 1'], array_slice(array_column($data['nodes'], 'name'), 0, 2), '按流量排');
        $this->assertSame([3000, 0.6522, null], [$byName['香港 V2bX']['total'], $byName['香港 V2bX']['share'], $byName['香港 V2bX']['avg_users']]);
        $this->assertSame([1500, 2.0, 6], [$byName['东京 1']['total'], (float) $byName['东京 1']['avg_users'], $byName['东京 1']['conns']], 'Rust 节点多一个日均用户');
        $this->assertSame([0, 0, 0, 0, 0, 500, 1000], $byName['东京 1']['series']);
        $this->assertSame(0, $byName['洛杉矶 2']['total'], '没流量的节点也列出来');
        $deleted = collect($data['nodes'])->firstWhere('id', 9999);
        $this->assertSame([true, 100], [$deleted['deleted'], $deleted['total']], '已经删掉的节点，流量还在合计里');

        // 往前挪一周：上一段有数可比
        $week = $this->postJson($this->adminPath('/nodeTraffic/overview'), ['from' => '2026-12-04', 'to' => self::DT])->json('data');
        $tokyo = collect($week['nodes'])->firstWhere('id', $this->node->id);
        $this->assertSame([1500, 250, 5.0], [$tokyo['total'], $tokyo['previous'], (float) $tokyo['change']]);

        $node = $this->postJson($this->adminPath('/nodeTraffic/node'), ['id' => $this->node->id, 'from' => '2026-12-06', 'to' => self::DT])->assertOk()->json('data');
        $this->assertSame([['dt' => '2026-12-06', 'u' => 100, 'd' => 400], ['dt' => self::DT, 'u' => 100, 'd' => 900]], $node['days']);
        $this->assertSame([true, '东京 1'], [$node['access_log'], $node['server']['name']]);
        $this->assertSame([[7, 'u7@example.test'], [8, 'u8@example.test']], array_map(fn($u) => [$u['user_id'], $u['email']], $node['users']));
        $this->assertSame('googlevideo.com', $node['sites'][0]['name']);
        $this->assertSame(6, $node['hours'][18]['avg_conns']);

        $plain = $this->postJson($this->adminPath('/nodeTraffic/node'), ['id' => $go->id, 'from' => '2026-12-06', 'to' => self::DT])->json('data');
        $this->assertSame([false, [], []], [$plain['access_log'], $plain['users'], $plain['sites']], 'Go 节点只有流量，没有用户和站点');
    }

    public function test_users_only_ever_see_their_own_traffic_and_can_ask_for_recent_days(): void
    {
        $today = Carbon::parse(self::DT, 'Asia/Shanghai')->getTimestamp();
        foreach ([[7, 0, 1], [7, 3, 2], [7, 10, 1], [7, 70, 1], [8, 0, 1]] as [$uid, $daysAgo, $rate]) {
            DB::table('v2_stat_user')->insert([
                'user_id' => $uid, 'server_rate' => $rate, 'u' => 100, 'd' => 900, 'record_type' => 'd',
                'record_at' => $today - $daysAgo * 86400, 'created_at' => $today, 'updated_at' => $today,
            ]);
        }
        Sanctum::actingAs(User::find(7));
        $month = $this->getJson('/api/v1/user/stat/getTrafficLog')->assertOk()->json('data');
        $this->assertCount(2, $month, '不带参数：本月 1 号起');
        $week = $this->getJson('/api/v1/user/stat/getTrafficLog?days=7')->assertOk()->json('data');
        $this->assertSame([$today, $today - 3 * 86400], array_column($week, 'record_at'));
        $this->assertCount(3, $this->getJson('/api/v1/user/stat/getTrafficLog?days=30')->json('data'));
        $this->assertCount(3, $this->getJson('/api/v1/user/stat/getTrafficLog?days=9999')->json('data'), '最多两个月');

        // 节点列表里没有任何流量、在线人数、负载
        $fields = array_keys((new \App\Http\Resources\NodeResource([
            'id' => 1, 'type' => 'vless', 'version' => null, 'name' => '东京 1', 'rate' => '1', 'tags' => [], 'is_online' => 1, 'cache_key' => 'k',
            'last_check_at' => null, 'online' => 55, 'u' => 1, 'd' => 2, 'load_status' => [],
        ]))->toArray(request()));
        $this->assertSame(['id', 'type', 'version', 'name', 'rate', 'tags', 'is_online', 'cache_key', 'last_check_at'], $fields);
    }
}
