<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\AbuseAlert;
use App\Models\AbuseExemption;
use App\Models\AccessLogFile;
use App\Models\Server;
use App\Models\User;
use App\Services\Abuse\AbuseBatchScan;
use App\Services\Abuse\AbuseConfig;
use App\Services\Abuse\AbuseState;
use App\Services\Abuse\ArrayAbuseState;
use App\Services\Abuse\RedisAbuseState;
use App\Services\AccessLog\AccessLogConfig;
use App\Services\AccessLog\AccessLogStorage;
use App\Services\AccessLog\ArraySubtotalBuffer;
use App\Services\AccessLog\SubtotalBuffer;
use App\Services\DeviceStateService;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;
use Throwable;

/**
 * 滥用预警：Rust 节点上传的访问记录批次 → abuse:check 归纳、累计、判定 → 预警、Telegram、每日邮件、后台处理。
 * 账号共享（同时在线）和流量异常不靠访问记录，用在线上报和按天统计。S3 用进程内的替身。
 */
class AbuseAlertTest extends TestCase
{
    use RefreshDatabase;

    private const LEDGER = '0123456789abcdef0123456789abcdef';
    private const SCANNER = 7;
    private const NORMAL = 8;
    private const OTHER = 39;

    private Server $node;
    private ArrayAbuseState $state;
    /** @var array<string,string> */
    private array $objects = [];
    private bool $failReads = false;
    private int $seq = 0;
    private int $hour;
    /** @var array<int,array<string,int[]>> 替身里各用户此刻在线的 IP */
    private array $online = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Redis::shouldReceive('sadd')->andReturn(1)->byDefault();
        $this->travelTo(Carbon::parse('2026-12-07 18:30:00', 'Asia/Shanghai'));
        $this->hour = Carbon::parse('2026-12-07 18:00:00', 'Asia/Shanghai')->getTimestamp();

        admin_setting([
            'server_token' => 'node-token',
            'access_log_enable' => 1,
            'access_log_s3_endpoint' => 'https://s3.example.test',
            'access_log_s3_bucket' => 'logs',
            'access_log_s3_access_key' => 'AKIDEXAMPLE',
            'access_log_s3_secret_key' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
            'abuse_enable' => 1,
        ]);
        $this->app->instance(AccessLogStorage::class, new AccessLogStorage(AccessLogConfig::fromSettings()->s3, $this->s3()));
        $this->app->instance(SubtotalBuffer::class, new ArraySubtotalBuffer());
        $this->state = new ArrayAbuseState();
        $this->app->instance(AbuseState::class, $this->state);
        $this->app->instance(DeviceStateService::class, new class($this->online) extends DeviceStateService {
            public function __construct(private array &$online)
            {
            }

            public function getOnlineIps(array $userIds): array
            {
                return array_intersect_key($this->online, array_flip($userIds));
            }
        });

        $this->node = Server::create([
            'type' => 'vless', 'name' => '东京 1', 'rate' => 1, 'group_ids' => ['1'], 'show' => true,
            'host' => 'n.example.test', 'port' => '443', 'server_port' => 443,
        ]);
        foreach ([self::SCANNER, self::NORMAL, self::OTHER] as $uid) {
            DB::table('v2_user')->insert([
                'id' => $uid, 'email' => "u{$uid}@example.test", 'password' => 'x', 'uuid' => "uuid-{$uid}",
                // 老用户：注册一个月了，不会被当成「新号大流量」
                'token' => "token-{$uid}", 'u' => 0, 'd' => 0, 't' => 0, 'created_at' => now()->getTimestamp() - 30 * 86400, 'updated_at' => now()->getTimestamp(),
            ]);
        }
        Bus::fake([SendTelegramJob::class, SendEmailJob::class]);
    }

    /** 一个只在内存里的桶：PUT / GET（含 Range） */
    private function s3(): Client
    {
        $handler = function (RequestInterface $request) {
            $key = substr(rawurldecode($request->getUri()->getPath()), strlen('/logs/'));
            if ($request->getMethod() === 'PUT') {
                $this->objects[$key] = (string) $request->getBody();
                return Create::promiseFor(new Response(200));
            }
            if ($this->failReads || !isset($this->objects[$key])) {
                return Create::promiseFor(new Response(503, [], '<Error><Code>SlowDown</Code></Error>'));
            }
            $body = $this->objects[$key];
            if (preg_match('/^bytes=(\d+)-(\d+)$/', $request->getHeaderLine('range'), $m)) {
                return Create::promiseFor(new Response(206, [], substr($body, (int) $m[1], (int) $m[2] - (int) $m[1] + 1)));
            }
            return Create::promiseFor(new Response(200, [], $body));
        };
        return new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
    }

    /** 一行访问记录。finished：1 结束，0 中途上报。节点只记连上的连接 */
    private function row(int $uid, string $host, int $port, array $with = []): array
    {
        return $with + ['uid' => $uid, 'host' => $host, 'port' => $port, 'net' => 'tcp', 'src' => '198.51.100.7', 'up' => 300, 'down' => 2000, 'finished' => 1];
    }

    /** 按节点的格式造一个批次并经真实接口上传 */
    private function upload(array $rows, ?int $hourAt = null, ?Server $node = null): void
    {
        $hourAt ??= $this->hour;
        $node ??= $this->node;
        $groups = array_fill(0, 32, '');
        $users = [];
        foreach ($rows as $r) {
            $groups[$r['uid'] % 32] .= implode("\t", [
                $r['uid'], $hourAt + 60, '1.5', $r['net'], $r['host'], $r['port'], 'direct', $r['src'], $r['up'], $r['down'], $r['finished'],
            ]) . "\n";
            $users[$r['uid']] ??= [$r['uid'], 0, 0, 0];
            $users[$r['uid']][1]++;
            $users[$r['uid']][2] += $r['up'];
            $users[$r['uid']][3] += $r['down'];
        }
        ksort($users);
        $data = '';
        $ranges = [];
        foreach ($groups as $text) {
            $offset = strlen($data);
            if ($text !== '') {
                $data .= gzencode($text);
            }
            $ranges[] = [$offset, strlen($data) - $offset];
        }
        $header = [
            'v' => 1, 'ledger' => self::LEDGER, 'seq' => $this->seq++, 'hour' => $hourAt, 'from' => $hourAt + 60, 'to' => $hourAt + 62,
            'records' => count($rows), 'dropped' => 0, 'groups' => $ranges, 'users' => array_values($users),
        ];
        $url = "/api/v2/server/access-log?token=node-token&node_id={$node->id}&node_type=vless";
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], json_encode($header) . "\n" . $data)
            ->assertOk()->assertJson(['stored' => true]);
    }

    /** 普通上网：几十个网站，都有回包 */
    private function browsing(int $uid, int $sites = 40): array
    {
        $rows = [];
        for ($i = 0; $i < $sites; $i++) {
            $rows[] = $this->row($uid, "site{$i}.example.com", 443);
        }
        return $rows;
    }

    private function check(bool $dryRun = false): string
    {
        Artisan::call('abuse:check', $dryRun ? ['--dry-run' => true] : []);
        return Artisan::output();
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    private function admin(?int $telegramId = null): User
    {
        $admin = User::create([
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'is_admin' => 1, 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0, 'telegram_id' => $telegramId,
        ]);
        Sanctum::actingAs($admin, ['admin']);
        return $admin;
    }

    /** @return string[] 这次测试里推给管理员的 Telegram 文本 */
    private function telegrams(): array
    {
        return Bus::dispatched(SendTelegramJob::class)
            ->map(fn(SendTelegramJob $job) => (fn() => $this->text)->call($job))
            ->all();
    }

    public function test_a_batch_is_summarised_per_user(): void
    {
        $config = AbuseConfig::fromSettings();
        $line = fn(array $r) => implode("\t", [$r['uid'], 1, '0.1', $r['net'], $r['host'], $r['port'], 'direct', $r['src'], $r['up'], $r['down'], $r['finished']]);
        $text = implode("\n", array_map($line, [
            $this->row(7, '203.0.113.5', 22, ['down' => 0]),
            $this->row(7, '203.0.113.5', 22, ['down' => 0]),
            $this->row(7, '203.0.113.6', 23),
            $this->row(7, '2001:db8::9', 3389, ['down' => 0, 'src' => '2001:db8:aa:1::5']),
            $this->row(7, '203.0.113.7', 51413, ['net' => 'udp', 'down' => 0]),
            $this->row(7, 'mx.mail.example', 25),
            $this->row(7, 'tracker.opentrackr.example', 1337),
            $this->row(7, 'long.example.com', 443, ['finished' => 0, 'src' => '198.51.100.99']),
            $this->row(39, 'example.com', 443),
        ])) . "\nnot a row\n";

        $users = AbuseBatchScan::fromConfig($config)->group($text);
        $u = $users[7];
        $this->assertSame(7, $u['conns'], '中途上报不算一次新连接');
        $this->assertSame(['203.0.113.5', '203.0.113.6', '2001:db8::9'], array_keys($u['sens']));
        $this->assertSame([22 => 2, 23 => 1, 3389 => 1], $u['sensPorts']);
        $this->assertSame(['203.0.113.5:22', '2001:db8::9:3389'], array_keys($u['silent']), '有回包的不算；高位端口归 P2P');
        $this->assertSame(['203.0.113.7'], array_keys($u['peers']));
        $this->assertSame(2, $u['targets']['203.0.113.5:22']);
        $this->assertSame([1, ['mx.mail.example']], [$u['mail'], array_keys($u['mailHosts'])]);
        $this->assertSame([0, ['tracker.opentrackr.example' => 1]], [$u['trackers'], $u['trackerNames']], '只是名字像 tracker 的先另外记着');
        $this->assertSame(2, count($u['sites']), '邮件服务器和 tracker 两个域名，中途上报的不算');
        $this->assertSame(['198.51.100.0/24', '2001:db8:aa::/48'], array_keys($u['prefixes']), '同一网段的两个地址只算一个');
        $this->assertSame([1, [], []], [$users[39]['conns'], $users[39]['peers'], $users[39]['sens']]);

        $this->assertTrue(AbuseBatchScan::isIp('10.0.0.1') && AbuseBatchScan::isIp('::1'));
        $this->assertFalse(AbuseBatchScan::isIp('a1.example.com') || AbuseBatchScan::isIp('1.2.3.4.example.xn--p1ai') || AbuseBatchScan::isIp('[redacted]'));
    }

    public function test_a_scanner_is_alerted_once_and_ordinary_users_are_not(): void
    {
        $this->admin(telegramId: 5001);
        // 两个批次各 130 个不同 IP 的 22 端口，连上了但没有任何返回；另有 20 个 3389。合起来过 50 的默认阈值
        foreach ([0, 1] as $batch) {
            $rows = $this->browsing(self::NORMAL);
            for ($i = 0; $i < 130; $i++) {
                $rows[] = $this->row(self::SCANNER, "203.0.{$batch}.{$i}", 22, ['down' => 0]);
            }
            for ($i = 0; $i < 10; $i++) {
                $rows[] = $this->row(self::SCANNER, "203.0.{$batch}.{$i}", 3389);
            }
            // 普通用户偶尔连几个 IP 的 22 端口（自己的服务器），到不了「值得记」的线
            $rows[] = $this->row(self::NORMAL, '192.0.2.10', 22);
            $this->upload($rows);
        }

        $this->check();

        $alert = AbuseAlert::sole();
        $this->assertSame([self::SCANNER, 'scan', '2026-12-07', 'scan_sensitive', 260, 50, 1, AbuseAlert::STATUS_NEW], [
            $alert->user_id, $alert->rule, (string) $alert->dt, $alert->metric, $alert->value, $alert->threshold, $alert->hits, $alert->status,
        ]);
        $this->assertSame(["vless-{$this->node->id}"], $alert->detail['nodes']);
        $this->assertSame([22 => 260, 3389 => 20], $alert->detail['ports']);
        $this->assertSame(['198.51.100.7' => 280], $alert->detail['sources']);
        $this->assertSame([$this->hour], $alert->detail['windows']);
        $this->assertSame(0, AccessLogFile::whereNull('abuse_scanned_at')->count());

        $sent = $this->telegrams();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('滥用预警：扫描、爆破', $sent[0]);
        $this->assertStringContainsString('用户 #7 u7@example.test', $sent[0]);
        $this->assertStringContainsString('一小时内在敏感端口上连通的不同 IP 260 个（阈值 50 个）', $sent[0]);
        $this->assertStringContainsString('节点：东京 1', $sent[0]);
        $this->assertStringContainsString('端口：22（260 次）、3389（20 次）', $sent[0]);

        // 下一轮没有新批次：同一小时再判一遍，不多出预警、不重复推
        $this->check();
        $this->assertSame([1, 1], [AbuseAlert::count(), AbuseAlert::sole()->hits]);
        $this->assertCount(1, $this->telegrams());

        // 下一个小时还在扫：还是这一条，时间窗加一，峰值抬高，不再推
        $this->travel(1)->hours();
        $rows = [];
        for ($i = 0; $i < 290; $i++) {
            $rows[] = $this->row(self::SCANNER, '203.1.' . intdiv($i, 250) . '.' . ($i % 250), 22, ['down' => 0]);
        }
        $this->upload($rows, $this->hour + 3600);
        $this->check();
        $alert = AbuseAlert::sole();
        $this->assertSame([2, 290], [$alert->hits, $alert->value]);
        $this->assertSame(300, AbuseConfig::fromSettings()->threshold('scan_silent'));
        $this->assertArrayNotHasKey('scan_silent', $alert->detail['metrics'], '没有返回的目标只有 290 个，没到 300');
        $this->assertCount(1, $this->telegrams());
    }

    public function test_spam_p2p_flood_and_port_probing_each_raise_their_own_alert(): void
    {
        admin_setting([
            'abuse_spam_conns' => 30, 'abuse_spam_servers' => 10, 'abuse_p2p_peers' => 48, 'abuse_p2p_trackers' => 20,
            'abuse_flood_conns' => 2400, 'abuse_flood_target' => 480, 'abuse_scan_ports' => 100, 'abuse_scan_brute' => 48,
        ]);
        $rows = $this->browsing(self::NORMAL);
        // 7：往 15 个邮件服务器的 25 端口发了 36 次
        for ($i = 0; $i < 36; $i++) {
            $rows[] = $this->row(7, 'mx' . ($i % 15) . '.mail.example', 25);
        }
        // 8：正常收发邮件，两个服务器、几次连接
        $rows[] = $this->row(self::NORMAL, 'smtp.gmail.example', 587);
        $rows[] = $this->row(self::NORMAL, 'smtp.office.example', 587);
        // 39：BT，60 个不同 IP 的高位端口（有的没有返回）、22 次 tracker
        for ($i = 0; $i < 60; $i++) {
            $rows[] = $this->row(39, "198.18.0.{$i}", 20000 + $i * 7, ['net' => $i % 2 ? 'udp' : 'tcp', 'down' => $i % 3 ? 500 : 0]);
        }
        for ($i = 0; $i < 22; $i++) {
            $rows[] = $this->row(39, 'tracker.example.org', 6969, ['net' => 'udp']);
        }
        $this->upload($rows);

        // 另一个用户：对同一个网站刷了 600 条连接，对同一台机器的 22 端口试了 60 次，又连通了它 150 个端口
        DB::table('v2_user')->insert(['id' => 71, 'email' => 'u71@example.test', 'password' => 'x', 'uuid' => 'uuid-71', 'token' => 'token-71', 'u' => 0, 'd' => 0, 't' => 0, 'created_at' => now()->getTimestamp(), 'updated_at' => now()->getTimestamp()]);
        $rows = [];
        for ($i = 0; $i < 600; $i++) {
            $rows[] = $this->row(71, 'victim.example.net', 443);
        }
        for ($i = 0; $i < 60; $i++) {
            $rows[] = $this->row(71, '192.0.2.50', 22, ['down' => 100]);
        }
        for ($i = 0; $i < 150; $i++) {
            $rows[] = $this->row(71, '192.0.2.50', 8000 + $i, ['down' => 0]);
        }
        $this->upload($rows);

        $this->check();

        $alerts = AbuseAlert::orderBy('user_id')->orderBy('rule')->get()->map(fn(AbuseAlert $a) => [$a->user_id, $a->rule, $a->metric, $a->value])->all();
        $this->assertSame([
            [7, 'spam', 'spam_servers', 15],
            [39, 'p2p', 'p2p_peers', 60],
            [71, 'flood', 'flood_target', 600],
            [71, 'scan', 'scan_ports', 151],
        ], $alerts);

        $spam = AbuseAlert::where('rule', 'spam')->sole();
        $this->assertSame(36, $spam->detail['metrics']['spam_conns']['value'], '同一规则下的两条判定并在一条预警里');
        $p2p = AbuseAlert::where('rule', 'p2p')->sole();
        $this->assertSame(22, $p2p->detail['metrics']['p2p_trackers']['value']);
        $this->assertSame(0, AbuseAlert::where('user_id', 39)->where('rule', 'scan')->count(), 'BT 没有返回的高位端口不算扫描');
        $flood = AbuseAlert::where('rule', 'flood')->sole();
        $this->assertSame(['victim.example.net:443' => 600, '192.0.2.50:22' => 60], $flood->detail['targets']);
        $scan = AbuseAlert::where('user_id', 71)->where('rule', 'scan')->sole();
        $this->assertSame(60, $scan->detail['metrics']['scan_brute']['value']);
    }

    public function test_many_source_networks_in_one_day_raise_a_sharing_alert(): void
    {
        admin_setting(['abuse_share_daily' => 6]);
        // 7：一天里从 6 个不同网段来（两个批次、两个节点）。8：同一网段里的 3 个地址加一个 IPv6
        $second = Server::create([
            'type' => 'vless', 'name' => '香港 2', 'rate' => 1, 'group_ids' => ['1'], 'show' => true,
            'host' => 'h.example.test', 'port' => '443', 'server_port' => 443,
        ]);
        $first = [];
        foreach (['198.51.100.7', '198.51.100.8', '203.0.113.9', '192.0.2.1', '2001:db8:1::1'] as $src) {
            $first[] = $this->row(7, 'example.com', 443, ['src' => $src]);
        }
        foreach (['100.64.1.1', '100.64.1.2', '100.64.1.3', '2001:db8:9:1::1', '2001:db8:9:2::1'] as $src) {
            $first[] = $this->row(8, 'example.com', 443, ['src' => $src]);
        }
        $this->upload($first);
        $this->check();
        $this->assertSame(0, AbuseAlert::count(), '7 目前 4 个网段，8 只有 2 个');

        $this->upload([
            $this->row(7, 'example.org', 443, ['src' => '2001:db8:2::1']),
            $this->row(7, 'example.org', 443, ['src' => '100.72.0.1']),
        ], $this->hour, $second);
        $this->check();

        $alert = AbuseAlert::sole();
        $this->assertSame([7, 'share', 'share_daily', 6, 6], [$alert->user_id, $alert->rule, $alert->metric, $alert->value, $alert->threshold]);
        $this->assertSame(["vless-{$second->id}"], $alert->detail['nodes']);
        $this->assertSame(['2001:db8:2::1', '100.72.0.1'], array_keys($alert->detail['sources']));
    }

    public function test_many_networks_online_at_once_alert_only_after_they_last(): void
    {
        admin_setting(['abuse_share_online' => 4, 'abuse_share_online_minutes' => 30]);
        DB::table('v2_user')->where('id', 7)->update(['online_count' => 6]);
        DB::table('v2_user')->where('id', 8)->update(['online_count' => 5]);
        $this->online = [
            // 7：四个网段同时在线
            7 => ['198.51.100.7' => [3], '203.0.113.9' => [3, 4], '192.0.2.1' => [4], '2001:db8:1::1' => [4], '2001:db8:1::2' => [4]],
            // 8：五个地址，但只有两个网段（一家人）
            8 => ['100.64.1.1' => [3], '100.64.1.2' => [3], '100.64.1.3' => [3], '2001:db8:9:1::1' => [3], '2001:db8:9:2::1' => [3]],
        ];

        $this->check();
        $this->assertSame(0, AbuseAlert::count(), '刚出现，还没持续够');
        $this->travel(10)->minutes();
        $this->check();
        $this->travel(10)->minutes();
        // 中途掉到阈值以下，之前的不算数
        $kept = $this->online[7];
        unset($this->online[7]['192.0.2.1']);
        $this->check();
        $this->online[7] = $kept;
        foreach (range(1, 3) as $ignored) {
            $this->travel(10)->minutes();
            $this->check();
            $this->assertSame(0, AbuseAlert::count());
        }
        $this->travel(10)->minutes();
        $this->check();

        $alert = AbuseAlert::sole();
        $this->assertSame([7, 'share', 'share_online', 4, 4], [$alert->user_id, $alert->rule, $alert->metric, $alert->value, $alert->threshold]);
        $this->assertSame('已持续 30 分钟', $alert->detail['note']);
        $this->assertSame(['#3', '#4'], $alert->detail['nodes']);
        $this->assertCount(5, $alert->detail['sources']);
    }

    public function test_heavy_or_unusual_daily_traffic_is_alerted_by_real_bytes(): void
    {
        $gb = AbuseConfig::GB;
        $today = Carbon::parse('2026-12-07 00:00:00', 'Asia/Shanghai')->getTimestamp();
        $stat = function (int $uid, int $day, float $gbBilled, float $rate = 1) use ($gb, $today) {
            DB::table('v2_stat_user')->insert([
                'user_id' => $uid, 'server_rate' => $rate, 'u' => (int) ($gbBilled * $gb * 0.1), 'd' => (int) ($gbBilled * $gb * 0.9),
                'record_type' => 'd', 'record_at' => $today - $day * 86400, 'created_at' => now()->getTimestamp(), 'updated_at' => now()->getTimestamp(),
            ]);
        };
        foreach ([71, 72, 73, 74] as $uid) {
            DB::table('v2_user')->insert(['id' => $uid, 'email' => "u{$uid}@example.test", 'password' => 'x', 'uuid' => "uuid-{$uid}", 'token' => "token-{$uid}", 'u' => 0, 'd' => 0, 't' => 0, 'created_at' => now()->getTimestamp() - 30 * 86400, 'updated_at' => now()->getTimestamp()]);
        }
        // 7：今天实际 120 GB（两个倍率的节点各 60）
        $stat(7, 0, 60);
        $stat(7, 0, 120, 2);
        // 8：计费 120 GB，但都在 2 倍率节点上，实际 60 GB，平时也是每天 50 GB
        $stat(8, 0, 120, 2);
        foreach (range(1, 7) as $day) {
            $stat(8, $day, 50);
        }
        // 71：平时每天 2 GB，今天 40 GB
        $stat(71, 0, 40);
        foreach (range(1, 5) as $day) {
            $stat(71, $day, 2);
        }
        // 72：今天 40 GB，但才用了一天，没有「平时」可比
        $stat(72, 0, 40);
        $stat(72, 1, 1);
        // 73：今天 20 GB，是平时的 10 倍，但没到 30 GB
        $stat(73, 0, 20);
        foreach (range(1, 5) as $day) {
            $stat(73, $day, 2);
        }
        // 74：上个月的月统计不算数
        DB::table('v2_stat_user')->insert(['user_id' => 74, 'server_rate' => 1, 'u' => 0, 'd' => 500 * $gb, 'record_type' => 'm', 'record_at' => $today, 'created_at' => now()->getTimestamp(), 'updated_at' => now()->getTimestamp()]);

        $this->check();

        $alerts = AbuseAlert::orderBy('user_id')->get()->map(fn(AbuseAlert $a) => [$a->user_id, $a->rule, $a->metric, (int) round($a->value / $gb), (int) round($a->threshold / $gb)])->all();
        $this->assertSame([[7, 'traffic', 'traffic_daily', 120, 100], [71, 'traffic', 'traffic_spike', 40, 30]], $alerts);
        $this->assertSame('平时日均 2 GB，今天是它的 20 倍', AbuseAlert::where('user_id', 71)->sole()->detail['note']);

        // 同一天再查：还是这两条
        $this->check();
        $this->assertSame([2, 1], [AbuseAlert::count(), AbuseAlert::where('user_id', 7)->sole()->hits]);
    }

    public function test_nothing_happens_while_the_switch_is_off_and_a_dry_run_only_lists(): void
    {
        admin_setting(['abuse_enable' => 0, 'abuse_spam_conns' => 30]);
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = $this->row(7, 'mx.mail.example', 25);
        }
        $this->upload($rows);

        $this->assertStringContainsString('没有打开', $this->check());
        $this->assertSame([0, 1], [AbuseAlert::count(), AccessLogFile::whereNull('abuse_scanned_at')->count()]);

        $output = $this->check(dryRun: true);
        $this->assertStringContainsString('#7 u7@example.test', $output);
        $this->assertStringContainsString('一小时内发信端口的连接 40 次（阈值 30 次）', $output);
        $this->assertSame(0, AbuseAlert::count());
        $this->assertCount(0, $this->telegrams());

        // 打开之后，试算时扫过的那一小时照样写成预警
        admin_setting(['abuse_enable' => 1]);
        $this->check();
        $this->assertSame([7, 'spam'], [AbuseAlert::sole()->user_id, AbuseAlert::sole()->rule]);

        // 单独关掉一条规则、或把一条判定填 0，就不看它
        admin_setting(['abuse_spam_enable' => 0]);
        $this->assertSame(0, AbuseConfig::fromSettings()->threshold('spam_conns'));
        admin_setting(['abuse_spam_enable' => 1, 'abuse_spam_conns' => 0]);
        $config = AbuseConfig::fromSettings();
        $this->assertSame([0, 10], [$config->threshold('spam_conns'), $config->threshold('spam_servers')]);
    }

    public function test_exempt_users_are_not_alerted_and_pushes_are_rate_limited(): void
    {
        $admin = $this->admin(telegramId: 5001);
        admin_setting(['abuse_spam_conns' => 30]);
        AbuseExemption::query()->insert(['user_id' => 8, 'rule' => 'spam', 'admin_id' => $admin->id, 'created_at' => now()->getTimestamp()]);
        // 13 个用户同时发垃圾邮件，其中 8 已被豁免
        $ids = [7, 8];
        for ($uid = 101; $uid <= 111; $uid++) {
            DB::table('v2_user')->insert(['id' => $uid, 'email' => "u{$uid}@example.test", 'password' => 'x', 'uuid' => "uuid-{$uid}", 'token' => "token-{$uid}", 'u' => 0, 'd' => 0, 't' => 0, 'created_at' => now()->getTimestamp(), 'updated_at' => now()->getTimestamp()]);
            $ids[] = $uid;
        }
        $rows = [];
        foreach ($ids as $uid) {
            for ($i = 0; $i < 40; $i++) {
                $rows[] = $this->row($uid, 'mx.mail.example', 25);
            }
        }
        $this->upload($rows);
        $this->check();

        $this->assertSame(12, AbuseAlert::count());
        $this->assertSame(0, AbuseAlert::where('user_id', 8)->count());
        $sent = $this->telegrams();
        $this->assertCount(11, $sent, '一轮最多单独推 10 条，其余合成一条');
        $this->assertStringContainsString('另有 2 条新预警', $sent[10]);
        $this->assertSame(12, AbuseAlert::whereNotNull('notified_at')->count());

        // 第二天同一个人同一条规则又命中：新的一条预警，但离上次推送不到 24 小时，不再推
        $this->travelTo(Carbon::parse('2026-12-08 09:10:00', 'Asia/Shanghai'));
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = $this->row(7, 'mx.mail.example', 25);
        }
        $this->upload($rows, Carbon::parse('2026-12-08 09:00:00', 'Asia/Shanghai')->getTimestamp());
        $this->check();
        $this->assertSame(2, AbuseAlert::where('user_id', 7)->count());
        $this->assertCount(11, $this->telegrams());

        // 关掉 Telegram 通知后只记不推
        admin_setting(['abuse_notify_telegram' => 0]);
        $this->travelTo(Carbon::parse('2026-12-09 19:10:00', 'Asia/Shanghai'));
        $this->upload($rows, Carbon::parse('2026-12-09 19:00:00', 'Asia/Shanghai')->getTimestamp());
        $this->check();
        $this->assertSame(3, AbuseAlert::where('user_id', 7)->count());
        $this->assertCount(11, $this->telegrams());
    }

    public function test_old_batches_are_skipped_and_unreadable_ones_are_retried(): void
    {
        admin_setting(['abuse_spam_conns' => 30]);
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = $this->row(7, 'mx.mail.example', 25);
        }
        // 预警打开之前就在库里的旧批次：不翻旧账
        $this->upload($rows, $this->hour - 3 * 3600);
        AccessLogFile::query()->update(['created_at' => now()->getTimestamp() - 7 * 3600]);
        // 存储一时读不到的批次：留到下一轮
        $this->upload($rows);
        $this->failReads = true;
        $this->assertStringContainsString('读不到 1 个，还剩 1 个没扫', $this->check());
        $this->assertSame(0, AbuseAlert::count());
        $this->assertSame([0, null], AccessLogFile::orderBy('id')->pluck('abuse_scanned_at')->all());

        $this->failReads = false;
        $this->check();
        $this->assertSame(40, AbuseAlert::sole()->value);
        $this->assertSame(0, AccessLogFile::whereNull('abuse_scanned_at')->count());
    }

    public function test_the_daily_email_lists_people_and_is_sent_once_a_day(): void
    {
        $admin = $this->admin();
        admin_setting(['abuse_spam_conns' => 30, 'app_name' => 'Sufe']);
        $this->artisan('abuse:digest')->expectsOutputToContain('没有新预警')->assertSuccessful();
        Bus::assertNotDispatched(SendEmailJob::class);
        Cache::forget(\App\Console\Commands\AbuseDigest::LAST_SENT_KEY);

        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = $this->row(7, 'mx.mail.example', 25);
        }
        $this->upload($rows);
        $this->check();
        AbuseAlert::create([
            'user_id' => 8, 'rule' => 'scan', 'dt' => '2026-12-07', 'metric' => 'scan_sensitive', 'value' => 900, 'threshold' => 200,
            'hits' => 3, 'status' => AbuseAlert::STATUS_FALSE_ALARM, 'first_at' => now()->getTimestamp(), 'last_at' => now()->getTimestamp(), 'detail' => [],
        ]);

        $this->artisan('abuse:digest', ['--once-per-day' => true])->assertSuccessful();
        Bus::assertDispatched(SendEmailJob::class, 1);
        $mail = (fn() => $this->params)->call(Bus::dispatched(SendEmailJob::class)->first());
        $this->assertSame($admin->email, $mail['email']);
        $this->assertSame('[Sufe] 滥用预警日报：高危 1 个，反复触发 0 个', $mail['subject']);
        $content = $mail['template_value']['content'];
        $this->assertStringContainsString('共 1 个用户触发预警：高危 1 个，反复触发 0 个，其余 0 个。新增预警 1 条，未处理的累计 1 条', $content);
        $this->assertStringContainsString('【高危，先看】1 个，全部列出', $content);
        $this->assertStringContainsString('- #7 u7@example.test，2026-11-07 注册：垃圾邮件：一小时内发信端口的连接 40 次（阈值 30 次）。节点 东京 1', $content);
        $this->assertStringNotContainsString('扫描', $content, '标成误报的不进日报');

        // 当天发过就不再发；收件人可以另外指定
        $this->artisan('abuse:digest', ['--once-per-day' => true])->expectsOutputToContain('今天已经发过')->assertSuccessful();
        Bus::assertDispatched(SendEmailJob::class, 1);
        admin_setting(['abuse_alert_emails' => 'Ops@example.test, bad-address']);
        $this->artisan('abuse:digest')->assertSuccessful();
        $this->assertSame('ops@example.test', (fn() => $this->params)->call(Bus::dispatched(SendEmailJob::class)->last())['email']);
        admin_setting(['abuse_notify_email' => 0]);
        $this->artisan('abuse:digest')->expectsOutputToContain('没有打开')->assertSuccessful();
        Bus::assertDispatched(SendEmailJob::class, 2);
    }

    public function test_admins_review_alerts_and_exempt_users_from_the_backend(): void
    {
        $admin = $this->admin();
        admin_setting(['abuse_spam_conns' => 30, 'abuse_p2p_peers' => 48]);
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = $this->row(7, 'mx' . ($i % 3) . '.mail.example', 25);
            $rows[] = $this->row(8, 'mx.mail.example', 465);
        }
        for ($i = 0; $i < 30; $i++) {
            $rows[] = $this->row(7, "198.18.0.{$i}", 30000 + $i);
        }
        $this->upload($rows);
        $this->check();

        $overview = $this->postJson($this->adminPath('/abuse/overview'))->assertOk()->json('data');
        $this->assertSame([true, true, 2, 2, 2, 0], [
            $overview['enable'], $overview['access_log_recording'], $overview['open'], $overview['new_24h'], $overview['users_24h'], $overview['unscanned_batches'],
        ]);
        $spam = collect($overview['rules'])->firstWhere('rule', 'spam');
        $this->assertSame(['垃圾邮件', true, 2], [$spam['label'], $spam['enable'], $spam['open']]);
        $this->assertSame(['spam_conns', 30, '30 次', true], array_values(array_intersect_key($spam['metrics'][0], array_flip(['metric', 'threshold', 'threshold_text', 'needs_access_log']))));
        $traffic = collect($overview['rules'])->firstWhere('rule', 'traffic');
        $this->assertSame(['100 GB', false], [$traffic['metrics'][0]['threshold_text'], $traffic['metrics'][0]['needs_access_log']]);
        // 试算：阈值减半会多命中谁。7 的 P2P 是 30 个，没到 48，但过了一半
        $trial = collect($overview['trial']['metrics'])->keyBy('metric');
        $this->assertSame(['0.25' => 2, '0.5' => 2, '1' => 2, '2' => 0, '4' => 0], $trial['spam_conns']['users']);
        $this->assertSame(['0.25' => 1, '0.5' => 1, '1' => 0, '2' => 0, '4' => 0], $trial['p2p_peers']['users']);

        $list = $this->postJson($this->adminPath('/abuse/alerts'), ['rule' => 'spam', 'email' => 'u7@'])->assertOk()->json();
        $this->assertSame(1, $list['total']);
        $row = $list['data'][0];
        $this->assertSame([7, 'u7@example.test', '垃圾邮件', '一小时内发信端口的连接 40 次（阈值 30 次）', '12-07 18:00 起的一小时', ['东京 1（#' . $this->node->id . '）'], ['198.51.100.7'], false], [
            $row['user_id'], $row['user']['email'], $row['rule_label'], $row['summary'], $row['when'], $row['nodes'], $row['sources'], $row['exempt'],
        ]);
        $this->assertSame(['mx0.mail.example:25' => 14], array_slice($row['targets'], 0, 1, true));

        // 标记已处理，带备注；默认列表只看未处理的
        $this->postJson($this->adminPath('/abuse/handle'), ['ids' => [$row['id']], 'status' => 'handled', 'note' => '已联系用户'])
            ->assertOk()->assertJsonPath('data.updated', 1);
        $handled = AbuseAlert::find($row['id']);
        $this->assertSame([AbuseAlert::STATUS_HANDLED, $admin->id, '已联系用户'], [$handled->status, $handled->handled_by, $handled->note]);
        $this->assertSame(1, $this->postJson($this->adminPath('/abuse/alerts'))->json('total'));
        $this->assertSame(2, $this->postJson($this->adminPath('/abuse/alerts'), ['status' => 'all'])->json('total'));
        $this->assertSame($admin->email, $this->postJson($this->adminPath('/abuse/alerts'), ['status' => 'handled'])->json('data.0.handler.email'));

        // 豁免 8 的垃圾邮件规则：他未处理的那条标成误报，之后不再预警
        $this->postJson($this->adminPath('/abuse/exempt'), ['user_id' => 8, 'rule' => 'spam', 'note' => '自建邮件服务器'])
            ->assertOk()->assertJsonPath('data.closed', 1);
        $this->assertSame(AbuseAlert::STATUS_FALSE_ALARM, AbuseAlert::where('user_id', 8)->sole()->status);
        $this->assertSame(
            [8, 'spam', '垃圾邮件', '自建邮件服务器', $admin->email],
            array_values(array_intersect_key(
                ($e = $this->postJson($this->adminPath('/abuse/exemptions'))->assertOk()->json('data.0')) + ['admin_email' => $e['admin']['email']],
                array_flip(['user_id', 'rule', 'rule_label', 'note', 'admin_email'])
            ))
        );
        $this->travelTo(Carbon::parse('2026-12-08 10:10:00', 'Asia/Shanghai'));
        $this->upload($rows, Carbon::parse('2026-12-08 10:00:00', 'Asia/Shanghai')->getTimestamp());
        $this->check();
        $this->assertSame([2, 1], [AbuseAlert::where('user_id', 7)->count(), AbuseAlert::where('user_id', 8)->count()]);

        $this->postJson($this->adminPath('/abuse/unexempt'), ['user_id' => 8, 'rule' => 'spam'])->assertOk()->assertJsonPath('data.removed', 1);
        $this->assertSame(0, AbuseExemption::count());
        $this->postJson($this->adminPath('/abuse/exempt'), ['user_id' => 999999])->assertStatus(404);
        $this->postJson($this->adminPath('/abuse/handle'), ['ids' => [$row['id']], 'status' => 'open'])->assertOk();
        $this->assertSame([AbuseAlert::STATUS_NEW, null], [AbuseAlert::find($row['id'])->status, AbuseAlert::find($row['id'])->handled_by]);

        // 设置：阈值和开关能存能读，写错的端口表存不进去
        $this->postJson($this->adminPath('/config/save'), ['abuse_scan_sensitive' => 500, 'abuse_p2p_enable' => 0, 'abuse_mail_ports' => '25, 2525-2530'])->assertOk();
        $saved = $this->getJson($this->adminPath('/config/fetch?key=abuse'))->assertOk()->json('data.abuse');
        $this->assertSame([500, false, '25, 2525-2530', true, 100], [
            $saved['abuse_scan_sensitive'], $saved['abuse_p2p_enable'], $saved['abuse_mail_ports'], $saved['abuse_enable'], $saved['abuse_traffic_daily'],
        ]);
        $this->assertSame([25, 2525, 2526, 2527, 2528, 2529, 2530], array_keys(AbuseConfig::fromSettings()->mailPorts));
        $this->postJson($this->adminPath('/config/save'), ['abuse_mail_ports' => '25; DROP'])->assertStatus(422);
    }

    public function test_old_alerts_are_pruned_once_a_day(): void
    {
        $old = ['user_id' => 7, 'rule' => 'scan', 'metric' => 'scan_sensitive', 'value' => 900, 'threshold' => 200, 'detail' => []];
        AbuseAlert::create($old + ['dt' => '2026-05-01', 'first_at' => now()->getTimestamp() - 200 * 86400, 'last_at' => now()->getTimestamp() - 200 * 86400]);
        AbuseAlert::create($old + ['dt' => '2026-11-01', 'first_at' => now()->getTimestamp() - 36 * 86400, 'last_at' => now()->getTimestamp() - 36 * 86400]);
        $this->check();
        $this->assertSame(['2026-11-01'], AbuseAlert::pluck('dt')->map(fn($dt) => (string) $dt)->all());
    }

    /** 换成真的 Redis（15 号库）；本机没有就跳过 */
    private function useRedis(): RedisAbuseState
    {
        config([
            'database.redis.default' => ['host' => '127.0.0.1', 'port' => (int) (getenv('XB_TEST_REDIS_PORT') ?: 6379), 'database' => 15, 'persistent' => false],
            'database.redis.options.prefix' => 'xb_abuse_test:',
        ]);
        $this->app->forgetInstance('redis');
        $this->app->forgetInstance('redis.connection');
        Redis::clearResolvedInstances();
        try {
            Redis::connection()->ping();
        } catch (Throwable $e) {
            $this->markTestSkipped('本机没有可用的 Redis：' . $e->getMessage());
        }
        Redis::flushdb();
        return new RedisAbuseState();
    }

    public function test_a_whole_check_gives_the_same_alerts_on_redis(): void
    {
        $this->app->instance(AbuseState::class, $this->useRedis());
        admin_setting(['abuse_spam_conns' => 30, 'abuse_p2p_peers' => 30, 'abuse_share_daily' => 4, 'abuse_flood_target' => 480]);
        foreach ([0, 1] as $batch) {
            $rows = $this->browsing(self::NORMAL);
            for ($i = 0; $i < 20; $i++) {
                $rows[] = $this->row(7, 'mx' . ($i % 4) . '.mail.example', 25);
                $rows[] = $this->row(39, "198.18.{$batch}.{$i}", 30000 + $i, ['net' => 'udp']);
            }
            for ($i = 0; $i < 300; $i++) {
                $rows[] = $this->row(39, 'victim.example.net', 443);
            }
            foreach (["203.0.{$batch}.1", "2001:db8:{$batch}::1", '198.51.100.7'] as $src) {
                $rows[] = $this->row(self::NORMAL, 'example.com', 443, ['src' => $src]);
            }
            $this->upload($rows);
            $this->check();
        }

        $alerts = AbuseAlert::orderBy('user_id')->orderBy('rule')->get()->map(fn(AbuseAlert $a) => [$a->user_id, $a->rule, $a->metric, $a->value])->all();
        $this->assertSame([
            [7, 'spam', 'spam_conns', 40],
            [8, 'share', 'share_daily', 5],
            [39, 'flood', 'flood_target', 600],
        ], array_slice($alerts, 0, 3));
        $this->assertCount(4, $alerts);
        // 不同目标数在 Redis 上是估出来的，40 个上下差不了一两个
        $this->assertSame([39, 'p2p', 'p2p_peers'], array_slice($alerts[3], 0, 3));
        $this->assertEqualsWithDelta(40, $alerts[3][3], 2);
        $this->assertSame(['victim.example.net:443' => 600], AbuseAlert::where('rule', 'flood')->sole()->detail['targets']);
        Redis::flushdb();
    }

    public function test_redis_state_counts_distinct_members_and_sums(): void
    {
        $state = $this->useRedis();
        $this->assertTrue($state->claim('f:1', 60));
        $this->assertFalse($state->claim('f:1', 60));

        $this->assertSame(3, $state->distinctAdd('s:a', ['1.1.1.1', '2.2.2.2', '3.3.3.3'], 60));
        $this->assertSame(4, $state->distinctAdd('s:a', ['3.3.3.3', '4.4.4.4'], 60));
        $this->assertSame([4, 0], [$state->distinctCount('s:a'), $state->distinctCount('s:none')]);
        // 成员很多时数出来是近似值，误差在百分之几以内
        $many = $state->distinctAdd('s:big', array_map(fn(int $i) => "10.{$i}", range(1, 5000)), 60);
        $this->assertEqualsWithDelta(5000, $many, 150);

        $state->hashIncrement('h:n', ['spam_conns' => 30, 'flood_conns' => 5], 60);
        $state->hashIncrement('h:n', ['spam_conns' => 12], 60);
        $state->hashSet('h:n', ['scan_ports' => 150], 60);
        $this->assertEquals(['spam_conns' => '42', 'flood_conns' => '5', 'scan_ports' => '150'], $state->hashAll('h:n'));
        $this->assertGreaterThan(0, Redis::connection()->ttl('abuse:h:n'));
        $state->forget('h:n');
        $this->assertSame([], $state->hashAll('h:n'));

        // 来源网段的摘要是二进制串，要原样存取
        $packed = pack('N', crc32('198.51.100.0/24')) . pack('N', 0x31323334) . "\0\0\0\n";
        $state->hashSetMany(['d:src:1' => [7 => $packed, 1031 => 'abcd'], 'd:src:2' => [8 => 'efgh']], 60);
        $this->assertSame(
            ['d:src:1' => [7 => $packed], 'd:src:2' => [8 => 'efgh']],
            $state->hashGetMany(['d:src:1' => [7, 99], 'd:src:2' => [8], 'd:src:3' => [9]])
        );
        $this->assertGreaterThan(0, Redis::connection()->ttl('abuse:d:src:1'));
        Redis::flushdb();
    }
}
