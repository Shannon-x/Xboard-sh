<?php

use App\Support\SubscribeDomainRule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 库里的 Surge / Surfboard 订阅模板：DOMAIN,$subs_domain,DIRECT → DOMAIN,$subs_domain,Proxy [subs-via-proxy-20261203]
 * Clash 系（clash、clashmeta、stash）的这条规则由代码插入，不在模板里，不用迁移。
 * 没有这行或没有 Proxy 组的模板原样跳过；down() 只把这一行改回直连。
 */
return new class extends Migration
{
    private array $templateNames = ['surge', 'surfboard'];

    public function up(): void
    {
        $this->rewrite(fn (string $name, string $content) => SubscribeDomainRule::patchTemplate($name, $content));
    }

    public function down(): void
    {
        $this->rewrite(fn (string $name, string $content) => SubscribeDomainRule::revertTemplate($content));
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

            $patched = $transform($name, $content);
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
