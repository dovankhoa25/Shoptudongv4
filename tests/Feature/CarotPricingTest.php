<?php

namespace Tests\Feature;

use App\Events\UserEvent;
use App\Models\{CarotRecharge, Setting, User};
use App\Services\CarotPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Event};
use Laravel\Passport\Passport;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class CarotPricingTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private isolatedRefresh; }

    public function refreshDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:')
            throw new \LogicException('Only SQLite :memory: is allowed for this test.');
        $this->isolatedRefresh();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.carot_app_key' => 'carot-fixture-key']);
        Event::fake([UserEvent::class]);
    }

    private function prices(int $price): array
    {
        return array_map(fn ($amount) => ['amount' => $amount, 'price' => $amount === 10000 ? $price : $amount], CarotPricing::AMOUNTS);
    }

    private function purchase(User $user, array $override = [])
    {
        Passport::actingAs($user, ['*']);
        return $this->postJson('/api/carot/recharges', [...[
            'type' => 'one', 'account_name' => 'carot-fixture@example.test', 'server_id' => 1, 'amount' => 10000,
            'pricing_version' => app(CarotPricing::class)->data()['version'],
        ], ...$override]);
    }

    private function providerUpdate(CarotRecharge $job, array $body, string $action = 'success')
    {
        return $this->withHeader('X-App-Key', 'carot-fixture-key')->postJson("/api/app/carot/recharges/$job->id/$action", $body);
    }

    public function test_public_prices_default_to_face_value_and_settings_cache_is_invalidated(): void
    {
        $initial = $this->getJson('/api/carot/pricing')->assertOk()->json('data');
        $this->assertSame(['amount' => 10000, 'price' => 10000], $initial['prices'][0]);
        $updated = app(CarotPricing::class)->save(['prices' => $this->prices(9000)]);
        $this->assertNotSame($initial['version'], $updated['version']);
        $this->getJson('/api/carot/pricing')->assertOk()->assertJsonPath('data.prices.0.price', 9000);
        $this->assertDatabaseCount('settings', 1);
    }

    public function test_custom_price_is_authoritative_and_old_order_refund_uses_its_snapshot(): void
    {
        app(CarotPricing::class)->save(['prices' => $this->prices(9000)]);
        $user = User::factory()->create(['balance' => 100000]);
        $response = $this->purchase($user, ['price' => 1, 'charge_amount' => 1])->assertCreated()
            ->assertJsonPath('data.total_amount', 9000)->assertJsonPath('data.items.0.amount.value', 10000)
            ->assertJsonPath('data.items.0.charged_amount.value', 9000);
        $job = CarotRecharge::findOrFail($response->json('data.items.0.id'));
        $this->assertSame(91000, (int) $user->fresh()->balance);
        $this->assertSame(9000, $job->chargedAmount());
        app(CarotPricing::class)->save(['prices' => $this->prices(8000)]);
        $this->providerUpdate($job, [], 'failed')->assertOk();
        $this->assertSame(100000, (int) $user->fresh()->balance);
        $this->assertDatabaseHas('transactions', ['type' => 'carot_recharge_refund', 'amount' => 9000, 'related_id' => $job->id]);
        $this->providerUpdate($job, [], 'failed')->assertOk();
        $this->assertSame(100000, (int) $user->fresh()->balance);
        $this->assertSame(1, DB::table('transactions')->where('type', 'carot_recharge_refund')->count());
    }

    public function test_stale_or_missing_custom_quote_cannot_charge_and_legacy_default_still_works(): void
    {
        $user = User::factory()->create(['balance' => 100000]);
        $old = app(CarotPricing::class)->data()['version'];
        app(CarotPricing::class)->save(['prices' => $this->prices(9500)]);
        $this->purchase($user, ['pricing_version' => $old])->assertStatus(409)->assertJsonPath('code', 'pricing_changed');
        $this->purchase($user, ['pricing_version' => null])->assertStatus(409);
        $this->assertDatabaseCount('carot_recharges', 0);
        $this->assertSame(100000, (int) $user->fresh()->balance);
        app(CarotPricing::class)->save(['prices' => $this->prices(10000)]);
        $this->purchase($user, ['pricing_version' => null])->assertCreated();
        $this->assertSame(90000, (int) $user->fresh()->balance);
    }

    public function test_list_prices_are_summed_and_insufficient_wallet_never_partially_creates(): void
    {
        app(CarotPricing::class)->save(['prices' => $this->prices(9000)]);
        $poor = User::factory()->create(['balance' => 8000]);
        $this->purchase($poor)->assertStatus(422)->assertJsonPath('data.total_amount', 9000);
        $this->assertDatabaseCount('carot_recharges', 0);
        $rich = User::factory()->create(['balance' => 100000]);
        $this->purchase($rich, ['type' => 'list', 'list' => "one@example.test|1|10000\ntwo@example.test|2|20000"])
            ->assertCreated()->assertJsonPath('data.total_amount', 29000)->assertJsonPath('data.total', 2);
        $this->assertSame(71000, (int) $rich->fresh()->balance);
    }

    public function test_provider_receipt_is_private_to_tool_admin_and_does_not_replace_shop_code(): void
    {
        $user = User::factory()->create(['balance' => 100000]);
        $id = $this->purchase($user)->assertCreated()->json('data.items.0.id');
        $job = CarotRecharge::findOrFail($id); $shopCode = $job->transaction_code;
        $this->providerUpdate($job, ['provider_topup_id' => '987654321', 'provider_balance_after' => 123456.75,
            'api_response' => ['dealer' => 'private-cookie-fixture', 'raw' => '<html>balance=123456.75</html>'],
            'message' => 'Provider balance=123456.75'])->assertOk()
            ->assertJsonPath('data.provider_topup_id', '987654321')->assertJsonPath('data.provider_balance_after', 123456.75);
        $job->refresh(); $processed = $job->processed_at->toDateTimeString();
        $this->assertSame($shopCode, $job->transaction_code);
        $public = $this->getJson('/api/carot/recharges/'.$id)->assertOk()
            ->assertJsonPath('data.provider_topup_id', '987654321')->assertJsonPath('data.api_response', null)
            ->assertJsonMissingPath('data.provider_balance_after');
        $this->assertStringNotContainsString('123456.75', $public->getContent());
        $this->assertStringNotContainsString('private-cookie-fixture', $public->getContent());
        $this->travel(2)->minutes();
        $this->providerUpdate($job, [])->assertOk();
        $this->assertSame($processed, $job->fresh()->processed_at->toDateTimeString());
        $this->assertSame('123456.75', $job->fresh()->provider_balance_after);
        $this->providerUpdate($job, ['provider_topup_id' => 'different'])->assertStatus(409);
        $this->providerUpdate($job, ['provider_balance_after' => 12])->assertStatus(409);
        $private = (new \App\Http\Resources\Admin\CarotRechargeResource($job))->resolve();
        $this->assertSame(123456.75, $private['provider_balance_after']);
    }

    public function test_legacy_topup_code_becomes_provider_reference_and_metadata_cannot_cross_orders(): void
    {
        $user = User::factory()->create(['balance' => 100000]);
        $id = $this->purchase($user)->assertCreated()->json('data.items.0.id');
        $job = CarotRecharge::findOrFail($id); $code = $job->transaction_code;
        $this->providerUpdate($job, ['transaction_code' => '1234567'])->assertOk();
        $this->assertSame($code, $job->fresh()->transaction_code);
        $this->assertSame('1234567', $job->fresh()->provider_topup_id);
        $id2 = $this->purchase($user)->assertCreated()->json('data.items.0.id');
        $other = CarotRecharge::findOrFail($id2);
        $this->providerUpdate($other, ['provider_topup_id' => '1234567'])->assertStatus(422);
        $this->assertSame('pending', $other->fresh()->status);
        $this->providerUpdate($other, ['provider_balance_after' => -1])->assertStatus(422);
        $this->providerUpdate($other, [])->assertOk();
        $this->assertNull($other->fresh()->provider_balance_after);
    }

    public function test_pending_tool_feed_preserves_face_and_supplies_configured_selling_prices(): void
    {
        app(CarotPricing::class)->save(['prices' => $this->prices(9000)]);
        $user = User::factory()->create(['balance' => 100000]);
        $this->purchase($user)->assertCreated();
        $this->withHeader('X-App-Key', 'carot-fixture-key')->getJson('/api/app/carot/recharges/pending')->assertOk()
            ->assertJsonPath('pricing.0.price', 9000)
            ->assertJsonPath('data.0.amount.value', 10000)->assertJsonPath('data.0.charged_amount.value', 9000);
    }

    public function test_pricing_update_is_permission_scoped_and_validates_all_denominations(): void
    {
        foreach (['carot-recharges.view', 'carot-recharges.manage'] as $name) Permission::findOrCreate($name, 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole(Role::findOrCreate('ctv', 'web'))->givePermissionTo('carot-recharges.view');
        $this->actingAs($viewer, 'web')->putJson('/admin/carot-recharges/pricing', ['prices' => $this->prices(9000)])->assertForbidden();
        $manager = User::factory()->create();
        $manager->assignRole('ctv')->givePermissionTo('carot-recharges.manage');
        $this->actingAs($manager, 'web')->putJson('/admin/carot-recharges/pricing', ['prices' => $this->prices(9000)])
            ->assertOk()->assertJsonPath('data.prices.0.price', 9000);
        $invalid = $this->prices(9000); $invalid[0]['price'] = 0;
        $this->putJson('/admin/carot-recharges/pricing', ['prices' => $invalid])->assertStatus(422);
        $invalid = $this->prices(9000); $invalid[1]['amount'] = 10000;
        $this->putJson('/admin/carot-recharges/pricing', ['prices' => $invalid])->assertStatus(422);
        $this->putJson('/admin/carot-recharges/pricing', ['prices' => array_slice($this->prices(9000), 1)])->assertStatus(422);
        $this->assertSame(9000, app(CarotPricing::class)->data()['prices'][0]['price']);
    }

    public function test_success_statistics_track_paid_money_and_zero_dealer_balance_is_known(): void
    {
        app(CarotPricing::class)->save(['prices' => $this->prices(9000)]);
        $user = User::factory()->create(['balance' => 100000]);
        $id = $this->purchase($user)->assertCreated()->json('data.items.0.id');
        $job = CarotRecharge::findOrFail($id);
        $this->providerUpdate($job, ['provider_balance_after' => 0])->assertOk()
            ->assertJsonPath('data.provider_balance_after', 0);
        $this->assertSame('0.00', $job->fresh()->provider_balance_after);
        $stat = DB::table('carot_recharge_statistics')->where('type', 'daily')
            ->where('user_id', $user->id)->where('server_id', 1)->first();
        $this->assertSame(9000, (int) $stat->total_amount);
        $this->assertSame(10, (int) $stat->total_carot);
        $private = (new \App\Http\Resources\Admin\CarotRechargeResource($job->fresh()))->resolve();
        $this->assertSame(0.0, $private['provider_balance_after']);
        $this->getJson('/api/carot/recharges/'.$id)->assertOk()->assertJsonMissingPath('data.provider_balance_after');
    }

    public function test_remote_journal_keeps_receipt_metadata_when_an_older_client_resaves(): void
    {
        config(['trading_v3.enabled' => true, 'trading_v3.hmac_secret' => 'carot-journal-fixture-secret-at-least-32-characters',
            'trading_v3.tool_id' => 'carot-fixture']);
        $user = User::factory()->create(['balance' => 100000]);
        $id = $this->purchase($user)->assertCreated()->json('data.items.0.id');
        $path = "/app/v3/carot/recharges/$id/attempt";
        $key = (string) \Illuminate\Support\Str::uuid();
        $journal = ['OrderId' => $id, 'AttemptKey' => $key, 'State' => 2, 'BaselineHistoryId' => 1,
            'SubmissionStartedAtUtc' => now()->toIso8601String(), 'UpdatedAtUtc' => now()->toIso8601String(),
            'TransactionCode' => '12345', 'ProviderTopupId' => '12345', 'ProviderBalanceAfter' => 0];
        $body = ['providerKey' => str_repeat('a', 64), 'action' => 'save', 'attemptKey' => $key, 'journal' => $journal];
        $signed = function (array $data) use ($path) {
            $time = (string) time(); $nonce = bin2hex(random_bytes(16));
            $hash = hash('sha256', json_encode($data));
            $signature = hash_hmac('sha256', implode("\n", ['POST', $path, 'carot-fixture', $time, $nonce, $hash]),
                'carot-journal-fixture-secret-at-least-32-characters');
            return $this->postJson($path, $data, ['X-Tool-Id' => 'carot-fixture', 'X-Tool-Timestamp' => $time,
                'X-Tool-Nonce' => $nonce, 'X-Tool-Signature' => $signature]);
        };
        $signed($body)->assertOk();
        unset($body['journal']['ProviderTopupId'], $body['journal']['ProviderBalanceAfter']);
        $signed($body)->assertOk();
        $saved = json_decode(DB::table('carot_tool_attempts')->where('order_id', $id)->value('journal'), true);
        $this->assertSame('12345', $saved['ProviderTopupId']);
        $this->assertSame(0, $saved['ProviderBalanceAfter']);
        $body['journal']['ProviderTopupId'] = 'different';
        $signed($body)->assertStatus(409);
    }

    public function test_legacy_rows_without_price_snapshot_refund_the_original_face_value(): void
    {
        $user = User::factory()->create(['balance' => 90000]);
        $job = CarotRecharge::create(['user_id' => $user->id, 'account_name' => 'old@example.test', 'server_id' => 1,
            'amount' => 10000, 'carot' => 10, 'transaction_code' => 'CAROT-LEGACY', 'status' => 'pending']);
        app(CarotPricing::class)->save(['prices' => $this->prices(5000)]);
        $this->providerUpdate($job, [], 'failed')->assertOk();
        $this->assertSame(100000, (int) $user->fresh()->balance);
    }
}
