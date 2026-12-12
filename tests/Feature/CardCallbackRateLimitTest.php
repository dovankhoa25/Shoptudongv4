<?php

namespace Tests\Feature;

use App\Services\FrontendClientRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardCallbackRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'access_security.trusted_proxies' => [],
            'access_security.proxy_secret' => null,
            'financial_webhook_ingress.allowed_peer_networks' => [],
        ]);
        $this->mock(FrontendClientRegistry::class)->shouldReceive('allowedOrigins')->andReturn([]);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.25']);
        $this->freezeTime();
    }

    public function test_card_callback_accepts_any_peer_but_limits_each_ip_to_thirty_requests_per_minute(): void
    {
        for ($i = 0; $i < 30; $i++) {
            // Invalid payloads must reach validation and consume the same budget.
            $this->postJson('/api/charge/callback', [])->assertUnprocessable();
        }

        config(['traffic_monitor.enabled' => true, 'traffic_monitor.store' => 'database']);
        DB::enableQueryLog();
        $this->postJson('/api/charge/callback', [])
            ->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame([], DB::getQueryLog());
        $this->assertFalse($this->app['request']->attributes->get('_traffic_enabled'));

        config(['traffic_monitor.enabled' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::25'])
            ->postJson('/api/charge/callback', [])->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.25']);
        $this->travel(61)->seconds();
        $this->postJson('/api/charge/callback', [])->assertUnprocessable();
    }

    public static function alternatePaths(): array
    {
        return [
            ['/%61pi/charge/callback'],
            ['/api%2Fcharge/callback'],
            ['/api/charge/callback/'],
            ['/api/charge/callback?fresh=1'],
        ];
    }

    #[DataProvider('alternatePaths')]
    public function test_path_variants_and_forged_headers_cannot_reset_the_budget(string $path): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/charge/callback', [])->assertUnprocessable();
        }
        $this->postJson($path, [], [
            'X-Forwarded-For' => '198.51.100.10',
            'CF-Connecting-IP' => '198.51.100.11',
            'X-Real-IP' => '198.51.100.12',
        ])->assertTooManyRequests();
    }

    public function test_card_callback_budget_is_separate_from_other_financial_callbacks(): void
    {
        config([
            'financial_webhook_ingress.allowed_peer_networks' => ['203.0.113.25/32'],
            'services.sepay.webhook_key' => 'test-sepay-key',
        ]);
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/charge/callback', [])->assertUnprocessable();
        }
        $this->postJson('/api/charge/callback', [])->assertTooManyRequests();
        $this->postJson('/api/webhook/sepay', [])->assertUnauthorized();
        $this->postJson('/api/recharge/card', [])->assertUnauthorized();
        $this->postJson('/api/charge', [])->assertUnauthorized();
    }
}
