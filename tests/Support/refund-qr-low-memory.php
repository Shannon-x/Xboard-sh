<?php

/**
 * RefundQrScannerTest 用的子进程脚本：模拟一个内存快到上限的 Octane 进程处理一张大的收款码截图。
 * 由 `php -d memory_limit=<N>M` 启动；成功时打印一行 `ok <宽>x<高> <结束时的 memory_limit>`。
 * 处理不了（内存超限）时 PHP 直接以 Fatal error 退出，退出码 255。
 */

use App\Services\Refund\RefundQrImage;
use Tests\Support\RefundQrImages;

require __DIR__ . '/../../vendor/autoload.php';

$painter = new class () {
    use RefundQrImages;

    public function desktopScreenshot(): string
    {
        return $this->qrScreenshotDataUrl(1600, 1600);
    }
};
$dataUrl = $painter->desktopScreenshot();
gc_collect_cycles();

// 把内存占到离上限只剩 headroom 字节：生产上 128M 的上限里进程自己常驻六七十 MB
$headroom = (int) ($argv[1] ?? 12 * 1024 * 1024);
$limit = ini_parse_quantity((string) ini_get('memory_limit'));
$filler = str_repeat('x', max(1, $limit - memory_get_usage() - $headroom));

$image = RefundQrImage::fromInput($dataUrl, requireCode: true);
echo 'ok ', $image->width, 'x', $image->height, ' ', ini_get('memory_limit'), PHP_EOL;
