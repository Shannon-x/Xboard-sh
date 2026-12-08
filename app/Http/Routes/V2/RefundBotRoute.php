<?php

namespace App\Http\Routes\V2;

use App\Http\Controllers\V2\RefundBot\BotController;
use Illuminate\Contracts\Routing\Registrar;

/**
 * 退款机器人（AirsufeRefundBot）的接口：/api/v2/refund-bot/*，Bearer 密钥鉴权（后台「退款」页生成）。
 * 没生成密钥时整组 404。机器人与面板同机部署时建议只走内网地址，不必对公网开放这组路径。
 */
class RefundBotRoute
{
    public function map(Registrar $router)
    {
        $router->group([
            'prefix' => 'refund-bot',
            'middleware' => 'refund.bot',
        ], function ($router) {
            $router->get('/sync', [BotController::class, 'sync']);
            $router->post('/ack', [BotController::class, 'ack']);
            $router->post('/reminded', [BotController::class, 'reminded']);
            $router->post('/digested', [BotController::class, 'digested']);
            $router->get('/operator', [BotController::class, 'operator']);
            $router->post('/action', [BotController::class, 'action']);
            $router->get('/pending', [BotController::class, 'pending']);
            $router->get('/lookup', [BotController::class, 'lookup']);
            $router->get('/qr', [BotController::class, 'qr']);
            $router->get('/stats', [BotController::class, 'stats']);
            $router->get('/settings', [BotController::class, 'settings']);
            $router->post('/settings', [BotController::class, 'saveSettings']);
            $router->post('/bind', [BotController::class, 'bind']);
        });
    }
}
