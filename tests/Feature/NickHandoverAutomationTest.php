<?php

namespace Tests\Feature;

use App\Helpers\AccountEncrypt;
use App\Models\{AccountAutoJob, Category, GameType, Nick, NickOrder, Server, User};
use App\Services\{NickHandoverAutomation, NickPasswordCodes, UnifiedToolHandoff};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;

class NickHandoverAutomationTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'sale-handover-fixture-secret-thirty-two-characters';
    private string $instance = '00000000-0000-4000-8000-000000000991';
    private string $prefix = '/app/v3/nick-handover';
    private User $seller;
    private User $buyer;
    private Nick $nick;
    private AccountAutoJob $job;
    private int $serverId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['trading_v3.enabled' => true, 'trading_v3.hmac_secret' => $this->secret, 'trading_v3.tool_id' => 'nro-trading-v3']);
        $this->seller = User::factory()->create(['balance' => 0]);
        $role = Role::findOrCreate('ctv', 'web');
        foreach (['nicks.password-codes', 'nicks.manage', 'nicks.refund', 'nicks.create'] as $permission) Permission::findOrCreate($permission, 'web');
        $role->givePermissionTo('nicks.password-codes');
        $this->seller->assignRole($role);
        NickPasswordCodes::save($this->seller, 'null1', 'private fixture');
        $this->buyer = User::factory()->create(['balance' => 300000]);
        $game = GameType::create(['name' => 'Sale fixture']);
        $category = Category::forceCreate(['id' => 1, 'game_type_id' => $game->id, 'name' => 'Mid',
            'template' => 'default', 'status' => 'active', 'is_public' => true]);
        $server = Server::create(['name' => '2 sao', 'status' => true]);
        $this->serverId = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $this->serverId, 'name' => '2 sao', 'ip' => 'fixture.invalid',
            'port' => '14445', 'server_id' => $server->id]);
        $this->nick = Nick::create(['user_id' => $this->seller->id, 'category_id' => $category->id,
            'account_name' => 'sale-fixture', 'account_password' => AccountEncrypt::encrypt(''), 'requires_handover' => true,
            'price' => 100000, 'description' => '', 'listing_type' => 'normal', 'status' => 'not_sold']);
        $this->job = AccountAutoJob::create(['user_id' => $this->seller->id, 'nick_id' => $this->nick->id,
            'category_id' => 1, 'request_id' => (string) Str::uuid(), 'account_name' => $this->nick->account_name,
            'account_password' => NickPasswordCodes::fingerprint($this->seller->id, 'private fixture'),
            'handover_login_password' => 'private fixture', 'password_code' => 'null1', 'price' => 100000,
            'capture_type' => 'mid', 'server_game_id' => $this->serverId, 'server_id' => $server->id,
            'server_index' => 1, 'status' => 'published', 'snapshot' => ['id' => 99, 'name' => 'fixtureChar']]);
        DB::table('unified_tool_sessions')->insert(['tool_id' => 'nro-trading-v3', 'instance' => $this->instance,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function signed(string $path, array $data = [])
    {
        $body = json_encode($data);
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        return $this->postJson($path, $data, ['X-Tool-Id' => 'nro-trading-v3', 'X-Tool-Timestamp' => $time,
            'X-Tool-Nonce' => $nonce, 'X-Tool-Signature' => hash_hmac('sha256',
                implode("\n", ['POST', $path, 'nro-trading-v3', $time, $nonce, hash('sha256', $body)]), $this->secret)]);
    }

    private function buy(): NickOrder
    {
        Passport::actingAs($this->buyer, ['*']);
        $id = $this->postJson('/api/purchase', ['productId' => $this->nick->id])->assertOk()
            ->assertJsonPath('nick.password', null)->json('nick.order_id');
        $this->travel(3)->seconds();
        return NickOrder::findOrFail($id);
    }

    private function sync(): array
    {
        return $this->signed($this->prefix.'/sync', ['instance' => $this->instance, 'limit' => 3])
            ->assertOk()->json('data.jobs');
    }

    private function inventory(NickOrder $order, array $changes = [])
    {
        return $this->signed($this->prefix.'/orders/'.$order->id.'/inventory', [
            'instance' => $this->instance, 'characterId' => 99, 'capturedAt' => now()->toISOString(),
            'bag' => [], 'chest' => [], 'equipped' => [], 'completeness' => ['bag' => true, 'chest' => true, 'equipped' => true],
            ...$changes]);
    }

    private function start(NickOrder $order, string $changeId)
    {
        return $this->signed($this->prefix.'/orders/'.$order->id.'/start', ['instance' => $this->instance, 'changeId' => $changeId]);
    }

    private function finish(NickOrder $order, ?string $changeId, string $outcome = 'changed')
    {
        return $this->signed($this->prefix.'/orders/'.$order->id.'/complete', ['instance' => $this->instance,
            'changeId' => $changeId, 'outcome' => $outcome]);
    }

    public function test_only_paid_alias_sales_enter_queue_and_original_credential_is_private(): void
    {
        $this->assertSame([], $this->sync());
        $order = $this->buy();
        $data = $this->sync();
        $this->assertCount(1, $data);
        $this->assertSame($order->id, $data[0]['id']);
        $this->assertSame('handover', $data[0]['mode']);
        $this->assertSame('null1', $data[0]['passwordCode']);
        $this->assertSame('completed', $data[0]['orderStatus']);
        $this->assertTrue($data[0]['paid']);
        $this->assertSame($this->seller->id, $data[0]['sellerId']);
        $this->assertSame('2', $data[0]['server']['forumCode']);
        $this->assertSame('private fixture', $data[0]['password']);
        $this->assertSame('inspect', $data[0]['phase']);
        $this->signed($this->prefix.'/sync', ['instance' => (string) Str::uuid()])->assertConflict();
        $this->signed($this->prefix.'/sync', ['instance' => $this->instance, 'changeAliases' => false])
            ->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertNull($order->fresh()->handover_password);
        $this->assertNotSame('private fixture', DB::table('account_auto_jobs')->find($this->job->id)->handover_login_password);
        $this->assertArrayNotHasKey('handover_login_password', $this->job->fresh()->toArray());
    }

    public function test_candidate_is_durable_and_permit_recovers_by_verifying_without_a_second_password_change(): void
    {
        $order = $this->buy();
        $job = $this->sync()[0];
        $candidate = $this->inventory($order)->assertOk()->assertJsonPath('data.action', 'change')->json('data');
        $password = $candidate['newPassword'];
        $changeId = $candidate['changeId'];
        $this->assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[0-9])[a-z0-9]{7,12}$/', $password);
        $this->assertSame($password, $order->fresh()->handover_candidate);
        $this->assertNotSame($password, DB::table('nick_orders')->find($order->id)->handover_candidate);
        $this->inventory($order)->assertOk()->assertJsonPath('data.changeId', $changeId)->assertJsonPath('data.newPassword', $password);
        $this->start($order, (string) Str::uuid())->assertConflict();
        $response = $this->start($order, $changeId);
        $this->assertSame(200, $response->status(), $response->getContent());
        $permit = $response->assertJsonPath('data.action', 'change')->json('data.permit');
        $this->assertSame($order->id, $permit['id']);
        $this->assertSame($permit['id'], $permit['orderId']);
        $this->assertSame('private fixture', $permit['password']);
        $this->assertSame('change', $permit['action']);
        $this->assertTrue($permit['paid']);
        $this->assertSame($changeId, $permit['changeId']);
        if ($fixture = getenv('WEB_AUTO_HANDOVER_FIXTURE_DIR')) {
            $dir = realpath($fixture);
            $temp = realpath(sys_get_temp_dir());
            $this->assertNotFalse($dir);
            $normalize = fn ($value) => strtolower(str_replace('\\', '/', $value));
            $this->assertStringStartsWith($normalize($temp).'/', $normalize($dir).'/');
            file_put_contents($dir.DIRECTORY_SEPARATOR.'fixture.json', json_encode([
                'apiRoot' => 'http://127.0.0.1/app/v3/', 'job' => [...$job, 'phase' => 'ready_change',
                    'changeId' => $candidate['changeId'], 'newPassword' => $password],
                'start' => $response->json('data'), 'receivedAt' => $permit['grantAt'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $this->assertSame('verify_change', $order->fresh()->auto_handover_phase);
        $this->start($order, $changeId)->assertOk()->assertJsonPath('data.action', 'verify');
        $next = (string) Str::uuid();
        app(UnifiedToolHandoff::class)->activate('nro-trading-v3', $next);
        $this->finish($order, $changeId)->assertConflict();
        $this->instance = $next;
        $fresh = $this->sync();
        $this->assertSame($changeId, $fresh[0]['changeId']);
        $this->assertSame('verify_change', $fresh[0]['phase']);
        $this->start($order, $changeId)->assertOk()->assertJsonPath('data.action', 'verify')
            ->assertJsonPath('data.permit.newPassword', $password);
        $this->finish($order, $changeId)->assertOk()->assertJsonPath('data.status', 'ready')->assertDontSee($password);
        $this->assertSame($password, $order->fresh()->handover_password);
        $this->assertNull($order->fresh()->handover_candidate);
        $this->assertNull($this->job->fresh()->handover_login_password);
        $this->finish($order, $changeId)->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertSame([], $this->sync());
        $this->getJson('/api/profile/orders')->assertOk()->assertJsonPath('data.0.nick.account_password', $password);
        $this->postJson('/api/purchase', ['productId' => $this->nick->id])->assertOk()->assertJsonPath('nick.password', $password);
        $this->assertSame(200000, (int) $this->buyer->fresh()->balance);
        $this->instance = (string) Str::uuid();
        app(UnifiedToolHandoff::class)->activate('nro-trading-v3', $this->instance);
        $this->finish($order, $changeId)->assertOk()->assertJsonPath('data.status', 'ready');
    }

    public function test_unpaid_or_wrong_buyer_cannot_get_a_permit_even_with_fabricated_completed_status(): void
    {
        $this->nick->update(['status' => 'sold']);
        $order = NickOrder::create(['nick_id' => $this->nick->id, 'buyer_id' => $this->buyer->id, 'seller_id' => $this->seller->id,
            'price' => 100000, 'status' => 'completed', 'handover_status' => 'preparing']);
        $this->assertSame([], $this->sync());
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $this->inventory($order)->assertConflict();
        $this->start($order, (string) Str::uuid())->assertConflict();
    }

    public function test_divine_three_stars_wait_once_and_second_observation_requires_a_new_read_after_deadline(): void
    {
        $order = $this->buy();
        $this->sync();
        $gear = ['bag' => [['templateId' => 555, 'options' => [['optionId' => 107, 'param' => 3]]]]];
        $this->inventory($order, $gear)->assertOk()->assertJsonPath('data.action', 'wait');
        $this->assertSame('flagged', $order->fresh()->inventory_review);
        $deadline = $order->fresh()->recheck_at;
        $this->assertSame([], $this->sync());
        $this->travel(14)->minutes();
        $this->inventory($order)->assertOk()->assertJsonPath('data.action', 'wait');
        $this->travel(2)->minutes();
        $this->inventory($order, ['capturedAt' => $deadline->subSecond()->toISOString()])->assertUnprocessable();
        $this->inventory($order, $gear)->assertOk()->assertJsonPath('data.action', 'admin');
        $this->assertSame('still_flagged', $order->fresh()->inventory_review);
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $this->assertSame([], $this->sync());
    }

    public function test_exclusions_clear_after_wait_but_partial_or_wrong_identity_never_release_passwords(): void
    {
        $order = $this->buy();
        $this->sync();
        $this->inventory($order, ['characterId' => 100])->assertUnprocessable();
        $this->inventory($order, ['capturedAt' => $order->created_at->toISOString()])->assertUnprocessable();
        $this->inventory($order, ['bag' => [['templateId' => 0, 'options' => [['optionId' => 102, 'param' => 3]]]]])
            ->assertOk()->assertJsonPath('data.action', 'wait');
        $this->travel(16)->minutes();
        $candidate = $this->inventory($order, ['equipped' => [
            ['templateId' => 650, 'options' => [['optionId' => 107, 'param' => 7]]],
            ['templateId' => 1048, 'options' => [['optionId' => 107, 'param' => 5]]],
        ]])->assertOk()->assertJsonPath('data.action', 'change')->json('data');
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->inventory($order, ['completeness' => ['bag' => true, 'chest' => false, 'equipped' => true]])
            ->assertOk()->assertJsonPath('data.action', 'admin');
        $this->start($order, $candidate['changeId'])->assertConflict();
        $this->assertNull($order->fresh()->handover_password);
    }

    public function test_new_flagged_inventory_revokes_unused_candidate(): void
    {
        $order = $this->buy();
        $this->sync();
        $candidate = $this->inventory($order)->assertOk()->json('data');
        $this->travel(2)->seconds();
        $this->inventory($order, ['chest' => [['templateId' => 555, 'options' => [['optionId' => 107, 'param' => 3]]]]])
            ->assertOk()->assertJsonPath('data.action', 'wait');
        $this->assertNull($order->fresh()->handover_change_id);
        $this->start($order, $candidate['changeId'])->assertConflict();
    }

    public function test_start_rechecks_newer_warehouse_observations_before_granting_mutation(): void
    {
        $order = $this->buy();
        $this->sync();
        $candidate = $this->inventory($order)->assertOk()->json('data');
        $account = \App\Models\NroAccount::create(['user_id' => $this->seller->id, 'account_name' => $this->job->account_name,
            'server_game_id' => $this->serverId, 'status' => 'active']);
        $snapshot = \App\Models\NroAccountSnapshot::create(['account_id' => $account->id, 'captured_at' => now(),
            'catalog_version' => 'fixture', 'summary_json' => [], 'completeness_json' => ['bag' => true, 'chest' => true, 'equipped' => true],
            'data_json' => ['character' => ['id' => 99], 'bag' => [
                ['templateId' => 555, 'options' => [['optionId' => 107, 'param' => 3]]],
            ], 'equipped' => [], 'chest' => []]]);
        $account->update(['latest_snapshot_id' => $snapshot->id]);
        $this->start($order, $candidate['changeId'])->assertOk()->assertJsonPath('data.action', 'wait')->assertJsonMissingPath('data.permit');
        $this->assertNull($order->fresh()->handover_started_at);
    }

    public function test_admin_cannot_refund_or_complete_active_changes_and_ambiguous_failures_go_to_admin(): void
    {
        $order = $this->buy();
        $this->sync();
        $candidate = $this->inventory($order)->assertOk()->json('data');
        $response = $this->start($order, $candidate['changeId']);
        $this->assertSame(200, $response->status(), $response->getContent());
        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'web');
        $admin->assignRole('admin')->givePermissionTo(['nicks.manage', 'nicks.refund']);
        $this->actingAs($admin, 'web')->postJson('/admin/nick-orders/'.$order->id.'/handover/review', ['review' => 'clear'])->assertConflict();
        $this->putJson('/admin/nick-orders/'.$order->id.'/refund', ['status' => 'refunded'])->assertConflict();
        $this->finish($order, $candidate['changeId'], 'unknown')->assertOk()->assertJsonPath('data.action', 'admin');
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $this->assertNull($order->fresh()->handover_password);
        $this->assertSame([], $this->sync());
    }

    public function test_matching_warehouse_work_defers_game_login_and_change_until_it_is_finished(): void
    {
        $order = $this->buy();
        $account = \App\Models\NroAccount::create(['user_id' => $this->seller->id, 'account_name' => $this->job->account_name,
            'server_game_id' => $this->serverId, 'status' => 'active']);
        $workId = DB::table('nro_worker_jobs')->insertGetId(['account_id' => $account->id,
            'type' => 'snapshot', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], $this->sync());
        $this->assertSame('preparing', $order->fresh()->handover_status);
        DB::table('nro_worker_jobs')->where('id', $workId)->update(['status' => 'completed']);
        $this->assertSame($order->id, $this->sync()[0]['id']);
        $candidate = $this->inventory($order)->assertOk()->json('data');
        DB::table('nro_worker_jobs')->where('id', $workId)->update(['status' => 'processing']);
        $this->start($order, $candidate['changeId'])->assertOk()->assertJsonPath('data.action', 'wait');
        $this->assertNull($order->fresh()->handover_started_at);
        DB::table('nro_worker_jobs')->where('id', $workId)->update(['status' => 'completed']);
        $this->start($order, $candidate['changeId'])->assertOk()->assertJsonPath('data.action', 'change');
        DB::table('nro_worker_jobs')->where('id', $workId)->update(['status' => 'processing']);
        $this->start($order, $candidate['changeId'])->assertOk()->assertJsonPath('data.action', 'verify');
    }

    public function test_terminal_notifications_are_private_and_do_not_contain_credentials(): void
    {
        $order = $this->buy();
        $this->sync();
        $candidate = $this->inventory($order)->assertOk()->json('data');
        $this->start($order, $candidate['changeId'])->assertOk();
        // Execute real commits so the production after-commit callback is exercised.
        DB::commit();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        \Illuminate\Support\Facades\Event::fake([\App\Events\UserEvent::class]);
        $this->finish($order, $candidate['changeId'])->assertOk();
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\UserEvent::class, function ($event) use ($order, $candidate) {
            $json = json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString($candidate['newPassword'], $json);
            $this->assertStringNotContainsString('private fixture', $json);
            $this->assertStringNotContainsString($candidate['changeId'], $json);
            return $event->userId === $order->buyer_id && $event->type === 'order_status'
                && $event->payload['order_type'] === 'nick' && $event->payload['order_id'] === $order->id
                && $event->payload['status'] === 'completed';
        });
        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\UserEvent::class, 1);
        $this->finish($order, $candidate['changeId'])->assertOk();
        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\UserEvent::class, 1);
    }

    public function test_ordinary_password_sales_deliver_immediately_and_never_enter_change_queue(): void
    {
        $this->nick->update(['requires_handover' => false, 'account_password' => AccountEncrypt::encrypt('ordinary fixture')]);
        Passport::actingAs($this->buyer, ['*']);
        $this->postJson('/api/purchase', ['productId' => $this->nick->id])->assertOk()->assertJsonPath('nick.password', 'ordinary fixture');
        $this->assertSame([], $this->sync());
    }

    public function test_tool_can_start_after_being_offline_longer_than_fifteen_minutes(): void
    {
        $order = $this->buy();
        $this->travel(20)->minutes();
        \App\Services\NickHandover::refreshDue();
        $this->assertSame('preparing', $order->fresh()->handover_status);
        $this->assertSame('inspect', $order->fresh()->auto_handover_phase);
        $this->assertSame($order->id, $this->sync()[0]['id']);
        $this->inventory($order)->assertOk()->assertJsonPath('data.action', 'change');
    }

    public function test_missing_encrypted_original_stops_that_order_without_guessing(): void
    {
        $order = $this->buy();
        $this->job->forceFill(['handover_login_password' => null])->save();
        DB::table('nick_password_codes')->where('user_id', $this->seller->id)->update(['secret' => null]);
        $this->assertSame([], $this->sync());
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $this->assertNull($order->fresh()->handover_candidate);
    }

    public function test_editing_setting_after_publication_preserves_correct_original_for_existing_sale(): void
    {
        $this->assertSame(['null1'], NickPasswordCodes::ready($this->seller));
        $this->assertNotSame('private fixture', DB::table('nick_password_codes')->value('secret'));
        NickPasswordCodes::save($this->seller, 'null1', 'changed setting');
        $order = $this->buy();
        $this->assertSame('private fixture', $this->sync()[0]['password']);
        $this->assertNull($order->fresh()->handover_password);
        $this->assertFalse(array_key_exists('handover_candidate', $order->fresh()->toArray()));
    }
}
