<?php

use App\Support\SubscriptionDomainTemplatePatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 库里的 surge、surfboard 订阅模板：订阅域名规则 DOMAIN,$subs_domain,DIRECT 改走 Proxy。
 * Clash 系（clash、clashmeta、stash）的订阅域名规则在代码里插入，不在模板里，不用改库。
 * 对不上的模板原样跳过；down() 只把这两行改回去。
 */
return new class extends Migration
{
    private array $templateNames = ['surge', 'surfboard'];

    public function up(): void
    {
        $this->rewrite(fn (string $content) => SubscriptionDomainTemplatePatch::apply($content));
    }

    public function down(): void
    {
        $this->rewrite(fn (string $content) => SubscriptionDomainTemplatePatch::revert($content));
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
