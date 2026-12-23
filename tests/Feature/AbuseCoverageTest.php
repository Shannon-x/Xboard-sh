<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\AbuseAlert;
use App\Services\Abuse\AbuseHostList;
use App\Services\Abuse\AbuseNotifier;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessLogHarness;
use Tests\TestCase;

/**
 * 滥用预警的漏报和误报（2026-12-23 用真实记录核实后改的）：
 * 端口跳跃、代码托管的 SSH、统计脚本、常用大站不再误报；漏洞回连、海量站点、轮流连很多台机器、
 * 封号后换号能发现；日报按人列，高危和反复触发的一个不漏。
 */
class AbuseCoverageTest extends TestCase
{
    use RefreshDatabase;
    use AccessLogHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAccessLog(['abuse_enable' => 1, 'abuse_notify_telegram' => 0]);
        foreach ([7, 8, 39] as $uid) {
            $this->makeUser($uid);
        }
        Bus::fake([SendTelegramJob::class, SendEmailJob::class]);
    }

    /** @return array<int,array{int,string,int}> 用户、判定、数值（一条预警里的每条判定） */
    private function hits(): array
    {
        $out = [];
        foreach (AbuseAlert::orderBy('user_id')->orderBy('id')->get() as $alert) {
            foreach ($alert->detail['metrics'] as $metric => $m) {
                $out[] = [$alert->user_id, $metric, $m['value']];
            }
        }
        return $out;
    }

    private function check(): void
    {
        $this->artisan_('abuse:check');
    }

    private function alert(int $uid, string $rule, string $metric, int $value, int $threshold, string $dt, array $with = []): AbuseAlert
    {
        $at = Carbon::parse("{$dt} 12:00:00", 'Asia/Shanghai')->getTimestamp();
        return AbuseAlert::create($with + [
            'user_id' => $uid, 'rule' => $rule, 'dt' => $dt, 'metric' => $metric, 'value' => $value, 'threshold' => $threshold, 'hits' => 1,
            'status' => AbuseAlert::STATUS_NEW, 'first_at' => $at, 'last_at' => $at,
            'detail' => ['metrics' => [$metric => ['value' => $value, 'threshold' => $threshold, 'at' => $at]], 'windows' => [$at]],
        ]);
    }

    public function test_host_lists_match_domains_keywords_addresses_and_ranges(): void
    {
        $list = AbuseHostList::parse("github.com, 140.82.112.0/20\n# 注释\nhttps://Oast.PRO/x\n8.8.8.8\nadtracker");
        $this->assertSame(
            ['github.com', 'github.com', null, '140.82.112.0/20', '140.82.112.0/20', null, 'oast.pro', '8.8.8.8', 'adtracker', null],
            array_map($list->match(...), ['github.com', 'ssh.GitHub.com', 'notgithub.com', '140.82.112.3', '140.82.127.9', '140.82.128.1', 'abc123.oast.pro', '8.8.8.8', 'x.adtracker.example', ''])
        );
    }

    public function test_port_hopping_and_everyday_ssh_are_not_scans(): void
    {
        $rows = [];
        for ($i = 0; $i < 256; $i++) {
            // 7：代理里面再连一层 HY2，端口跳跃。8：同样多的端口，但是 TCP
            $rows[] = $this->row(7, '192.0.2.80', 31000 + $i, ['net' => 'udp']);
            $rows[] = $this->row(8, '192.0.2.81', 31000 + $i);
        }
        for ($i = 0; $i < 3000; $i++) {
            $rows[] = $this->row(7, $i % 2 ? 'github.com' : '140.82.113.4', 22);
        }
        // 39：轮流连 12 台机器的 SSH，每台都不多。7 管着 3 台自己的机器，总数更多也不算
        for ($i = 0; $i < 240; $i++) {
            $rows[] = $this->row(39, '203.0.113.' . ($i % 12), 22);
            $rows[] = $this->row(7, '198.18.0.' . ($i % 3), 22);
        }
        $this->upload($rows);
        $this->check();

        $this->assertSame([[8, 'scan_ports', 256], [39, 'scan_spread', 240]], $this->hits());
    }

    public function test_callback_domains_and_crawling_thousands_of_sites_are_scans(): void
    {
        admin_setting(['abuse_scan_callbacks' => 24, 'abuse_scan_sites' => 48]);
        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = $this->row(7, "c{$i}x.oast.pro", 443);
        }
        for ($i = 0; $i < 50; $i++) {
            $rows[] = $this->row(8, "shop{$i}.example", 443);
            $rows[] = $this->row(39, 'shop' . ($i % 20) . '.example', 443);
        }
        $this->upload($rows);
        $this->check();

        $this->assertSame([[7, 'scan_callbacks', 30], [8, 'scan_sites', 50]], $this->hits());
        $this->assertSame(['oast.pro' => 30], AbuseAlert::where('user_id', 7)->sole()->detail['targets'], '随机子域名并到名单里的那一条');
    }

    public function test_statistics_scripts_named_tracker_are_not_bittorrent(): void
    {
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            // 7：一个统计网站和一个不在名单里、名字像 tracker 的网站
            $rows[] = $this->row(7, $i % 2 ? 'api.tokentracker.cc' : 'tracker.stats.example', 443);
            // 8：真的 BT，轮流连 5 个 tracker。39：只连一个，但是 tracker 的端口
            $rows[] = $this->row(8, 'tracker' . ($i % 5) . '.example', 443);
            $rows[] = $this->row(39, 'pt.example', 6969, ['net' => 'udp']);
        }
        $this->upload($rows);
        $this->check();

        $this->assertSame([[8, 'p2p_trackers', 40], [39, 'p2p_trackers', 40]], $this->hits());
        $this->assertCount(5, AbuseAlert::where('user_id', 8)->sole()->detail['targets']);
    }

    public function test_common_sites_have_their_own_higher_threshold(): void
    {
        admin_setting(['abuse_flood_target' => 240, 'abuse_flood_common' => 480]);
        $rows = [];
        for ($i = 0; $i < 500; $i++) {
            $rows[] = $this->row(39, 'chatgpt.com', 443);
            if ($i < 300) {
                $rows[] = $this->row(7, 'www.google.com', 443);
                $rows[] = $this->row(8, 'victim.example', 443);
            }
        }
        $this->upload($rows);
        $this->check();

        $this->assertSame([[8, 'flood_target', 300], [39, 'flood_common', 500]], $this->hits());
    }

    public function test_a_banned_user_coming_back_with_a_new_account_is_noticed(): void
    {
        $now = now()->getTimestamp();
        $this->upload([
            $this->row(7, 'example.com', 443, ['src' => '203.0.113.50']),
            $this->row(8, 'example.com', 443, ['src' => '203.0.113.50']),
            $this->row(7, 'example.com', 443, ['src' => '203.0.113.60']),
        ]);
        $this->check();
        DB::table('v2_user')->where('id', 7)->update(['banned' => 1, 'last_online_at' => now()->toDateTimeString(), 'updated_at' => $now]);

        $this->travel(2)->hours();
        // 101：封号两小时后注册、同一个 IP。8：同一个 IP 上的老账号（家人）
        $this->makeUser(101, daysOld: 0);
        $rows = [$this->row(101, 'example.org', 443, ['src' => '203.0.113.50']), $this->row(8, 'example.org', 443, ['src' => '203.0.113.50'])];
        // 102～107：六个新账号挤在另一个 IP 上（大内网）
        for ($uid = 102; $uid <= 107; $uid++) {
            $this->makeUser($uid, daysOld: 0);
            $rows[] = $this->row($uid, 'example.org', 443, ['src' => '203.0.113.60']);
        }
        $this->upload($rows, $this->hour + 7200);
        $this->check();

        $this->assertSame([[101, 'banned_source', 1]], $this->hits());
        $alert = AbuseAlert::sole();
        $this->assertSame('return', $alert->rule);
        $this->assertSame('和被封的 #7 用过同一个来源 IP；#7 最后在线 12-07 18:30，这个账号是之后 2 小时注册的', $alert->detail['note']);
        $this->assertSame(0, (int) DB::table('v2_user')->where('id', 101)->value('banned'), '只提示，不处置');
    }

    public function test_an_ip_that_goes_round_between_strangers_links_nobody(): void
    {
        // 拨号、手机网络的 IP：7、8、39 三天前都用过，今天轮到新账号 101
        $this->upload(array_map(fn(int $uid) => $this->row($uid, 'example.com', 443, ['src' => '203.0.113.70']), [7, 8, 39]));
        $this->check();
        DB::table('v2_user')->where('id', 7)->update(['banned' => 1, 'last_online_at' => now()->toDateTimeString(), 'updated_at' => now()->getTimestamp()]);

        $this->travel(3)->days();
        $this->makeUser(101, daysOld: 0);
        $this->upload([$this->row(101, 'example.org', 443, ['src' => '203.0.113.70'])], $this->hour + 3 * 86400);
        $this->check();

        $this->assertSame([], $this->hits(), '两天内只有 101 一个，但这几天里用过的人多，不能当成换号');
    }

    public function test_the_same_rare_target_links_a_new_account_to_a_banned_one(): void
    {
        DB::table('v2_user')->where('id', 7)->update(['banned' => 1, 'last_online_at' => '2026-12-06 10:00:00', 'updated_at' => now()->getTimestamp()]);
        $this->makeUser(101, daysOld: 1);
        $target = fn(string ...$hosts) => ['detail' => ['metrics' => [], 'targets' => array_fill_keys($hosts, 900)]];
        $this->alert(7, 'flood', 'flood_target', 9000, 5000, '2026-12-05', $target('shop.example:443', 'oast.pro:443', 'www.google.com:443'));
        $this->alert(101, 'flood', 'flood_target', 9000, 5000, '2026-12-07', $target('shop.example:443', 'oast.pro:443'));
        // 8 是封号之前的老账号
        $this->alert(8, 'flood', 'flood_target', 9000, 5000, '2026-12-07', $target('shop.example:443'));
        $this->check();

        $alert = AbuseAlert::where('rule', 'return')->sole();
        $this->assertSame([101, 'banned_target', 1], [$alert->user_id, $alert->metric, $alert->value], '回连域名和大站不算少见的目标');
        $this->assertStringContainsString('和被封的 #7 连过同一个少见的目标', $alert->detail['note']);
    }

    public function test_the_digest_leaves_out_nobody_who_is_dangerous_or_keeps_coming_back(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 09:00:00', 'Asia/Shanghai'));
        // 80 个人三天都在命中 BT，每天只有一个小时；另有 40 个人只命中一天
        for ($uid = 1001; $uid <= 1080; $uid++) {
            $this->makeUser($uid);
            foreach (['2026-12-03', '2026-12-05', '2026-12-07'] as $dt) {
                $this->alert($uid, 'p2p', 'p2p_trackers', 30, 20, $dt);
            }
        }
        for ($uid = 2001; $uid <= 2040; $uid++) {
            $this->makeUser($uid);
            $this->alert($uid, 'p2p', 'p2p_trackers', 100, 20, '2026-12-07', ['hits' => 20]);
        }
        // 高危的只扫了一个小时；对一个普通网站刷到阈值的 12 倍也算
        $this->alert(7, 'scan', 'scan_sensitive', 60, 50, '2026-12-07');
        $this->alert(8, 'flood', 'flood_target', 60000, 5000, '2026-12-07');
        // 已经处理的、误报的、已经封号的不列
        $this->alert(39, 'spam', 'spam_conns', 99, 30, '2026-12-07', ['status' => AbuseAlert::STATUS_HANDLED]);
        $this->makeUser(3001, ['banned' => 1]);
        $this->alert(3001, 'scan', 'scan_sensitive', 900, 50, '2026-12-07');

        $until = now()->getTimestamp();
        $digest = app(AbuseNotifier::class)->digest($until - 86400, $until);

        $this->assertStringContainsString('高危 2 个，反复触发 80 个', $digest['subject']);
        $this->assertStringContainsString('共 122 个用户触发预警：高危 2 个，反复触发 80 个，其余 40 个', $digest['content']);
        $this->assertStringContainsString('另有 1 个已经封号，不再列出', $digest['content']);
        for ($uid = 1001; $uid <= 1080; $uid++) {
            $this->assertStringContainsString("#{$uid}", $digest['content']);
        }
        $this->assertStringContainsString('另外 20 个：', $digest['content'], '说明只写前 60 个，编号一个不少');
        $this->assertStringContainsString('BT、P2P（一周 3 天）：一小时内连接 tracker 的次数 30 次（阈值 20 次）', $digest['content']);
        $this->assertMatchesRegularExpression('/- #7 .*扫描、爆破：一小时内在敏感端口上连通的不同 IP 60 个/u', $digest['content']);
        $this->assertStringContainsString('没有列出来的还有 35 个', $digest['content']);
        $this->assertStringNotContainsString('#39 ', $digest['content']);
        $this->assertStringNotContainsString('#3001', $digest['content']);
    }
}
