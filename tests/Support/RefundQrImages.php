<?php

namespace Tests\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * 退款测试用的「收款码」截图：申请时图里必须认得出二维码（RefundQrScanner），
 * 所以测试图要画一个真二维码，而不是一块黑方块。
 */
trait RefundQrImages
{
    /**
     * 一张带真二维码的截图（data URL）。
     *
     * @param int $width 整张图的宽
     * @param int $height 整张图的高
     * @param bool $transparent 底色透明（检验铺白底）；否则浅灰底
     * @param string $content 二维码内容（默认像支付宝个人收款码；测试里不会被扫）
     */
    protected function qrScreenshotDataUrl(
        int $width = 300,
        int $height = 300,
        bool $transparent = false,
        string $content = 'https://qr.alipay.com/fkx00000000000000000test',
    ): string {
        $image = imagecreatetruecolor($width, $height);
        if ($transparent) {
            imagesavealpha($image, true);
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 245, 245, 245));
        }

        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $modules = $matrix->getWidth();
        // 二维码连同 4 格静区画在图的中间，边长取短边的 80%
        $cell = max(2, intdiv((int) (min($width, $height) * 0.8), $modules + 8));
        $side = $cell * ($modules + 8);
        $left = intdiv($width - $side, 2);
        $top = intdiv($height - $side, 2);
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        imagefilledrectangle($image, $left, $top, $left + $side - 1, $top + $side - 1, $white);
        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $px = $left + ($x + 4) * $cell;
                    $py = $top + ($y + 4) * $cell;
                    imagefilledrectangle($image, $px, $py, $px + $cell - 1, $py + $cell - 1, $black);
                }
            }
        }

        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /**
     * 一张大截图里放一个小二维码（返回 GD 图）：检验大图分块后小码仍然认得出。
     *
     * @param int $cell 每个模块的像素数（2～3 是截图缩到 1600 像素后还可能出现的最小值）
     * @param float $fx 二维码在横向的位置，0 = 贴左边，1 = 贴右边
     * @param float $fy 二维码在纵向的位置，0 = 贴顶，1 = 贴底
     */
    protected function smallQrInScreenshot(int $width, int $height, int $cell, float $fx, float $fy): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 245, 245, 245));
        $ink = (int) imagecolorallocate($image, 60, 60, 60);
        for ($i = 0; $i < intdiv($height, 40); $i++) {
            imagestring($image, 5, 30, 20 + $i * 40, 'Order 2026121000' . $i . '  paid  20.00  alipay', $ink);
        }
        $matrix = Encoder::encode('https://qr.alipay.com/fkx00000000000000000test', ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $modules = $matrix->getWidth();
        $side = $cell * ($modules + 8);
        $left = (int) (($width - $side) * $fx);
        $top = (int) (($height - $side) * $fy);
        imagefilledrectangle($image, $left, $top, $left + $side - 1, $top + $side - 1, (int) imagecolorallocate($image, 255, 255, 255));
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $px = $left + ($x + 4) * $cell;
                    $py = $top + ($y + 4) * $cell;
                    imagefilledrectangle($image, $px, $py, $px + $cell - 1, $py + $cell - 1, $black);
                }
            }
        }
        return $image;
    }

    /** 一张没有二维码的「账单截图」：白底、几行字、一个绿色对勾圆 */
    protected function billScreenshotDataUrl(int $width = 720, int $height = 1600): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 247, 247, 247));
        imagefilledellipse($image, intdiv($width, 2), 160, 120, 120, (int) imagecolorallocate($image, 7, 193, 96));
        $ink = (int) imagecolorallocate($image, 40, 40, 40);
        for ($i = 0; $i < 20; $i++) {
            imagestring($image, 5, 40, 300 + $i * 60, 'Payment detail line ' . $i . '    -12.34', $ink);
        }
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }
}
