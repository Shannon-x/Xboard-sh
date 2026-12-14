<?php

namespace App\Console\Commands;

use App\Jobs\SendBillingMailJob;
use App\Models\BillingDocument;
use App\Models\RechargeOrder;
use App\Services\Billing\BillingArchive;
use App\Services\Billing\BillingDocumentService;
use Illuminate\Console\Command;

/**
 * 给已到账、还没有收据的余额充值单补开收据（充值收据上线前付的单）。
 * 默认只存进「账单与收据」，用户在面板里就能下载；加 --mail 才同时发邮件。
 */
class RechargeReceipts extends Command
{
    protected $signature = 'billing:recharge-receipts
        {--id=* : 只处理这些充值单（id 或单号）}
        {--since= : 只处理这个时间之后到账的（如 2026-12-01）}
        {--mail : 同时发收据邮件}
        {--dry-run : 只列出会开的单，不写入}';

    protected $description = '给已到账的余额充值单补开收据';

    public function handle(BillingDocumentService $docs, BillingArchive $archive): int
    {
        $query = RechargeOrder::where('status', RechargeOrder::STATUS_COMPLETED)
            ->whereNotIn('id', BillingDocument::whereNotNull('recharge_id')->select('recharge_id'))
            ->orderBy('id');
        $ids = array_filter((array) $this->option('id'));
        if ($ids) {
            $query->where(fn ($q) => $q->whereIn('id', array_filter($ids, 'ctype_digit'))->orWhereIn('trade_no', $ids));
        }
        if ($since = $this->option('since')) {
            $ts = strtotime((string) $since);
            if ($ts === false) {
                $this->error('--since 时间格式不对');
                return self::FAILURE;
            }
            $query->where('paid_at', '>=', $ts);
        }

        $made = 0;
        $skipped = 0;
        foreach ($query->cursor() as $recharge) {
            if ($this->option('dry-run')) {
                $this->line("{$recharge->id}\t{$recharge->trade_no}\t" . number_format(((int) $recharge->pay_amount) / 100, 2));
                $made++;
                continue;
            }
            if ($this->option('mail')) {
                SendBillingMailJob::dispatchRecharge($recharge);
                $made++;
                continue;
            }
            $data = BillingDocumentService::withLocale(fn () => $docs->rechargeReceipt($recharge));
            if ($data === null) {
                $skipped++;
                continue;
            }
            $doc = $archive->storeRecharge($recharge, $data);
            $this->line("{$recharge->trade_no}\t{$doc->doc_no}");
            $made++;
        }
        $this->info(($this->option('dry-run') ? '会开' : '已处理') . " {$made} 张，跳过 {$skipped} 张（用户没邮箱或实付为 0）");
        return self::SUCCESS;
    }
}
