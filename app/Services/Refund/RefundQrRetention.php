<?php

namespace App\Services\Refund;

use App\Models\RefundQr;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * 收款码什么时候删（refund:prune-qr 每天跑；账号注销时 AccountDeletionService 也会立刻调一次）。
 *
 * 收款码只是让支付商在原路退不回时按码转账用的，退款结束就没用了，留着只会多一份个人收款信息。
 * 还在走流程的（待处理 / 处理中）一律不动；结束的按下面删：
 *
 *   用户撤销（cancelled）            立刻删：冷静期里撤销的从没交给支付商
 *   已退款 / 已拒绝                  结束（resolved_at）满 config('refund.qr.retention_days') 天删，
 *                                   留这几天给支付商对账、给管理员「撤回拒绝」后重新发卡片
 *   账号已注销或已删除、退款单已不在   立刻删
 */
final class RefundQrRetention
{
    public static function retentionDays(): int
    {
        return max(0, (int) config('refund.qr.retention_days', 30));
    }

    /**
     * 现在到期该删的收款码（只含图还在的）
     *
     * @return Builder<RefundQr>
     */
    public static function due(int $now): Builder
    {
        $cutoff = $now - self::retentionDays() * 86400;
        return RefundQr::query()
            ->select('v2_refund_qr.*')
            ->whereNull('v2_refund_qr.purged_at')
            ->leftJoin('v2_refund_request as r', 'r.id', '=', 'v2_refund_qr.refund_id')
            ->leftJoin('v2_user as u', 'u.id', '=', 'r.user_id')
            ->where(function ($q) use ($cutoff) {
                $q->whereNull('r.id')
                    ->orWhere('r.status', RefundRequest::STATUS_CANCELLED)
                    ->orWhere(function ($q) use ($cutoff) {
                        $q->whereIn('r.status', [RefundRequest::STATUS_REFUNDED, RefundRequest::STATUS_REJECTED])
                            ->where(function ($q) use ($cutoff) {
                                $q->where('r.resolved_at', '<=', $cutoff)
                                    ->orWhereNull('u.id')
                                    ->orWhereNotNull('u.account_deleted_at');
                            });
                    });
            });
    }

    /**
     * @return array{purged:int, failed:int}
     */
    public static function prune(int $now, bool $dryRun = false, ?RefundQrStorage $storage = null): array
    {
        $storage ??= RefundQrStorage::make();
        $purged = 0;
        $failed = 0;
        foreach (self::due($now)->orderBy('v2_refund_qr.refund_id')->get() as $qr) {
            if ($dryRun) {
                $purged++;
                continue;
            }
            if (self::purgeOne($qr, $now, $storage)) {
                $purged++;
            } else {
                $failed++;
            }
        }
        return ['purged' => $purged, 'failed' => $failed];
    }

    /**
     * 账号注销后立刻删掉这个用户已结束退款的收款码。删不掉的（桶暂时连不上）留给每天的 refund:prune-qr。
     */
    public static function purgeForUser(int $userId, int $now, ?RefundQrStorage $storage = null): int
    {
        $storage ??= RefundQrStorage::make();
        $refundIds = RefundRequest::where('user_id', $userId)
            ->whereNotIn('status', RefundRequest::OPEN)
            ->pluck('id');
        if ($refundIds->isEmpty()) {
            return 0;
        }
        $purged = 0;
        foreach (RefundQr::whereIn('refund_id', $refundIds)->available()->get() as $qr) {
            if (self::purgeOne($qr, $now, $storage)) {
                $purged++;
            }
        }
        return $purged;
    }

    private static function purgeOne(RefundQr $qr, int $now, RefundQrStorage $storage): bool
    {
        try {
            $qr->purge($now, $storage);
            return true;
        } catch (\Throwable $e) {
            Log::warning('[refund-qr] 删收款码失败，下次再删', ['refund_id' => $qr->refund_id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            return false;
        }
    }
}
