<?php

namespace App\Services\AccountDeletion;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\Mail\MailLane;
use Illuminate\Support\Facades\Cache;

/**
 * 注销用的邮箱验证码：发到账号当前的邮箱，5 分钟有效（与通用验证码邮件模板写的一致），错 5 次作废。
 * 给忘了密码、或者一直用 Google / 邮件链接登录的用户用；记得密码的直接输密码即可。
 */
final class DeletionCode
{
    public const TTL = 300;
    public const COOLDOWN = 60;
    public const DAILY_LIMIT = 10;
    public const MAX_ATTEMPTS = 5;

    /** @return array{resend_after: int} */
    public static function send(User $user): array
    {
        $now = time();
        $cooldownKey = self::key($user, 'cooldown');
        if (Cache::get($cooldownKey)) {
            throw new AccountDeletionException('code_cooldown', '验证码刚发过，请稍后再试');
        }
        $dayKey = self::key($user, 'day:' . date('Ymd', $now));
        $count = (int) Cache::get($dayKey, 0);
        if ($count >= self::DAILY_LIMIT) {
            throw new AccountDeletionException('code_daily_limit', '今天发送验证码的次数已达上限，请明天再试或改用密码验证');
        }
        Cache::put($dayKey, $count + 1, 86400);
        Cache::put($cooldownKey, 1, self::COOLDOWN);

        $code = (string) random_int(100000, 999999);
        Cache::put(self::key($user, 'code'), ['hash' => self::hash($user, $code), 'attempts' => 0], self::TTL);

        $name = admin_setting('app_name', 'XBoard');
        SendEmailJob::dispatch([
            'email' => (string) $user->email,
            'user_id' => (int) $user->id,
            'subject' => $name . ' 账号注销验证码',
            'template_name' => 'verify',
            'template_value' => [
                'name' => $name,
                'code' => $code,
                'url' => admin_setting('app_url'),
            ],
            'not_after' => $now + self::TTL,
        ], MailLane::INSTANT);

        return ['resend_after' => $now + self::COOLDOWN];
    }

    /** 核对验证码；对了就作废（一次性），错满 5 次也作废 */
    public static function verify(User $user, string $code): bool
    {
        $key = self::key($user, 'code');
        $entry = Cache::get($key);
        if (!is_array($entry) || !preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        if (hash_equals((string) ($entry['hash'] ?? ''), self::hash($user, $code))) {
            Cache::forget($key);
            return true;
        }
        $attempts = (int) ($entry['attempts'] ?? 0) + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            Cache::forget($key);
        } else {
            Cache::put($key, ['hash' => $entry['hash'], 'attempts' => $attempts], self::TTL);
        }
        return false;
    }

    private static function hash(User $user, string $code): string
    {
        // 绑定账号与邮箱：换过邮箱后旧验证码自然失效
        return hash_hmac('sha256', $user->id . '|' . strtolower((string) $user->email) . '|' . $code, (string) config('app.key'));
    }

    private static function key(User $user, string $suffix): string
    {
        return 'account_deletion_code:' . $user->id . ':' . $suffix;
    }
}
