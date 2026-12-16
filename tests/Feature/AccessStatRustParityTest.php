<?php

namespace Tests\Feature;

use App\Services\AccessStat\AccessStatAccumulator;
use App\Services\AccessStat\SiteClassifier;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * 访问分析汇总的 Rust 试验版（tools/access-stat-rs）必须和面板的 AccessStatAccumulator 逐行相同。
 *
 * 两边读同一份样本 tools/access-stat-rs/tests/fixtures/parity：批次清单 batches.jsonl、批次对象 objects/，
 * 和面板算出的期望结果 expected/*.json.gz（整天重算 / 分三轮增量，各有不并长尾和提前并长尾两种）。
 * 这里核对面板现在的汇总器还能一字不差地算出期望结果；Rust 那边的 cargo test 核对它也算出同样的结果。
 *
 * 这个测试失败 = 面板的汇总口径变了：Rust 版要跟着改，然后重新生成样本和期望结果：
 *   ACCESS_STAT_PARITY_REGENERATE=1 vendor/bin/phpunit --filter AccessStatRustParityTest
 */
class AccessStatRustParityTest extends TestCase
{
    /** 场景 => [增量, PAIR_CAP]（null = 默认上限，样本里不会触发提前并长尾） */
    public const SCENARIOS = [
        'full' => [false, null],
        'full-fold' => [false, 1200],
        'incremental' => [true, null],
        'incremental-fold' => [true, 1200],
    ];
    public const ROUNDS = 3;
    private const DT = '2026-12-15';

    public static function dir(): string
    {
        return base_path('tools/access-stat-rs/tests/fixtures/parity');
    }

    public function test_panel_accumulator_still_matches_the_shared_fixture(): void
    {
        if (getenv('ACCESS_STAT_PARITY_REGENERATE')) {
            self::regenerate();
        }
        $batches = self::readBatches();
        $this->assertGreaterThan(50, count($batches), '样本读不到：' . self::dir());
        foreach (self::SCENARIOS as $name => [$incremental, $pairCap]) {
            $got = self::normalize(self::feedLikePanel($batches, $incremental, $pairCap));
            $want = self::readExpected($name);
            $this->assertSame($want['records'], $got['records'], "{$name}: records");
            $this->assertSame($want['unreadable'], $got['unreadable'], "{$name}: unreadable");
            foreach (['day', 'rank', 'hour', 'user', 'site_user'] as $table) {
                $this->assertSame(
                    count($want['tables'][$table]),
                    count($got['tables'][$table]),
                    "{$name}: {$table} 的行数变了（面板的汇总口径改了？Rust 版要跟着改，再重新生成样本，见类注释）"
                );
                foreach ($want['tables'][$table] as $i => $row) {
                    $this->assertSame($row, $got['tables'][$table][$i], "{$name}: {$table} 第 {$i} 行不一样");
                }
            }
        }
    }

    public function test_fixture_exercises_the_tricky_parts(): void
    {
        $full = self::readExpected('full');
        $fold = self::readExpected('full-fold');
        $ranks = static fn(array $rows, string $kind, string $type = '') => array_values(array_filter(
            $rows['tables']['rank'],
            static fn(array $r) => $r['kind'] === $kind && $r['node_type'] === $type
        ));
        // 端口超过 300 个、有节点站点超过 200 个、有站点用户超过 20 个、有网段账号超过 50 个：截断和「(other)」都走到了
        $ports = $ranks($full, 'port');
        $this->assertSame(AccessStatAccumulator::OTHER, end($ports)['name']);
        $this->assertCount(AccessStatAccumulator::MAX_PORTS + 1, $ports);
        $nodeSites = array_filter($full['tables']['rank'], static fn(array $r) => $r['kind'] === 'site' && $r['node_type'] !== '' && $r['name'] === AccessStatAccumulator::OTHER);
        $this->assertNotEmpty($nodeSites);
        $siteUsers = array_count_values(array_column($full['tables']['site_user'], 'site'));
        $this->assertContains(AccessStatAccumulator::SITE_USER_TOP, $siteUsers);
        $nets = $ranks($full, 'net');
        $this->assertSame(AccessStatAccumulator::SOURCE_USER_IDS, max(array_map(static fn(array $r) => count(json_decode($r['extra'], true)['user_ids']), $nets)));
        // 提前并长尾确实发生了（结果和不并的不一样），读不到的段也有
        $this->assertNotSame($full['tables']['rank'], $fold['tables']['rank']);
        $this->assertGreaterThan(0, $full['unreadable']);
    }

    /** access-log:compare --base：两份结果文件互相比（Rust 试验版的输出 vs 面板增量汇总的影子结果） */
    public function test_compare_command_takes_two_files(): void
    {
        $payload = ['dt' => self::DT] + self::readExpected('full');
        $base = tempnam(sys_get_temp_dir(), 'base') . '.json.gz';
        $same = tempnam(sys_get_temp_dir(), 'same') . '.json.gz';
        $off = tempnam(sys_get_temp_dir(), 'off') . '.json.gz';
        file_put_contents($base, gzencode((string) json_encode($payload)));
        file_put_contents($same, gzencode((string) json_encode($payload)));
        $payload['tables']['user'][0]['up']++;
        file_put_contents($off, gzencode((string) json_encode($payload)));
        try {
            $this->assertSame(0, Artisan::call('access-log:compare', ['--date' => self::DT, '--base' => $base, '--file' => $same]));
            $this->assertStringContainsString('结论：通过', Artisan::output());
            $this->assertSame(1, Artisan::call('access-log:compare', ['--date' => self::DT, '--base' => $base, '--file' => $off]));
            $this->assertStringContainsString('只在基准 0', Artisan::output());
        } finally {
            array_map('unlink', [$base, $same, $off]);
        }
    }

    /**
     * 按面板的做法喂一遍：整天重算按「节点、批次号」的顺序一次喂完（AccessStatRollup::rollDay）；
     * 增量分 ROUNDS 轮，每轮只喂新批次，节点状态和全站状态在轮与轮之间存起来（AccessStatIncremental::roll）。
     *
     * @param list<array<string,mixed>> $batches
     * @return array{records:int,unreadable:int,tables:array<string,array>}
     */
    public static function feedLikePanel(array $batches, bool $incremental, ?int $pairCap): array
    {
        $classifier = new SiteClassifier();
        $rounds = $incremental ? range(1, self::ROUNDS) : [null];
        $global = null;
        $nodeStates = [];
        $unreadable = 0;
        $rows = [];
        $records = 0;
        foreach ($rounds as $round) {
            $todo = array_values(array_filter($batches, static fn(array $b) => $round === null || $b['round'] === $round));
            usort($todo, static fn(array $a, array $b) => [$a['node_type'], $a['node_id'], $a['id']] <=> [$b['node_type'], $b['node_id'], $b['id']]);
            $acc = $global === null
                ? new AccessStatAccumulator($classifier, $pairCap)
                : AccessStatAccumulator::fromState($classifier, unserialize(serialize($global)));
            $current = null;
            foreach ($todo as $b) {
                if ($b['bytes'] <= 0) {
                    continue;
                }
                $node = "{$b['node_type']}-{$b['node_id']}";
                if ($incremental && $node !== $current) {
                    if ($current !== null) {
                        $nodeStates[$current] = $acc->closeNode();
                    }
                    $acc->openNode($node, isset($nodeStates[$node]) ? unserialize(serialize($nodeStates[$node])) : null);
                    $current = $node;
                }
                $body = (string) file_get_contents(self::dir() . '/objects/' . $b['object_key']);
                $offsets = $b['offsets'];
                for ($group = 0; $group < count($offsets); $group++) {
                    $start = $offsets[$group];
                    $length = max(0, ($offsets[$group + 1] ?? $b['bytes']) - $start);
                    if ($length === 0) {
                        continue;
                    }
                    $text = @gzdecode(substr($body, $start, $length));
                    if ($text === false) {
                        $unreadable++;
                        continue;
                    }
                    $acc->feed($text, $node, (int) $b['hour']);
                }
            }
            if ($incremental) {
                if ($current !== null) {
                    $nodeStates[$current] = $acc->closeNode();
                }
                $global = $acc->exportState();
            }
            $rows = $acc->rows();
            $records = $acc->records();
        }
        return ['records' => $records, 'unreadable' => $unreadable, 'tables' => $rows];
    }

    /** JSON 来回一趟，和读回来的期望结果同一种样子 */
    private static function normalize(array $payload): array
    {
        return json_decode(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), true);
    }

    /** @return list<array<string,mixed>> */
    private static function readBatches(): array
    {
        $path = self::dir() . '/batches.jsonl';
        if (!is_file($path)) {
            return [];
        }
        $out = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $out[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }
        return $out;
    }

    private static function readExpected(string $name): array
    {
        $raw = (string) file_get_contents(self::dir() . "/expected/{$name}.json.gz");
        return json_decode((string) gzdecode($raw), true, 512, JSON_THROW_ON_ERROR);
    }

    // —— 生成样本（只在 ACCESS_STAT_PARITY_REGENERATE=1 时跑） ——

    private static function regenerate(): void
    {
        $dir = self::dir();
        foreach (['', '/objects', '/expected'] as $sub) {
            if (!is_dir($dir . $sub)) {
                mkdir($dir . $sub, 0775, true);
            }
        }
        array_map('unlink', glob($dir . '/objects/*') ?: []);
        $batches = self::generate();
        $lines = [];
        foreach ($batches as $b) {
            file_put_contents($dir . '/objects/' . $b['object_key'], $b['body']);
            unset($b['body']);
            $lines[] = json_encode($b, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        file_put_contents($dir . '/batches.jsonl', implode("\n", $lines) . "\n");
        $batches = self::readBatches();
        foreach (self::SCENARIOS as $name => [$incremental, $pairCap]) {
            $payload = self::normalize(self::feedLikePanel($batches, $incremental, $pairCap));
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            file_put_contents($dir . "/expected/{$name}.json.gz", gzencode($json, 9));
        }
    }

    /**
     * 造一天的批次：6 个节点、分 3 轮到达，故意带上各种边角：并列的流量（截断时谁先谁后）、各种写法的目标
     * （大小写、结尾的点、co.uk、IPv4 / IPv6、[redacted]、带端口）、坏行、读不到的段、空批次、
     * 晚到的小号批次、扫端口的用户（高位端口超过 2000 个）、共用出口的网段（账号超过 50 个）。
     *
     * @return list<array<string,mixed>>
     */
    private static function generate(): array
    {
        mt_srand(20261216, MT_RAND_MT19937);
        $pick = static fn(array $list) => $list[mt_rand(0, count($list) - 1)];
        $known = [
            'youtube.com', 'www.youtube.com', 'rr3---sn-x.googlevideo.com', 'netflix.com', 'api.netflix.com', 'i.ytimg.com',
            'www.google.com', 'google.com.hk', 'fonts.gstatic.com', 'graph.facebook.com', 'scontent.cdninstagram.com',
            'open.spotify.com', '91.108.4.17', '91.108.56.130', '149.154.167.51', '185.76.151.3',
        ];
        $special = [
            '', '[redacted]', 'Example.COM.', 'example.com:443', 'localhost', '1.2.3.04', 'www.bbc.co.uk', 'news.bbc.co.uk',
            'a.b.example.uk', '2001:db8:aa::1', '2001:db8:aa:1::2', '::ffff:1.2.3.4', 'fe80::1%eth0', '.', 'x.co', 'WWW.YouTube.com',
        ];
        $host = static function () use ($pick, $known, $special): string {
            $r = mt_rand(1, 100);
            return match (true) {
                $r <= 30 => $pick($known),
                $r <= 36 => $pick($special),
                $r <= 46 => '203.0.' . mt_rand(0, 40) . '.' . mt_rand(1, 254),
                $r <= 52 => 'cdn' . mt_rand(1, 3) . '.shop' . mt_rand(1, 60) . '.co.uk',
                default => 'www.site' . mt_rand(1, 700) . '.com',
            };
        };
        $uid = static fn(): int => (int) floor(400 * (mt_rand() / mt_getrandmax()) ** 3) + 1;
        $source = static function (int $uid) use ($pick): string {
            $r = mt_rand(1, 100);
            return match (true) {
                $r <= 60 => sprintf('100.64.%d.%d', intdiv($uid, 50), $uid % 50 + mt_rand(0, 1)),
                $r <= 75 => '198.51.100.7',
                $r <= 90 => sprintf('2001:db8:%x:%x::%x', $uid % 3, mt_rand(0, 2), mt_rand(1, 3)),
                $r <= 95 => '192.0.2.' . mt_rand(1, 254),
                default => $pick(['', 'not-an-ip', '01.2.3.4']),
            };
        };
        $port = static function () use ($pick): string {
            $r = mt_rand(1, 100);
            return match (true) {
                $r <= 40 => '443',
                $r <= 60 => '80',
                $r <= 65 => '53',
                $r <= 75 => (string) mt_rand(1, 1023),
                $r <= 95 => (string) mt_rand(1024, 65535),
                default => $pick(['', 'x', '-1', '70000', '8443abc']),
            };
        };
        $seconds = static function () use ($pick): string {
            return mt_rand(1, 4) === 1
                ? sprintf('%.3f', mt_rand(0, 100000) / 1000)
                : $pick(['0', '0.05', '0.5', '1', '1.25', '12.345', '599.9', '600', '601.5', '3600', '86399.999', '', 'abc', '-3']);
        };
        $bytes = static fn(): string => (string) $pick([0, 0, 0, 100, 100, 1000, 4096, 65536, mt_rand(0, 10000000), 20000000, -5]);
        $line = static function () use ($pick, $host, $uid, $source, $port, $seconds, $bytes): string {
            $u = $uid();
            $cols = [
                (string) $u, (string) (1797300000 + mt_rand(0, 86400)), $seconds(), mt_rand(1, 10) <= 7 ? 'tcp' : 'udp',
                $host(), $port(), $pick(['direct', 'direct', 'direct', 'warp', 'warp', '', 'block', 'hk-relay']), $source($u),
                $bytes(), $bytes(), $pick(['1', '1', '1', '1', '1', '1', '0', '0', '1 ', 'yes']),
            ];
            $r = mt_rand(1, 100);
            if ($r <= 1) {
                $cols[0] = $pick(['0', 'abc', '-5', '']);
            } elseif ($r <= 2) {
                $cols = array_slice($cols, 0, mt_rand(1, 10));
            } elseif ($r <= 3) {
                $cols[] = 'extra';
            }
            return implode("\t", $cols);
        };
        $group = static function (int $n) use ($line): string {
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[] = $line();
            }
            return implode("\n", $out) . "\n";
        };

        $nodes = [['vless', 1], ['vless', 2], ['vmess', 10], ['hysteria2', 3], ['trojan', 7], ['shadowsocks', 22]];
        $specs = [];
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $inRound = [];
            foreach ($nodes as [$type, $id]) {
                $count = mt_rand(3, 5);
                for ($k = 0; $k < $count; $k++) {
                    $groups = [];
                    for ($g = mt_rand(1, 3); $g > 0; $g--) {
                        $groups[] = gzencode($group(mt_rand(50, 250)), 6);
                    }
                    $inRound[] = ['node_type' => $type, 'node_id' => $id, 'round' => $round, 'hour' => mt_rand(0, 23), 'groups' => $groups];
                }
            }
            // 边角：扫端口的用户、空批次、读不到的段、解出来是空的段、长度为 0 的段
            if ($round === 2) {
                $scan = [];
                for ($k = 0; $k < 2300; $k++) {
                    $scan[] = implode("\t", ['9', '1797310000', '0.2', 'tcp', '198.18.' . ($k % 256) . '.' . intdiv($k, 256), (string) (1024 + $k * 7), 'direct', '100.64.0.9', '60', '0', '1']);
                }
                $inRound[] = ['node_type' => 'trojan', 'node_id' => 7, 'round' => 2, 'hour' => 4, 'groups' => [gzencode(implode("\n", $scan) . "\n", 6)]];
                $inRound[] = ['node_type' => 'vless', 'node_id' => 2, 'round' => 2, 'hour' => 5, 'groups' => []];
                $inRound[] = ['node_type' => 'vmess', 'node_id' => 10, 'round' => 2, 'hour' => 6, 'groups' => [gzencode($group(30), 6), 'not gzip at all', gzencode('', 6), '']];
            }
            shuffle($inRound);
            $specs[$round] = $inRound;
        }

        // 编号：按到达的轮次递增；第 1 轮里空出一个号，第 3 轮的一个批次用它（晚提交的小号）
        $batches = [];
        $next = 1;
        $hole = 4;
        $late = array_pop($specs[3]);
        foreach ($specs as $round => $list) {
            foreach ($list as $spec) {
                if ($next === $hole) {
                    $next++;
                }
                $batches[] = self::object($spec, $next++);
            }
        }
        $batches[] = self::object($late, $hole);
        return $batches;
    }

    private static function object(array $spec, int $id): array
    {
        $body = '';
        $offsets = [];
        foreach ($spec['groups'] as $g) {
            $offsets[] = strlen($body);
            $body .= $g;
        }
        return [
            'id' => $id,
            'node_type' => $spec['node_type'],
            'node_id' => $spec['node_id'],
            'dt' => self::DT,
            'hour' => $spec['hour'],
            'round' => $spec['round'],
            'created_at' => 1797300000 + $id * 10 + ($spec['round'] === 3 && $id === 4 ? 5000 : 0),
            'object_key' => sprintf('%s-%d-%05d.bin', $spec['node_type'], $spec['node_id'], $id),
            'bytes' => strlen($body),
            'offsets' => $offsets,
            'body' => $body,
        ];
    }
}
