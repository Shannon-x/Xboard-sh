<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\AbuseAlert;
use App\Models\Plan;
use App\Services\Abuse\AbuseConfig;
use App\Services\Abuse\AbuseRollupCheck;
use App\Services\AccessStat\AccessStatRollup;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessLogHarness;
use Tests\TestCase;

/**
 * 滥用预警的细化：按套餐单独设阈值、按节点豁免规则、名单网站、超出设备上限、新号大流量、多账号同源、挂机。
 * 基本流程（批次归纳、累计、通知、后台处理）在 AbuseAlertTest。
 */
class AbuseRefinementTest extends TestCase
{
    use RefreshDatabase;
    use AccessLogHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAccessLog(['abuse_enable' => 1]);
        foreach ([7, 8, 39] as $uid) {
            $this->makeUser($uid);
        }
        Bus::fake([SendTelegramJob::class, SendEmailJob::class]);
    }

    private function plan(string $name): Plan
    {
        return Plan::create(['name' => $name, 'group_id' => 1, 'transfer_enable' => 100, 'prices' => ['monthly' => 10]]);
    }

    private function check(): string
    {
        return $this->artisan_('abuse:check');
    }

    /** @return array<int,array{int,string,string,int,int}> 用户、规则、判定、数值、阈值 */
    private function alerts(): array
    {
        return AbuseAlert::orderBy('user_id')->orderBy('rule')->get()
            ->map(fn(AbuseAlert $a) => [$a->user_id, $a->rule, $a->metric, $a->value, $a->threshold])->all();
    }

    public function test_settings_are_parsed_into_plan_thresholds_node_exemptions_and_a_watch_list(): void
    {
        $config = AbuseConfig::fromSettings([
            'abuse_plan_overrides' => [
                ['plan_id' => 5, 'metric' => 'spam_conns', 'value' => 5],
                ['plan_id' => 5, 'metric' => 'traffic_daily', 'value' => 20],
                ['plan_id' => 6, 'metric' => 'p2p_peers', 'value' => 0],
                ['plan_id' => 0, 'metric' => 'spam_conns', 'value' => 1],
                ['plan_id' => 5, 'metric' => 'nope', 'value' => 1],
                // 同一个套餐同一条判定填了两遍：后面的算数
                ['plan_id' => 5, 'metric' => 'spam_conns', 'value' => 6],
            ],
            'abuse_node_exempt' => [
                ['node_id' => 2, 'rules' => ['p2p', 'traffic', 'bogus']],
                ['node_id' => 3, 'rules' => ['multi']],
            ],
            'abuse_watch_domains' => "bad.example\n*.Evil.test\n# 注释不算\nhttps://Foo.Bar/path?x=1, torrentz\nab\n203.0.113.9\n2001:db8::1\n",
        ]);

        $this->assertSame([6, 30, 30], [$config->threshold('spam_conns', 5), $config->threshold('spam_conns', 6), $config->threshold('spam_conns')]);
        $this->assertSame(20 * AbuseConfig::GB, $config->threshold('traffic_daily', 5));
        $this->assertSame([0, 300], [$config->threshold('p2p_peers', 6), $config->threshold('p2p_peers', 5)], '0 = 这个套餐不看这一条');
        $this->assertSame([6, 300], [$config->minThreshold('spam_conns'), $config->minThreshold('p2p_peers')]);
        $this->assertTrue($config->hasPlanOverrides('spam_conns'));
        $this->assertFalse($config->hasPlanOverrides('scan_ports'));

        $this->assertTrue($config->nodeExempts(2, 'p2p') && $config->nodeExempts('vless-2', 'p2p') && $config->nodeExempts('#2', 'p2p'));
        $this->assertFalse($config->nodeExempts(2, 'traffic') || $config->nodeExempts(3, 'multi') || $config->nodeExempts(4, 'p2p'), '按天统计的规则没有节点可豁免');

        $this->assertSame(['bad.example', 'evil.test', 'foo.bar'], array_keys($config->watch['domains']));
        $this->assertSame(['torrentz'], $config->watch['keywords'], '不到 3 个字符的关键字不要');
        $this->assertSame(['203.0.113.9', '2001:db8::1'], array_keys($config->watch['ips']));

        $saved = $config->toAdminArray();
        $this->assertSame([
            ['plan_id' => 5, 'metric' => 'spam_conns', 'value' => 6],
            ['plan_id' => 5, 'metric' => 'traffic_daily', 'value' => 20],
            ['plan_id' => 6, 'metric' => 'p2p_peers', 'value' => 0],
        ], $saved['abuse_plan_overrides']);
        $this->assertSame([['node_id' => 2, 'rules' => ['p2p']]], $saved['abuse_node_exempt']);

        // 规则总开关关了，套餐阈值也不生效
        $off = AbuseConfig::fromSettings(['abuse_spam_enable' => 0, 'abuse_plan_overrides' => [['plan_id' => 5, 'metric' => 'spam_conns', 'value' => 5]]]);
        $this->assertSame([0, 0], [$off->threshold('spam_conns', 5), $off->minThreshold('spam_conns')]);
    }

    public function test_a_plan_can_have_its_own_threshold_or_be_left_out(): void
    {
        $trial = $this->plan('试用');
        $business = $this->plan('商务');
        DB::table('v2_user')->where('id', 7)->update(['plan_id' => $trial->id]);
        DB::table('v2_user')->where('id', 8)->update(['plan_id' => $business->id]);
        admin_setting([
            'abuse_spam_conns' => 30, 'abuse_spam_servers' => 0,
            'abuse_plan_overrides' => [
                ['plan_id' => $trial->id, 'metric' => 'spam_conns', 'value' => 5],
                ['plan_id' => $business->id, 'metric' => 'spam_conns', 'value' => 0],
            ],
        ]);
        $rows = [];
        // 7（试用）发了 6 次信；39（没有套餐）也是 6 次；8（商务，不看发信）40 次
        foreach ([7 => 6, 39 => 6, 8 => 40] as $uid => $times) {
            for ($i = 0; $i < $times; $i++) {
                $rows[] = $this->row($uid, 'mx' . ($i % 2) . '.mail.example', 25);
            }
        }
        $this->upload($rows);
        $this->check();

        $this->assertSame([[7, 'spam', 'spam_conns', 6, 5]], $this->alerts());

        // 一天内的来源网段也按套餐：试用 3 个就算，其它人还是 15 个
        admin_setting(['abuse_plan_overrides' => [
            ['plan_id' => $trial->id, 'metric' => 'spam_conns', 'value' => 5],
            ['plan_id' => $business->id, 'metric' => 'spam_conns', 'value' => 0],
            ['plan_id' => $trial->id, 'metric' => 'share_daily', 'value' => 3],
        ]]);
        $rows = [];
        foreach ([7, 39] as $uid) {
            foreach (['198.51.100.7', '203.0.113.9', '192.0.2.1'] as $src) {
                $rows[] = $this->row($uid, 'example.com', 443, ['src' => $src]);
            }
        }
        $this->upload($rows);
        $this->check();
        $this->assertSame([[7, 'share', 'share_daily', 3, 3], [7, 'spam', 'spam_conns', 6, 5]], $this->alerts());
    }

    public function test_a_node_can_be_left_out_of_some_rules(): void
    {
        $bt = $this->makeNode('荷兰 BT');
        admin_setting(['abuse_p2p_peers' => 48, 'abuse_node_exempt' => [['node_id' => $bt->id, 'rules' => ['p2p']]]]);
        $peers = function (int $uid): array {
            $rows = [];
            for ($i = 0; $i < 60; $i++) {
                $rows[] = $this->row($uid, "198.18.0.{$i}", 20000 + $i * 7, ['net' => 'udp']);
            }
            return $rows;
        };
        // 39 在允许 BT 的节点上下载；8 在那个节点上扫 22 端口（只豁免了 P2P，扫描照样看）
        $onBt = $peers(39);
        for ($i = 0; $i < 60; $i++) {
            $onBt[] = $this->row(8, "203.0.113.{$i}", 22, ['down' => 0]);
        }
        $this->upload($onBt, null, $bt);
        // 7 在普通节点上下载
        $this->upload($peers(7));
        $this->check();

        $this->assertSame([[7, 'p2p', 'p2p_peers', 60, 48], [8, 'scan', 'scan_sensitive', 60, 50]], $this->alerts());
    }

    public function test_visits_to_listed_sites_are_alerted_with_the_sites_as_evidence(): void
    {
        admin_setting(['abuse_watch_domains' => "bad.example\ncasino\n203.0.113.66"]);
        $rows = [
            $this->row(7, 'www.bad.example', 443),
            $this->row(7, 'www.bad.example', 443),
            $this->row(7, 'cdn.casino-king.test', 443),
            // 还开着的长连接也算在访问
            $this->row(7, '203.0.113.66', 8080, ['finished' => 0]),
            // 名字像但不是：notbad.example 不是 bad.example 的子域名
            $this->row(8, 'notbad.example', 443),
            $this->row(8, 'good.example.com', 443),
            $this->row(8, '203.0.113.67', 8080),
        ];
        $this->upload($rows);
        $this->check();

        $alert = AbuseAlert::sole();
        $this->assertSame([7, 'watch', 'watch_hits', 4, 1], [$alert->user_id, $alert->rule, $alert->metric, $alert->value, $alert->threshold]);
        $this->assertSame(['www.bad.example' => 2, 'cdn.casino-king.test' => 1, '203.0.113.66' => 1], $alert->detail['targets']);

        // 名单清空后不再看
        AbuseAlert::query()->delete();
        admin_setting(['abuse_watch_domains' => '']);
        $this->upload([$this->row(39, 'www.bad.example', 443)]);
        $this->check();
        $this->assertSame(0, AbuseAlert::count());
        $config = AbuseConfig::fromSettings();
        $this->assertSame([false, 0, false], [$config->hasWatchList(), $config->threshold('watch_hits'), $config->needsAccessLog() && $config->minThreshold('watch_hits') > 0]);
    }

    public function test_more_networks_online_than_the_device_limit_allows_is_sharing(): void
    {
        $shared = $this->makeNode('公共 Wi-Fi 入口');
        admin_setting([
            'abuse_share_online' => 0, 'abuse_share_devices' => 2, 'abuse_share_online_minutes' => 30,
            'abuse_node_exempt' => [['node_id' => $shared->id, 'rules' => ['share']]],
        ]);
        $this->makeUser(71, ['device_limit' => 1, 'online_count' => 3]);
        DB::table('v2_user')->where('id', 7)->update(['device_limit' => 1, 'online_count' => 3]);
        DB::table('v2_user')->where('id', 8)->update(['device_limit' => 3, 'online_count' => 4]);
        DB::table('v2_user')->where('id', 39)->update(['online_count' => 6]);
        $main = $this->node->id;
        $this->online = [
            // 7：上限 1 台，三个网段同时在线，多出 2 个
            7 => ['198.51.100.7' => [$main], '203.0.113.9' => [$main], '2001:db8:1::1' => [$main]],
            // 8：上限 3 台，四个网段，只多出 1 个
            8 => ['198.51.100.7' => [$main], '203.0.113.9' => [$main], '192.0.2.1' => [$main], '100.64.1.1' => [$main]],
            // 39：没有设备上限，不看这一条
            39 => ['198.51.100.7' => [$main], '203.0.113.9' => [$main], '192.0.2.1' => [$main], '100.64.1.1' => [$main], '100.72.1.1' => [$main], '100.80.1.1' => [$main]],
            // 71：上限 1 台、三个网段，但有两个只出现在豁免了账号共享的节点上
            71 => ['198.51.100.7' => [$main], '203.0.113.9' => [$shared->id], '192.0.2.1' => [$shared->id]],
        ];

        foreach (range(1, 3) as $ignored) {
            $this->check();
            $this->assertSame(0, AbuseAlert::count(), '还没持续够 30 分钟');
            $this->travel(10)->minutes();
        }
        $this->check();

        $alert = AbuseAlert::sole();
        $this->assertSame([7, 'share', 'share_devices', 2, 2], [$alert->user_id, $alert->rule, $alert->metric, $alert->value, $alert->threshold]);
        $this->assertSame('设备上限 1，同时在线 3 个来源网段，已持续 30 分钟', $alert->detail['note']);
    }

    public function test_a_new_account_with_heavy_traffic_is_alerted_early(): void
    {
        $gb = AbuseConfig::GB;
        $trial = $this->plan('试用');
        admin_setting(['abuse_plan_overrides' => [['plan_id' => $trial->id, 'metric' => 'traffic_new', 'value' => 5]]]);
        $today = Carbon::parse('2026-12-07 00:00:00', 'Asia/Shanghai')->getTimestamp();
        $used = function (int $uid, float $gbUsed) use ($gb, $today) {
            DB::table('v2_stat_user')->insert([
                'user_id' => $uid, 'server_rate' => 1, 'u' => 0, 'd' => (int) ($gbUsed * $gb),
                'record_type' => 'd', 'record_at' => $today, 'created_at' => now()->getTimestamp(), 'updated_at' => now()->getTimestamp(),
            ]);
        };
        // 71：昨天注册，今天 25 GB。72：注册 10 天了，同样 25 GB。74：昨天注册，10 GB，没到 20
        $this->makeUser(71, [], 1);
        $this->makeUser(72, [], 10);
        $this->makeUser(74, [], 1);
        // 73：试用套餐，两小时前注册，6 GB（试用阈值 5 GB）
        $this->makeUser(73, ['plan_id' => $trial->id, 'created_at' => now()->getTimestamp() - 7200]);
        $used(71, 25);
        $used(72, 25);
        $used(73, 6);
        $used(74, 10);

        $this->check();

        $alerts = AbuseAlert::orderBy('user_id')->get()->map(fn(AbuseAlert $a) => [$a->user_id, $a->rule, $a->metric, (int) round($a->value / $gb), (int) round($a->threshold / $gb)])->all();
        $this->assertSame([[71, 'traffic', 'traffic_new', 25, 20], [73, 'traffic', 'traffic_new', 6, 5]], $alerts);
        $this->assertSame('注册于 12-06 18:30，到现在 1 天', AbuseAlert::where('user_id', 71)->sole()->detail['note']);
        $this->assertSame('注册于 12-07 16:30，到现在 2 小时', AbuseAlert::where('user_id', 73)->sole()->detail['note']);
    }

    public function test_related_accounts_behind_one_ip_are_alerted_once_as_a_group(): void
    {
        $now = now()->getTimestamp();
        $day = 86400;
        // 7 是老用户，邀请了 8 和 39；71 没有邀请人，只比 39 晚注册 3 小时
        DB::table('v2_user')->where('id', 7)->update(['created_at' => $now - 300 * $day]);
        DB::table('v2_user')->where('id', 8)->update(['created_at' => $now - 40 * $day, 'invite_user_id' => 7]);
        DB::table('v2_user')->where('id', 39)->update(['created_at' => $now - 20 * $day, 'invite_user_id' => 7]);
        $this->makeUser(71, ['created_at' => $now - 20 * $day + 3 * 3600]);
        // 同一个出口上互不相干的老用户（校园网、公司）：注册时间各不相同，没有邀请关系
        foreach ([72 => 100, 73 => 200, 74 => 250] as $uid => $daysOld) {
            $this->makeUser($uid, [], $daysOld);
        }
        // 另一个 IP 上的三个号：75、76 是同一个人（不在这个 IP 上）邀请的，77 比 76 晚 10 分钟注册。三个，不到阈值
        $this->makeUser(75, ['invite_user_id' => 900], 60);
        $this->makeUser(76, ['invite_user_id' => 900, 'created_at' => $now - 5 * $day]);
        $this->makeUser(77, ['created_at' => $now - 5 * $day + 600]);

        $rows = [];
        foreach ([7 => 5000, 8 => 4000, 39 => 3000, 71 => 2000, 72 => 9000, 73 => 8000, 74 => 7000] as $uid => $down) {
            $rows[] = $this->row($uid, 'example.com', 443, ['src' => '198.51.100.7', 'down' => $down]);
        }
        foreach ([75, 76, 77] as $uid) {
            $rows[] = $this->row($uid, 'example.com', 443, ['src' => '203.0.113.5']);
        }
        // 7、8、39 还一起出现在第三个 IP 上：是同一组小了一圈，不再记一条
        foreach ([7, 8, 39] as $uid) {
            $rows[] = $this->row($uid, 'example.net', 443, ['src' => '192.0.2.44']);
        }
        $this->upload($rows);

        $this->check();
        $this->assertSame(0, AbuseAlert::count(), '还没汇总，没有可看的');

        $this->artisan_('access-log:rollup');
        $this->check();
        // 七个账号在同一个 IP 上，只有互相有关系的那四个算一组，记在邀请人 7 上
        $this->assertSame([[7, 'multi', 'multi_accounts', 4, 4]], $this->alerts());
        $alert = AbuseAlert::sole();
        $this->assertSame(['198.51.100.7' => 4], $alert->detail['sources']);
        $this->assertSame('同一个 IP 上和它有关联的账号：#8（它邀请的）、#39（它邀请的）、#71（和 #39 注册只差 3 小时）', $alert->detail['note']);
        $this->assertSame('2026-12-07', (string) $alert->dt);

        // 同一份汇总不重复判
        $this->check();
        $this->assertSame([1, 1], [AbuseAlert::count(), $alert->fresh()->hits]);

        // 阈值调到 3：另一个 IP 上那三个也够了，记在最早注册的 75 上
        admin_setting(['abuse_multi_accounts' => 3]);
        AbuseAlert::query()->delete();
        $this->travel(20)->minutes();
        $this->upload([$this->row(7, 'example.org', 443, ['src' => '198.51.100.7'])]);
        $this->artisan_('access-log:rollup');
        $this->check();
        $this->assertSame([[7, 'multi', 'multi_accounts', 4, 3], [75, 'multi', 'multi_accounts', 3, 3]], $this->alerts());
        $this->assertSame(
            '同一个 IP 上和它有关联的账号：#76（邀请人同为 #900）、#77（和 #76 注册只差 10 分钟）',
            AbuseAlert::where('user_id', 75)->sole()->detail['note']
        );

        // 按套餐放宽：7 的套餐 10 个账号才算
        $family = $this->plan('家庭');
        DB::table('v2_user')->where('id', 7)->update(['plan_id' => $family->id]);
        admin_setting(['abuse_plan_overrides' => [['plan_id' => $family->id, 'metric' => 'multi_accounts', 'value' => 10]]]);
        AbuseAlert::query()->delete();
        $this->travel(20)->minutes();
        $this->upload([$this->row(7, 'example.org', 443, ['src' => '198.51.100.7'])]);
        $this->artisan_('access-log:rollup');
        $this->check();
        $this->assertSame([75], AbuseAlert::orderBy('user_id')->pluck('user_id')->all());
    }

    public function test_accounts_are_grouped_by_invitation_and_by_registering_close_together(): void
    {
        $day = 86400;
        // 账号 => [注册时间, 邀请人]
        $accounts = [
            1 => [1000 * $day, 0],
            2 => [1100 * $day, 1],              // 1 邀请的
            3 => [1200 * $day, 1],              // 1 邀请的
            4 => [1300 * $day, 50],             // 和 5 同一个邀请人（#50 不在这个 IP 上）
            5 => [1400 * $day, 50],
            6 => [1500 * $day, 0],              // 6、7、8 一个接一个注册，首尾相差超过一天也连成一串
            7 => [1500 * $day + 20 * 3600, 0],
            8 => [1500 * $day + 40 * 3600, 0],
            9 => [1700 * $day, 0],              // 谁也不挨着
            10 => [1800 * $day, 9999],          // 邀请人不在这里，也没有同门
        ];
        $this->assertSame(
            [[1, 2, 3], [4, 5], [6, 7, 8]],
            AbuseRollupCheck::relatedGroups(array_keys($accounts), $accounts)
        );
        // 刚好一天算，多一秒不算
        $edge = [1 => [0, 0], 2 => [AbuseRollupCheck::REGISTERED_WITHIN, 0], 3 => [2 * AbuseRollupCheck::REGISTERED_WITHIN + 1, 0]];
        $this->assertSame([[1, 2]], AbuseRollupCheck::relatedGroups([1, 2, 3], $edge));
        $this->assertSame([], AbuseRollupCheck::relatedGroups([9, 10], $accounts));
    }

    public function test_an_account_busy_around_the_clock_for_days_is_alerted_as_a_bot(): void
    {
        $mb = AbuseConfig::MB;
        // 某一天里前 $busy 个小时每小时 $perHour MB
        $day = function (int $uid, string $dt, int $busy, int $perHour = 80) use ($mb) {
            $hours = array_fill(0, 24, 1000);
            for ($h = 0; $h < $busy; $h++) {
                $hours[$h] = $perHour * $mb;
            }
            DB::table('v2_access_stat_user')->insert([
                'dt' => $dt, 'user_id' => $uid, 'conns' => 100, 'udp_conns' => 0, 'silent' => 0, 'up' => 0, 'down' => array_sum($hours),
                'seconds' => 1000, 'sites' => 5, 'ports' => 2, 'source_ips' => 1, 'source_nets' => 1, 'nodes' => 1, 'hour_bytes' => json_encode($hours),
            ]);
        };
        // 7：三天分别 21、24、20 个小时在跑。8：只有两天够。39：24 小时都有流量，但每小时才 10 MB
        foreach (['2026-12-04' => 21, '2026-12-05' => 24, '2026-12-06' => 20] as $dt => $busy) {
            $day(7, $dt, $busy);
        }
        foreach (['2026-12-04' => 22, '2026-12-05' => 10, '2026-12-06' => 23] as $dt => $busy) {
            $day(8, $dt, $busy);
        }
        foreach (['2026-12-04', '2026-12-05', '2026-12-06'] as $dt) {
            $day(39, $dt, 24, 10);
        }

        $this->check();
        $this->assertSame(0, AbuseAlert::count(), '昨天还没汇总完，先不判');

        DB::table('v2_access_stat_rollup')->insert([
            'dt' => '2026-12-06', 'files' => 0, 'max_file_id' => 0, 'records' => 0, 'unreadable' => 0, 'version' => AccessStatRollup::VERSION, 'took_ms' => 1, 'rolled_at' => now()->getTimestamp(),
        ]);
        $this->check();

        $alert = AbuseAlert::sole();
        $this->assertSame([7, 'bot', 'bot_hours', 20, 20, '2026-12-06'], [$alert->user_id, $alert->rule, $alert->metric, $alert->value, $alert->threshold, (string) $alert->dt]);
        $this->assertSame('连续 3 天，每天有 20–24 个小时流量超过 50 MB；2026-12-06 当天 1.6 GB', $alert->detail['note']);

        $this->check();
        $this->assertSame([1, 1], [AbuseAlert::count(), AbuseAlert::sole()->hits], '昨天的只判一遍');
    }

    public function test_admins_save_the_refinements_and_see_them_beside_each_rule(): void
    {
        $this->admin();
        $trial = $this->plan('试用');
        $bt = $this->makeNode('荷兰 BT');
        $save = fn(array $data) => $this->postJson($this->adminPath('/config/save'), $data);

        $save(['abuse_plan_overrides' => [['plan_id' => $trial->id, 'metric' => 'no_such_metric', 'value' => 1]]])->assertStatus(422);
        $save(['abuse_node_exempt' => [['node_id' => $bt->id, 'rules' => ['traffic']]]])->assertStatus(422);
        $save(['abuse_bot_hours' => 25])->assertStatus(422);

        $save([
            'abuse_plan_overrides' => [
                ['plan_id' => $trial->id, 'metric' => 'traffic_daily', 'value' => 20],
                ['plan_id' => $trial->id, 'metric' => 'p2p_peers', 'value' => 0],
            ],
            'abuse_node_exempt' => [['node_id' => $bt->id, 'rules' => ['p2p', 'share']]],
            'abuse_watch_domains' => "bad.example\ncasino",
            'abuse_share_devices' => 3,
            'abuse_bot_hours' => 22,
        ])->assertOk();

        $fetched = $this->getJson($this->adminPath('/config/fetch?key=abuse'))->assertOk()->json('data.abuse');
        $this->assertSame([3, 22, 20, 3, 4, 1], [
            $fetched['abuse_share_devices'], $fetched['abuse_bot_hours'], $fetched['abuse_traffic_new'],
            $fetched['abuse_traffic_new_days'], $fetched['abuse_multi_accounts'], $fetched['abuse_watch_hits'],
        ]);
        $this->assertSame([true, true, true], [$fetched['abuse_watch_enable'], $fetched['abuse_multi_enable'], $fetched['abuse_bot_enable']]);
        $this->assertSame(['plan_id' => $trial->id, 'metric' => 'traffic_daily', 'value' => 20], $fetched['abuse_plan_overrides'][0]);
        $this->assertSame([['node_id' => $bt->id, 'rules' => ['share', 'p2p']]], $fetched['abuse_node_exempt']);

        $overview = $this->postJson($this->adminPath('/abuse/overview'))->assertOk()->json('data');
        $this->assertSame(2, $overview['watch_entries']);
        $rules = array_column($overview['rules'], null, 'rule');
        $this->assertSame(['share', 'traffic', 'scan', 'spam', 'p2p', 'flood', 'watch', 'multi', 'bot', 'return'], array_keys($rules));
        $metric = fn(string $rule, string $name) => array_column($rules[$rule]['metrics'], null, 'metric')[$name];

        $this->assertSame(
            [['plan_id' => $trial->id, 'plan_name' => '试用', 'value' => 20, 'text' => '20 GB']],
            $metric('traffic', 'traffic_daily')['plan_overrides']
        );
        $this->assertSame('不看', $metric('p2p', 'p2p_peers')['plan_overrides'][0]['text']);
        $this->assertSame([['node_id' => $bt->id, 'node_name' => '荷兰 BT']], $rules['p2p']['exempt_nodes']);
        $this->assertSame([['node_id' => $bt->id, 'node_name' => '荷兰 BT']], $rules['share']['exempt_nodes']);
        $this->assertSame([true, false, false], [$rules['p2p']['node_exemptable'], $rules['traffic']['node_exemptable'], $rules['bot']['node_exemptable']]);
        $this->assertSame(
            [true, true, true, false, false],
            [
                $metric('watch', 'watch_hits')['needs_access_log'], $metric('multi', 'multi_accounts')['needs_access_log'],
                $metric('bot', 'bot_hours')['needs_access_log'], $metric('share', 'share_devices')['needs_access_log'],
                $metric('traffic', 'traffic_new')['needs_access_log'],
            ]
        );
        $this->assertSame('3 个', $metric('share', 'share_devices')['threshold_text']);

        // 清空也能存
        $save(['abuse_plan_overrides' => [], 'abuse_node_exempt' => []])->assertOk();
        $cleared = AbuseConfig::fromSettings();
        $this->assertSame([[], []], [$cleared->planThresholds, $cleared->nodeExempt]);
    }
}
