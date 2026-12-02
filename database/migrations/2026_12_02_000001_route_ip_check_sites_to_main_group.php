<?php

use App\Support\IpCheckRuleTemplatePatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 给库里的 clashmeta、stash 订阅模板加上「测 IP 网站跟主选择组同出口」的规则集和规则。
 * 老 clash 模板不动：它的兜底本来就是 MATCH,$app_name。
 * 模板里没有 rule-providers 或 RULE-SET,direct,DIRECT 的（比如全新安装的默认模板）原样跳过。
 * down() 只摘掉这次加的几行。
 */
return new class extends Migration
{
    private array $templateNames = ['clashmeta', 'stash'];

    public function up(): void
    {
        $this->rewrite(fn (string $content) => IpCheckRuleTemplatePatch::apply($content));
    }

    public function down(): void
    {
        $this->rewrite(fn (string $content) => IpCheckRuleTemplatePatch::revert($content));
    }

    private function rewrite(callable $transform): void
    {
        foreach ($this->templateNames as $name) {
            $content = DB::table('v2_subscribe_templates')
                ->where('name', $name)
                ->value('content');

            if (!is_string($content) || $content === '') {
                continue;
            }

            $patched = $transform($content);
            if ($patched === $content) {
                continue;
            }

            DB::table('v2_subscribe_templates')
                ->where('name', $name)
                ->update([
                    'content' => $patched,
                    'updated_at' => now(),
                ]);

            try {
                Cache::store('redis')->forget("subscribe_template:{$name}");
            } catch (Throwable) {
                // Redis may not be available while migrations run in some deploy paths.
            }
        }
    }
};
