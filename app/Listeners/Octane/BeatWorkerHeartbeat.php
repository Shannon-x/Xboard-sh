<?php

namespace App\Listeners\Octane;

use App\Support\OctaneWorkerGuard;

/**
 * worker 启动、请求开始和结束时写一次心跳，顺带巡查别的 worker（见 OctaneWorkerGuard）。
 */
class BeatWorkerHeartbeat
{
    public function handle(mixed $event): void
    {
        OctaneWorkerGuard::beat();
    }
}
