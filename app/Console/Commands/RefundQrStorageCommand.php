<?php

namespace App\Console\Commands;

use App\Models\RefundQr;
use App\Services\Refund\RefundQrRetention;
use App\Services\Refund\RefundQrStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 收款码存放情况，以及把还在数据库里的收款码搬进 S3（docs/self-service-refund.md「收款码」）。
 *
 *   php artisan refund:qr-storage            现在用哪种存储、库里 / 桶里 / 已删除各几张
 *   php artisan refund:qr-storage --probe    往桶里写一个测试对象、读回来、删掉，检查凭据和权限
 *   php artisan refund:qr-storage --migrate  先删掉到期的，再把剩下还在库里的逐张写进桶、读回比对一致后清掉库里的 base64
 *
 * 搬完库里不再有图，但数据库的旧备份、binlog 里还有，要不要清那些是另一回事。
 */
class RefundQrStorageCommand extends Command
{
    protected $signature = 'refund:qr-storage
        {--probe : 检查 S3 配置：写、读、删一个测试对象}
        {--migrate : 把还存在数据库里的收款码搬进 S3}
        {--dry-run : 和 --migrate 一起用，只列出要搬的}';

    protected $description = '查看退款收款码存在哪；检查 S3 配置；把数据库里的收款码搬进 S3';

    public function handle(): int
    {
        $storage = RefundQrStorage::make();
        $info = $storage->describe();

        if ($info['driver'] === RefundQrStorage::DRIVER_S3) {
            $this->info("存储：工单附件的 S3 桶 {$info['bucket']}（{$info['endpoint']}，前缀 {$info['prefix']}/）");
            if ($info['public']) {
                $this->warn('注意：工单附件配了公开访问地址，这个桶对外可读。收款码的 key 是随机的、面板不给直链，但知道 key 就能看；建议关掉公开访问、附件改用后端中转');
            }
        } else {
            $this->warn('存储：数据库（工单附件没有用 S3，或 S3 的桶 / 密钥没填全，新收款码仍存进数据库）');
        }
        $this->line('已退款 / 已拒绝的收款码保留 ' . RefundQrRetention::retentionDays() . ' 天');

        if ($this->option('probe')) {
            if (!$storage->usesS3()) {
                $this->error('工单附件没有用 S3，无从检查');
                return self::FAILURE;
            }
            try {
                $storage->probe();
            } catch (\Throwable $e) {
                $this->error('S3 检查没通过：' . $e->getMessage());
                return self::FAILURE;
            }
            $this->info('S3 检查通过：能写、能读、能删');
        }

        if ($this->option('migrate')) {
            if (!$storage->usesS3()) {
                $this->error('工单附件没有用 S3，没有桶可搬');
                return self::FAILURE;
            }
            $status = $this->migrate($storage, (bool) $this->option('dry-run'));
            if ($status !== self::SUCCESS) {
                $this->counts();
                return $status;
            }
        }

        $this->counts();
        return self::SUCCESS;
    }

    private function migrate(RefundQrStorage $storage, bool $dryRun): int
    {
        // 到期的不用搬，直接删
        $pruned = RefundQrRetention::prune(time(), $dryRun, $storage);
        if ($pruned['purged'] > 0) {
            $this->line(($dryRun ? '[dry-run] ' : '') . "到期的先删掉 {$pruned['purged']} 张");
        }

        $pending = RefundQr::available()->whereNull('object_key')->whereNotNull('data')->orderBy('refund_id')->pluck('refund_id');
        if ($pending->isEmpty()) {
            $this->info('数据库里已经没有要搬的收款码');
            return self::SUCCESS;
        }
        if ($dryRun) {
            $this->line("[dry-run] 要搬进 S3 的 {$pending->count()} 张：退款单 " . $pending->implode(', '));
            return self::SUCCESS;
        }

        $moved = 0;
        $failed = [];
        foreach ($pending as $refundId) {
            $qr = RefundQr::find($refundId);
            if (!$qr || $qr->isPurged() || $qr->inObjectStorage()) {
                continue;
            }
            $key = null;
            try {
                $bytes = $qr->binary();
                $key = $storage->put($bytes, $qr->mime);
                if (!hash_equals(hash('sha256', $bytes), hash('sha256', $storage->get($key)))) {
                    throw new \RuntimeException('写进去再读回来的内容不一致');
                }
                // 只在这一行仍是「库里有图、没有 key」时才改，期间被删掉的不会被改回来
                $updated = RefundQr::whereKey($refundId)->whereNull('object_key')->whereNull('purged_at')
                    ->update(['object_key' => $key, 'data' => null]);
                if ($updated !== 1) {
                    $storage->delete($key);
                    continue;
                }
                $moved++;
            } catch (\Throwable $e) {
                $failed[] = $refundId;
                $this->warn("退款单 {$refundId} 没搬成：" . mb_substr($e->getMessage(), 0, 200));
                if ($key !== null) {
                    try {
                        $storage->delete($key);
                    } catch (\Throwable) {
                        // 留在桶里的孤儿对象不影响什么，库里仍是原图
                    }
                }
            }
        }

        $this->info("搬进 S3 {$moved} 张" . ($failed !== [] ? '，没搬成 ' . count($failed) . ' 张（库里原图不动，再跑一次即可）' : ''));
        if ($moved > 0 && DB::connection()->getDriverName() === 'mysql') {
            // 清空的 base64 占的空间要重建表才还给磁盘；这张表就几十行，瞬间完成
            try {
                DB::statement('OPTIMIZE TABLE v2_refund_qr');
            } catch (\Throwable $e) {
                $this->warn('OPTIMIZE TABLE 没跑成（不影响结果）：' . $e->getMessage());
            }
        }
        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    private function counts(): void
    {
        $inDb = RefundQr::available()->whereNull('object_key')->count();
        $inS3 = RefundQr::available()->whereNotNull('object_key')->count();
        $purged = RefundQr::whereNotNull('purged_at')->count();
        $this->line("收款码：数据库里 {$inDb} 张，S3 里 {$inS3} 张，已删除 {$purged} 张");
    }
}
