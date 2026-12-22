<?php

namespace Tests\Feature;

use App\Events\UserEvent;
use App\Models\CarotRecharge;
use App\Models\CarotToolAttempt;
use App\Models\User;
use App\Services\CarotManualResolution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class CarotSuccessBatchTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private isolatedRefresh; }

    private const BASE = '/app/v3/carot/recharges/';

    private const SECRET = 'fixture-only-carot-signed-requests-32-characters';

    private const TOOL = 'fixture-carot';

    private const PROVIDER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function refreshDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \LogicException('Only isolated SQLite :memory: is allowed for this test.');
        }
        $this->isolatedRefresh();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([UserEvent::class]);
        config([
            'trading_v3.enabled' => true,
            'trading_v3.hmac_secret' => self::SECRET,
            'trading_v3.tool_id' => self::TOOL,
            'services.carot_app_key' => 'fixture-only',
        ]);
    }

    private function signed(string $path, ?array $post = null)
    {
        $url = self::BASE.$path;
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $method = $post === null ? 'GET' : 'POST';
        $hash = hash('sha256', $post === null ? '' : json_encode($post, JSON_THROW_ON_ERROR));
        $canonical = implode("\n", [$method, $url, self::TOOL, $time, $nonce, $hash]);
        $headers = [
            'X-Tool-Id' => self::TOOL, 'X-Tool-Timestamp' => $time, 'X-Tool-Nonce' => $nonce,
            'X-Tool-Signature' => hash_hmac('sha256', $canonical, self::SECRET),
        ];

        return $post === null ? $this->get($url, [...$headers, 'Accept' => 'application/json']) : $this->postJson($url, $post, $headers);
    }

    private function order(?User $buyer = null): CarotRecharge
    {
        return CarotRecharge::create([
            'user_id' => ($buyer ?? User::factory()->create(['balance' => 91000]))->id,
            'account_name' => 'fixture@example.test', 'server_id' => 21,
            'amount' => 10000, 'charge_amount' => 9000, 'carot' => 10,
            'transaction_code' => 'CAROT-'.Str::uuid(), 'status' => 'pending',
        ]);
    }

    private function attempt(CarotRecharge $order, int $state = 1): array
    {
        $key = (string) Str::uuid();

        return [
            'action' => 'save', 'attemptKey' => $key, 'providerKey' => self::PROVIDER,
            'journal' => [
                'OrderId' => $order->id, 'AttemptKey' => $key, 'State' => $state,
                'BaselineHistoryId' => 100, 'SubmissionStartedAtUtc' => now()->subMinutes(5)->toISOString(),
                'UpdatedAtUtc' => now()->toISOString(), 'RawResponse' => 'do-not-store',
                'ReceiptContext' => [
                    'Account' => $order->account_name, 'Server' => '21', 'Denomination' => 10000,
                    'Quantity' => 1, 'ProviderKey' => self::PROVIDER, 'ShopCode' => $order->transaction_code,
                    'ChargedAmount' => 9000, 'BackendKey' => str_repeat('b', 64), 'Password' => 'do-not-store',
                ],
            ],
        ];
    }

    private function retry(array $attempt): array
    {
        $key = (string) Str::uuid();

        return [...$attempt, 'attemptKey' => $key, 'journal' => [
            ...$attempt['journal'], 'AttemptKey' => $key, 'State' => 0, 'BaselineHistoryId' => 102,
            'PreviousAttemptKey' => $attempt['attemptKey'], 'ResubmissionCount' => 1,
            'SubmissionStartedAtUtc' => now()->toISOString(),
        ]];
    }

    public function test_only_signed_v3_advertises_and_authorizes_batch_and_checks_all_ids_before_writing(): void
    {
        $order = $this->order();
        $this->signed('pending')->assertOk()->assertJsonPath('supports_success_batch', true);
        $this->withHeader('X-App-Key', 'fixture-only')->getJson('/api/app/carot/recharges/pending')
            ->assertOk()->assertJsonMissingPath('supports_success_batch');
        $this->postJson(self::BASE.'success-batch', ['items' => [['id' => $order->id]]])->assertUnauthorized();
        $item = ['id' => $order->id];
        foreach ([[], [$item, $item], [$item, []], [['id' => true]], [$item, ['id' => -1]], array_map(fn ($n) => ['id' => $n], range(1, 21))] as $items) {
            $this->signed('success-batch', ['items' => $items])->assertUnprocessable();
        }
        $this->assertSame('pending', $order->fresh()->status);
        Event::assertNotDispatched(UserEvent::class);
    }

    public function test_independent_success_replay_and_deferred_metadata_keep_exact_money_and_events(): void
    {
        $buyer = User::factory()->create(['balance' => 82000]);
        $a = $this->order($buyer);
        $b = $this->order($buyer);
        $items = [
            ['id' => $a->id, 'message' => 'OK', 'api_response' => ['first']],
            ['id' => $b->id, 'provider_topup_id' => '453', 'provider_balance_after' => 0],
        ];
        $this->signed('success-batch', compact('items'))->assertOk()->assertJsonPath('success', true)
            ->assertJsonCount(2, 'results')->assertJsonPath('results.0.id', $a->id)
            ->assertJsonPath('results.0.http_status', 200)->assertJsonPath('results.0.data.status.value', 'success')
            ->assertJsonPath('results.0.data.provider_topup_id', null)
            ->assertJsonPath('results.1.data.provider_balance_after', 0);
        $processed = $a->fresh()->processed_at;
        $this->travel(3)->minutes();
        $items[0] = ['id' => $a->id, 'provider_topup_id' => '454', 'provider_balance_after' => 97500];
        for ($i = 0; $i < 2; $i++) {
            $this->signed('success-batch', compact('items'))->assertOk()
                ->assertJsonPath('results.0.success', true)->assertJsonPath('results.1.success', true)
                ->assertJsonPath('results.0.data.provider_topup_id', '454')
                ->assertJsonPath('results.0.data.provider_balance_after', 97500);
        }
        $this->signed($a->id.'/success', ['message' => 'replay'])->assertOk()->assertJsonPath('data.provider_topup_id', '454');
        $this->assertSame($a->transaction_code, $a->fresh()->transaction_code);
        $this->assertSame(['first'], $a->fresh()->api_response);
        $this->assertTrue($processed->eq($a->fresh()->processed_at));
        $this->assertSame(82000, (int) $buyer->fresh()->balance);
        $stats = DB::table('carot_recharge_statistics')->where('type', 'daily')
            ->where('user_id', $buyer->id)->where('server_id', 21)->first();
        $this->assertSame(2, (int) $stats->success_transactions);
        $this->assertSame(18000, (int) $stats->total_amount);
        $this->assertSame(20, (int) $stats->total_carot);
        Event::assertDispatchedTimes(UserEvent::class, 2);
    }

    public function test_one_invalid_receipt_admin_refund_or_unknown_id_does_not_stop_other_orders(): void
    {
        $a = $this->order();
        $b = $this->order();
        $c = $this->order();
        $d = $this->order();
        $e = $this->order();
        $this->signed($a->id.'/success', ['provider_topup_id' => '4'])->assertOk();
        $this->signed($b->id.'/attempt', $this->attempt($b))->assertOk();
        app(CarotManualResolution::class)->resolve($b->id, User::factory()->create(),
            ['action' => 'refund', 'message' => 'fixture'], null, null);

        $items = [
            ['id' => $a->id, 'provider_topup_id' => '444'],
            ['id' => $b->id, 'provider_topup_id' => '4'],
            ['id' => $c->id, 'provider_balance_after' => -123],
            ['id' => 99999999], ['id' => $d->id, 'provider_topup_id' => '4'],
            ['id' => $e->id, 'provider_topup_id' => '555'],
        ];
        $response = $this->signed('success-batch', compact('items'))->assertOk()
            ->assertJsonPath('success', true)->assertJsonPath('results.1.code', 'order_resolved')
            ->assertJsonPath('results.1.data.id', $b->id)->assertJsonPath('results.1.data.status', 'failed')
            ->assertJsonPath('results.5.data.provider_topup_id', '555');
        $this->assertSame([409, 409, 422, 404, 422, 200], array_column($response->json('results'), 'http_status'));
        $this->assertSame([false, false, false, false, false, true], array_column($response->json('results'), 'success'));
        $this->assertSame('4', $a->fresh()->provider_topup_id);
        $this->assertSame(100000, (int) $b->user->fresh()->balance);
        $this->assertSame('pending', $c->fresh()->status);
        $this->assertSame('pending', $d->fresh()->status);
        $this->assertSame('success', $e->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_atomic_retry_binds_original_context_once_and_survives_old_client_resave_and_replay(): void
    {
        foreach ([0, 1] as $state) {
            $order = $this->order();
            $url = $order->id.'/attempt';
            $first = $this->attempt($order, $state);
            $retry = $this->retry($first);
            $this->signed($url, $retry)->assertConflict();
            $this->signed($url, $first)->assertOk();
            $invalid = $retry;
            $invalid['journal']['ReceiptContext']['Account'] = 'wrong';
            $this->signed($url, $invalid)->assertConflict();
            $invalid = $retry;
            $invalid['journal']['PreviousAttemptKey'] = (string) Str::uuid();
            $this->signed($url, $invalid)->assertConflict();
            $this->signed($url, $retry)->assertOk()->assertJsonPath('ok', true);
            $this->signed($url, $retry)->assertOk();
            $this->signed($url, $first)->assertConflict();
            $this->signed($url, $this->retry($first))->assertConflict();
            $this->signed($url, $this->retry($retry))->assertConflict();
            $this->signed($url, [...$first, 'action' => 'clear'])->assertConflict();
            $oldClient = $retry;
            unset($oldClient['journal']['ReceiptContext'], $oldClient['journal']['PreviousAttemptKey'], $oldClient['journal']['ResubmissionCount']);
            $oldClient['journal']['State'] = 1;
            $this->signed($url, $oldClient)->assertOk();
            $this->signed($url.'?providerKey='.self::PROVIDER)->assertOk()
                ->assertJsonPath('data.AttemptKey', $retry['attemptKey'])
                ->assertJsonPath('data.ResubmissionCount', 1)
                ->assertJsonPath('data.PreviousAttemptKey', $first['attemptKey'])
                ->assertJsonPath('data.PreviousAttempt.BaselineHistoryId', 100)
                ->assertJsonPath('data.ReceiptContext.BackendKey', str_repeat('b', 64))
                ->assertJsonMissingPath('data.RawResponse')->assertJsonMissingPath('data.ReceiptContext.Password');
            $this->assertSame(1, CarotToolAttempt::whereKey($order->id)->count());
        }
    }

    public function test_confirmed_attempt_is_never_replaced_even_before_success_callback(): void
    {
        $order = $this->order();
        $url = $order->id.'/attempt';
        $first = $this->attempt($order, 2);
        $this->signed($url, $first)->assertOk();
        $this->signed($url, $this->retry($first))->assertConflict();
        $this->assertSame($first['attemptKey'], $order->toolAttempt->attempt_key);
    }

    public function test_partial_receipt_with_zero_balance_cannot_be_replaced_as_an_empty_history(): void
    {
        $order = $this->order();
        $url = $order->id.'/attempt';
        $first = $this->attempt($order);
        $retry = $this->retry($first);
        $first['journal']['ProviderBalanceAfter'] = 0;
        $first['journal']['ResubmissionCount'] = null;
        $this->signed($url, $first)->assertOk();
        $this->signed($url, $retry)->assertConflict();
        $this->signed($url.'?providerKey='.self::PROVIDER)->assertOk()
            ->assertJsonPath('data.AttemptKey', $first['attemptKey'])
            ->assertJsonPath('data.ProviderBalanceAfter', 0)
            ->assertJsonMissingPath('data.ResubmissionCount');
    }
}
