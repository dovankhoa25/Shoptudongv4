<?php

namespace Tests\Feature;

use App\Models\CardType;
use App\Models\User;
use App\Services\Deposit\CardRechargeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

class OriginIpErrorResponseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.5']);
    }

    public function test_card_submission_does_not_return_infrastructure_exception_details(): void
    {
        config()->set('services.turnstile.site_key', 'test-captcha-public');
        config()->set('services.turnstile.secret', 'test-captcha-secret');
        config()->set('cors.static_allowed_origins', ['https://123nick.com']);
        Http::preventStrayRequests();
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true, 'hostname' => '123nick.com', 'action' => 'recharge_card',
            ]),
        ]);
        CardType::create(['telco' => 'viettel', 'discount_rate' => 20, 'status' => true]);
        Passport::actingAs(User::factory()->create(), ['balance:deposit']);
        $this->mock(CardRechargeService::class)->shouldReceive('submit')->once()
            ->andThrow(new \RuntimeException('Connection failed at 203.0.113.42:3306 /srv/private'));

        $response = $this->postJson('/api/recharge/card', [
            'captcha' => 'valid-token',
            'telco' => 'VIETTEL', 'amount' => 100000,
            'card_code' => 'TESTCARD123', 'card_serial' => 'TESTSERIAL123',
        ])->assertStatus(503)->assertJsonPath('success', false);

        $this->assertStringNotContainsString('203.0.113.42', $response->getContent());
        $this->assertStringNotContainsString('/srv/private', $response->getContent());
        $this->assertDatabaseCount('cards', 0);
    }

    public function test_callback_does_not_return_infrastructure_exception_details(): void
    {
        $this->mock(CardRechargeService::class)->shouldReceive('processCallback')->once()
            ->andThrow(new \RuntimeException('Connection failed at 203.0.113.42:3306 /srv/private'));

        $response = $this->postJson('/api/charge/callback', [
            'code' => 'TESTCARD123', 'serial' => 'TESTSERIAL123',
            'callback_sign' => str_repeat('a', 32), 'status' => 1,
        ])->assertStatus(503)->assertJsonPath('message', 'Tạm thời chưa thể xử lý callback.');

        $this->assertStringNotContainsString('203.0.113.42', $response->getContent());
        $this->assertStringNotContainsString('/srv/private', $response->getContent());
    }
}
