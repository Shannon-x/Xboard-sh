<?php

namespace App\Services\Refund;

use App\Support\MemoryLimit;

/**
 * 用户上传的收款码图片：校验后重新编码成 JPEG。
 *
 * 重新编码而不是原样存：去掉 EXIF（手机照片里有定位）、把带透明的 PNG 铺上白底（Telegram 会把透明处显示成黑色，
 * 黑底上的二维码扫不出来）、长边压到 MAX_SIDE 以内，也顺带挡掉夹带别的内容的「图片」。
 * 前端上传前已经压缩过（中间件对请求体有 1 MB 的上限），这里按没压缩过的最坏情况兜底。
 *
 * 用户申请时（$requireCode）还要在图里认得出二维码（RefundQrScanner）：不少人把付款记录、账单截图当成
 * 「收款码」传上来，支付商拿着没法转账，所以认不出就当场拒收（qr_no_code），让用户换一张。
 */
final class RefundQrImage
{
    /** 解码前的原图上限：前端压缩后一般在 300 KB 以内 */
    public const MAX_INPUT_BYTES = 3 * 1024 * 1024;
    /** 入库的长边上限；手机截图（约 1200×2600）缩到这里二维码仍然清晰 */
    public const MAX_SIDE = 1600;
    /** 短边下限：再小就扫不出来了 */
    public const MIN_SIDE = 120;
    /** 解码时的像素上限（GD 每像素约 4 字节，16M 像素约 64 MB 内存） */
    private const MAX_PIXELS = 4096 * 4096;
    /**
     * 处理一张图时 memory_limit 至少要有这么多：最坏情况是 16M 像素的原图（64 MB）+ 缩好的画布（10 MB）
     * + 请求体和 base64 的几份拷贝（约 10 MB）+ 找二维码（约 25 MB），再加上 Octane 进程本身的六七十 MB。
     * 不够就临时抬到这个数（MemoryLimit::atLeast）—— 在 Octane 里内存超限的后果是整个进程报废，不只是这一次请求失败。
     */
    public const WORK_MEMORY_BYTES = 384 * 1024 * 1024;
    private const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];
    public const NO_CODE_MESSAGE = '图片里没有找到二维码。请上传支付宝或微信的收款二维码截图，不是付款记录或账单截图';

    private function __construct(
        public readonly string $bytes,
        public readonly int $width,
        public readonly int $height,
        public readonly string $mime = 'image/jpeg',
    ) {
    }

    /**
     * @param string|null $input data URL（data:image/png;base64,…）或裸 base64；空则返回 null
     * @param bool $requireCode 图里必须认得出二维码（用户申请退款时）
     * @throws RefundException qr_invalid / qr_no_code
     */
    public static function fromInput(?string $input, bool $requireCode = false): ?self
    {
        $input = trim((string) $input);
        if ($input === '') {
            return null;
        }
        if (str_starts_with($input, 'data:')) {
            if (!preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $input, $m)) {
                throw self::invalid();
            }
            $input = substr($input, strlen($m[0]));
        }
        if (strlen($input) > intdiv(self::MAX_INPUT_BYTES, 3) * 4 + 4) {
            throw new RefundException('qr_invalid', '收款码图片太大，请截一张屏幕截图上传');
        }
        $raw = base64_decode(preg_replace('/\s+/', '', $input) ?? '', true);
        if ($raw === false || $raw === '') {
            throw self::invalid();
        }
        return self::fromBinary($raw, $requireCode);
    }

    /** @throws RefundException qr_invalid / qr_no_code */
    public static function fromBinary(string $raw, bool $requireCode = false): self
    {
        if (strlen($raw) > self::MAX_INPUT_BYTES) {
            throw new RefundException('qr_invalid', '收款码图片太大，请截一张屏幕截图上传');
        }
        // 先只读文件头：类型和尺寸不对就不解码，免得一张超大图把内存吃光
        $info = @getimagesizefromstring($raw);
        if ($info === false || !in_array($info[2] ?? null, self::TYPES, true)) {
            throw self::invalid();
        }
        [$width, $height] = [(int) $info[0], (int) $info[1]];
        if ($width <= 0 || $height <= 0 || $width * $height > self::MAX_PIXELS) {
            throw new RefundException('qr_invalid', '收款码图片尺寸太大，请截一张屏幕截图上传');
        }
        if (min($width, $height) < self::MIN_SIDE) {
            throw new RefundException('qr_invalid', '收款码图片太小，看不清二维码');
        }

        return MemoryLimit::atLeast(
            self::WORK_MEMORY_BYTES,
            fn () => self::normalise($raw, $width, $height, $requireCode),
        );
    }

    /** @throws RefundException qr_invalid / qr_no_code */
    private static function normalise(string $raw, int $width, int $height, bool $requireCode): self
    {
        $source = @imagecreatefromstring($raw);
        if ($source === false) {
            throw self::invalid();
        }
        // GdImage 是对象，离开作用域就释放（PHP 8.5 起 imagedestroy 已弃用）
        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $outW = max(1, (int) round($width * $scale));
        $outH = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($outW, $outH);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $outW, $outH, $width, $height);
        unset($source);
        // 在铺好白底、缩好尺寸的图上找（透明 PNG 直接找会把透明处当黑色）
        if ($requireCode && RefundQrScanner::find($canvas) === null) {
            throw new RefundException('qr_no_code', self::NO_CODE_MESSAGE);
        }
        ob_start();
        $ok = imagejpeg($canvas, null, 88);
        $jpeg = (string) ob_get_clean();
        unset($canvas);
        if (!$ok || $jpeg === '') {
            throw self::invalid();
        }
        return new self($jpeg, $outW, $outH);
    }

    private static function invalid(): RefundException
    {
        return new RefundException('qr_invalid', '收款码图片无法识别，请上传 PNG、JPG 或 WebP 格式的截图');
    }
}
