<?php

namespace Tests\Support;

use App\Models\Server;
use App\Models\User;
use App\Services\Abuse\AbuseState;
use App\Services\Abuse\ArrayAbuseState;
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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Psr\Http\Message\RequestInterface;

/**
 * 访问记录相关测试共用的环境：进程内的 S3 替身、按节点格式造批次并经真实接口上传、在线 IP 的替身、管理员登录。
 * 时间定在 2026-12-07 18:30（面板时区 Asia/Shanghai）。
 */
trait AccessLogHarness
{
    protected Server $node;
    protected ArrayAbuseState $state;
    /** @var array<string,string> */
    protected array $objects = [];
    protected bool $failReads = false;
    protected int $seq = 0;
    protected int $hour;
    /** @var array<int,array<string,int[]>> 替身里各用户此刻在线的 IP */
    protected array $online = [];

    protected function bootAccessLog(array $settings = []): void
    {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetScopedInstances();
        Redis::shouldReceive('sadd')->andReturn(1)->byDefault();
        $this->travelTo(Carbon::parse('2026-12-07 18:30:00', 'Asia/Shanghai'));
        $this->hour = Carbon::parse('2026-12-07 18:00:00', 'Asia/Shanghai')->getTimestamp();

        admin_setting($settings + [
            'server_token' => 'node-token',
            'access_log_enable' => 1,
            'access_log_s3_endpoint' => 'https://s3.example.test',
            'access_log_s3_bucket' => 'logs',
            'access_log_s3_access_key' => 'AKIDEXAMPLE',
            'access_log_s3_secret_key' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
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
        $this->node = $this->makeNode('东京 1');
    }

    protected function makeNode(string $name, float $rate = 1): Server
    {
        return Server::create([
            'type' => 'vless', 'name' => $name, 'rate' => $rate, 'group_ids' => ['1'], 'show' => true,
            'host' => 'n.example.test', 'port' => '443', 'server_port' => 443,
        ]);
    }

    /** 直接往库里放一个用户；$daysOld 是注册了多少天 */
    protected function makeUser(int $id, array $with = [], int $daysOld = 30): void
    {
        DB::table('v2_user')->insert($with + [
            'id' => $id, 'email' => "u{$id}@example.test", 'password' => 'x', 'uuid' => "uuid-{$id}", 'token' => "token-{$id}",
            'u' => 0, 'd' => 0, 't' => 0, 'created_at' => now()->getTimestamp() - $daysOld * 86400, 'updated_at' => now()->getTimestamp(),
        ]);
    }

    /** 一个只在内存里的桶：PUT / GET（含 Range） */
    protected function s3(): Client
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
    protected function row(int $uid, string $host, int $port, array $with = []): array
    {
        return $with + [
            'uid' => $uid, 'host' => $host, 'port' => $port, 'net' => 'tcp', 'src' => '198.51.100.7', 'up' => 300, 'down' => 2000,
            'finished' => 1, 'seconds' => '1.5', 'outbound' => 'direct',
        ];
    }

    /** 按节点的格式造一个批次并经真实接口上传 */
    protected function upload(array $rows, ?int $hourAt = null, ?Server $node = null): void
    {
        $hourAt ??= $this->hour;
        $node ??= $this->node;
        $groups = array_fill(0, 32, '');
        $users = [];
        foreach ($rows as $r) {
            $groups[$r['uid'] % 32] .= implode("\t", [
                $r['uid'], $hourAt + 60, $r['seconds'], $r['net'], $r['host'], $r['port'], $r['outbound'], $r['src'], $r['up'], $r['down'], $r['finished'],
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
            'v' => 1, 'ledger' => '0123456789abcdef0123456789abcdef', 'seq' => $this->seq++, 'hour' => $hourAt, 'from' => $hourAt + 60, 'to' => $hourAt + 62,
            'records' => count($rows), 'dropped' => 0, 'groups' => $ranges, 'users' => array_values($users),
        ];
        $url = "/api/v2/server/access-log?token=node-token&node_id={$node->id}&node_type=vless";
        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], json_encode($header) . "\n" . $data)
            ->assertOk()->assertJson(['stored' => true]);
    }

    protected function artisan_(string $command, array $args = []): string
    {
        Artisan::call($command, $args);
        return Artisan::output();
    }

    protected function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))) . $path;
    }

    protected function admin(?int $telegramId = null): User
    {
        $admin = User::create([
            'email' => Str::random(10) . '@example.test', 'password' => 'x', 'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'is_admin' => 1, 'balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0, 'telegram_id' => $telegramId,
        ]);
        Sanctum::actingAs($admin, ['admin']);
        return $admin;
    }
}
