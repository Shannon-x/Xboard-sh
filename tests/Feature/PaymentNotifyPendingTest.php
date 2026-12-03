<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 插件返回 ['pending' => true]（已验签、有意不确认的中间态，如 BEpusdt status=1「等待支付」）时：
 * 应答与拒绝完全相同（422 verify error，网关照旧重投），但只记 info，不再记成 verify failed。
 */
class PaymentNotifyPendingTest extends TestCase
{
    use RefreshDatabase;

    private function fakePlugin(mixed $result): Payment
    {
        $payment = Payment::create([
            'uuid' => Str::random(8),
            'payment' => 'BEpusdt',
            'name' => 'USDT',
            'icon' => null,
            'config' => ['api_token' => 't'],
            'enable' => true,
        ]);
        $plugin = new class ($result) {
            public array $config = [];
            public function __construct(private mixed $result) {}
            public function getPluginCode(): string { return 'bepusdt_test'; }
            public function setConfig(array $config): void { $this->config = $config; }
            public function notify($params) { return $this->result; }
        };
        HookManager::registerFilter('available_payment_methods', fn ($methods) => $methods + ['BEpusdt' => ['plugin_code' => 'bepusdt_test']]);
        app()->instance(PluginManager::class, new class ($plugin) extends PluginManager {
            public function __construct(private object $fake) {}
            public function getEnabledPaymentPlugins(): array { return [$this->fake]; }
        });
        return $payment;
    }

    public function test_pending_callback_is_answered_like_a_rejection_but_logged_as_info(): void
    {
        $payment = $this->fakePlugin(['pending' => true, 'status' => 1, 'order_id' => 'T1-abc']);
        Log::spy();

        $this->postJson("/api/v1/guest/payment/notify/BEpusdt/{$payment->uuid}", ['status' => 1])
            ->assertStatus(422)->assertJsonPath('message', 'verify error');

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context = []) => $message === '[payment] notify pending, not acknowledged'
            && $context['status'] === 1 && $context['order_id'] === 'T1-abc' && $context['method'] === 'BEpusdt')->once();
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    public function test_real_verify_failure_is_still_a_warning(): void
    {
        $payment = $this->fakePlugin(false);
        Log::spy();

        $this->postJson("/api/v1/guest/payment/notify/BEpusdt/{$payment->uuid}", ['status' => 2])
            ->assertStatus(422)->assertJsonPath('message', 'verify error');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === '[payment] notify rejected'
            && $context['reason'] === 'verify failed')->once();
    }
}
