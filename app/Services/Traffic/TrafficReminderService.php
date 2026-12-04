<?php

namespace App\Services\Traffic;

use App\Jobs\SendBillingMailJob;
use App\Models\Plan;
use App\Models\StatUser;
use App\Models\User;
use App\Services\Billing\BillingDocumentService;
use App\Services\Payg\PaygConfig;
use App\Services\Payg\PaygService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

/**
 * 流量提醒：谁该收、收哪一封、怎么不重复。
 *
 * 触发：节点每次上报流量（TrafficFetchJob）把这批用户放进 Redis 集合 traffic:remind_pending，
 * traffic:remind 每 5 分钟取出来判一遍，所以从用量到线到邮件发出最多十来分钟（原来是每天 11:30 扫一次）。
 * 每天 11:00 以后另外把最近一天有过流量的人整体再判一遍，防 Redis 重启丢了集合。
 *
 * 去重（v2_user）：
 *   traffic_notified_level      本周期已发到的档位 0 / 1 快用完 / 2 仅剩一点 / 3 已用完，只升不降；
 *   traffic_notified_remaining  发上一封（或上次重新武装）时的剩余字节。剩余比它多了 = 流量重置、
 *                               续费、加购或后台加了流量 → 重新武装：档位降到「现在该在的档」和原档里较低的那个，
 *                               不补发，之后再往上走才发（刚加购的人不会马上收到一封「快用完」）；
 *                               只看剩余有没有变多，不看速度，速度忽高忽低不会让同一周期反复收到同一封。
 *   traffic_anomaly_notified_at 上次单日用量异常提醒的时间，冷却期内不再发。
 * 都是先条件更新打标记再派发，两个进程同时跑也只会有一个发出去。
 */
class TrafficReminderService
{
    public const PENDING_KEY = 'traffic:remind_pending';
    /** 每次最多处理多少人（每批 500，一次跑不完的留给下一次） */
    public const MAX_PER_RUN = 20000;
    private const CHUNK = 500;

    private TrafficReminderPolicy $policy;
    private ?bool $columnsReady = null;
    /** @var array<int, Plan|null> */
    private array $plans = [];

    public function __construct(
        private ?TrafficReminderSettings $settings = null,
        private ?PaygConfig $payg = null,
    ) {
        $this->settings ??= TrafficReminderSettings::fromSettings();
        $this->policy = new TrafficReminderPolicy($this->settings);
    }

    /** 后台关掉了提醒邮件（remind_mail_enable）就什么都不做，和每天的到期提醒同一个开关 */
    public static function enabled(): bool
    {
        return (bool) admin_setting('remind_mail_enable', false);
    }

    /**
     * 处理最近上报过流量的用户。
     *
     * @return array{checked: int, warn: int, low: int, exhausted: int, anomaly: int, rearmed: int}
     */
    public function runPending(?int $now = null): array
    {
        $now ??= time();
        $stats = self::emptyStats();
        if (!$this->columnsReady()) {
            return $stats;   // 迁移还没跑：集合留着，等迁移跑完再处理
        }
        $taken = 0;
        while ($taken < self::MAX_PER_RUN) {
            try {
                $ids = Redis::spop(self::PENDING_KEY, self::CHUNK);
            } catch (\Throwable $e) {
                Log::warning('[traffic-remind] 读待检集合失败', ['error' => $e->getMessage()]);
                break;
            }
            $ids = array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));
            if ($ids === []) {
                break;
            }
            $taken += count($ids);
            $this->evaluate($this->eligible()->whereIn('id', $ids)->get(), $now, $stats);
        }
        return $stats;
    }

    /**
     * 兜底：每天一次把最近一天有过流量的人都判一遍（Redis 丢了集合、后台改了流量等不经过上报的变化）。
     * $force 跳过「今天已经扫过」的检查。
     */
    public function sweep(?int $now = null, bool $force = false): ?array
    {
        $now ??= time();
        if (!$force && !Cache::add('traffic:remind:sweep:' . date('Ymd', $now), 1, 2 * 86400)) {
            return null;
        }
        $stats = self::emptyStats();
        if (!$this->columnsReady()) {
            return $stats;
        }
        $this->eligible()
            ->where('t', '>=', $now - 86400)
            ->chunkById(self::CHUNK, function (Collection $users) use ($now, &$stats) {
                $this->evaluate($users, $now, $stats);
            });
        return $stats;
    }

    /** 有资格收流量提醒的人：开着流量提醒、没封号、有邮箱、有套餐且没过期、有流量额度 */
    private function eligible()
    {
        $now = time();
        $columns = ['id', 'email', 'plan_id', 'u', 'd', 'transfer_enable', 'expired_at', 'next_reset_at', 't',
            'remind_traffic', 'banned', 'balance', 'payg_auto_topup', 'traffic_notified_level'];
        if ($this->columnsReady()) {
            array_push($columns, 'traffic_notified_remaining', 'traffic_anomaly_notified_at');
        }
        return User::query()
            ->select($columns)
            ->where('remind_traffic', true)
            ->where('banned', false)
            ->whereNotNull('email')
            ->whereNotNull('plan_id')
            ->where('transfer_enable', '>', 0)
            ->where(fn ($q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', $now));
    }

    /**
     * 判一批用户，该发的打标记并派发邮件。
     *
     * @param iterable<User> $users
     */
    public function evaluate(iterable $users, int $now, array &$stats): void
    {
        $users = $users instanceof Collection ? $users : collect($users);
        if ($users->isEmpty() || !$this->columnsReady()) {
            return;
        }
        $todayStart = (int) strtotime(date('Y-m-d', $now));
        $days = [];
        for ($i = 0; $i < $this->settings->windowDays; $i++) {
            $days[] = (int) strtotime("-{$i} day", $todayStart);
        }
        $history = $this->history($users->pluck('id')->all(), $days);

        foreach ($users as $user) {
            $stats['checked']++;
            try {
                $this->evaluateOne($user, $now, $todayStart, $history[(int) $user->id] ?? [], $stats);
            } catch (\Throwable $e) {
                Log::error('[traffic-remind] 判定失败', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @param array<int, int> $history */
    private function evaluateOne(User $user, int $now, int $todayStart, array $history, array &$stats): void
    {
        $used = (int) $user->u + (int) $user->d;
        $total = (int) $user->transfer_enable;
        $remaining = $total - $used;
        [$kind, $periodEnd] = $this->kindOf($user, $now);

        $decision = $this->policy->decide([
            'kind' => $kind,
            'used' => $used,
            'total' => $total,
            'now' => $now,
            'today_start' => $todayStart,
            'period_end' => $periodEnd,
            'history' => $history,
            'covered' => $kind === TrafficReminderPolicy::KIND_WALLET && $this->autoTopupCovers($user),
            'anomaly_last_at' => $user->traffic_anomaly_notified_at !== null ? (int) $user->traffic_anomaly_notified_at : null,
        ]);
        $stage = $decision['stage'];

        // 重新武装：剩余比上次提醒时多了（重置 / 续费 / 加购 / 后台加流量）
        $level = (int) ($user->traffic_notified_level ?? 0);
        if ($level > 0) {
            $snapshot = $user->traffic_notified_remaining;
            $refilled = $snapshot !== null
                ? $remaining > (int) $snapshot
                : $total > 0 && $used * 100 / $total < $this->settings->warnPercent;
            if ($refilled) {
                $newLevel = min($stage, $level);
                $changed = User::where('id', $user->id)
                    ->where('traffic_notified_level', $level)
                    ->update(['traffic_notified_level' => $newLevel, 'traffic_notified_remaining' => $remaining]);
                if ($changed > 0) {
                    $level = $newLevel;
                    $stats['rearmed']++;
                }
            }
        }

        $sendStage = $stage > $level && $this->markStage($user, $stage, $remaining, $now) ? $stage : null;
        $sendAnomaly = $decision['anomaly'] && $this->markAnomaly($user, $now);
        if ($sendStage === null && !$sendAnomaly) {
            return;
        }

        $context = [
            'remaining' => $remaining,
            'rate' => $decision['rate'] !== null ? (int) round($decision['rate']) : null,
            'runout_days' => $decision['runout_days'],
            'period_end' => $decision['period_end'],
            'forecast' => $decision['forecast'],
            'anomaly' => $sendAnomaly,
            'today_bytes' => $decision['today_bytes'],
            'baseline' => $decision['baseline'] !== null ? (int) round($decision['baseline']) : null,
            'kind' => $kind,
        ];
        // 同时该发档位提醒和异常提醒：并成一封（档位那封里带一段异常说明）
        SendBillingMailJob::dispatchTraffic($user, $sendStage !== null ? self::stageName($sendStage) : BillingDocumentService::TRAFFIC_ANOMALY, $context);
        if ($sendStage !== null) {
            $stats[self::stageName($sendStage)]++;
        }
        if ($sendAnomaly) {
            $stats['anomaly']++;
        }
    }

    public static function stageName(int $stage): string
    {
        return match ($stage) {
            TrafficReminderPolicy::EXHAUSTED => BillingDocumentService::TRAFFIC_EXHAUSTED,
            TrafficReminderPolicy::LOW => BillingDocumentService::TRAFFIC_LOW,
            default => BillingDocumentService::TRAFFIC_WARN,
        };
    }

    /**
     * 套餐类型和截止日：按量钱包 / 有重置或到期日的（能预测）/ 都没有的一次性套餐。
     *
     * @return array{0: string, 1: ?int}
     */
    public function kindOf(User $user, int $now): array
    {
        if (PaygService::isWallet($user, $this->paygConfig())) {
            return [TrafficReminderPolicy::KIND_WALLET, null];
        }
        $ends = array_filter([
            $user->next_reset_at !== null ? (int) $user->next_reset_at : null,
            $user->expired_at !== null ? (int) $user->expired_at : null,
        ], fn ($t) => $t !== null && $t > $now);
        return $ends === []
            ? [TrafficReminderPolicy::KIND_ONETIME, null]
            : [TrafficReminderPolicy::KIND_PERIODIC, min($ends)];
    }

    /** 按量钱包会自动补上：站点和用户都开了自动补充、账户余额够补一份 */
    private function autoTopupCovers(User $user): bool
    {
        $config = $this->paygConfig();
        if (!$config->autoTopupEnable || !$user->payg_auto_topup) {
            return false;
        }
        $id = (int) $user->plan_id;
        if (!array_key_exists($id, $this->plans)) {
            $this->plans[$id] = Plan::find($id);
        }
        $plan = $this->plans[$id];
        $amount = $plan ? PaygConfig::baseAmount($plan) : 0;
        return $amount > 0 && (int) ($user->balance ?? 0) >= $amount;
    }

    private function paygConfig(): PaygConfig
    {
        return $this->payg ??= PaygConfig::fromSettings();
    }

    /** 先打标记再派发：只有档位比它低的时候才改得到 */
    private function markStage(User $user, int $stage, int $remaining, int $now): bool
    {
        return User::where('id', $user->id)
            ->where(fn ($q) => $q->whereNull('traffic_notified_level')->orWhere('traffic_notified_level', '<', $stage))
            ->update([
                'traffic_notified_level' => $stage,
                'traffic_notified_at' => $now,
                'traffic_notified_remaining' => $remaining,
            ]) > 0;
    }

    private function markAnomaly(User $user, int $now): bool
    {
        $since = $now - $this->settings->anomalyCooldownDays * 86400;
        return User::where('id', $user->id)
            ->where(fn ($q) => $q->whereNull('traffic_anomaly_notified_at')->orWhere('traffic_anomaly_notified_at', '<', $since))
            ->update(['traffic_anomaly_notified_at' => $now]) > 0;
    }

    /**
     * 每人每天的用量（已按倍率），只看日统计。
     *
     * @param list<int> $userIds
     * @param list<int> $days
     * @return array<int, array<int, int>> user_id => [当天 0 点 => 字节]
     */
    public function history(array $userIds, array $days): array
    {
        if ($userIds === [] || $days === []) {
            return [];
        }
        $out = [];
        StatUser::query()
            ->where('record_type', 'd')
            ->whereIn('record_at', $days)
            ->whereIn('user_id', $userIds)
            ->groupBy('user_id', 'record_at')
            ->selectRaw('user_id, record_at, SUM(u + d) AS bytes')
            ->get()
            ->each(function ($row) use (&$out) {
                $out[(int) $row->user_id][(int) $row->record_at] = (int) $row->bytes;
            });
        return $out;
    }

    private function columnsReady(): bool
    {
        return $this->columnsReady ??= Schema::hasColumn('v2_user', 'traffic_notified_remaining')
            && Schema::hasColumn('v2_user', 'traffic_anomaly_notified_at');
    }

    private static function emptyStats(): array
    {
        return ['checked' => 0, 'warn' => 0, 'low' => 0, 'exhausted' => 0, 'anomaly' => 0, 'rearmed' => 0];
    }
}
