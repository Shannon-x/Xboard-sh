<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 接口没写提示的校验规则，也要给用户一句看得懂的话：以前会直接显示 validation.max.string */
class ValidationMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_with_an_overlong_password_gets_a_readable_message(): void
    {
        $payload = ['email' => 'user@example.com', 'password' => str_repeat('a', 65)];

        $this->postJson('/api/v1/passport/auth/login', $payload)
            ->assertStatus(422)
            ->assertJsonPath('errors.password.0', '密码最多 64 个字符');
        $this->postJson('/api/v1/passport/auth/login', $payload, ['Content-Language' => 'zh-TW'])
            ->assertStatus(422)
            ->assertJsonPath('errors.password.0', '密碼最多 64 個字元');
    }
}
