<?php

namespace Tests\Feature;

use App\Events\UserEvent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\{CarotRecharge, CarotToolAttempt, User};
use App\Services\{CarotManualResolution, TransactionService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Event};
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class CarotManualResolutionTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private isolatedRefresh; }

    public function refreshDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \LogicException('Only SQLite :memory: is allowed for this test.');
        }
        $this->isolatedRefresh();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([UserEvent::class]);
        config(['services.carot_app_key' => 'manual-carot-fixture-key']);
        foreach (['carot-recharges.view', 'carot-recharges.manage'] as $ability) Permission::findOrCreate($ability, 'web');
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('ctv', 'web'))->givePermissionTo('carot-recharges.manage');
        $this->actingAs($user, 'web');
        return $user;
    }

    private function order(?int $state = 1, ?int $charge = 9000, int $balance = 91000): CarotRecharge
    {
        $buyer = User::factory()->create(['balance' => $balance]);
        $order = CarotRecharge::create(['user_id' => $buyer->id, 'account_name' => 'fixture@example.test', 'server_id' => 21,
            'amount' => 10000, 'charge_amount' => $charge, 'carot' => 10,
            'transaction_code' => 'CAROT-'.Str::uuid(), 'status' => 'pending',
            'api_response' => ['original_evidence' => 'preserve-provider-evidence']]);
        if ($state !== null) {
            $key = (string) Str::uuid();
            CarotToolAttempt::create(['order_id' => $order->id, 'provider_key' => str_repeat('a', 64), 'attempt_key' => $key,
                'journal' => ['OrderId' => $order->id, 'AttemptKey' => $key, 'State' => $state, 'BaselineHistoryId' => 1,
                    'SubmissionStartedAtUtc' => now()->subMinutes(20)->toIso8601String(),
                    'UpdatedAtUtc' => now()->subMinutes(10)->toIso8601String(), 'Message' => 'Chưa có biên nhận']]);
        }
        return $order;
    }

    private function payload(string $action = 'refund', array $extra = []): array
    {
        return [...['action' => $action, 'provider_checked' => true, 'message' => 'Đã kiểm tra lịch sử nhà cung cấp.'], ...$extra];
    }

    private function resolve(CarotRecharge $order, array $payload)
    {
        return $this->postJson('/admin/carot-recharges/'.$order->id.'/resolve', $payload);
    }

    private function provider(CarotRecharge $order, string $action)
    {
        return $this->withHeader('X-App-Key', 'manual-carot-fixture-key')
            ->postJson('/api/app/carot/recharges/'.$order->id.'/'.$action, []);
    }

    public function test_refund_is_paid_snapshot_audited_idempotent_and_keeps_provider_journal(): void
    {
        $actor = $this->manager();
        $order = $this->order();
        $original = DB::table('carot_tool_attempts')->where('order_id', $order->id)->value('journal');
        $payload = $this->payload();
        $this->resolve($order, $payload)->assertOk()->assertJsonPath('replayed', false)
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.reconciliation.can_resolve', false);
        $this->assertSame(100000, (int) $order->user->fresh()->balance);
        $this->assertDatabaseHas('transactions', ['type' => 'carot_recharge_refund', 'amount' => 9000,
            'performed_by' => $actor->id, 'idempotency_key' => 'carot-recharge-refund:'.$order->id]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $actor->id, 'action' => 'carot.manual.refund', 'target_id' => $order->id]);
        $this->assertSame($original, DB::table('carot_tool_attempts')->where('order_id', $order->id)->value('journal'));
        $this->assertSame(['original_evidence' => 'preserve-provider-evidence'], $order->fresh()->api_response);
        $this->resolve($order, $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(100000, (int) $order->user->fresh()->balance);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->resolve($order, $this->payload('complete'))->assertStatus(409)->assertJsonPath('code', 'order_resolved');
        $this->provider($order, 'success')->assertStatus(409)->assertJsonPath('code', 'order_resolved')->assertJsonPath('data.status', 'failed');
        $this->provider($order, 'failed')->assertStatus(409)->assertJsonPath('code', 'order_resolved');
        $this->assertSame('failed', $order->fresh()->status);
    }

    public function test_completion_sets_receipt_and_statistics_without_changing_money_or_shop_code(): void
    {
        $this->manager();
        $order = $this->order();
        $code = $order->transaction_code;
        $payload = $this->payload('complete', ['provider_topup_id' => '7654321', 'provider_balance_after' => 0]);
        $this->resolve($order, $payload)->assertOk()->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.provider_topup_id', '7654321')->assertJsonPath('data.provider_balance_after', 0);
        $this->resolve($order, $payload)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame($code, $order->fresh()->transaction_code);
        $this->assertSame(91000, (int) $order->user->fresh()->balance);
        $this->assertSame('0.00', $order->fresh()->provider_balance_after);
        $stat = DB::table('carot_recharge_statistics')->where('type', 'daily')->where('user_id', $order->user_id)
            ->where('server_id', 21)->first();
        $this->assertSame(1, (int) $stat->success_transactions);
        $this->assertSame(9000, (int) $stat->total_amount);
        $this->assertSame(10, (int) $stat->total_carot);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->provider($order, 'success')->assertStatus(409)->assertJsonPath('code', 'order_resolved')
            ->assertJsonPath('data.status', 'success')->assertJsonPath('data.provider_balance_after', 0);
        $this->provider($order, 'failed')->assertStatus(409)->assertJsonPath('data.status', 'success');
        $this->assertStringStartsWith('Admin đã xác nhận', $order->fresh()->message);
    }

    public function test_permission_and_explicit_provider_check_are_required(): void
    {
        $viewer = User::factory()->create();
        $viewer->assignRole(Role::findOrCreate('ctv', 'web'))->givePermissionTo('carot-recharges.view');
        $order = $this->order();
        $this->actingAs($viewer, 'web');
        $this->resolve($order, $this->payload())->assertForbidden();
        $this->manager();
        $this->resolve($order, $this->payload(extra: ['provider_checked' => false]))->assertUnprocessable();
        $this->resolve($order, $this->payload(extra: ['message' => '     ']))->assertUnprocessable();
        $this->resolve($order, $this->payload(extra: ['provider_topup_id' => '999']))->assertUnprocessable();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(91000, (int) $order->user->fresh()->balance);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    private function confirmed(string $receipt, string $field = 'ProviderTopupId'): CarotRecharge
    {
        $order = $this->order(2);
        $attempt = $order->toolAttempt;
        $attempt->update(['journal' => [...$attempt->journal, $field => $receipt]]);
        return $order;
    }

    public function test_duplicate_receipts_on_the_admin_page_are_checked_together_and_rechecked_before_settlement(): void
    {
        $this->manager()->givePermissionTo('carot-recharges.view');
        $owner = $this->order(null);
        $owner->update(['status' => 'success', 'provider_topup_id' => '1619667']);
        $first = $this->confirmed('1619667');
        $second = $this->confirmed('1619667', 'TransactionCode');
        $unbound = $this->confirmed('1619668');
        $invalid = $this->confirmed('1619667');
        $invalid->toolAttempt->update(['attempt_key' => (string) Str::uuid()]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->get('/admin/carot-recharges?status=pending', [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create('/login')) ?? '',
            ])->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(1, array_filter($queries, fn ($row) => str_contains($row['query'], 'provider_topup_id" in')));
        $rows = collect($response->json('props.recharges.data'))->keyBy('id');
        foreach ([$first, $second] as $order) {
            $row = $rows[$order->id];
            $this->assertTrue($row['reconciliation']['can_resolve']);
            $this->assertSame('confirmed', $row['reconciliation']['state']);
            $this->assertSame($owner->id, $row['reconciliation']['conflicting_order_id']);
            $this->assertStringContainsString("1619667 đã gắn với đơn #{$owner->id}", $row['message']);
            $this->assertNull($row['provider_topup_id']);
        }
        $this->assertFalse($rows[$unbound->id]['reconciliation']['can_resolve']);
        $this->assertFalse($rows[$invalid->id]['reconciliation']['can_resolve']);
        $this->resolve($invalid, $this->payload())->assertConflict();
        $this->resolve($unbound, $this->payload())->assertConflict();
        $owner->update(['provider_topup_id' => '1619669']);
        $this->resolve($first, $this->payload())->assertConflict();
        $this->assertSame('pending', $first->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_confirmed_duplicate_is_resolved_manually_without_moving_the_original_receipt_or_refunding_twice(): void
    {
        $this->manager();
        $owner = $this->order(null);
        $owner->update(['status' => 'success', 'provider_topup_id' => '1619667']);
        $order = $this->confirmed('1619667');
        $original = $order->toolAttempt->journal;
        $this->resolve($order, $this->payload(extra: ['provider_checked' => false]))->assertUnprocessable();
        $this->resolve($order, $this->payload('complete', ['provider_topup_id' => '1619667']))->assertConflict();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('transactions', 0);
        $this->resolve($order, $this->payload())->assertOk()->assertJsonPath('data.status', 'failed');
        $this->resolve($order, $this->payload())->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(100000, (int) $order->user->fresh()->balance);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame($original, $order->fresh()->toolAttempt->journal);
        $this->assertNull($order->fresh()->provider_topup_id);
        $meta = json_decode(CarotManualResolution::audits($order)->value('meta'), true);
        $this->assertSame(2, $meta['tool_state']);
        $this->assertSame($owner->id, $meta['conflicting_order_id']);
        $this->assertSame('1619667', $meta['conflicting_provider_topup_id']);
        $this->provider($order, 'success')->assertConflict()->assertJsonPath('code', 'order_resolved');
        $complete = $this->confirmed('1619667');
        $this->resolve($complete, $this->payload('complete', ['provider_topup_id' => '1619668']))
            ->assertOk()->assertJsonPath('data.provider_topup_id', '1619668');
        $this->assertSame('success', $complete->fresh()->status);
        $this->assertSame('1619667', $owner->fresh()->provider_topup_id);
        $this->assertSame('success', $owner->fresh()->status);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_without_a_duplicate_only_bound_ambiguous_journal_allows_resolution(): void
    {
        $this->manager();
        foreach ([null, 0, 2] as $state) {
            $order = $this->order($state);
            $this->resolve($order, $this->payload())->assertStatus(409);
            $this->assertSame('pending', $order->fresh()->status);
        }
        $order = $this->order();
        $attempt = $order->toolAttempt;
        $journal = $attempt->journal;
        $journal['OrderId'] = $order->id + 100;
        $attempt->update(['journal' => $journal]);
        $this->resolve($order, $this->payload('complete'))->assertStatus(409);
        $journal['OrderId'] = $order->id;
        $journal['AttemptKey'] = (string) Str::uuid();
        $attempt->update(['journal' => $journal]);
        $this->resolve($order, $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_duplicate_provider_receipt_rolls_back_and_refund_cannot_include_provider_fields(): void
    {
        $this->manager();
        $other = $this->order();
        $other->update(['status' => 'success', 'provider_topup_id' => '111111']);
        $order = $this->order();
        $this->resolve($order, $this->payload('complete', ['provider_topup_id' => '111111']))->assertStatus(409);
        $this->resolve($order, $this->payload('complete', ['provider_topup_id' => 'not-digits']))->assertUnprocessable();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->provider_topup_id);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->resolve($order, $this->payload('complete', ['provider_topup_id' => null, 'provider_balance_after' => null]))->assertOk();
        $this->assertNull($order->fresh()->provider_balance_after);
    }

    public function test_legacy_snapshot_and_existing_refund_never_credit_twice(): void
    {
        $this->manager();
        $order = $this->order(charge: null, balance: 90000);
        $this->resolve($order, $this->payload())->assertOk();
        $this->assertSame(100000, (int) $order->user->fresh()->balance);
        $inconsistent = $this->order();
        DB::table('transactions')->insert(['user_id' => $inconsistent->user_id, 'type' => 'carot_recharge_refund', 'amount' => 9000, 'balance_before' => 82000, 'balance_after' => 91000,
            'idempotency_key' => 'carot-recharge-refund:'.$inconsistent->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->resolve($inconsistent, $this->payload())->assertStatus(409);
        $this->assertSame(91000, (int) $inconsistent->user->fresh()->balance);
        $this->assertSame('pending', $inconsistent->fresh()->status);
        $this->assertSame(1, DB::table('audit_logs')->count());
    }

    public function test_balance_overflow_rolls_back_status_statistics_and_audit(): void
    {
        $this->manager();
        $order = $this->order(balance: TransactionService::MAX_BALANCE - 1);
        $this->resolve($order, $this->payload())->assertUnprocessable();
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(TransactionService::MAX_BALANCE - 1, (int) $order->user->fresh()->balance);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('carot_recharge_statistics', 0);
    }

    public function test_tool_attempt_endpoints_report_manual_terminal_state_and_keep_journal(): void
    {
        $this->manager();
        $order = $this->order();
        $this->resolve($order, $this->payload())->assertOk();
        $attempt = $order->toolAttempt;
        $path = '/app/v3/carot/recharges/'.$order->id.'/attempt';
        config(['trading_v3.enabled' => true, 'trading_v3.hmac_secret' => 'manual-carot-fixture-secret-at-least-32-characters',
            'trading_v3.tool_id' => 'manual-carot-fixture']);
        $signed = function (string $method, array $body) use ($path) {
            $time = (string) time(); $nonce = bin2hex(random_bytes(16));
            $hash = hash('sha256', $method === 'GET' ? '' : json_encode($body));
            $url = $method === 'GET' ? $path.'?'.http_build_query($body) : $path;
            $signature = hash_hmac('sha256', implode("\n", [$method, $url, 'manual-carot-fixture', $time, $nonce, $hash]),
                'manual-carot-fixture-secret-at-least-32-characters');
            $headers = ['X-Tool-Id' => 'manual-carot-fixture', 'X-Tool-Timestamp' => $time,
                'X-Tool-Nonce' => $nonce, 'X-Tool-Signature' => $signature];
            return $method === 'GET' ? $this->get($url, [...$headers, 'Accept' => 'application/json'])
                : $this->postJson($path, $body, $headers);
        };
        $signed('GET', ['providerKey' => str_repeat('a', 64)])->assertStatus(409)
            ->assertJsonPath('code', 'order_resolved')->assertJsonPath('data.id', $order->id)->assertJsonPath('data.status', 'failed');
        $signed('POST', ['providerKey' => str_repeat('a', 64), 'action' => 'clear', 'attemptKey' => $attempt->attempt_key])
            ->assertStatus(409)->assertJsonPath('code', 'order_resolved');
        $this->assertDatabaseHas('carot_tool_attempts', ['order_id' => $order->id]);
    }

    public function test_pending_poll_reports_only_watched_admin_resolutions_without_an_extra_request(): void
    {
        $this->manager();
        $refunded = $this->order();
        $completed = $this->order();
        $ordinaryPending = $this->order();
        $ordinaryTerminal = $this->order();
        $ordinaryTerminal->update(['status' => 'failed']);
        $this->resolve($refunded, $this->payload())->assertOk();
        $this->resolve($completed, $this->payload('complete', ['provider_topup_id' => '555555', 'provider_balance_after' => 0]))->assertOk();
        $query = http_build_query(['watch_ids' => [$refunded->id, $completed->id, $ordinaryPending->id,
            $ordinaryTerminal->id, 999999]]);
        $response = $this->withHeader('X-App-Key', 'manual-carot-fixture-key')
            ->getJson('/api/app/carot/recharges/pending?'.$query)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ordinaryPending->id)
            ->assertJsonCount(2, 'admin_resolutions')
            ->assertJsonPath('admin_resolutions.0.id', $refunded->id)
            ->assertJsonPath('admin_resolutions.0.status', 'failed')
            ->assertJsonPath('admin_resolutions.1.id', $completed->id)
            ->assertJsonPath('admin_resolutions.1.status', 'success')
            ->assertJsonPath('admin_resolutions.1.provider_topup_id', '555555')
            ->assertJsonPath('admin_resolutions.1.provider_balance_after', 0)
            ->assertJsonMissingPath('admin_resolutions.0.user_id')
            ->assertJsonMissingPath('admin_resolutions.0.journal');
        $this->assertIsString($response->json('admin_resolutions.0.message'));
        $this->assertSame(100000, (int) $refunded->user->fresh()->balance);
        $this->assertDatabaseCount('audit_logs', 2);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('carot_tool_attempts', 4);
        $onlyOther = http_build_query(['watch_ids' => [$ordinaryPending->id, $ordinaryTerminal->id, 999999]]);
        $this->getJson('/api/app/carot/recharges/pending?'.$onlyOther)->assertOk()->assertJsonCount(0, 'admin_resolutions');
    }

    public function test_pending_poll_without_watch_list_does_not_query_admin_audits(): void
    {
        $this->manager();
        $order = $this->order();
        $this->resolve($order, $this->payload())->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->withHeader('X-App-Key', 'manual-carot-fixture-key')
                ->getJson('/api/app/carot/recharges/pending')->assertOk()->assertJsonCount(0, 'admin_resolutions');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertFalse(collect($queries)->contains(fn ($query) => str_contains($query['query'], 'audit_logs')));
    }

    public function test_pending_watch_ids_are_bounded_positive_distinct_and_authorized(): void
    {
        $this->manager();
        foreach ([range(1, 101), [1, 1], [0], [-1], ['not-an-id'], ['key' => 1]] as $ids) {
            $query = http_build_query(['watch_ids' => $ids]);
            $this->withHeader('X-App-Key', 'manual-carot-fixture-key')
                ->getJson('/api/app/carot/recharges/pending?'.$query)->assertUnprocessable();
        }
        $this->withHeader('X-App-Key', 'invalid-fixture-key')
            ->getJson('/api/app/carot/recharges/pending?watch_ids[]=1')->assertUnauthorized();
    }

}
