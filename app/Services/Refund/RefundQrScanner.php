<?php

namespace App\Services\Refund;

use GdImage;
use Throwable;
use Zxing\QrReader;

/**
 * 在用户上传的收款码图片里找二维码（纯 PHP 的 ZXing 移植，只用 GD）。
 *
 * 为什么要找：上线头两天线上 65 张「收款码」里有 14 张根本没有二维码，大多是付款记录 / 账单截图 ——
 * 用户把「收款码」理解成了「付款凭证」，支付商拿着这种图没法转账。找不到二维码就不收，让用户当场换一张。
 *
 * 只判断「有没有二维码」，不判断是不是支付宝 / 微信的收款码：线上认得出的 51 张全是，
 * 多一道内容校验挡不住新问题，反而可能误伤（商家收款码、新版收款码的地址格式会变）。
 *
 * 手机截图里二维码通常只占中间一块，整张认不出时再缩小一档、再按上 / 中 / 下三段各试一次。
 * 一张 1600 像素的截图全部试完约一两秒，只在申请退款时跑一次。
 */
final class RefundQrScanner
{
    /** 缩小那一档的长边：大图里模块太粗或有噪点时，缩小反而容易认 */
    private const SMALL_SIDE = 800;

    /**
     * @return string|null 认出的二维码内容；没认出返回 null
     */
    public static function find(GdImage $image): ?string
    {
        foreach (self::candidates($image) as $candidate) {
            $text = self::decode($candidate);
            if ($text !== null) {
                return $text;
            }
        }
        return null;
    }

    /** @return iterable<GdImage> 依次尝试的图：整张 → 缩小 → 竖长截图按上 / 中 / 下三段 */
    private static function candidates(GdImage $image): iterable
    {
        $w = imagesx($image);
        $h = imagesy($image);
        yield $image;

        if (max($w, $h) > self::SMALL_SIDE) {
            $scale = self::SMALL_SIDE / max($w, $h);
            $small = imagescale($image, max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
            if ($small !== false) {
                yield $small;
            }
        }

        if ($h > $w * 1.3) {
            // 各取一半高度，上下互相重叠一半，二维码落在哪一段都能完整出现在某一段里
            $part = intdiv($h, 2);
            foreach ([0, intdiv($h, 4), $h - $part] as $y) {
                $crop = imagecrop($image, ['x' => 0, 'y' => $y, 'width' => $w, 'height' => $part]);
                if ($crop !== false) {
                    yield $crop;
                }
            }
        }
    }

    private static function decode(GdImage $image): ?string
    {
        try {
            $text = (new QrReader($image, QrReader::SOURCE_TYPE_RESOURCE, false))->text();
        } catch (Throwable) {
            // 库在认不出时偶尔会抛异常而不是返回 false，一律当没认出
            return null;
        }
        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
