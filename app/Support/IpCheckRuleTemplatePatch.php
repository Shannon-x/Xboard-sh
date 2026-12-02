<?php

namespace App\Support;

/**
 * 测 IP 网站跟主选择组（$app_name）同出口 [ipcheck-20261202]
 *
 * 客户在主组里选哪个节点，ip.sb、ipinfo.io、ip-api.com 这类测 IP 网站测出来就是哪个节点，
 * 不再因为「🐟 漏网之鱼」被单独改成别的节点而对不上。
 *
 * 做法：给库里的 Clash 系模板（clashmeta、stash）加一个规则集和一条规则，不新增分组：
 *   - 规则集用 MetaCubeX 每天构建的 category-ip-geo-detect（约 1700 个测 IP / 查归属地 / 查泄漏网站），
 *     yaml 格式，mihomo、Stash、老 Clash Premium 都能读。名字取普通的 tools，
 *     客户端「规则」「连接」页只显示 RuleSet(tools) → 主组；原始配置文件里仍能看到清单地址。
 *   - 规则放在 RULE-SET,direct,DIRECT 之后：ip138、ipip.net、cip.cc 这些国内查询站仍按国内名单直连，
 *     广告拦截名单（含 iplogger 等记录 IP 的追踪站）也照旧优先；之后的 GEOIP,CN 等是 no-resolve，不影响域名连接。
 *
 * 只认模板里已有 rule-providers 和 RULE-SET,direct,DIRECT 的情况，找不到就原样返回；已经打过的不重复打。
 * revert() 只摘掉这里加的几行（规则集地址要对得上），运营在后台改过的其他内容不动。
 */
final class IpCheckRuleTemplatePatch
{
    public const PROVIDER = 'tools';

    public const MARKER = '[ipcheck-20261202]';

    public const URL = 'https://testingcf.jsdelivr.net/gh/MetaCubeX/meta-rules-dat@meta/geo/geosite/category-ip-geo-detect.yaml';

    public const RULE = 'RULE-SET,' . self::PROVIDER . ',$app_name';

    public static function apply(string $content): string
    {
        $newline = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\n|\r/', $content);
        if (!is_array($lines)) {
            return $content;
        }

        $providersIndex = self::topLevelKeyIndex($lines, 'rule-providers');
        $rulesIndex = self::topLevelKeyIndex($lines, 'rules');
        if ($providersIndex === null || $rulesIndex === null) {
            return $content;
        }

        $providersEnd = self::blockEnd($lines, $providersIndex);
        $rulesEnd = self::blockEnd($lines, $rulesIndex);

        // 已经打过（或运营自己建了同名规则集）就不动
        if (self::providerIndex($lines, $providersIndex, $providersEnd) !== null) {
            return $content;
        }
        for ($i = $rulesIndex + 1; $i < $rulesEnd; $i++) {
            if (preg_match('/^\s*-\s*RULE-SET\s*,\s*' . preg_quote(self::PROVIDER, '/') . '\s*,/', $lines[$i])) {
                return $content;
            }
        }

        $anchor = null;
        $ruleIndent = '  ';
        for ($i = $rulesIndex + 1; $i < $rulesEnd; $i++) {
            if (preg_match('/^(\s*)-\s*RULE-SET\s*,\s*direct\s*,\s*DIRECT\s*(?:#.*)?$/', $lines[$i], $m)) {
                $anchor = $i;
                $ruleIndent = $m[1];
                break;
            }
        }
        if ($anchor === null) {
            return $content;
        }

        // 照着已有规则集的缩进和写法（clashmeta 带 proxy: DIRECT，stash 不带）
        $keyIndent = '  ';
        $fieldIndent = '    ';
        $withProxyDirect = false;
        $foundKey = false;
        $lastContent = $providersIndex;
        for ($i = $providersIndex + 1; $i < $providersEnd; $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $lastContent = $i;
            if (!$foundKey && preg_match('/^(\s+)[^\s#:][^:]*:\s*$/', $line, $m)) {
                $keyIndent = $m[1];
                $foundKey = true;
                if (isset($lines[$i + 1]) && preg_match('/^(\s+)\S/', $lines[$i + 1], $f) && strlen($f[1]) > strlen($keyIndent)) {
                    $fieldIndent = $f[1];
                }
            }
            if (preg_match('/^\s+proxy:\s*["\']?DIRECT["\']?\s*$/', $line)) {
                $withProxyDirect = true;
            }
        }

        $providerLines = [
            $keyIndent . '# 测 IP 网站清单（MetaCubeX category-ip-geo-detect，约 1700 个域名），名字取普通的 tools，下面规则让它跟主选择组同出口 ' . self::MARKER,
            $keyIndent . self::PROVIDER . ':',
            $fieldIndent . 'type: http',
        ];
        if ($withProxyDirect) {
            $providerLines[] = $fieldIndent . 'proxy: DIRECT';
        }
        array_push(
            $providerLines,
            $fieldIndent . 'behavior: domain',
            $fieldIndent . 'url: "' . self::URL . '"',
            $fieldIndent . 'path: ./ruleset/meta/' . self::PROVIDER . '.yaml',
            $fieldIndent . 'interval: 86400'
        );

        $ruleLines = [
            $ruleIndent . '# 测 IP 网站跟「$app_name」主选择组同出口：客户在主组选哪个节点就测出哪个节点，不受漏网之鱼单独改选影响；放在国内名单之后，ip138、ipip 等国内查询站仍直连作对照 ' . self::MARKER,
            $ruleIndent . '- ' . self::RULE,
        ];

        // 先插文件里靠后的那段，再插靠前的，下标不会错位
        if ($anchor > $lastContent) {
            array_splice($lines, $anchor + 1, 0, $ruleLines);
            array_splice($lines, $lastContent + 1, 0, $providerLines);
        } else {
            array_splice($lines, $lastContent + 1, 0, $providerLines);
            array_splice($lines, $anchor + 1, 0, $ruleLines);
        }

        return implode($newline, $lines);
    }

    public static function revert(string $content): string
    {
        $newline = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\n|\r/', $content);
        if (!is_array($lines)) {
            return $content;
        }

        $remove = [];
        $providersIndex = self::topLevelKeyIndex($lines, 'rule-providers');
        if ($providersIndex !== null) {
            $providersEnd = self::blockEnd($lines, $providersIndex);
            $start = self::providerIndex($lines, $providersIndex, $providersEnd);
            if ($start !== null) {
                $keyIndent = strlen($lines[$start]) - strlen(ltrim($lines[$start], ' '));
                $end = $start + 1;
                $ours = false;
                while ($end < $providersEnd) {
                    $line = $lines[$end];
                    $trimmed = trim($line);
                    $indent = strlen($line) - strlen(ltrim($line, ' '));
                    if ($trimmed !== '' && $indent <= $keyIndent) {
                        break;
                    }
                    if (str_contains($line, self::URL)) {
                        $ours = true;
                    }
                    $end++;
                }
                // 规则集后面的空行原本就有，不跟着删
                while ($end > $start + 1 && trim($lines[$end - 1]) === '') {
                    $end--;
                }
                if ($ours) {
                    for ($i = $start; $i < $end; $i++) {
                        $remove[$i] = true;
                    }
                }
            }
        }

        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '#') && str_contains($trimmed, self::MARKER)) {
                $remove[$i] = true;
            }
            if (preg_match('/^\s*-\s*' . preg_quote(self::RULE, '/') . '\s*$/', $line)) {
                $remove[$i] = true;
            }
        }

        if (!$remove) {
            return $content;
        }

        return implode($newline, array_values(array_diff_key($lines, $remove)));
    }

    private static function topLevelKeyIndex(array $lines, string $key): ?int
    {
        foreach ($lines as $i => $line) {
            if (preg_match('/^' . preg_quote($key, '/') . ':\s*(?:#.*)?$/', $line)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * 顶层块的结束位置：下一个顶格的键（空行、注释不算）
     */
    private static function blockEnd(array $lines, int $start): int
    {
        for ($i = $start + 1; $i < count($lines); $i++) {
            $line = $lines[$i];
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (!preg_match('/^\s/', $line)) {
                return $i;
            }
        }

        return count($lines);
    }

    private static function providerIndex(array $lines, int $start, int $end): ?int
    {
        for ($i = $start + 1; $i < $end; $i++) {
            if (preg_match('/^\s+["\']?' . preg_quote(self::PROVIDER, '/') . '["\']?:\s*(?:#.*)?$/', $lines[$i])) {
                return $i;
            }
        }

        return null;
    }
}
