<?php

namespace App\Providers;

use App\Services\Abuse\AbuseState;
use App\Services\Abuse\RedisAbuseState;
use Illuminate\Support\ServiceProvider;

class AbuseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AbuseState::class, RedisAbuseState::class);
    }
}
