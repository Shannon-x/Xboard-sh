<?php

namespace App\Services\Ban;

use App\Models\UserBan;
use Illuminate\Http\Request;

/** 封禁时填的内容 */
final class BanInput
{
    public const RULES = [
        'reason_code' => 'nullable|string|max:32',
        'reason' => 'nullable|string|max:1000',
        'note' => 'nullable|string|max:1000',
        'notify' => 'nullable|boolean',
        'allow_appeal' => 'nullable|boolean',
    ];

    public function __construct(
        public readonly string $source = UserBan::SOURCE_ADMIN,
        public readonly string $reasonCode = BanReason::OTHER,
        /** 给用户看的补充说明 */
        public readonly ?string $reason = null,
        /** 内部备注，用户看不到 */
        public readonly ?string $note = null,
        public readonly ?int $operatorId = null,
        public readonly bool $notify = true,
        public readonly bool $allowAppeal = true,
    ) {
    }

    /** 没传的字段用默认值：老后台前端只传用户编号，照样发通知、允许申诉 */
    public static function fromRequest(Request $request, string $prefix = ''): self
    {
        $rules = [];
        foreach (self::RULES as $key => $rule) {
            $rules[$prefix . $key] = $rule;
        }
        $data = $request->validate($rules);
        $code = (string) ($data[$prefix . 'reason_code'] ?? '');
        return new self(
            reasonCode: isset(BanReason::ALL[$code]) ? $code : BanReason::OTHER,
            reason: self::text($data[$prefix . 'reason'] ?? null),
            note: self::text($data[$prefix . 'note'] ?? null),
            operatorId: $request->user() ? (int) $request->user()->id : null,
            notify: (bool) ($data[$prefix . 'notify'] ?? BanSettings::fromSettings()->notify),
            allowAppeal: (bool) ($data[$prefix . 'allow_appeal'] ?? true),
        );
    }

    /** 写进封禁记录的字段 */
    public function columns(): array
    {
        return [
            'source' => $this->source,
            'reason_code' => $this->reasonCode,
            'reason' => $this->reason,
            'note' => $this->note,
            'operator_id' => $this->operatorId,
            'allow_appeal' => $this->allowAppeal,
        ];
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}
