<?php

namespace App\Jobs;

use App\Models\User;
use App\Jobs\Concerns\HasReceiptKey;
use App\Support\JobReceipt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, HasReceiptKey;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    /**
     * 原先 tries=1：一次死锁 / 锁等待超时就把这一块用户的流量整个丢掉（只留在 failed_jobs 里）。
     * 现在落库经过 JobReceipt（回执和 UPDATE 同一事务），重试不会重复累加，所以可以放心重试。
     */
    public $tries = 3;
    public $timeout = 20;

    public function backoff(): array
    {
        return [1, 5, 10];
    }

    public function __construct(array $server, array $data, $protocol, int $timestamp)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        $userIds = $this->userIds();
        if ($userIds === []) {
            return;
        }

        JobReceipt::applyOnce($this->job, 'traffic_fetch', fn () => $this->apply(), $this->receiptKey);

        self::flagForChecks($userIds);
    }

    /**
     * 这一块里会被入账的用户 id（非正整数的 uid 已剔除）。
     *
     * @return int[]
     */
    public function userIds(): array
    {
        return array_keys($this->rows());
    }

    /**
     * 把这一块用户的流量累加到 v2_user。只管写库：事务和回执由调用方包（本任务的 handle()，
     * 或把整次上报放进一个事务的 TrafficReportJob）。
     */
    public function apply(): void
    {
        $rows = $this->rows();
        if ($rows === []) {
            return;
        }
        $userIds = array_keys($rows);
        $now = time();

        // 单条 CASE WHEN UPDATE 覆盖整个 chunk，避免历史上每个 user 一条 UPDATE 命中 v2_user 主键写锁与 binlog。
        //   节点 N × 在线 M × 1/push_interval QPS 全部命中同一主键，10×5000×1/60 ≈ 833 UPS 落单条 SQL。
        // 这里改成一次 SQL：UPDATE ... SET u = CASE id WHEN ? THEN u + ? ... END, ...
        $caseU = '';
        $caseD = '';
        $bindings = [];
        foreach ($rows as $uid => [$u, $d]) {
            $caseU .= ' WHEN ? THEN u + ?';
            $caseD .= ' WHEN ? THEN d + ?';
            $bindings[] = $uid; $bindings[] = $u;       // for caseU
        }
        // 第二段绑定（caseD）追加，必须与 caseD 占位顺序一致
        foreach ($rows as $uid => [$u, $d]) {
            $bindings[] = $uid; $bindings[] = $d;
        }
        $bindings[] = $now;                              // t = ?
        $bindings = array_merge($bindings, $userIds);    // WHERE id IN (?,?,...)

        $idPlaceholders = implode(',', array_fill(0, count($userIds), '?'));
        $sql = "UPDATE v2_user SET "
            . "u = CASE id{$caseU} ELSE u END, "
            . "d = CASE id{$caseD} ELSE d END, "
            . "t = ? "
            . "WHERE id IN ({$idPlaceholders})";

        DB::update($sql, $bindings);
    }

    /**
     * 入账之后把用户放进两个待检集合。不管这次是真写入还是回执命中跳过都要做：集合语义，重复无害；
     * 上一次若在写入提交后、sadd 之前被杀，这里正好补上。
     *
     * @param int[] $userIds
     */
    public static function flagForChecks(array $userIds): void
    {
        if ($userIds === []) {
            return;
        }
        Redis::sadd('traffic:pending_check', ...$userIds);
        // 流量提醒待检（traffic:remind 每 5 分钟取）：尽力而为，失败不影响流量入账，每天还有一次兜底扫描
        try {
            Redis::sadd('traffic:remind_pending', ...$userIds);
        } catch (\Throwable $e) {
            Log::notice('[traffic-remind] 放入待检集合失败', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @return array<int, array{0:int,1:int}> 用户 id => [乘过倍率的上行, 下行]，按 id 升序
     */
    private function rows(): array
    {
        if (empty($this->data)) {
            return [];
        }
        // rate 可能是 float（数据库 decimal cast），但 u/d 是 bigint。
        // 这里乘完用 intval 截到整数；同时 max(0, ...) 兜底，即便上游清洗漏过负数也不会让累计倒扣。
        $rate = (float) $this->server['rate'];
        $rows = [];
        foreach ($this->data as $uid => $v) {
            $uid = (int) $uid;
            if ($uid <= 0) {
                continue;
            }
            $u = (int) max(0, ((int) $v[0]) * $rate);
            $d = (int) max(0, ((int) $v[1]) * $rate);
            // 即便 rate=0 或上报全 0，也保留行以更新 t（last seen），与历史 incrementEach({...},['t'=>now]) 行为一致
            $rows[$uid] = [$u, $d];
        }
        // 按主键升序：并发的上报、在线状态的批量写都按同一个顺序给 v2_user 加锁
        ksort($rows);

        return $rows;
    }
}
