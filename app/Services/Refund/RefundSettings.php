<?php

namespace App\Services\Refund;

use App\Models\Order;

/**
 * 自助退款的设置快照（全部存于 v2_settings，后台「退款」页和机器人 /settings 都改这里）。
 *
 * 功能默认关闭：流量阈值没想好之前合并上线不影响任何用户。只有这次更新部署之后开通的订单能自助退款
 * （开通快照与开关无关、部署起就在记；更早的订单没有快照，见 OrderOpenRecorder）。
 */
final class RefundSettings
{
    public const DEFAULT_WINDOW_HOURS = 48;
    /** 流量上限的封顶（MB）。上限 = 这张订单买的流量 × 比例，但不超过封顶 */
    public const DEFAULT_TRAFFIC_LIMIT_MB = 51200; // 50 GB
    /** 流量上限占这张订单所购流量的百分比；0 = 不按比例，一律用封顶 */
    public const DEFAULT_TRAFFIC_PERCENT = 10;
    public const DEFAULT_REMIND_HOURS = 6;
    /** 冷静期：用户提交后多少分钟内可以自己撤销，期间申请不发到群里。0 = 提交即发、不能撤销 */
    public const DEFAULT_CANCEL_MINUTES = 10;
    public const DEFAULT_POLL_SECONDS = 5;
    /**
     * 退款次数按多少天滚动计算：最近这么多天里（按退款申请的提交时间）已退款的单数到了 refund_max_per_user 就不能再退。
     * 默认 30 天、每次 1 单，即距上一次退款满 30 天才能再退。0 = 不按天数，终身累计（改之前的规则）
     */
    public const DEFAULT_QUOTA_DAYS = 30;

    /**
     * 「订单类型」设置里能选的类型：新购、续费（后台页面是一个「含续费」勾选框，存的就是这两个）。
     * 套餐变更另有开关 refund_upgrade（见 $upgrade）：它退的是这次变更实付的差价，账户回到变更前的旧套餐，
     * 被折抵掉的旧订单改回已完成。单独一个键，后台旧页面保存「订单类型」时不会把它冲掉。
     * 流量重置 / 流量加购牵涉叠加，不支持自助退款。
     */
    public const ALLOWED_TYPES = [Order::TYPE_NEW_PURCHASE, Order::TYPE_RENEWAL];

    /** 开通时要记快照的订单类型：设置里能打开的全部（套餐变更关着也照记，打开后部署之后的单就能退） */
    public const RECORDED_TYPES = [Order::TYPE_NEW_PURCHASE, Order::TYPE_RENEWAL, Order::TYPE_UPGRADE];

    /** 后台 / 机器人可以写的键 → 校验规则 */
    public const RULES = [
        'refund_enable' => 'nullable|boolean',
        'refund_window_hours' => 'nullable|integer|min:1|max:720',
        'refund_traffic_limit_mb' => 'nullable|integer|min:0|max:10485760',
        'refund_traffic_percent' => 'nullable|integer|min:0|max:100',
        'refund_order_types' => 'nullable|array',
        'refund_order_types.*' => 'integer|in:1,2',
        'refund_upgrade' => 'nullable|boolean',
        'refund_max_per_user' => 'nullable|integer|min:0|max:100',
        'refund_quota_days' => 'nullable|integer|min:0|max:3650',
        'refund_fee_refundable' => 'nullable|boolean',
        'refund_remind_hours' => 'nullable|integer|min:0|max:168',
        'refund_cancel_minutes' => 'nullable|integer|min:0|max:1440',
        'refund_operator_tg_ids' => 'nullable|string|max:500',
        'refund_tg_chat_id' => 'nullable|string|max:32',
        'refund_tg_thread_id' => 'nullable|integer|min:0',
        'refund_bot_poll_seconds' => 'nullable|integer|min:2|max:300',
    ];

    /**
     * @param list<int> $orderTypes
     * @param list<int> $operatorTgIds
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly int $windowHours,
        public readonly int $trafficLimitMb,
        public readonly int $trafficPercent,
        public readonly array $orderTypes,
        public readonly int $maxPerUser,
        public readonly bool $feeRefundable,
        public readonly int $remindHours,
        public readonly int $cancelMinutes,
        public readonly array $operatorTgIds,
        public readonly ?int $chatId,
        public readonly ?int $threadId,
        public readonly int $pollSeconds,
        public readonly bool $botTokenSet,
        /** 套餐变更（实付差价的那一单）能不能自助退款，默认关 */
        public readonly bool $upgrade = false,
        /**
         * 申请时收款码图里必须认得出二维码（RefundQrScanner），默认开。
         * 后台没有按钮，只是识别出问题时的应急开关：v2_settings 写 refund_qr_scan = 0 就退回只检查是不是图片
         */
        public readonly bool $qrScan = true,
        /** 退款次数的滚动周期（天），见 DEFAULT_QUOTA_DAYS；0 = 终身累计 */
        public readonly int $quotaDays = self::DEFAULT_QUOTA_DAYS,
    ) {
    }

    public static function fromSettings(): self
    {
        $types = admin_setting('refund_order_types', [Order::TYPE_NEW_PURCHASE]);
        if (is_string($types)) {
            $decoded = json_decode($types, true);
            $types = is_array($decoded) ? $decoded : (preg_split('/[\s,]+/', $types) ?: []);
        }
        $types = array_values(array_unique(array_intersect(array_map('intval', (array) $types), self::ALLOWED_TYPES)));

        $chat = trim((string) admin_setting('refund_tg_chat_id', ''));
        $thread = (int) admin_setting('refund_tg_thread_id', 0);

        return new self(
            enabled: (bool) (int) admin_setting('refund_enable', 0),
            windowHours: max(1, min(720, (int) admin_setting('refund_window_hours', self::DEFAULT_WINDOW_HOURS))),
            trafficLimitMb: max(0, (int) admin_setting('refund_traffic_limit_mb', self::DEFAULT_TRAFFIC_LIMIT_MB)),
            trafficPercent: max(0, min(100, (int) admin_setting('refund_traffic_percent', self::DEFAULT_TRAFFIC_PERCENT))),
            orderTypes: $types === [] ? [Order::TYPE_NEW_PURCHASE] : $types,
            maxPerUser: max(0, (int) admin_setting('refund_max_per_user', 1)),
            feeRefundable: (bool) (int) admin_setting('refund_fee_refundable', 1),
            remindHours: max(0, min(168, (int) admin_setting('refund_remind_hours', self::DEFAULT_REMIND_HOURS))),
            cancelMinutes: max(0, min(1440, (int) admin_setting('refund_cancel_minutes', self::DEFAULT_CANCEL_MINUTES))),
            operatorTgIds: self::parseIds((string) admin_setting('refund_operator_tg_ids', '')),
            chatId: preg_match('/^-?\d+$/', $chat) ? (int) $chat : null,
            threadId: $thread > 0 ? $thread : null,
            pollSeconds: max(2, min(300, (int) admin_setting('refund_bot_poll_seconds', self::DEFAULT_POLL_SECONDS))),
            botTokenSet: self::botToken() !== '',
            upgrade: (bool) (int) admin_setting('refund_upgrade', 0),
            qrScan: (bool) (int) admin_setting('refund_qr_scan', 1),
            quotaDays: max(0, min(3650, (int) admin_setting('refund_quota_days', self::DEFAULT_QUOTA_DAYS))),
        );
    }

    /** 机器人接口密钥：至少 32 位才算设置过，太短的一律当没设（整组接口 404） */
    public static function botToken(): string
    {
        $token = trim((string) admin_setting('refund_bot_token', ''));
        return strlen($token) >= 32 ? $token : '';
    }

    /** 次数限制从什么时候算起（申请提交时间不早于它的已退款单才计数）；终身累计时返回 null */
    public function quotaSince(int $now): ?int
    {
        return $this->quotaDays > 0 ? $now - $this->quotaDays * 86400 : null;
    }

    public function windowSeconds(): int
    {
        return $this->windowHours * 3600;
    }

    /** 流量上限的封顶（字节） */
    public function trafficLimitBytes(): int
    {
        return $this->trafficLimitMb * 1024 * 1024;
    }

    /**
     * 一张订单的流量上限（字节）：这张订单买的流量 × 比例，不超过封顶。
     * 小套餐不会用光再退（50 GB 的套餐只能用 5 GB），大套餐到封顶为止跟原来一样。
     * 比例设为 0、或者算不出这张订单买了多少流量（不限量套餐、套餐已删）时，一律用封顶。
     *
     * @param int|null $purchasedBytes 这张订单买的流量（字节，不含赠送），见 RefundTraffic::purchasedBytes
     */
    public function trafficLimitFor(?int $purchasedBytes): int
    {
        $cap = $this->trafficLimitBytes();
        if ($this->trafficPercent <= 0 || $purchasedBytes === null || $purchasedBytes <= 0) {
            return $cap;
        }
        return min($cap, intdiv($purchasedBytes * $this->trafficPercent, 100));
    }

    /** 给后台 / 机器人看的设置（不含密钥本身） */
    public function toArray(): array
    {
        return [
            'refund_enable' => $this->enabled,
            'refund_window_hours' => $this->windowHours,
            'refund_traffic_limit_mb' => $this->trafficLimitMb,
            'refund_traffic_percent' => $this->trafficPercent,
            'refund_order_types' => $this->orderTypes,
            'refund_upgrade' => $this->upgrade,
            'refund_max_per_user' => $this->maxPerUser,
            'refund_quota_days' => $this->quotaDays,
            'refund_fee_refundable' => $this->feeRefundable,
            'refund_remind_hours' => $this->remindHours,
            'refund_cancel_minutes' => $this->cancelMinutes,
            'refund_operator_tg_ids' => implode(',', $this->operatorTgIds),
            'refund_tg_chat_id' => $this->chatId === null ? '' : (string) $this->chatId,
            'refund_tg_thread_id' => $this->threadId ?? 0,
            'refund_bot_poll_seconds' => $this->pollSeconds,
            'refund_bot_token_set' => $this->botTokenSet,
        ];
    }

    /** 给用户端看的政策说明（订单页据此写「付款后 48 小时内、用量不超过 1 GB 可全额退款」） */
    public function policy(): array
    {
        return [
            'enabled' => $this->enabled,
            'window_hours' => $this->windowHours,
            // 流量上限 = 这张订单买的流量 × traffic_percent%，最多 traffic_limit_bytes（每张订单的具体数字见资格里的 traffic_limit）
            'traffic_limit_bytes' => $this->trafficLimitBytes(),
            'traffic_percent' => $this->trafficPercent,
            'order_types' => $this->orderTypes,
            // 套餐变更：退这次变更实付的差价，账户回到变更前的套餐
            'upgrade' => $this->upgrade,
            // 按量充值（首充、续充）也可以退，不受 order_types 限制
            'payg' => true,
            // 网关实付部分只认易支付（支付宝、微信），USDT 等不能自助退款；纯余额支付的照常可以退
            'epay_only' => true,
            'max_per_user' => $this->maxPerUser,
            // 次数按最近多少天滚动算（0 = 终身累计）：默认每 30 天 1 次，距上次退款满 30 天可以再退
            'quota_days' => $this->quotaDays,
            // 提交后多少分钟内可以自己撤销（0 = 提交后不能撤销），前端在确认框里要说清楚
            'cancel_minutes' => $this->cancelMinutes,
            'reasons' => \App\Models\RefundRequest::REASONS,
        ];
    }

    /**
     * 游客也能看到的那部分（公共配置接口）：只有对外承诺的条件，没有内部处理用的设置。
     * 关着的时候只给开关，前台就不会宣传一个申请不了的退款。
     */
    public function toGuestArray(): array
    {
        if (!$this->enabled) {
            return ['refund_enable' => 0];
        }
        return [
            'refund_enable' => 1,
            'refund_window_hours' => $this->windowHours,
            // 流量上限的封顶；refund_traffic_percent > 0 时每张订单的上限 = 所购流量 × 百分比，最多到封顶
            'refund_traffic_limit_bytes' => $this->trafficLimitBytes(),
            'refund_traffic_percent' => $this->trafficPercent,
            'refund_max_per_user' => $this->maxPerUser,
            // 次数按最近多少天滚动算，0 = 终身累计；默认 30 天 1 次
            'refund_quota_days' => $this->quotaDays,
            // 1 = 新购，2 = 续费（普通套餐）
            'refund_order_types' => $this->orderTypes,
            // 套餐变更（补差价换套餐）也能退：退这一单实付的差价，账户回到换之前的套餐
            'refund_upgrade' => $this->upgrade ? 1 : 0,
            // 按量充值：首充、续充都能退，上限按这一笔买的流量算
            'refund_payg' => 1,
            // 只有支付宝、微信（易支付）付款的订单能退，USDT 等不行；前台据此写条件
            'refund_epay_only' => 1,
        ];
    }

    /**
     * 保存一组已校验的设置（键必须在 RULES 里）。布尔与数组先规整成库里的样子。
     *
     * @param array<string, mixed> $data
     */
    public static function save(array $data): void
    {
        foreach ($data as $key => $value) {
            if (!array_key_exists($key, self::RULES) || str_contains($key, '.') || $value === null) {
                continue;
            }
            if (in_array($key, ['refund_enable', 'refund_fee_refundable', 'refund_upgrade'], true)) {
                $value = $value ? 1 : 0;
            } elseif ($key === 'refund_order_types') {
                $value = array_values(array_unique(array_intersect(array_map('intval', (array) $value), self::ALLOWED_TYPES)));
                if ($value === []) {
                    $value = [Order::TYPE_NEW_PURCHASE];
                }
            } elseif ($key === 'refund_operator_tg_ids') {
                $value = implode(',', self::parseIds((string) $value));
            } elseif ($key === 'refund_tg_chat_id') {
                $value = preg_match('/^-?\d+$/', trim((string) $value)) ? trim((string) $value) : '';
            }
            admin_setting([$key => $value]);
        }
    }

    /** @return list<int> */
    private static function parseIds(string $raw): array
    {
        $ids = [];
        foreach (preg_split('/[\s,，;]+/u', $raw) ?: [] as $id) {
            if (preg_match('/^\d{3,20}$/', $id)) {
                $ids[(int) $id] = true;
            }
        }
        return array_keys($ids);
    }
}
