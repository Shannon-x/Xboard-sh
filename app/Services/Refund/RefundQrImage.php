<?php

namespace App\Services\Refund;

/**
 * 用户上传的收款码图片：校验后重新编码成 JPEG。
 *
 * 重新编码而不是原样存：去掉 EXIF（手机照片里有定位）、把带透明的 PNG 铺上白底（Telegram 会把透明处显示成黑色，
 * 黑底上的二维码扫不出来）、长边压到 MAX_SIDE 以内，也顺带挡掉夹带别的内容的「图片」。
 * 前端上传前已经压缩过（中间件对请求体有 1 MB 的上限），这里按没压缩过的最坏情况兜底。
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
    private const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];

    private function __construct(
        public readonly string $bytes,
        public readonly int $width,
        public readonly int $height,
        public readonly string $mime = 'image/jpeg',
    ) {
    }

    /**
     * @param string|null $input data URL（data:image/png;base64,…）或裸 base64；空则返回 null
     * @throws RefundException qr_invalid
     */
    public static function fromInput(?string $input): ?self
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
        return self::fromBinary($raw);
    }

    /** @throws RefundException qr_invalid */
    public static function fromBinary(string $raw): self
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
