<?php

namespace Tests\Unit;

use Laravel\Octane\Contracts\OperationTerminated;
use App\Listeners\Octane\RollBackLeakedTransactions;
use App\Support\MemoryLimit;
use Laravel\Octane\Listeners\DisconnectFromDatabases;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OctaneConfigTest extends TestCase
{
    #[Test]
    public function swoole_workers_are_not_recycled_every_few_hundred_requests(): void
    {
        // 命令行默认 500：生产 48 个 worker、约 40 req/s 时每 11.7 秒就有一个 worker 重新 boot 框架
        $this->assertGreaterThanOrEqual(10000, (int) config('octane.swoole.options.max_request'));
        $this->assertGreaterThanOrEqual(10000, (int) config('octane.swoole.options.task_max_request'));
    }

    #[Test]
    public function requests_go_to_idle_workers_instead_of_being_pinned_to_a_connection(): void
    {
        // 中间件只有几条 keep-alive 长连接；按连接固定分配（默认 2）会让 48 个 worker 里只有几个在干活
        $this->assertSame(3, config('octane.swoole.options.dispatch_mode'));
        // Swoole 只在模式 2/4 下接受 send_yield；不显式关掉，Octane 的默认 true 会在每次启动时打告警
        $this->assertFalse(config('octane.swoole.options.send_yield'));
    }

    #[Test]
    public function workers_start_with_a_memory_limit_well_above_the_php_default(): void
    {
        // 镜像里没有 php.ini，默认 128M；进程常驻六七十 MB，一张大图就能顶到上限。Octane + PHP 8.5 下
        // 内存超限的进程不退出，之后每个请求都回 503（2026-12-10），所以启动 swoole-server 时带上更高的上限。
        $options = config('octane.swoole.php_options');
        $this->assertIsArray($options);
        $index = array_search('-d', $options, true);
        $this->assertNotFalse($index);
        $this->assertMatchesRegularExpression('/^memory_limit=\S+$/', (string) ($options[$index + 1] ?? ''));
        $limit = MemoryLimit::bytes(substr((string) $options[$index + 1], strlen('memory_limit=')));
        $this->assertTrue($limit === -1 || $limit >= 512 * 1024 * 1024);
    }

    #[Test]
    public function database_connections_are_reused_but_leaked_transactions_are_rolled_back(): void
    {
        // 每请求断开重连是生产每秒约 50 次新建连接的来源；现在复用连接，
        // 只有连接上还挂着未提交事务（手写 beginTransaction 漏了 rollBack）时才回滚并断开。
        $listeners = config('octane.listeners')[OperationTerminated::class];
        $this->assertNotContains(DisconnectFromDatabases::class, $listeners);
        $this->assertContains(RollBackLeakedTransactions::class, $listeners);
    }
}
