<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Auth\MailLinkService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 临时令牌（邮件链接 / 快捷登录）兑换登录：/passport/auth/token2Login?verify=…
 */
class TempTokenLoginTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'email' => Str::random(12) . '@example.test', 'password' => 'test',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ]);
    }

    private function issue(User $user): string
    {
        $url = (string) app(LoginService::class)->generateQuickLoginUrl($user);
        $this->assertSame(1, preg_match('/verify=([^&]+)/', $url, $m));
        return $m[1];
    }

    /** 上游 v2board #397：verify 传成数组时 Cache::get(数组) 把请求里的值当成用户 ID，任意账号可登录。 */
    public function test_an_array_token_cannot_name_the_user_to_log_in_as(): void
    {
        $user = $this->user();
        foreach (['v1', 'v2'] as $version) {
            foreach (["verify[{$user->id}]={$user->id}", "verify[]={$user->id}"] as $query) {
                $this->getJson("/api/{$version}/passport/auth/token2Login?{$query}")
                    ->assertStatus(422)->assertJsonMissingPath('data');
            }
        }
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_only_well_formed_tokens_are_looked_up(): void
    {
        $user = $this->user();
        foreach (['abc', str_repeat('A', 32), str_repeat('a', 31), str_repeat('a', 33), str_repeat('a', 32) . "\n"] as $bad) {
            Cache::put(CacheKey::get('TEMP_TOKEN', $bad), $user->id, 60);
            $this->assertNull(app(MailLinkService::class)->handleTokenLogin($bad), json_encode($bad));
        }
        $this->getJson('/api/v1/passport/auth/token2Login?verify=abc')->assertStatus(400)->assertJsonMissingPath('data');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', Helper::guid(), '签发的令牌要能通过格式校验');
    }

    public function test_a_token_logs_in_once(): void
    {
        $user = $this->user();
        $code = $this->issue($user);
        $this->getJson("/api/v1/passport/auth/token2Login?verify={$code}")->assertOk()->assertJsonPath('data.token', $user->token);
        $this->getJson("/api/v1/passport/auth/token2Login?verify={$code}")->assertStatus(400);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_a_token_taken_by_a_concurrent_request_is_rejected(): void
    {
        $code = $this->issue($this->user());
        // 读到令牌之后、删掉之前，另一个请求已经用它登录了
        User::retrieved(fn () => Cache::forget(CacheKey::get('TEMP_TOKEN', $code)));
        $this->assertNull(app(MailLinkService::class)->handleTokenLogin($code));
    }
}
