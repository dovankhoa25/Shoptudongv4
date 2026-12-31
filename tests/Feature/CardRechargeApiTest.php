<?php

namespace Tests\Feature;

use App\Events\UserEvent;
use App\Models\Card;
use App\Models\CardType;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CardRechargeApiTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const CAPTCHA_SUCCESS = ['success' => true, 'hostname' => '123nick.com', 'action' => 'recharge_card'];

    protected function setUp(): void
    {
        parent::setUp();
        // Simulate the real connection arriving through an allowed Cloudflare edge.
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.5']);

        Http::preventStrayRequests();
        config()->set('cors.static_allowed_origins', ['https://123nick.com']);
        config()->set('services.turnstile.site_key', 'test-captcha-public');
        config()->set('services.turnstile.secret', 'test-captcha-secret');
        config()->set('services.card_partner.url', 'https://partner.test/charging');
        config()->set('services.card_partner.id', 'partner-id');
        config()->set('services.card_partner.key', 'partner-secret');
        Event::fake([UserEvent::class]);
    }

    private function prepareCardSubmission(): array
    {
        CardType::create(['telco' => 'viettel', 'discount_rate' => 20, 'status' => true]);
        Passport::actingAs(User::factory()->create(), ['balance:deposit']);

        return [
            'telco' => 'viettel',
            'amount' => 100000,
            'card_code' => '1234567890',
            'card_serial' => 'SERIAL123456',
        ];
    }

    #[TestWith(['/api/recharge/card'])]
    #[TestWith(['/api/charge'])]
    public function test_missing_or_malformed_captcha_is_rejected_locally(string $url): void
    {
        $payload = $this->prepareCardSubmission();
        Http::fake();

        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('captcha');
        foreach ([' ', ['invalid'], str_repeat('x', 2049)] as $badInput) {
            $this->postJson($url, $payload + ['captcha' => $badInput])
                ->assertUnprocessable()->assertJsonValidationErrors('captcha');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('cards', 0);
    }

    #[TestWith(['/api/recharge/card'])]
    #[TestWith(['/api/charge'])]
    public function test_card_requires_a_valid_captcha_before_contacting_partner(string $url): void
    {
        $payload = $this->prepareCardSubmission();
        Http::fakeSequence(self::VERIFY_URL)
            ->push(['success' => false, 'error-codes' => ['invalid-input-response']])
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->push(['success' => true, 'hostname' => '123nick.com.example.test', 'action' => 'recharge_card']);

        foreach (['invalid-token' => 'không hợp lệ', 'expired-token' => 'đã hết hạn', 'wrong-host-token' => 'tên miền'] as $token => $message) {
            $this->postJson($url, $payload + ['captcha' => $token])
                ->assertUnprocessable()->assertJsonValidationErrors('captcha')
                ->assertJsonPath('message', fn (string $actual) => str_contains($actual, $message));
        }

        Http::assertSentInOrder([self::VERIFY_URL, self::VERIFY_URL, self::VERIFY_URL]);
        $this->assertDatabaseCount('cards', 0);
    }

    #[TestWith(['register', '123nick.com'])]
    #[TestWith([null, '123nick.com'])]
    #[TestWith(['recharge_card', 'shophhp.net'])]
    public function test_turnstile_token_must_match_the_card_action_and_request_origin(?string $action, string $hostname): void
    {
        config()->set('cors.static_allowed_origins', ['https://123nick.com', 'https://shophhp.net']);
        Http::fake([
            self::VERIFY_URL => Http::response(array_filter([
                'success' => true, 'action' => $action, 'hostname' => $hostname,
            ])),
        ]);

        $payload = $this->prepareCardSubmission() + ['captcha' => 'different-context'];
        $this->postJson('/api/recharge/card', $payload, ['Origin' => 'https://123nick.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('captcha');

        Http::assertSentInOrder([self::VERIFY_URL]);
        $this->assertDatabaseCount('cards', 0);
    }

    public function test_turnstile_token_from_a_registered_shop_cannot_be_replayed_on_the_other_endpoint(): void
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Registered shop', ['https://vanghhp.vn'], false, User::factory()->create(),
        );
        $client->forceFill([
            'is_first_party' => true,
            'allowed_origins' => json_encode(['https://vanghhp.vn']),
        ])->save();

        Http::fake([
            self::VERIFY_URL => Http::response(['success' => true, 'hostname' => 'vanghhp.vn', 'action' => 'recharge_card']),
            'https://partner.test/charging' => Http::response(['status' => 99]),
        ]);

        $payload = $this->prepareCardSubmission() + ['captcha' => 'single-use'];
        $this->withHeader('Origin', 'https://vanghhp.vn');
        $this->postJson('/api/recharge/card', $payload)->assertCreated();
        $payload['card_code'] = 'SECOND12345';
        $payload['card_serial'] = 'SECOND67890';
        $this->postJson('/api/charge', $payload)->assertUnprocessable()->assertJsonValidationErrors('captcha');

        Http::assertSentInOrder([self::VERIFY_URL, 'https://partner.test/charging']);
        $this->assertDatabaseCount('cards', 1);

        $payload['captcha'] = 'fresh-token';
        $this->postJson('/api/charge', $payload)->assertCreated();
        $this->assertDatabaseCount('cards', 2);
    }

    public function test_card_is_not_submitted_when_captcha_is_unavailable(): void
    {
        $payload = $this->prepareCardSubmission();
        Http::fakeSequence(self::VERIFY_URL)
            ->pushFailedConnection()
            ->pushStatus(502)
            ->push(['success' => false, 'error-codes' => ['invalid-input-secret']])
            ->push('invalid JSON');

        foreach (['network', 'gateway', 'bad-secret', 'malformed'] as $token) {
            $this->postJson('/api/recharge/card', $payload + ['captcha' => $token])
                ->assertServiceUnavailable()->assertJsonPath('error_code', 'CAPTCHA_UNAVAILABLE');
        }

        Http::assertSequencesAreEmpty();
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://partner.test/charging');
        $this->assertDatabaseCount('cards', 0);
    }

    public function test_turnstile_internal_error_is_reported_without_exposing_provider_details(): void
    {
        Log::spy();
        $payload = $this->prepareCardSubmission();
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => false, 'error-codes' => ['internal-error']]),
        ]);

        foreach (['/api/charge', '/api/recharge/card'] as $index => $endpoint) {
            $this->postJson($endpoint, $payload + ['captcha' => 'test-token-'.$index])->assertServiceUnavailable()
                ->assertJsonPath('error_code', 'CAPTCHA_UNAVAILABLE')
                ->assertDontSee('internal-error')->assertDontSee('test-token')->assertDontSee('test-captcha-secret');
        }

        Log::shouldHaveReceived('warning')->once()->with('Turnstile unavailable', ['reason' => 'verification']);
        Http::assertSentInOrder([self::VERIFY_URL, self::VERIFY_URL]);
        $this->assertDatabaseCount('cards', 0);
    }

    public function test_turnstile_configuration_exposes_only_the_current_public_key(): void
    {
        foreach (['site-key-1', 'site-key-2'] as $key) {
            config()->set('services.turnstile.site_key', $key);
            $response = $this->getJson('/api/turnstile')->assertOk()->assertExactJson(['site_key' => $key]);
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
    }

    #[TestWith(['', 'test-captcha-secret'])]
    #[TestWith(['test-captcha-public', ''])]
    #[TestWith(['test-captcha-secret', 'test-captcha-secret'])]
    public function test_missing_or_misconfigured_turnstile_keys_prevent_card_submission(string $siteKey, string $secret): void
    {
        config()->set('services.turnstile.site_key', $siteKey);
        config()->set('services.turnstile.secret', $secret);
        Http::fake();

        $this->getJson('/api/turnstile')->assertServiceUnavailable()
            ->assertJsonMissingPath('site_key')->assertDontSee('test-captcha-secret');
        $this->postJson('/api/charge', $this->prepareCardSubmission() + ['captcha' => 'test-token'])
            ->assertServiceUnavailable()->assertJsonPath('error_code', 'CAPTCHA_UNAVAILABLE');

        Http::assertNothingSent();
        $this->assertDatabaseCount('cards', 0);
    }

    public function test_user_submits_card_and_successful_callback_credits_discounted_amount_once(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response(self::CAPTCHA_SUCCESS),
            'https://partner.test/charging' => Http::response([
                'status' => 99,
                'message' => 'Pending',
                'trans_id' => 'PARTNER-001',
            ]),
        ]);

        $cardType = CardType::query()->create([
            'telco' => 'viettel',
            'discount_rate' => 20,
            'status' => true,
        ]);
        $user = User::factory()->create(['balance' => 10000]);
        Passport::actingAs($user, ['balance:deposit']);

        $response = $this->postJson('/api/recharge/card', [
            'captcha' => 'valid-token',
            'telco' => 'VIETTEL',
            'amount' => '100000',
            'card_code' => '1234567890',
            'card_serial' => 'SERIAL123456',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', Card::STATUS_PENDING)
            ->assertJsonPath('data.declared_value', 100000);

        $card = Card::query()->sole();
        $this->assertSame($cardType->id, $card->card_type_id);
        $this->assertFalse($card->loaded_type);
        $this->assertSame(99, $card->partner_status);
        $this->assertSame('Pending', $card->partner_message);
        $this->assertSame(200, $card->partner_http_status);
        $this->assertNotNull($card->partner_response_at);
        $this->assertNull($card->callback_received_at);

        Http::assertSentInOrder([
            fn (Request $request): bool => $request->url() === self::VERIFY_URL
                && $request->method() === 'POST' && $request->isForm()
                && $request['secret'] === 'test-captcha-secret'
                && $request['response'] === 'valid-token'
                && array_diff(array_keys($request->data()), ['secret', 'response', 'remoteip', 'idempotency_key']) === [],
            fn (Request $request): bool => $request->url() === 'https://partner.test/charging'
                && ! str_contains($request->body(), 'valid-token')
                && ! str_contains($request->body(), 'test-captcha-secret')
                && $request['request_id'] === $card->id
                && $request['partner_id'] === 'partner-id'
                && $request['sign'] === md5('partner-secret1234567890SERIAL123456'),
        ]);

        $callback = [
            'request_id' => $card->id,
            'telco' => 'VIETTEL',
            'code' => '1234567890',
            'serial' => 'SERIAL123456',
            'callback_sign' => md5('partner-secret1234567890SERIAL123456'),
            'status' => 1,
            'declared_value' => 100000,
            'value' => 100000,
            'amount' => 80000,
            'message' => 'SUCCESS',
            'trans_id' => 24353912,
        ];

        $this->postJson('/api/charge/callback', $callback)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('credited_amount', 80000)
            ->assertJsonPath('status', Card::STATUS_COMPLETED);

        $this->assertSame(90000, (int) $user->refresh()->balance);
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'type' => Transaction::TYPE_CARD_DEPOSIT,
            'amount' => 80000,
            'balance_before' => 10000,
            'balance_after' => 90000,
            'related_type' => Card::class,
            'related_id' => (string) $card->id,
            'idempotency_key' => 'card:'.$card->id,
        ]);

        $this->postJson('/api/charge/callback', $callback)
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('duplicate', true);

        $this->assertSame(90000, (int) $user->refresh()->balance);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame(1, $card->refresh()->partner_status);
        $this->assertSame('24353912', $card->trans_id);
        $this->assertNotNull($card->callback_received_at);
    }

    public function test_unknown_partner_status_is_failed_and_diagnostics_are_preserved(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response(self::CAPTCHA_SUCCESS),
            'https://partner.test/charging' => Http::response([
                'status' => 102,
                'message' => 'INPUT_DATA_INCORRECT',
            ]),
        ]);

        CardType::query()->create([
            'telco' => 'viettel',
            'discount_rate' => 20,
            'status' => true,
        ]);
        Passport::actingAs(User::factory()->create(), ['balance:deposit']);

        $this->postJson('/api/recharge/card', [
            'captcha' => 'valid-token',
            'telco' => 'viettel',
            'amount' => 100000,
            'card_code' => '9999999999',
            'card_serial' => 'SERIAL999999',
        ])->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Đối tác từ chối xử lý thẻ')
            ->assertJsonPath('data.status', Card::STATUS_FAILED)
            ->assertJsonPath('data.note', 'Đối tác từ chối xử lý thẻ')
            ->assertJsonMissingPath('data.partner_status')
            ->assertJsonMissingPath('data.partner_message')
            ->assertJsonMissingPath('data.partner_http_status')
            ->assertJsonMissingPath('data.partner_response_at')
            ->assertJsonMissingPath('data.callback_received_at');

        $card = Card::query()->sole();

        $this->assertSame(Card::STATUS_FAILED, $card->status);
        $this->assertSame(102, $card->partner_status);
        $this->assertSame('INPUT_DATA_INCORRECT', $card->partner_message);
        $this->assertSame(200, $card->partner_http_status);
        $this->assertNotNull($card->partner_response_at);
        $this->assertNull($card->callback_received_at);
    }

    public function test_card_endpoints_validate_scope_active_telco_duplicate_and_signature(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response(self::CAPTCHA_SUCCESS),
            'https://partner.test/charging' => Http::response(['status' => 99]),
        ]);

        CardType::query()->create([
            'telco' => 'viettel',
            'discount_rate' => 10,
            'status' => true,
        ]);
        CardType::query()->create([
            'telco' => 'disabled',
            'discount_rate' => 0,
            'status' => false,
        ]);

        $this->getJson('/api/card-types')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.telco', 'viettel');

        $payload = [
            'captcha' => 'valid-token',
            'telco' => 'viettel',
            'amount' => 100000,
            'card_code' => '1234567890',
            'card_serial' => 'SERIAL123456',
        ];

        $this->postJson('/api/charge', $payload)->assertUnauthorized();

        Passport::actingAs(User::factory()->create(), ['profile:write']);
        $this->postJson('/api/charge', $payload)->assertForbidden();
        Http::assertNothingSent();

        $user = User::factory()->create();
        Passport::actingAs($user, ['balance:deposit']);
        $this->postJson('/api/charge', $payload)->assertCreated();
        $payload['captcha'] = 'new-valid-token';
        $this->postJson('/api/charge', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('card_code');

        $card = Card::query()->sole();
        $this->postJson('/api/charge/callback', [
            'request_id' => $card->id,
            'code' => $card->code,
            'serial' => $card->serial,
            'callback_sign' => str_repeat('0', 32),
            'status' => 1,
            'value' => 100000,
        ])->assertUnauthorized()->assertJsonPath('success', false);

        $this->assertSame(0, (int) $user->refresh()->balance);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_invalid_callback_is_rejected_without_the_disabled_temporary_ingress_probe(): void
    {
        Log::spy();

        $this->postJson('/api/charge/callback', [
            'request_id' => 123,
            'status' => 99,
        ])->assertUnprocessable();

        // routes/api.php intentionally disables the temporary production ingress probe.
        Log::shouldNotHaveReceived('info', ['TEMP card partner callback reached Laravel before validation', \Mockery::any()]);
    }
}
