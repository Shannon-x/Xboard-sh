<?php

namespace Tests\Unit;

use App\Services\Refund\RefundQrScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\RefundQrImages;

/**
 * 找二维码这一步的内存和认码率。
 *
 * 2026-12-10 线上：解码库给每个像素一个数组元素，一张 1600×1600 的截图要 68 MB，超过 128M 的 memory_limit；
 * 在 Octane + PHP 8.5 下超限的进程不退出，之后每个请求都回 503。所以这里把「大图也只用二十来 MB」钉住。
 */
class RefundQrScannerTest extends TestCase
{
    use RefundQrImages;

    /** 改之前：900×1600 要 33.5 MB，1600×1600 要 67.6 MB；改之后每张都在 18 MB 以内 */
    private const PEAK_BUDGET_BYTES = 26 * 1024 * 1024;

    #[DataProvider('largeScreenshots')]
    public function test_large_screenshots_stay_within_the_decoder_memory_budget(int $width, int $height): void
    {
        // 没有二维码的图会把所有候选图都试一遍，是内存和耗时的最坏情况
        $image = $this->noCodeScreenshot($width, $height);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertNull(RefundQrScanner::find($image));

        $this->assertLessThan(self::PEAK_BUDGET_BYTES, memory_get_peak_usage() - $before, "{$width}x{$height}");
    }

    /** @return array<string, array{int, int}> */
    public static function largeScreenshots(): array
    {
        return [
            'desktop, capped to 1600 wide' => [1600, 900],
            'square at the size cap' => [1600, 1600],
            'phone, capped to 1600 tall' => [900, 1600],
        ];
    }

    #[DataProvider('smallCodes')]
    public function test_a_small_code_in_a_large_screenshot_is_found_wherever_it_sits(int $width, int $height, int $cell, float $fx, float $fy): void
    {
        $image = $this->smallQrInScreenshot($width, $height, $cell, $fx, $fy);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertSame('https://qr.alipay.com/fkx00000000000000000test', RefundQrScanner::find($image));

        $this->assertLessThan(self::PEAK_BUDGET_BYTES, memory_get_peak_usage() - $before);
    }

    /**
     * 每个模块 2 像素的码整张缩小后就糊了，只能靠原图分块认出来；位置取分块的边角和交界处。
     *
     * @return array<string, array{int, int, int, float, float}>
     */
    public static function smallCodes(): array
    {
        return [
            'desktop, right edge' => [1600, 900, 2, 1.0, 0.5],
            'desktop, middle' => [1600, 900, 2, 0.5, 0.5],
            'desktop, bottom left' => [1600, 900, 2, 0.0, 1.0],
            'square, centre' => [1600, 1600, 2, 0.5, 0.5],
            'square, bottom right' => [1600, 1600, 2, 1.0, 1.0],
            'square, left middle' => [1600, 1600, 2, 0.0, 0.5],
            'phone, bottom' => [900, 1600, 2, 0.5, 1.0],
            'phone, top left' => [900, 1600, 2, 0.0, 0.0],
            'nearly square, centre' => [1200, 1500, 3, 0.5, 0.5],
            'nearly square, off centre' => [1200, 1500, 2, 0.62, 0.62],
        ];
    }

    public function test_a_large_upload_is_processed_in_a_process_that_is_nearly_out_of_memory(): void
    {
        // 上限 96M、只剩 12 MB 可用：找二维码要 17 MB 左右，不临时抬高上限就会 Fatal error
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=96M', dirname(__DIR__) . '/Support/refund-qr-low-memory.php']);
        $process->setTimeout(120);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        // 处理完上限改回原值（Octane 进程常驻，不能把抬高后的上限留给后面的请求）
        $this->assertSame('ok 1600x1600 96M', trim($process->getOutput()));
    }

    private function noCodeScreenshot(int $width, int $height): \GdImage
    {
        $image = imagecreatefromstring((string) base64_decode(substr($this->billScreenshotDataUrl($width, $height), strlen('data:image/png;base64,'))));
        $this->assertInstanceOf(\GdImage::class, $image);
        return $image;
    }
}
