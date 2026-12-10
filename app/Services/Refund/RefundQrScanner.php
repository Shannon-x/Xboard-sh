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
 * 手机截图里二维码通常只占中间一块，整张认不出时再缩小一档、再按原图分块各试一次。
 * 一张 1600 像素的截图全部试完约一到三秒，只在申请退款时跑一次。
 *
 * 内存：解码库把每个像素存成一个 PHP 数组元素（16 字节），数组按 2 的幂扩容 —— 刚过 104 万像素就要一次
 * 再申请 32 MB。2026-12-10 线上就是在这一步超过 128M 的 memory_limit，把 Octane 进程变成只回 503 的坏进程
 * （见 App\Support\MemoryLimit）。所以交给解码库的每一张图都不超过 MAX_PIXELS（实测每张峰值约 18 MB）：
 * 整张超了就先缩小，原图分辨率的细节靠分块来看。
 */
final class RefundQrScanner
{
    /** 交给解码库的单张图的像素上限：解码库的数组在 1,048,576 个元素以内只占 16 MB */
    public const MAX_PIXELS = 1_000_000;
    /** 缩小那一档的长边：大图里模块太粗或有噪点时，缩小反而容易认 */
    private const SMALL_SIDE = 800;
    /** 长边超过短边这么多倍才算竖长 / 横长，按三段切 */
    private const LONG_RATIO = 1.3;
    /** 接近方形的大图切四角，每块取边长的 5/8：1600×1600 的图每块正好 1000×1000 */
    private const CORNER_NUM = 5;
    private const CORNER_DEN = 8;
    /**
     * 让解码库每 3 行扫一次定位图案。默认按图高跳行（1000 像素高的图每 13 行扫一次），
     * 小二维码的定位图案只有十几像素高，扫不扫得到全凭运气。
     */
    private const HINTS = ['TRY_HARDER' => true];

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

    /**
     * 依次尝试的图，每张都不超过 MAX_PIXELS：
     * 整张（太大就缩到上限内）→ 缩小一档 → 原图分块（竖长按上 / 中 / 下，横长按左 / 中 / 右，方形大图按四角）。
     *
     * @return iterable<GdImage>
     */
    private static function candidates(GdImage $image): iterable
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $oversized = $w * $h > self::MAX_PIXELS;

        $whole = $oversized ? self::scaled($image, sqrt(self::MAX_PIXELS / ($w * $h))) : $image;
        if ($whole !== null) {
            yield $whole;
        }
        unset($whole);

        if (max($w, $h) > self::SMALL_SIDE) {
            $small = self::scaled($image, self::SMALL_SIDE / max($w, $h));
            if ($small !== null) {
                yield $small;
            }
            unset($small);
        }

        foreach (self::regions($w, $h, $oversized) as [$x, $y, $rw, $rh]) {
            $crop = imagecrop($image, ['x' => $x, 'y' => $y, 'width' => $rw, 'height' => $rh]);
            if ($crop === false) {
                continue;
            }
            // 正常进不到这里（1600 像素以内的图分块都在上限内），留着兜底：调用方传更大的图也不会超
            if ($rw * $rh > self::MAX_PIXELS) {
                $crop = self::scaled($crop, sqrt(self::MAX_PIXELS / ($rw * $rh)));
                if ($crop === null) {
                    continue;
                }
            }
            yield $crop;
            unset($crop);
        }
    }

    /**
     * 原图上要单独看的几块 [x, y, 宽, 高]。相邻两块互相重叠，二维码落在哪里都能完整出现在某一块里
     * （三段切法容得下半边长以内的码，四角切法容得下四分之一边长以内的码；更大的码整张缩小后就认得出）。
     *
     * @return list<array{int, int, int, int}>
     */
    private static function regions(int $w, int $h, bool $oversized): array
    {
        if ($h > $w * self::LONG_RATIO) {
            $part = intdiv($h, 2);
            return array_map(fn (int $y) => [0, $y, $w, $part], [0, intdiv($h, 4), $h - $part]);
        }
        if ($w > $h * self::LONG_RATIO) {
            $part = intdiv($w, 2);
            return array_map(fn (int $x) => [$x, 0, $part, $h], [0, intdiv($w, 4), $w - $part]);
        }
        if (!$oversized) {
            // 不大的方形图整张已经按原分辨率看过了
            return [];
        }
        $tw = intdiv($w * self::CORNER_NUM, self::CORNER_DEN);
        $th = intdiv($h * self::CORNER_NUM, self::CORNER_DEN);
        return [
            [0, 0, $tw, $th],
            [$w - $tw, 0, $tw, $th],
            [0, $h - $th, $tw, $th],
            [$w - $tw, $h - $th, $tw, $th],
        ];
    }

    private static function scaled(GdImage $image, float $factor): ?GdImage
    {
        // 向下取整：按 sqrt 算出的比例四舍五入可能刚好超出上限几个像素
        $w = max(1, (int) floor(imagesx($image) * $factor));
        $h = max(1, (int) floor(imagesy($image) * $factor));
        $out = imagescale($image, $w, $h);
        return $out === false ? null : $out;
    }

    private static function decode(GdImage $image): ?string
    {
        try {
            $text = (new QrReader($image, QrReader::SOURCE_TYPE_RESOURCE, false))->text(self::HINTS);
        } catch (Throwable) {
            // 库在认不出时偶尔会抛异常而不是返回 false，一律当没认出
            return null;
        }
        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
