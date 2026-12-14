<?php

namespace App\Jobs;

use App\Jobs\Middleware\MailLaneThrottle;
use App\Models\BillingDocument;
use App\Models\CommissionWithdrawal;
use App\Models\Order;
use App\Models\RechargeOrder;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Billing\BillingArchive;
use App\Services\Billing\BillingDocumentService;
use App\Services\Mail\DeliveryMonitor;
use App\Services\Mail\MailLane;
use App\Services\MailService;
use App\Services\Notification\NotificationPreference;
use App\Services\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 收据 / 按量月度保底凭证 / 续费账单 / 提现结果 / 到期后通知邮件：payload 只带 id，到 worker 里才组装数据、渲染 PDF
 * （PDF 是二进制，塞进 payload 会让 json_encode 失败）。
 *
 * 顺序是「先记录，再投递」：收据和账单先把内容快照记入 v2_billing_document（不存 PDF 文件，下载时按快照现生成），
 * 用户随时能从面板重新下载、后台能重发；之后才尝试邮件。收据开过一次就固定，重发 / 重试都照快照发。
 * 邮件退信（地址被抑制 / 不存在）时转 Telegram 发同一份文件，两条路都走不通就只留在面板里
 * （后台「待送达文件」能看到）。临时失败和 SMTP 配置问题才重试。
 */
class SendBillingMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const KIND_RECEIPT = 'receipt';
    public const KIND_RECHARGE = 'recharge';   // 余额充值收据：id 是 v2_recharge_order 的 id
    public const KIND_PAYG_FLOOR = 'payg_floor';   // 上网按量月度保底凭证：id 是 v2_billing_document 的 id（开具在 PaygService 里已做完）
    public const KIND_INVOICE = 'invoice';
    public const KIND_WITHDRAWAL = 'withdrawal';
    public const KIND_EXPIRED = 'expired';     // 到期当天：服务已暂停
    public const KIND_WINBACK = 'winback';     // 到期后第 N 天：挽回
    public const KIND_TRAFFIC = 'traffic';     // 流量用到阈值 / 用完
    public const KIND_REFUND = 'refund';       // 自助退款：id 是 v2_refund_request 的 id，stage 是下面的 REFUND_*

    /** 退款邮件的档：已收到申请 / 退款已完成 / 未通过；cancelled 只更新凭证快照、不发信（是用户自己撤的） */
    public const REFUND_REQUESTED = 'requested';
    public const REFUND_REFUNDED = 'refunded';
    public const REFUND_REJECTED = 'rejected';
    public const REFUND_CANCELLED = 'cancelled';

    /** 各类邮件对应的通知类别：收据 / 提现结果是交易类（null，永远发），账单与到期当天归「账单」，挽回归「营销」 */
    public const CATEGORY = [
        self::KIND_RECEIPT => null,
        self::KIND_RECHARGE => null,     // 与订单收据同为交易类
        self::KIND_PAYG_FLOOR => null,   // 与收据同为交易类：钱包里的钱被扣了，用户关不掉这封
        self::KIND_WITHDRAWAL => null,
        self::KIND_REFUND => null,       // 交易类：退款进度用户关不掉
        self::KIND_INVOICE => NotificationPreference::BILLING,
        self::KIND_EXPIRED => NotificationPreference::BILLING,
        self::KIND_WINBACK => NotificationPreference::MARKETING,
        self::KIND_TRAFFIC => NotificationPreference::USAGE,
    ];

    public const RESULT_EMAIL = 'email';
    public const RESULT_TELEGRAM = 'telegram';
    public const RESULT_SKIPPED = 'skipped';   // 没发出去也不会再试：没有内容可发 / 用户被标记且没有 Telegram
    public const RESULT_RETRY = 'retry';       // 临时失败：已 release，队列稍后重试
    public const RESULT_QUEUED = 'queued';     // 已交给 Rust 投递服务：发成功记 sent、退信转 Telegram 都由 MailRelayResults 在结果回来时做

    public $tries = 3;
    public $timeout = 60;   // 首次渲染要建字体度量缓存，比普通邮件慢得多

    /** 最近一次 handle() 的结果，供日志与测试查看 */
    public ?string $result = null;

    /**
     * @param int|null $expiry 邮件对应的到期时间戳：派发到执行之间用户续了费（expired_at 变了）就作废这封邮件
     * @param bool $force 后台重发：忽略「已发过」标记（receipt_sent_at / 自动续费将覆盖）
     */
    /**
     * @param array $context 流量提醒：判定那一刻的剩余、日均、截止日、异常用量等（见 TrafficReminderService），
     *                       发信时据此核对「派发之后有没有加过流量」，并写进邮件
     */
    public function __construct(public string $kind, public int $id, public ?string $stage = null, public ?int $expiry = null, public bool $force = false, public array $context = [])
    {
        $this->onQueue(self::laneFor($kind, $force));
    }

    /**
     * 收据 / 保底凭证 / 提现结果是用户刚付完钱、刚处理完的交易回执，走交易通道；
     * 账单、到期、挽回、流量提醒是定时扫描批量派的，走批量通道。后台手动重发一律按交易类：管理员在等。
     */
    public static function laneFor(string $kind, bool $force = false): string
    {
        if ($force) {
            return MailLane::TRANSACTIONAL;
        }
        return match ($kind) {
            self::KIND_RECEIPT, self::KIND_RECHARGE, self::KIND_PAYG_FLOOR, self::KIND_WITHDRAWAL, self::KIND_REFUND => MailLane::TRANSACTIONAL,
            default => MailLane::BULK,
        };
    }

    public function middleware(): array
    {
        return [new MailLaneThrottle()];
    }

    /** 事务提交后再派发：OrderHandleJob 把 open() 包在事务里，回滚了就不该发收据。 */
    public static function dispatchReceipt(Order $order): void
    {
        self::dispatch(self::KIND_RECEIPT, (int) $order->id)->afterCommit();
    }

    /** 保底凭证已记入 v2_billing_document 之后派发；同收据，事务提交后再派发。 */
    /** 余额充值到账：开收据并发邮件（提交后再派发，入账回滚就不开）。 */
    public static function dispatchRecharge(RechargeOrder $recharge): void
    {
        self::dispatch(self::KIND_RECHARGE, (int) $recharge->id)->afterCommit();
    }

    public static function resendRecharge(RechargeOrder $recharge): void
    {
        self::dispatch(self::KIND_RECHARGE, (int) $recharge->id, null, null, true);
    }

    public static function dispatchPaygFloor(BillingDocument $doc): void
    {
        self::dispatch(self::KIND_PAYG_FLOOR, (int) $doc->id)->afterCommit();
    }

    public static function resendPaygFloor(BillingDocument $doc): void
    {
        self::dispatch(self::KIND_PAYG_FLOOR, (int) $doc->id, null, null, true);
    }

    public static function dispatchInvoice(User $user, string $stage): void
    {
        self::dispatch(self::KIND_INVOICE, (int) $user->id, $stage, (int) $user->expired_at);
    }

    /** 打款 / 驳回后派发；邮件内容到执行时再按记录当时的状态组装。 */
    public static function dispatchWithdrawal(CommissionWithdrawal $withdrawal): void
    {
        self::dispatch(self::KIND_WITHDRAWAL, (int) $withdrawal->id)->afterCommit();
    }

    /** 退款单状态变化后派发：邮件与凭证内容到执行时按退款单当时的状态组装。 */
    public static function dispatchRefund(RefundRequest $refund, string $stage): void
    {
        self::dispatch(self::KIND_REFUND, (int) $refund->id, $stage)->afterCommit();
    }

    /** 后台重发：按退款单现在的状态发对应的那一封 */
    public static function resendRefund(RefundRequest $refund): void
    {
        $stage = match ($refund->status) {
            RefundRequest::STATUS_REFUNDED => self::REFUND_REFUNDED,
            RefundRequest::STATUS_REJECTED => self::REFUND_REJECTED,
            default => self::REFUND_REQUESTED,
        };
        self::dispatch(self::KIND_REFUND, (int) $refund->id, $stage, null, true);
    }

    /** 到期后序列：第 1 档是「服务已暂停」，之后各档是挽回邮件（档号从 2 起，对应 billing_winback_days 的顺序）。 */
    public static function dispatchLifecycle(User $user, int $stage): void
    {
        self::dispatch($stage === 1 ? self::KIND_EXPIRED : self::KIND_WINBACK, (int) $user->id, (string) $stage, (int) $user->expired_at);
    }

    /**
     * 流量提醒：stage 是 BillingDocumentService::TRAFFIC_*（快用完 / 仅剩一点 / 已用完 / 单日用量异常）；
     * 去重标记由 TrafficReminderService 先打好。
     */
    public static function dispatchTraffic(User $user, string $stage, array $context = []): void
    {
        self::dispatch(self::KIND_TRAFFIC, (int) $user->id, $stage, null, false, $context);
    }

    public static function resendReceipt(Order $order): void
    {
        self::dispatch(self::KIND_RECEIPT, (int) $order->id, null, null, true);
    }

    public static function resendInvoice(User $user, BillingDocument $doc): void
    {
        self::dispatch(self::KIND_INVOICE, (int) $user->id, (string) ($doc->stage ?: BillingDocumentService::STAGE_FIRST), (int) $doc->expired_at, true);
    }

    public function handle(BillingDocumentService $docs, BillingArchive $archive): void
    {
        // mPDF 嵌中文字体时峰值 ~40MB，生产 memory_limit=128M 够用；只在被压得更低时抬一下
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < 128 * 1024 * 1024) {
            ini_set('memory_limit', '128M');
        }
        $this->result = BillingDocumentService::withLocale(fn () => match ($this->kind) {
            self::KIND_RECEIPT => $this->sendReceipt($docs, $archive),
            self::KIND_RECHARGE => $this->sendRecharge($docs, $archive),
            self::KIND_PAYG_FLOOR => $this->sendPaygFloor($docs, $archive),
            self::KIND_WITHDRAWAL => $this->sendWithdrawal($docs),
            self::KIND_REFUND => $this->sendRefund($docs, $archive),
            self::KIND_EXPIRED => $this->sendExpired($docs),
            self::KIND_WINBACK => $this->sendWinback($docs),
            self::KIND_TRAFFIC => $this->sendTraffic($docs),
            default => $this->sendInvoice($docs, $archive),
        }) ?? self::RESULT_SKIPPED;
        if ($this->result === self::RESULT_RETRY) {
            $this->release(30);   // 与 SendEmailJob 一致：临时失败触发重试，退信不重试
        }
    }

    private function sendReceipt(BillingDocumentService $docs, BillingArchive $archive): ?string
    {
        $order = Order::find($this->id);
        if (!$order || (int) $order->status !== Order::STATUS_COMPLETED) {
            return null;
        }
        if ($order->receipt_sent_at && !$this->force) {
            return null;
        }
        $doc = BillingDocument::where('order_id', $order->id)->where('kind', BillingDocument::KIND_RECEIPT)->first();
        if ($doc) {
            // 已经开过（后台重发 / 队列重试）：照开具时的快照原样再发，不按订单现状重开一张
            $data = $archive->data($doc, $docs);
        } else {
            $data = $docs->receipt($order);
            if ($data !== null) {
                $doc = $archive->storeReceipt($order, $data);   // 先记下：邮件发不出去用户也能在面板下载
            }
        }
        if ($data === null) {
            return null;   // 0 元单 / 用户没邮箱：没有收据可开
        }
        $user = $order->user;
        $pdf = BillingDocumentService::withLocale(fn () => $docs->pdf($data), $doc->locale ?: null);
        $result = $this->notify($user, $data, 'billing.mail.receipt', $pdf, $doc, $docs, $archive);
        // 交给投递服务也算「处理过」：之后重复派发 / 后台误触不会再排一封；真的退信了 MailRelayResults 会转 Telegram
        if ($result === self::RESULT_EMAIL || $result === self::RESULT_TELEGRAM || $result === self::RESULT_QUEUED) {
            DB::table('v2_order')->where('id', $order->id)->update(['receipt_sent_at' => time()]);
        }
        return $result;
    }

    /**
     * 余额充值收据：与订单收据同一套（先存档案再发），已投递过的不再发，后台重发 force 除外。
     */
    private function sendRecharge(BillingDocumentService $docs, BillingArchive $archive): ?string
    {
        $recharge = RechargeOrder::find($this->id);
        if (!$recharge || (int) $recharge->status !== RechargeOrder::STATUS_COMPLETED) {
            return null;
        }
        $doc = BillingDocument::where('recharge_id', $recharge->id)->first();
        if ($doc && $doc->sent_at && !$this->force) {
            return null;
        }
        if ($doc) {
            $data = $archive->data($doc, $docs);
        } else {
            $data = $docs->rechargeReceipt($recharge);
            if ($data !== null) {
                $doc = $archive->storeRecharge($recharge, $data);
            }
        }
        if ($data === null || !$doc) {
            return null;
        }
        $user = User::find($recharge->user_id);
        if (!$user) {
            return null;
        }
        $pdf = BillingDocumentService::withLocale(fn () => $docs->pdf($data), $doc->locale ?: null);
        return $this->notify($user, $data, 'billing.mail.receipt', $pdf, $doc, $docs, $archive);
    }

    /**
     * 按量月度保底凭证：照开具时的快照发（开具在 PaygService::settleFloor 提交之后已经做完），
     * 已投递过的不再发（重试 / 重复派发），后台重发 force 除外。
     */
    private function sendPaygFloor(BillingDocumentService $docs, BillingArchive $archive): ?string
    {
        $doc = BillingDocument::find($this->id);
        if (!$doc || !$doc->isPaygFloor() || ($doc->sent_at && !$this->force)) {
            return null;
        }
        $user = User::find($doc->user_id);
        $data = $user ? $archive->data($doc, $docs) : null;
        if ($data === null) {
            return null;
        }
        $pdf = BillingDocumentService::withLocale(fn () => $docs->pdf($data), $doc->locale ?: null);
        return $this->notify($user, $data, 'billing.mail.payg_floor', $pdf, $doc, $docs, $archive);
    }

    private function sendInvoice(BillingDocumentService $docs, BillingArchive $archive): ?string
    {
        $user = User::find($this->id);
        if (!$user || !$user->email || $user->banned || !$user->remind_expire || !$user->plan_id) {
            return null;
        }
        $expiredAt = (int) $user->expired_at;
        if ($expiredAt <= time() || ($this->expiry !== null && $expiredAt !== $this->expiry)) {
            return null;   // 已过期，或派发后已续费：这张账单作废
        }
        $stage = (string) ($this->stage ?: BillingDocumentService::STAGE_FIRST);
        $data = $docs->invoice($user, $stage);
        // 24 小时档且自动续费马上会扣款（每小时跑一次）：收据随后就到，这封提醒只是噪音
        if ($stage === BillingDocumentService::STAGE_FINAL && $data['auto_covered'] && !$this->force) {
            return null;
        }
        $pdf = null;
        $doc = null;
        if ($data['has_pdf']) {
            // 先记录再渲染：免登录付款链接要用这条记录的 id 签名，正文和 PDF 都从存好的快照出
            $doc = $archive->storeInvoice($user, $stage, $data);
            $data = $archive->data($doc, $docs) ?? $data;
            $pdf = $docs->pdf($data);
        }
        return $this->notify($user, $data, 'billing.mail.invoice', $pdf, $doc, $docs, $archive);
    }

    private function sendWithdrawal(BillingDocumentService $docs): ?string
    {
        $withdrawal = CommissionWithdrawal::find($this->id);
        $data = $withdrawal ? $docs->withdrawal($withdrawal) : null;
        if ($data === null) {
            return null;   // 记录没了 / 还在待处理 / 用户自己取消的：没有邮件可发
        }
        $user = User::find($withdrawal->user_id);
        if (!$user) {
            return null;
        }
        return $this->notify($user, $data, 'billing.mail.withdrawal', null, null, $docs, null);
    }

    /**
     * 退款通知：先按退款单现在的状态重存凭证快照（面板里下载到的永远是最新状态的那份），再发这一档的邮件。
     * 派发到执行之间状态又变了的不发：「已收到申请」排到时单子已经处理完，那封就过时了，后面那一档会自己发。
     */
    private function sendRefund(BillingDocumentService $docs, BillingArchive $archive): ?string
    {
        $refund = RefundRequest::find($this->id);
        $user = $refund ? User::find($refund->user_id) : null;
        if (!$refund || !$user) {
            return null;
        }
        $data = $docs->refund($refund);
        if ($data === null) {
            return null;   // 用户没邮箱：没有凭证可开
        }
        $doc = $archive->storeRefund($refund, $data);
        $current = match ($refund->status) {
            RefundRequest::STATUS_REFUNDED => self::REFUND_REFUNDED,
            RefundRequest::STATUS_REJECTED => self::REFUND_REJECTED,
            RefundRequest::STATUS_CANCELLED => self::REFUND_CANCELLED,
            default => self::REFUND_REQUESTED,
        };
        if ($current === self::REFUND_CANCELLED || (string) $this->stage !== $current) {
            return null;
        }
        $data = $archive->data($doc, $docs) ?? $data;
        $pdf = !empty($data['has_pdf'])
            ? BillingDocumentService::withLocale(fn () => $docs->pdf($data), $doc->locale ?: null)
            : null;
        return $this->notify($user, $data, 'billing.mail.refund', $pdf, $doc, $docs, $archive);
    }

    private function sendExpired(BillingDocumentService $docs): ?string
    {
        $user = $this->lifecycleUser();
        if ($user === null) {
            return null;
        }
        return $this->notify($user, $docs->expired($user), 'billing.mail.expired', null, null, $docs, null);
    }

    private function sendWinback(BillingDocumentService $docs): ?string
    {
        $user = $this->lifecycleUser();
        if ($user === null) {
            return null;
        }
        return $this->notify($user, $docs->winback($user, (int) $this->stage), 'billing.mail.winback', null, null, $docs, null);
    }

    /**
     * 流量提醒：执行时再核一遍（派发到执行之间流量重置、续费、加购了就不发）。
     *   已用完：现在确实已用 ≥ 总量；
     *   快用完 / 仅剩一点：还没用完，且剩余没有比判定时多（多了 = 加过流量，那一刻的判断已经不成立）；
     *   这两条不成立、但判定时顺带发现了异常用量的，改发单独的异常提醒，不把那件事丢掉；
     *   单日用量异常：只要账号还有效就发。
     * 不管收据 / 账单邮件开没开都用这套模板（原来关掉时会退回一个写死「已使用 80%」的老模板）。
     */
    private function sendTraffic(BillingDocumentService $docs): ?string
    {
        $user = User::find($this->id);
        // 只发给套餐有效的用户：派发后到期了也不再发
        if (!$user || !$user->email || !$user->isActive() || !$user->remind_traffic || (int) $user->transfer_enable <= 0) {
            return null;
        }
        if (!NotificationPreference::allows($user, self::CATEGORY[self::KIND_TRAFFIC])) {
            return null;
        }
        $context = $this->context;
        $total = (int) $user->transfer_enable;
        $used = (int) $user->u + (int) $user->d;
        $stage = in_array($this->stage, BillingDocumentService::TRAFFIC_STAGES, true) ? $this->stage : BillingDocumentService::TRAFFIC_WARN;

        $still = match ($stage) {
            BillingDocumentService::TRAFFIC_EXHAUSTED => $used >= $total,
            BillingDocumentService::TRAFFIC_ANOMALY => isset($context['today_bytes'], $context['baseline']),
            // 升级前派发的老任务没有 context：按原来的口径，仍 ≥ 预警阈值才发
            default => $used < $total && (isset($context['remaining'])
                ? $total - $used <= (int) $context['remaining']
                : $used * 100 / $total >= BillingDocumentService::trafficWarnPercent()),
        };
        if (!$still) {
            if ($stage === BillingDocumentService::TRAFFIC_ANOMALY || empty($context['anomaly']) || !isset($context['today_bytes'], $context['baseline'])) {
                return null;
            }
            $stage = BillingDocumentService::TRAFFIC_ANOMALY;
        }
        return $this->notify($user, $docs->traffic($user, $stage, $context), 'billing.mail.traffic', null, null, $docs, null);
    }

    /**
     * 到期后邮件的收件人：派发后续了费（expired_at 变了或又在未来）、封禁、关了这一类通知的都不发
     * （「服务已暂停」跟账单类 remind_expire，挽回跟「营销与活动」）。
     */
    private function lifecycleUser(): ?User
    {
        $user = User::find($this->id);
        if (!$user || !$user->email || $user->banned || !$user->plan_id) {
            return null;
        }
        if (!NotificationPreference::allows($user, self::CATEGORY[$this->kind] ?? null)) {
            return null;
        }
        $expiredAt = (int) $user->expired_at;
        if ($expiredAt <= 0 || $expiredAt > time() || ($this->expiry !== null && $expiredAt !== $this->expiry)) {
            return null;
        }
        return $user;
    }

    /**
     * 投递：没被标记的先走邮件；成功记 sent；临时失败 / 配置问题交给队列重试（配置问题重试用完进 failed_jobs）；
     * 退信（这一次就被标记）、本来就被标记的、或最后一次重试仍是临时失败的转 Telegram；都不行就只留在面板。
     */
    private function notify(User $user, array $data, string $view, ?string $pdf, ?BillingDocument $doc, BillingDocumentService $docs, ?BillingArchive $archive): string
    {
        // 收件人永远是用户现在的邮箱：重发旧收据时快照里的「账单寄往」可能是改之前的地址
        $email = (string) ($user->email ?: ($data['bill_to']['email'] ?? ''));
        $attachments = $pdf !== null
            ? [['name' => $docs->attachmentName($data), 'data' => $pdf, 'mime' => 'application/pdf']]
            : [];
        // 用户关掉了这一类通知：邮件、Telegram 都不发（后台重发 force 也尊重），文件照样留在面板
        $category = self::CATEGORY[$this->kind] ?? null;
        if (!NotificationPreference::allows($user, $category)) {
            return self::RESULT_SKIPPED;
        }
        if (!DeliveryMonitor::suppressed($user)) {
            $log = MailService::deliver($email, (string) $data['subject'], $view, $data, $attachments, (int) $user->id, $category,
                MailLane::normalize($this->queue ?? self::laneFor($this->kind, $this->force)), ['billing' => $this->relayMeta($user, $data, $pdf, $doc)]);
            if (!empty($log['queued'])) {
                return self::RESULT_QUEUED;
            }
            if (!$log['error']) {
                if ($doc && $archive) {
                    $archive->markSent($doc, BillingDocument::CHANNEL_EMAIL);
                }
                return self::RESULT_EMAIL;
            }
            // 配置问题（我们自己的 SMTP 坏了）每次都交给队列：用完重试次数会留在 failed_jobs，修好 SMTP 后能整批重跑
            if ($log['category'] === DeliveryMonitor::CONFIG
                || (DeliveryMonitor::isRetryable($log['category']) && $this->attempts() < $this->tries)) {
                return self::RESULT_RETRY;
            }
            // 退信：DeliveryMonitor 已把用户标记为暂停投递，下面改走 Telegram。
            // 最后一次重试仍是临时失败也走这里：再 release 就是 MaxAttemptsExceeded，这封信会直接丢掉，
            // 扫描标记已经打过，之后也不会补发
        }
        if ($this->telegram($user, $data, $pdf, $docs)) {
            if ($doc && $archive) {
                $archive->markSent($doc, BillingDocument::CHANNEL_TELEGRAM);
            }
            return self::RESULT_TELEGRAM;
        }
        Log::info('[billing] 邮件未能送达且无 Telegram，文件仅留在面板', ['user_id' => $user->id, 'kind' => $this->kind, 'document_id' => $doc?->id]);
        return self::RESULT_SKIPPED;
    }

    /**
     * 交给投递服务时随信带走的东西：结果回来时 MailRelayResults 用它记 sent、或退信时转 Telegram。
     * PDF 不带（太大），转 Telegram 时按 doc_id 从存档重新生成；没有存档的（到期 / 挽回 / 流量提醒）只发文字。
     */
    private function relayMeta(User $user, array $data, ?string $pdf, ?BillingDocument $doc): array
    {
        return [
            'kind' => $this->kind,
            'user_id' => (int) $user->id,
            'doc_id' => $doc?->id,
            'pdf' => $pdf !== null && $doc !== null,
            'tg' => ['subject' => (string) ($data['subject'] ?? ''), 'intro' => (string) ($data['intro'] ?? ''), 'cta_url' => (string) ($data['cta_url'] ?? '')],
        ];
    }

    /** Telegram 兜底：有 PDF 就发文件（caption 带主题与入口），没有就发文字。失败只记日志，不抛出。 */
    private function telegram(User $user, array $data, ?string $pdf, BillingDocumentService $docs): bool
    {
        return self::telegramFallback($user, $data, $pdf, $docs, $this->kind);
    }

    public static function telegramFallback(User $user, array $data, ?string $pdf, BillingDocumentService $docs, string $kind): bool
    {
        if (!(int) admin_setting('telegram_bot_enable', 0) || !$user->telegram_id) {
            return false;
        }
        $intro = trim(html_entity_decode(strip_tags((string) ($data['intro'] ?? '')), ENT_QUOTES, 'UTF-8'));
        $text = trim((string) $data['subject'] . "\n\n" . $intro . "\n\n" . (string) ($data['cta_url'] ?? ''));
        try {
            $telegram = app(TelegramService::class);
            if ($pdf !== null) {
                $telegram->sendDocument((int) $user->telegram_id, $pdf, $docs->attachmentName($data), $text);
            } else {
                $telegram->sendMessage((int) $user->telegram_id, $text);
            }
            return true;
        } catch (\Throwable $e) {
            Log::warning('[billing] Telegram 兜底发送失败', ['user_id' => $user->id, 'kind' => $kind, 'error' => $e->getMessage()]);
            return false;
        }
    }

    private static function bytes(string $ini): int
    {
        if ($ini === '' || $ini === '-1') return 0;
        $unit = strtolower(substr($ini, -1));
        $n = (int) $ini;
        return match ($unit) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    }
}
