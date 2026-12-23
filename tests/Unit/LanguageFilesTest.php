<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 三份语言文件要和代码里用到的文案对得上。漏了的话，中文用户会看到英文原句，
 * 校验失败时甚至会看到 validation.max.string 这样的键名。
 */
class LanguageFilesTest extends TestCase
{
    private const LOCALES = ['zh-CN', 'zh-TW', 'en-US'];

    public static function locales(): array
    {
        return array_combine(self::LOCALES, array_map(fn (string $locale) => [$locale], self::LOCALES));
    }

    #[DataProvider('locales')]
    public function test_every_literal_message_in_code_is_translated(string $locale): void
    {
        $messages = json_decode(file_get_contents(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        $used = $this->literalMessages();
        $this->assertGreaterThan(200, count($used), '没有扫到代码里的文案，检查扫描规则');

        $this->assertSame([], array_values(array_diff(array_keys($used), array_keys($messages))));
    }

    public function test_locales_have_the_same_messages(): void
    {
        $keys = array_map(function (string $locale) {
            $keys = array_keys(json_decode(file_get_contents(lang_path("{$locale}.json")), true));
            sort($keys);
            return $keys;
        }, self::LOCALES);

        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame($keys[0], $keys[2]);
    }

    #[DataProvider('locales')]
    public function test_validation_messages_cover_every_laravel_rule(string $locale): void
    {
        $laravel = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
        unset($laravel['custom'], $laravel['attributes']);
        $ours = require lang_path("{$locale}/validation.php");
        unset($ours['attributes']);

        $expected = Arr::dot($laravel);
        $actual = Arr::dot($ours);
        $this->assertSame([], array_keys(array_diff_key($expected, $actual)));
        foreach ($expected as $key => $line) {
            $this->assertSame($this->placeholders($line), $this->placeholders($actual[$key]), "{$locale} validation.{$key} 的占位符和 Laravel 不一致");
        }
    }

    /** @return array<string, string> 文案 => 出处；billing.xxx 这类分组键不在 JSON 里，跳过 */
    private function literalMessages(): array
    {
        $found = [];
        foreach (['app', 'plugins', 'resources/views'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                preg_match_all('/(?<![\w>:])__\(\s*(\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\$])*")\s*[,)]/', file_get_contents($file->getPathname()), $matches);
                foreach ($matches[1] as $literal) {
                    $quote = $literal[0];
                    $text = str_replace(['\\' . $quote, '\\\\'], [$quote, '\\'], substr($literal, 1, -1));
                    if (!preg_match('/^[a-z_]+\.[\w.]*$/', $text)) {
                        $found[$text] = $file->getPathname();
                    }
                }
            }
        }
        return $found;
    }

    private function placeholders(string $line): array
    {
        preg_match_all('/:[a-z]+/', $line, $matches);
        $names = array_unique($matches[0]);
        sort($names);
        return $names;
    }
}
