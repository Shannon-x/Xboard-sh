<?php

namespace App\Services\AccessStat;

use RuntimeException;

/**
 * 增量汇总（AccessStatIncremental）存盘的中间状态。放在 config('access_stat.state_dir')，线上是 dn437 的
 * /storage（SATA 盘 sdb），不放 /data 的 NVMe（MySQL、Redis 在上面，寿命已经用了大半），也不放 Redis。
 *
 * 布局（每个日期一份，互不影响）：
 *   <base>/<dt>/current                  里面只有一个数：当前那一代的编号 N
 *   <base>/<dt>/gen-<N>/manifest.json    格式版本、汇总口径版本、编码、已处理批次（低水位 + 集合）、重试表、
 *                                        各文件的校验和
 *   <base>/<dt>/gen-<N>/global.bin       全站累计 + 站点序号表 + 各节点结好的行（AccessStatAccumulator::exportState）
 *   <base>/<dt>/gen-<N>/nodes/<节点>.bin  每个节点自己的累计（closeNode() 交出的状态）
 *   <base>/shadow/<dt>.json.gz           影子模式算出的 5 张表（access-log:compare 拿它和生产表对比）
 *
 * 原子性：每一轮写到新的 gen-<N+1>（这一轮没喂到的节点从上一代硬链接过来，不重写），全部写完再写 manifest，
 * 最后 rename 一下 current 指针，再删旧的那一代。中途崩溃时 current 还指着旧的那一份，下一轮从旧状态重来。
 * 读的时候校验和对不上、格式或编码对不上，都抛 AccessStatStateCorrupt，调用方把这一天整天重算一次。
 *
 * 编码：PHP 序列化（有 igbinary 扩展就用它，生产镜像目前没有）+ gzip 1 级。
 */
final class AccessStatStateStore
{
    public const FORMAT = 1;
    private const MANIFEST = 'manifest.json';
    private const GLOBAL_FILE = 'global.bin';
    private const POINTER = 'current';
    private const SHADOW_DIR = 'shadow';
    private const LOCK_FILE = '.lock';

    /** @var resource|null */
    private $lock = null;
    /** 这一进程写了多少字节（命令打印出来，看每天往盘上写多少） */
    private int $written = 0;

    public function __construct(private readonly string $base)
    {
        if (trim($base) === '') {
            throw new RuntimeException('访问分析：增量汇总的状态目录没有配置（ACCESS_STAT_STATE_DIR）');
        }
    }

    public static function fromConfig(): self
    {
        return new self(rtrim((string) config('access_stat.state_dir'), '/'));
    }

    public function base(): string
    {
        return $this->base;
    }

    public function bytesWritten(): int
    {
        return $this->written;
    }

    /** 目录建得出来、写得进去（scheduler 容器没挂上 /storage 时这里就过不了） */
    public function writable(): bool
    {
        if (!is_dir($this->base)) {
            @mkdir($this->base, 0775, true);
        }
        return is_dir($this->base) && is_writable($this->base);
    }

    /**
     * 同一时间只让一个进程改状态（定时的增量、影子、手动 --rebuild 都会碰它）。拿不到返回 false。
     */
    public function lock(): bool
    {
        if ($this->lock !== null) {
            return true;
        }
        if (!$this->writable()) {
            throw new RuntimeException("访问分析：状态目录 {$this->base} 不存在或写不进去");
        }
        $handle = fopen($this->base . '/' . self::LOCK_FILE, 'c');
        if ($handle === false) {
            throw new RuntimeException("访问分析：打不开锁文件 {$this->base}/" . self::LOCK_FILE);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->lock = $handle;
        return true;
    }

    public function unlock(): void
    {
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    public static function codec(): string
    {
        return function_exists('igbinary_serialize') ? 'igbinary' : 'php';
    }

    /**
     * 这一天当前那一代的 manifest；没有、读不了、格式或编码不对时返回 null（当作没有状态）。
     *
     * @return array<string,mixed>|null
     */
    public function current(string $dt): ?array
    {
        $gen = $this->currentGeneration($dt);
        if ($gen === null) {
            return null;
        }
        $raw = @file_get_contents($this->genDir($dt, $gen) . '/' . self::MANIFEST);
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ($manifest['gen'] ?? null) !== $gen
            || ($manifest['dt'] ?? null) !== $dt || !in_array($manifest['codec'] ?? null, self::codecs(), true)) {
            return null;
        }
        return $manifest;
    }

    /** @return array<string,mixed> */
    public function readGlobal(string $dt, array $manifest): array
    {
        return $this->readFile($this->genDir($dt, (int) $manifest['gen']) . '/' . self::GLOBAL_FILE, $manifest['global'] ?? null, $manifest['codec']);
    }

    /**
     * 一个节点上一代存下的状态；manifest 里没有这个节点返回 null（这一天第一次见到它）。
     *
     * @return array<string,mixed>|null
     */
    public function readNode(string $dt, array $manifest, string $node): ?array
    {
        $meta = $manifest['nodes'][$node] ?? null;
        if ($meta === null) {
            return null;
        }
        return $this->readFile($this->genDir($dt, (int) $manifest['gen']) . '/nodes/' . $meta['file'], $meta, $manifest['codec']);
    }

    /**
     * 开新的一代（编号 = 当前 + 1），顺手删掉以前崩溃留下的、不是当前那一代的目录。
     */
    public function begin(string $dt): int
    {
        $dayDir = $this->dayDir($dt);
        $current = $this->currentGeneration($dt);
        foreach (glob($dayDir . '/gen-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if ($dir !== ($current === null ? null : $this->genDir($dt, $current))) {
                self::removeTree($dir);
            }
        }
        $gen = ($current ?? 0) + 1;
        $dir = $this->genDir($dt, $gen);
        if (!is_dir($dir . '/nodes') && !@mkdir($dir . '/nodes', 0775, true) && !is_dir($dir . '/nodes')) {
            throw new RuntimeException("访问分析：建不了状态目录 {$dir}");
        }
        return $gen;
    }

    /** @return array{file:string,hash:string,bytes:int} */
    public function writeNode(string $dt, int $gen, string $node, array $state): array
    {
        $file = self::nodeFile($node);
        return ['file' => $file] + $this->writeFile($this->genDir($dt, $gen) . '/nodes/' . $file, $state);
    }

    /**
     * 这一轮没喂到的节点：上一代的文件原样带进新的一代（硬链接，不重写；跨盘或不支持时才复制）。
     *
     * @param array{file:string,hash:string,bytes:int} $meta
     */
    public function carryNode(string $dt, int $fromGen, int $toGen, array $meta): void
    {
        $from = $this->genDir($dt, $fromGen) . '/nodes/' . $meta['file'];
        $to = $this->genDir($dt, $toGen) . '/nodes/' . $meta['file'];
        if (!@link($from, $to)) {
            if (!@copy($from, $to)) {
                throw new AccessStatStateCorrupt("访问分析：带不过去上一代的节点状态 {$meta['file']}");
            }
            $this->written += (int) $meta['bytes'];
        }
    }

    /** @return array{hash:string,bytes:int} */
    public function writeGlobal(string $dt, int $gen, array $state): array
    {
        return $this->writeFile($this->genDir($dt, $gen) . '/' . self::GLOBAL_FILE, $state);
    }

    /**
     * 写 manifest、切 current 指针、删上一代。这一步之后新状态才算数。
     *
     * @param array<string,mixed> $manifest
     */
    public function commit(string $dt, int $gen, array $manifest): void
    {
        $dir = $this->genDir($dt, $gen);
        $manifest = ['format' => self::FORMAT, 'dt' => $dt, 'gen' => $gen, 'codec' => self::codec()] + $manifest;
        $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        self::writeAtomic($dir . '/' . self::MANIFEST, $json);
        $previous = $this->currentGeneration($dt);
        self::writeAtomic($this->dayDir($dt) . '/' . self::POINTER, (string) $gen);
        $this->written += strlen($json);
        if ($previous !== null && $previous !== $gen) {
            self::removeTree($this->genDir($dt, $previous));
        }
    }

    /** 这一轮没写完：删掉写了一半的新一代，current 不动 */
    public function abort(string $dt, int $gen): void
    {
        if ($gen !== $this->currentGeneration($dt)) {
            self::removeTree($this->genDir($dt, $gen));
        }
    }

    /** 删掉一天的状态（--rebuild、状态坏了） */
    public function drop(string $dt): void
    {
        self::removeTree($this->dayDir($dt));
    }

    /** @return string[] 有状态的日期 */
    public function dates(): array
    {
        $out = [];
        foreach (glob($this->base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $name)) {
                $out[] = $name;
            }
        }
        sort($out);
        return $out;
    }

    /** 过了回看窗口的日期：状态和影子结果都删掉（结果表里的数不受影响） */
    public function pruneBefore(string $cutoff): int
    {
        $n = 0;
        foreach ($this->dates() as $dt) {
            if ($dt < $cutoff) {
                $this->drop($dt);
                $n++;
            }
        }
        foreach (glob($this->base . '/' . self::SHADOW_DIR . '/*.json.gz') ?: [] as $file) {
            if (basename($file, '.json.gz') < $cutoff) {
                @unlink($file);
            }
        }
        return $n;
    }

    // —— 影子结果 ——

    public function shadowPath(string $dt): string
    {
        return $this->base . '/' . self::SHADOW_DIR . '/' . $dt . '.json.gz';
    }

    /** @param array<string,mixed> $payload */
    public function writeShadow(string $dt, array $payload): string
    {
        $dir = $this->base . '/' . self::SHADOW_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("访问分析：建不了影子结果目录 {$dir}");
        }
        $data = gzencode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1);
        $path = $this->shadowPath($dt);
        self::writeAtomic($path, $data);
        $this->written += strlen($data);
        return $path;
    }

    /** @return array<string,mixed>|null */
    public static function readShadowFile(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        $json = str_ends_with($path, '.gz') ? @gzdecode($raw) : $raw;
        $payload = is_string($json) ? json_decode($json, true) : null;
        return is_array($payload) ? $payload : null;
    }

    // —— 内部 ——

    private function dayDir(string $dt): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) {
            throw new RuntimeException("访问分析：日期格式不对：{$dt}");
        }
        return $this->base . '/' . $dt;
    }

    private function genDir(string $dt, int $gen): string
    {
        return $this->dayDir($dt) . '/gen-' . $gen;
    }

    private function currentGeneration(string $dt): ?int
    {
        $raw = @file_get_contents($this->dayDir($dt) . '/' . self::POINTER);
        if (!is_string($raw) || !preg_match('/^\d+$/', trim($raw))) {
            return null;
        }
        $gen = (int) trim($raw);
        return $gen > 0 && is_dir($this->genDir($dt, $gen)) ? $gen : null;
    }

    /** 节点 "vless-12" → 文件名；只留安全字符，再带一截哈希免得两个节点撞成同一个名字 */
    private static function nodeFile(string $node): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $node) ?? 'node';
        return $safe === $node ? $node . '.bin' : $safe . '-' . substr(md5($node), 0, 8) . '.bin';
    }

    /** @return list<string> */
    private static function codecs(): array
    {
        return function_exists('igbinary_unserialize') ? ['php', 'igbinary'] : ['php'];
    }

    /** @return array{hash:string,bytes:int} */
    private function writeFile(string $path, array $state): array
    {
        $raw = self::codec() === 'igbinary' ? igbinary_serialize($state) : serialize($state);
        if (!is_string($raw)) {
            throw new RuntimeException('访问分析：状态序列化失败');
        }
        $data = gzencode($raw, 1);
        unset($raw);
        if ($data === false) {
            throw new RuntimeException('访问分析：状态压缩失败');
        }
        self::writeAtomic($path, $data);
        $this->written += strlen($data);
        return ['hash' => hash('xxh128', $data), 'bytes' => strlen($data)];
    }

    /**
     * @param array{hash:string,bytes:int}|null $meta
     * @return array<string,mixed>
     */
    private function readFile(string $path, ?array $meta, string $codec): array
    {
        $data = @file_get_contents($path);
        if (!is_string($data) || $meta === null || strlen($data) !== (int) $meta['bytes'] || hash('xxh128', $data) !== $meta['hash']) {
            throw new AccessStatStateCorrupt('访问分析：状态文件缺失或校验和对不上：' . basename($path));
        }
        $raw = @gzdecode($data);
        unset($data);
        if ($raw === false) {
            throw new AccessStatStateCorrupt('访问分析：状态文件解压失败：' . basename($path));
        }
        $state = $codec === 'igbinary' ? @igbinary_unserialize($raw) : @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($state)) {
            throw new AccessStatStateCorrupt('访问分析：状态文件读不出来：' . basename($path));
        }
        return $state;
    }

    private static function writeAtomic(string $path, string $data): void
    {
        $tmp = $path . '.tmp-' . getmypid();
        $handle = @fopen($tmp, 'wb');
        if ($handle === false) {
            throw new RuntimeException("访问分析：写不进 {$tmp}");
        }
        try {
            if (fwrite($handle, $data) !== strlen($data)) {
                throw new RuntimeException("访问分析：写 {$tmp} 没写完（盘满了？）");
            }
            fflush($handle);
            @fsync($handle);
        } finally {
            fclose($handle);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("访问分析：换不上 {$path}");
        }
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            if (is_file($dir) || is_link($dir)) {
                @unlink($dir);
            }
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
