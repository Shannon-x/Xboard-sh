<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Support\JobReceipt;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * 一次节点上报 = 一个队列任务，整次上报在这一个任务里落库。
 *
 * 每 1,000 个用户一块；每一块在一个事务里写三样东西，外加一行回执（见 JobReceipt）：
 *   · v2_user 的 u / d / t（TrafficFetchJob::apply）；
 *   · v2_stat_user 当天按用户的统计（StatUserJob::apply）；
 *   · 第一块顺带写 v2_stat_server 当天按节点的统计（StatServerJob::apply，只要整次上报的总和）。
 * 任务中途失败时重试，已经提交的块回执还在、整块跳过，没提交的块照常入账：每块恰好一次。
 *
 * 2026-12 之前这里只负责拆块，再把每块派成 TrafficFetchJob + StatUserJob 两个子任务，最后派一个
 * StatServerJob：一次上报 4 个任务、3 个事务、3 行回执。生产上每秒约 9 次上报，这些子任务带着同一份
 * 明细在 Redis 里各走一遍「入队、Horizon 记录、取出、确认」，回执表每天多出 230 万行随机主键的插入，
 * 都是实打实的磁盘写入（Redis AOF、redo、数据页），而那块 SSD 的寿命已经见底。合并之后一次上报
 * 1 个任务、每块 1 个事务、1 行回执，入账结果与原来逐字节相同。
 *
 * 回执键沿用原先 TrafficFetchJob 那一块的键（父键 + 'traffic_fetch' + 块号）：升级前已经由子任务入账的
 * 上报，节点没拿到确认而在升级后重发时，新代码照样认得出来、不会再记一遍。三个子任务类保留着，
 * 升级那一刻还在队列里的旧子任务由它们照原样处理完。
 *
 * 带批次身份的上报（见 App\Support\TrafficBatchKey）用批次身份代替队列 uuid 做父键：节点没拿到
 * 确认而重发的同一批，回执键完全相同，第二份不再记账。
 */
class TrafficReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** 每块用户数，与原先 UserService::trafficFetch 的拆法一致 */
    public const CHUNK = 1000;

    /** 回执键的命名空间（UUID v5），固定不变：改了会让重试、节点重发认不出已经落库的那一块 */
    private const RECEIPT_NAMESPACE = 'b0f0a7f4-6a43-4f53-9a62-5d0a8c3f1e27';

    protected array $server;
    protected array $data;
    protected string $protocol;
    protected int $timestamp;
    /** 批次身份算出的父键；null（V2bX、旧任务）时用队列 uuid，与原来一样 */
    protected ?string $parentKey = null;

    public $tries = 5;
    public $timeout = 30;

    public function backoff(): array
    {
        return [1, 5, 10, 30];
    }

    public function __construct(array $server, array $data, string $protocol, int $timestamp, ?string $parentKey = null)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
        $this->parentKey = $parentKey;
    }

    public function handle(): void
    {
        if (empty($this->data)) {
            return;
        }
        // 批次身份优先；否则用队列 uuid。没有队列上下文（测试里直接 handle()）时也没有 uuid：
        // 每次执行都算一次新的上报。
        $parent = $this->parentKey ?: ($this->job?->uuid() ?: (string) Str::uuid());

        // StatServerJob 只累加 $traffic[0] / [1]、不乘倍率，给它整次上报的总和
        $totalU = 0;
        $totalD = 0;
        foreach ($this->data as $traffic) {
            $totalU += (int) $traffic[0];
            $totalD += (int) $traffic[1];
        }
        $serverStat = new StatServerJob($this->server, [[$totalU, $totalD]], $this->protocol, 'd');

        foreach (array_chunk($this->data, self::CHUNK, true) as $index => $chunk) {
            $fetch = new TrafficFetchJob($this->server, $chunk, $this->protocol, $this->timestamp);
            $userStat = new StatUserJob($this->server, $chunk, $this->protocol, 'd');

            // 一块一个事务：先 v2_user，再 v2_stat_user，最后 v2_stat_server，所有上报都按这个顺序加锁。
            // 任何一步抛异常整块回滚（回执也没了），重试时照常再做。
            JobReceipt::applyOnce($this->job, 'traffic_report', function () use ($fetch, $userStat, $serverStat, $index) {
                $fetch->apply();
                $userStat->apply();
                if ($index === 0) {
                    $serverStat->apply();
                }
            }, self::receiptKey($parent, 'traffic_fetch', $index));

            // 入账之后把这一块用户放进超量 / 提醒待检集合；回执命中跳过时也补一次（见 flagForChecks）
            TrafficFetchJob::flagForChecks($fetch->userIds());
        }
    }

    public static function receiptKey(string $parent, string $job, int $index): string
    {
        return Uuid::uuid5(self::RECEIPT_NAMESPACE, "{$parent}:{$job}:{$index}")->toString();
    }
}
