<?php

namespace Tests\Feature;

use App\Models\{AccountAutoJob, Category, GameType, Nick, Server, User};
use App\Services\{AccountAutoService, NickListingService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Schema, Storage};
use Illuminate\Support\Str;
use Spatie\Permission\Models\{Permission, Role};
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class AccountAutoTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private isolatedRefresh; }
    public function refreshDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:')
            throw new \LogicException('AccountAutoTest only permits SQLite :memory:.');
        $this->isolatedRefresh();
    }
    private User $seller;
    private Category $category;
    private string $secret = 'account-auto-test-hmac-secret-at-least-32-characters';
    private string $worker = '00000000-0000-4000-8000-000000000123';
    private string $web = '/admin/games/accounts/auto';
    private string $api = '/app/v3/account-auto';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['trading_v3.enabled' => true, 'trading_v3.hmac_secret' => $this->secret,
            'trading_v3.tool_id' => 'nro-trading-v3', 'media-library.disk_name' => 'public']);
        Storage::fake('nick-staging'); Storage::fake('public');
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\CleanupRefreshedNickImages::class]);
        foreach (['nicks.create', 'nicks.manage', 'categories.manage'] as $permission) Permission::findOrCreate($permission, 'web');
        Role::findOrCreate('ctv', 'web');
        $this->seller = User::factory()->create();
        $this->seller->assignRole('ctv')->givePermissionTo('nicks.create');
        $server = Server::create(['name' => '2 sao', 'status' => true]);
        $loginId = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $loginId, 'name' => 'SV2 fixture', 'ip' => 'fixture.invalid', 'port' => '14445', 'server_id' => $server->id]);
        $game = GameType::create(['name' => 'Auto account fixture']);
        $this->category = Category::forceCreate(['id' => 1, 'game_type_id' => $game->id, 'name' => 'Auto category', 'template' => 'default',
            'status' => 'active', 'is_public' => true, 'auto_capture_type' => 'newborn', 'auto_server_game_id' => $loginId,
            'auto_server_id' => $server->id, 'auto_server_index' => 2]);
        $this->seller->categories()->attach($this->category->id, ['can_post' => true]);
        $this->actingAs($this->seller);
    }

    private function payload(array $override = []): array
    {
        return [...['request_id' => (string) Str::uuid(), 'account_name' => 'fixture-account', 'account_password' => ' exact password ',
            'price' => 100000, 'description' => '', 'category_id' => $this->category->id, 'server_game_id' => $this->category->auto_server_game_id, 'future_chest' => false], ...$override];
    }

    private function signed(string $method, string $path, array $data = [])
    {
        $body = $method === 'GET' ? '' : json_encode($data); $time = (string) time(); $nonce = bin2hex(random_bytes(16));
        $headers = ['X-Tool-Id' => 'nro-trading-v3', 'X-Tool-Timestamp' => $time, 'X-Tool-Nonce' => $nonce,
            'X-Tool-Signature' => hash_hmac('sha256', implode("\n", [$method, $path, 'nro-trading-v3', $time, $nonce, hash('sha256', $body)]), $this->secret)];
        return $method === 'GET' ? $this->get($path, [...$headers, 'Accept' => 'application/json']) : $this->json($method, $path, $data, $headers);
    }

    private function enqueue(array $override = []): AccountAutoJob
    {
        $id = $this->postJson($this->web, $this->payload($override))->assertCreated()->json('data.id');
        return AccountAutoJob::findOrFail($id);
    }

    private function claim(): ?array
    {
        return $this->signed('POST', $this->api.'/claim', ['workerInstance' => $this->worker])->assertOk()->json('data');
    }

    private function lease(array $claim): array { return ['workerInstance' => $this->worker, 'leaseToken' => $claim['leaseToken']]; }

    private function upload(array $claim, int $index = 0, string $name = 'avatar.png'): int
    {
        $bytes = UploadedFile::fake()->image($name, 10, 10)->getContent();
        return $this->signed('POST', $this->api.'/jobs/'.$claim['id'].'/images', [...$this->lease($claim),
            'index' => $index, 'name' => $name, 'sha256' => hash('sha256', $bytes), 'base64' => base64_encode($bytes)])
            ->assertOk()->json('data.id');
    }

    private function batchBody(array $claim, array $parts): string
    {
        $images = [];
        $bytes = '';
        foreach ($parts as [$index, $name, $png]) {
            $images[] = ['index' => $index, 'name' => $name, 'bytes' => strlen($png), 'sha256' => hash('sha256', $png)];
            $bytes .= $png;
        }
        $meta = json_encode([...$this->lease($claim), 'images' => $images], JSON_THROW_ON_ERROR);

        return pack('N', strlen($meta)).$meta.$bytes;
    }

    private function batch(array $claim, string $body, ?string $signatureBody = null)
    {
        $path = $this->api.'/jobs/'.$claim['id'].'/images/batch';
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $canonical = implode("\n", ['POST', $path, 'nro-trading-v3', $time, $nonce, hash('sha256', $signatureBody ?? $body)]);
        return $this->call('POST', $path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($body), 'HTTP_X_TOOL_ID' => 'nro-trading-v3',
            'HTTP_X_TOOL_TIMESTAMP' => $time, 'HTTP_X_TOOL_NONCE' => $nonce,
            'HTTP_X_TOOL_SIGNATURE' => hash_hmac('sha256', $canonical, $this->secret),
        ], $body);
    }

    public function test_binary_batch_recovers_and_publishes_first_manifest_image_as_cover(): void
    {
        $job = $this->enqueue();
        $claim = $this->claim();
        $path = $this->api.'/jobs/'.$job->id;
        $this->signed('GET', $path.'/receipt?'.http_build_query($this->lease($claim)))->assertOk()
            ->assertJsonPath('data.imageBatchVersion', 1)
            ->assertJsonPath('data.imageBatchMaxBytes', \App\Services\AccountAutoImages::limit());
        $png = UploadedFile::fake()->image('overview.png', 12, 10)->getContent();
        $png2 = UploadedFile::fake()->image('avatar.png', 11, 11)->getContent();
        $parts = [[1, 'avatar.png', $png2], [0, 'overview.png', $png]];
        $body = $this->batchBody($claim, $parts);
        $original = config('media-library.max_file_size');
        $result = $this->batch($claim, $body)->assertOk()->assertJsonPath('success', true)->json('data.images');
        $this->assertSame($original, config('media-library.max_file_size'));
        $this->assertSame([1, 0], array_column($result, 'index'));
        $this->assertSame('Đã nhận 2 ảnh.', $job->fresh()->progress_message);
        $this->assertSame('upload', $job->fresh()->phase);
        $this->assertNull($job->fresh()->capture_key);
        $this->assertSame($result, $this->batch($claim, $body)->assertOk()->json('data.images'));
        $first = Media::findOrFail($result[1]['id']);
        Storage::disk('nick-staging')->delete($first->getPathRelativeToRoot());
        $this->batch($claim, $this->batchBody($claim, [$parts[1]]))->assertOk()->assertJsonPath('data.images.0.id', $first->id);
        $this->assertSame($png, Storage::disk('nick-staging')->get($first->getPathRelativeToRoot()));
        $this->assertDatabaseCount('media', 2);
        $payload = $this->success($claim, [$result[1]['id'], $result[0]['id']]);
        $payload['manifest']['uploadImages'] = [
            ['role' => 'character_overview', 'order' => 1, 'path' => 'gallery/overview.png'],
            ['role' => 'main', 'order' => 2, 'path' => 'avatar.png'],
        ];
        $bad = $payload;
        $bad['manifest']['uploadImages'][0]['order'] = 2;
        $this->signed('POST', $path.'/complete', $bad)->assertUnprocessable();
        $bad = $payload;
        $bad['manifest']['uploadImages'][0]['path'] = 'parts/overview.png';
        $this->signed('POST', $path.'/complete', $bad)->assertUnprocessable();
        $this->signed('POST', $path.'/complete', $payload)->assertOk()->assertJsonPath('data.status', 'published');
        $this->signed('POST', $path.'/complete', $payload)->assertOk();
        $nick = Nick::withoutUserOwnedScope()->findOrFail($job->fresh()->nick_id);
        $this->assertSame(['overview.png', 'avatar.png'], $nick->getMedia('images')->pluck('file_name')->all());
        $this->assertSame($nick->getFirstMedia('images')->getUrl(), $nick->image);
        $this->assertSame($png, Storage::disk('public')->get($nick->getFirstMedia('images')->getPathRelativeToRoot()));
        $this->assertDatabaseCount('media', 4);
        $this->assertDatabaseCount('nicks', 1);
        $this->batch($claim, $body)->assertConflict();
    }

    public function test_invalid_batch_never_stages_partial_gallery_or_bypasses_lease(): void
    {
        $job = $this->enqueue();
        $claim = $this->claim();
        $png = UploadedFile::fake()->image('capture.png', 10, 10)->getContent();
        $first = [0, 'main.png', $png];
        $body = $this->batchBody($claim, [$first]);
        $this->batch($claim, $body, $body.'x')->assertUnauthorized();
        $this->batch($claim, $this->batchBody([...$claim, 'leaseToken' => (string) Str::uuid()], [$first]))->assertConflict();
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/images/batch', [])->assertStatus(415);
        foreach (['', substr($body, 0, -1), $body.'x', substr($body, 0, -1).'x', pack('N', 524289).'x',
            $this->batchBody($claim, []), $this->batchBody($claim, array_fill(0, 201, $first))] as $invalid) {
            $this->batch($claim, $invalid)->assertUnprocessable();
        }
        foreach ([$first, [200, 'out.png', $png], [1, 'image.png', 'invalid'],
            [1, 'image.png', substr($png, 0, 30)], [1, '../other.png', $png], [1, 'bad.php.png', $png]] as $bad) {
            $this->batch($claim, $this->batchBody($claim, [$first, $bad]))->assertUnprocessable();
        }
        $this->assertSame('capture', $job->fresh()->phase);
        $this->assertDatabaseCount('media', 0);
        $this->assertSame([], Storage::disk('nick-staging')->allFiles());
        $existing = $this->upload($claim, 0, 'main.png');
        $this->batch($claim, $body)->assertOk()->assertJsonPath('data.images.0.id', $existing);
        $conflict = $this->batchBody($claim, [[1, 'new.png', $png], [0, 'different.png', $png]]);
        $this->batch($claim, $conflict)->assertConflict();
        $this->assertDatabaseCount('media', 1);
        $this->assertCount(1, Storage::disk('nick-staging')->allFiles());
    }

    private function success(array $claim, array $imageIds): array
    {
        return [...$this->lease($claim), 'outcome' => 'success', 'message' => 'Đã chụp.', 'imageIds' => $imageIds,
            'manifest' => ['schemaVersion' => 4, 'status' => 'complete', 'error' => null, 'warnings' => [],
                'imageSource' => 'native_game_framebuffer', 'captureType' => 'mid', 'listingReady' => true, 'characterId' => 99,
                'taskId' => 24, 'futureChestStatus' => 'not_requested', 'uploadImages' => [['order' => 1, 'role' => 'main', 'path' => 'avatar.png']]],
            'snapshot' => ['id' => 99, 'name' => 'fixtureChar', 'power' => 40000000000, 'gender' => 2,
                'captureType' => 'mid', 'taskId' => 24, 'equipped' => [], 'bag' => [], 'chest' => [], 'discipleEquipped' => [], 'futureChest' => []]];
    }

    private function enableCodes(): void
    {
        Role::findByName('ctv', 'web')->givePermissionTo('nicks.password-codes');
        $this->seller->unsetRelation('roles');
        $this->putJson($this->web.'/password-codes', ['code' => 'null1', 'account_password' => ' private fixture '])
            ->assertOk()->assertJsonPath('password_codes', ['null1'])->assertDontSee('private fixture');
    }

    public function test_alias_setting_is_resolved_privately_without_retyping_its_password(): void
    {
        $this->enableCodes();
        $this->getJson($this->web.'/config')->assertOk()->assertJsonPath('data.password_codes_ready', ['null1'])
            ->assertDontSee('private fixture');
        $job = $this->enqueue(['account_password' => 'null1']);
        $this->assertSame(' private fixture ', $job->account_password);
        $this->assertSame('null1', $job->password_code);
        DB::table('nick_password_codes')->where('user_id', $this->seller->id)->update(['secret' => null]);
        $this->postJson($this->web, $this->payload(['account_name' => 'different', 'account_password' => 'null1']))
            ->assertUnprocessable()->assertJsonValidationErrors('account_password');
        $this->getJson($this->web.'/config')->assertOk()->assertJsonPath('data.password_codes_ready', []);
    }

    public function test_codes_are_role_scoped_and_require_an_exact_secret_and_mid_category(): void
    {
        $this->seller->givePermissionTo('nicks.password-codes');
        $this->putJson($this->web.'/password-codes', ['code' => 'null1', 'account_password' => 'fixture'])->assertForbidden();
        $this->postJson($this->web, $this->payload(['account_password' => 'null1']))->assertForbidden();
        $this->enableCodes();
        $this->getJson($this->web.'/config')->assertJsonPath('data.can_use_password_codes', true)
            ->assertJsonPath('data.password_codes', ['null1'])->assertDontSee('private fixture');
        $this->assertNotSame(' private fixture ', DB::table('nick_password_codes')->value('password_hash'));
        $this->putJson($this->web.'/password-codes', ['code' => 'null6', 'account_password' => 'fixture'])->assertUnprocessable();
        $this->postJson($this->web, $this->payload(['account_password' => 'null2']))->assertUnprocessable();
        $this->postJson($this->web, $this->payload(['account_password' => 'null1', 'capture_password' => 'private fixture']))
            ->assertUnprocessable()->assertDontSee('private fixture');
        $this->postJson($this->web, $this->payload(['account_password' => ' private fixture ']))->assertUnprocessable();
        $other = User::factory()->create();
        $other->assignRole('ctv')->givePermissionTo('nicks.create');
        $other->categories()->attach(1, ['can_post' => true]);
        $this->actingAs($other)->getJson($this->web.'/config')->assertJsonPath('data.password_codes', []);
        $this->postJson($this->web, $this->payload(['account_password' => 'null1', 'capture_password' => ' private fixture ']))
            ->assertUnprocessable();
        $this->putJson($this->web.'/password-codes', ['code' => 'null1', 'account_password' => 'other'])->assertOk();
        $this->assertDatabaseCount('nick_password_codes', 2);
        $this->actingAs($this->seller);
        $job = $this->enqueue(['account_password' => 'null1', 'capture_password' => ' private fixture ']);
        Category::forceCreate(['id' => 2, 'game_type_id' => $this->category->game_type_id, 'name' => 'Baby',
            'template' => 'default', 'status' => 'active', 'is_public' => true]);
        $this->seller->categories()->attach(2, ['can_post' => true]);
        $this->patchJson($this->web.'/'.$job->id, ['category_id' => 2])->assertUnprocessable();
        Role::findByName('ctv', 'web')->revokePermissionTo('nicks.password-codes');
        $this->assertNull($this->claim());
        $this->assertSame('rejected', $job->fresh()->status);
    }

    private function codedSale(bool $flagged = true): array
    {
        $this->enableCodes();
        $payload = $this->payload(['account_password' => 'null1', 'capture_password' => ' private fixture ']);
        $jobId = $this->postJson($this->web, $payload)->assertCreated()->assertDontSee('private fixture')->json('data.id');
        $claim = $this->claim();
        $data = $this->success($claim, [$this->upload($claim)]);
        if ($flagged) {
            $data['snapshot']['chest'][] = ['templateId' => 555, 'itemType' => 0, 'name' => 'Thần Linh',
                'options' => [['id' => 107, 'param' => 3]]];
        }
        $nickId = $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', $data)->assertOk()->json('data.nickId');
        $this->postJson($this->web, $payload)->assertCreated()->assertJsonPath('data.id', $jobId);
        $this->assertNotSame(' private fixture ', AccountAutoJob::findOrFail($jobId)->account_password);
        $this->assertSame('', \App\Helpers\AccountEncrypt::decrypt(DB::table('nicks')->find($nickId)->account_password));
        $buyer = User::factory()->create(['balance' => 300000]);
        \Laravel\Passport\Passport::actingAs($buyer, ['*']);
        $response = $this->postJson('/api/purchase', ['productId' => $nickId])->assertOk()
            ->assertJsonPath('nick.password', null)->assertJsonPath('nick.handover_status', 'preparing')
            ->assertDontSee('private fixture')->assertDontSee('null1');
        $orderId = $response->json('nick.order_id');
        // These fixtures exercise the retained manual review and warehouse-receipt path.
        \App\Models\NickOrder::whereKey($orderId)->update(['auto_handover_phase' => null]);
        $this->postJson('/api/purchase', ['productId' => $nickId])->assertOk()->assertJsonPath('nick.order_id', $orderId)
            ->assertJsonPath('nick.password', null);
        $this->assertEquals(200000, $buyer->fresh()->balance);
        $this->getJson('/api/profile/orders')->assertOk()->assertJsonPath('data.0.nick.account_password', null)
            ->assertJsonPath('data.0.handover_status', 'preparing');
        $admin = User::factory()->create();
        Role::findOrCreate('admin', 'web');
        Permission::findOrCreate('nicks.refund', 'web');
        $admin->assignRole('admin')->givePermissionTo(['nicks.manage', 'nicks.refund']);
        return [\App\Models\NickOrder::findOrFail($orderId), $admin, $buyer];
    }

    private function inventoryFiles(array $changes = [], array $meta = []): array
    {
        $id = (string) Str::uuid();
        $time = now()->subSecond()->utc()->format('Y-m-d\TH:i:s.u').'0+00:00';
        $manifest = ['captureId' => $id, 'captureType' => 'mid', 'status' => 'complete', 'listingReady' => true,
            'snapshot' => 'snapshot.json', 'imageSource' => 'native_game_framebuffer', 'characterId' => 99,
            'character' => 'fixtureChar', 'server' => 'SV2 fixture', 'startedAt' => $time,
            'updatedAt' => now()->toISOString(), 'warnings' => [], 'error' => null, ...$meta];
        $snapshot = ['captureId' => $id, 'captureType' => 'mid', 'name' => 'fixtureChar', 'id' => 99,
            'server' => 'SV2 fixture', 'inventoryPartial' => false, 'bag' => [], 'equipped' => [], 'chest' => [],
            'inventoryReadAt' => array_fill_keys(['bag', 'equipped', 'chest'], $time), ...$changes];
        return [
            'manifest' => UploadedFile::fake()->createWithContent('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)),
            'snapshot' => UploadedFile::fake()->createWithContent('snapshot.json', json_encode($snapshot, JSON_THROW_ON_ERROR)),
        ];
    }

    public function test_post_sale_files_can_clear_an_old_flagged_listing_without_redistributing_the_shared_secret(): void
    {
        [$order, $admin, $buyer] = $this->codedSale();
        $this->assertNull($order->inventory_review);
        $this->assertNull($order->recheck_at);
        $this->travel(5)->seconds();
        $url = '/admin/nick-orders/'.$order->id.'/handover/inventory';
        $this->seller->givePermissionTo('nicks.manage');
        $this->actingAs($this->seller, 'web')->postJson($url, $this->inventoryFiles())->assertForbidden();
        $this->actingAs($admin, 'web');
        $this->postJson($url, $this->inventoryFiles(['bag' => [
            ['templateId' => 650, 'options' => [['id' => 107, 'param' => 7]]],
            ['templateId' => 1048, 'options' => [['id' => 102, 'param' => 5]]],
        ], 'equipped' => [['templateId' => 555, 'options' => [['id' => 107, 'param' => 2]]]]]))
            ->assertOk()->assertJsonPath('success', true)->assertDontSee('private fixture')->assertDontSee('fixtureChar');
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->assertSame($admin->id, $order->fresh()->reviewed_by);
        $this->assertNull($order->fresh()->handover_password);
        $this->postJson($url, $this->inventoryFiles())->assertConflict();
        $this->assertDatabaseCount('account_auto_jobs', 1);
        $this->assertDatabaseCount('nicks', 1);
        \Laravel\Passport\Passport::actingAs($buyer, ['*']);
        $this->getJson('/api/profile/orders')->assertOk()->assertJsonPath('data.0.nick.account_password', null);
    }

    public function test_files_with_stale_reads_or_wrong_character_server_or_incomplete_data_do_not_clear_an_order(): void
    {
        [$order, $admin] = $this->codedSale(false);
        $this->travel(8)->seconds();
        $this->actingAs($admin, 'web');
        $url = '/admin/nick-orders/'.$order->id.'/handover/inventory';
        $times = array_fill_keys(['bag', 'equipped', 'chest'], now()->subSecond()->toISOString());
        foreach ([
            [['captureId' => (string) Str::uuid()]], [['id' => 98]], [['name' => 'other']],
            [['server' => 'SV1'], ['server' => 'SV1']], [[], ['status' => 'capturing']],
            [[], ['startedAt' => $order->created_at->toISOString()]],
            [['inventoryReadAt' => [...$times, 'chest' => $order->created_at->toISOString()]]],
            [['inventoryReadAt' => [...$times, 'equipped' => null]]],
            [['inventoryReadAt' => [...$times, 'bag' => 'now']]],
            [['inventoryReadAt' => [...$times, 'bag' => now()->addMinute()->toISOString()]]],
            [['inventoryPartial' => true]], [['chest' => null]], [['equipped' => (object) []]],
            [['bag' => [['templateId' => 555]]]], [['bag' => [['templateId' => 555, 'options' => (object) []]]]],
            [['chest' => [['templateId' => 555, 'options' => [['id' => 107, 'param' => 50]]]]]],
        ] as $params) {
            $this->postJson($url, $this->inventoryFiles(...$params))->assertUnprocessable();
        }
        $this->postJson($url, [...$this->inventoryFiles(),
            'snapshot' => UploadedFile::fake()->createWithContent('snapshot.json', '{')])->assertUnprocessable();
        $this->postJson($url, [...$this->inventoryFiles(),
            'manifest' => UploadedFile::fake()->create('manifest.json', 2049)])->assertUnprocessable();
        $this->assertNull($order->fresh()->inventory_review);
        $this->assertNull($order->fresh()->recheck_at);
        $this->assertNull($order->fresh()->handover_password);
    }

    public function test_files_trigger_one_hold_from_first_fresh_observation_and_require_a_second_read_after_it(): void
    {
        [$order, $admin] = $this->codedSale(false);
        $this->travel(6)->minutes();
        $this->actingAs($admin, 'web');
        $url = '/admin/nick-orders/'.$order->id.'/handover';
        $gear = ['chest' => [['templateId' => 555, 'options' => [['id' => 107, 'param' => 3]]]]];
        $this->postJson($url.'/inventory', $this->inventoryFiles($gear))->assertOk();
        $this->assertSame('flagged', $order->fresh()->inventory_review);
        $this->assertEquals(now()->addMinutes(15)->timestamp, $order->fresh()->recheck_at->timestamp);
        $this->travel(14)->minutes();
        $early = $this->inventoryFiles();
        $this->postJson($url.'/inventory', $this->inventoryFiles())->assertConflict();
        $this->travel(2)->minutes();
        $this->postJson($url.'/inventory', $early)->assertUnprocessable();
        $this->postJson($url.'/inventory', $this->inventoryFiles($gear))->assertOk();
        $this->assertSame('still_flagged', $order->fresh()->inventory_review);
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $this->assertNull($order->fresh()->handover_password);
        $this->travel(5)->seconds();
        $this->postJson($url.'/inventory', $this->inventoryFiles())->assertOk();
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->assertSame('preparing', $order->fresh()->handover_status);
    }

    public function test_files_cannot_release_a_sale_after_newer_warehouse_gear_appears(): void
    {
        [$order, $admin] = $this->codedSale(false);
        $this->travel(5)->seconds();
        $url = '/admin/nick-orders/'.$order->id.'/handover';
        $this->actingAs($admin, 'web')->postJson($url.'/inventory', $this->inventoryFiles())->assertOk();
        $job = AccountAutoJob::where('nick_id', $order->nick_id)->firstOrFail();
        $account = \App\Models\NroAccount::create(['user_id' => $this->seller->id, 'account_name' => $job->account_name,
            'server_game_id' => $job->server_game_id, 'status' => 'active']);
        $snapshot = \App\Models\NroAccountSnapshot::create(['account_id' => $account->id, 'captured_at' => now(),
            'catalog_version' => 'fixture', 'summary_json' => [], 'completeness_json' => ['bag' => true, 'chest' => true, 'equipped' => true],
            'data_json' => ['character' => ['id' => 99], 'equipped' => [
                ['templateId' => 555, 'options' => [['optionId' => 107, 'param' => 3]]],
            ], 'bag' => [], 'chest' => []]]);
        $account->update(['latest_snapshot_id' => $snapshot->id]);
        $this->postJson($url.'/complete', ['confirmed' => true, 'account_password' => 'fresh',
            'account_password_confirmation' => 'fresh'])->assertConflict();
        $this->assertSame('flagged', $order->fresh()->inventory_review);
        $this->assertNull($order->fresh()->handover_password);
    }

    public function test_new_warehouse_data_can_revoke_clear_even_if_the_notification_is_lost(): void
    {
        [$order, $admin] = $this->codedSale();
        $job = AccountAutoJob::where('nick_id', $order->nick_id)->firstOrFail();
        $account = \App\Models\NroAccount::create(['user_id' => $this->seller->id, 'account_name' => $job->account_name,
            'server_game_id' => $job->server_game_id, 'status' => 'active']);
        $observe = function (array $bag = [], bool $full = true) use ($account) {
            $snapshot = \App\Models\NroAccountSnapshot::create(['account_id' => $account->id, 'captured_at' => now(),
                'catalog_version' => 'fixture', 'summary_json' => [], 'completeness_json' => ['bag' => true, 'chest' => $full, 'equipped' => true],
                'data_json' => ['character' => ['id' => 99], 'equipped' => [], 'bag' => $bag, 'chest' => []]]);
            $account->update(['latest_snapshot_id' => $snapshot->id]);
        };
        $refresh = fn () => \App\Services\NickHandover::inventoryReceived($account->user_id, $account->account_name, $account->server_game_id);
        $this->travel(10)->seconds();
        $observe();
        $refresh();
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->travel(5)->seconds();
        $observe([], false);
        $refresh();
        $this->assertSame('unknown', $order->fresh()->inventory_review);
        $this->travel(5)->seconds();
        $observe();
        $refresh();
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->travel(5)->seconds();
        $observe([['templateId' => 0, 'options' => [['optionId' => 102, 'param' => 3]]]]);
        $url = '/admin/nick-orders/'.$order->id.'/handover/complete';
        $this->actingAs($admin, 'web')->postJson($url, ['confirmed' => true, 'account_password' => 'fresh',
            'account_password_confirmation' => 'fresh'])->assertConflict();
        $this->assertSame('flagged', $order->fresh()->inventory_review);
        $this->assertNull($order->fresh()->handover_password);
        $this->travel(14)->minutes();
        $observe();
        $refresh();
        $this->assertSame('flagged', $order->fresh()->inventory_review);
        $this->travel(2)->minutes();
        \App\Services\NickHandover::refreshDue();
        $this->assertSame('unknown', $order->fresh()->inventory_review);
        $observe();
        $refresh();
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->postJson($url, ['confirmed' => true, 'account_password' => 'fresh',
            'account_password_confirmation' => 'fresh'])->assertOk();
        $this->assertSame('ready', $order->fresh()->handover_status);
        $this->postJson($url, ['confirmed' => true, 'account_password' => 'fresh',
            'account_password_confirmation' => 'fresh'])->assertConflict();
    }

    public function test_handover_wait_and_delivery_are_separate_from_the_purchase_and_replays(): void
    {
        [$order, $admin, $buyer] = $this->codedSale();
        $this->assertNull($order->inventory_review);
        $this->getJson('/api/profile/orders?status=pending')->assertOk()->assertJsonPath('data.0.id', $order->id);
        $this->getJson('/api/profile/orders?status=completed')->assertOk()->assertJsonCount(0, 'data');
        $base = '/admin/nick-orders/'.$order->id.'/handover';
        $this->seller->givePermissionTo('nicks.manage');
        $this->actingAs($this->seller, 'web')->postJson($base.'/review', ['review' => 'clear'])->assertForbidden();
        $this->actingAs($admin, 'web')->get('/admin/games/accounts/history')
            ->assertOk()->assertInertia(fn ($page) => $page->where('orders.data.0.check_status', 'captured')
                ->where('orders.data.0.can_manage_handover', true)->where('orders.data.0.nick.account_password', null));
        $this->postJson($base.'/review', ['review' => 'flagged'])->assertOk();
        $this->assertSame('flagged', $order->fresh()->inventory_review);
        $deliver = fn ($password) => $this->postJson($base.'/complete', ['confirmed' => true,
            'account_password' => $password, 'account_password_confirmation' => $password]);
        $this->travel(14)->minutes();
        $this->postJson($base.'/review', ['review' => 'clear'])->assertConflict();
        $deliver('fresh')->assertConflict();
        $this->travel(1)->minutes();
        $this->postJson($base.'/review', ['review' => 'flagged'])->assertOk();
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $deliver('fresh')->assertConflict();
        $this->postJson($base.'/review', ['review' => 'clear'])->assertOk();
        $deliver('null5')->assertUnprocessable();
        $this->actingAs($this->seller, 'web')->putJson($this->web.'/password-codes',
            ['code' => 'null1', 'account_password' => 'replaced'])->assertOk();
        $this->actingAs($admin, 'web');
        $deliver(' private fixture ')->assertUnprocessable();
        $deliver('replaced')->assertUnprocessable();
        $deliver(' fresh ')->assertOk()->assertDontSee('fresh');
        $deliver('another')->assertConflict();
        $this->assertArrayNotHasKey('handover_password', $order->fresh()->toArray());
        $this->assertNotSame(' fresh ', DB::table('nick_orders')->find($order->id)->handover_password);
        \Laravel\Passport\Passport::actingAs($buyer, ['*']);
        $this->getJson('/api/profile/orders')->assertOk()->assertJsonPath('data.0.nick.account_password', ' fresh ')
            ->assertJsonPath('data.0.handover_status', 'ready');
        $this->getJson('/api/profile/orders?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/profile/orders?status=completed')->assertOk()->assertJsonPath('data.0.id', $order->id);
        $this->postJson('/api/purchase', ['productId' => $order->nick_id])->assertOk()->assertJsonPath('nick.password', ' fresh ');
        $this->assertEquals(200000, $buyer->fresh()->balance);
    }

    public function test_missing_new_inventory_escalates_and_refund_stops_handover(): void
    {
        [$order, $admin, $buyer] = $this->codedSale();
        $this->travel(16)->minutes();
        \App\Services\NickHandover::refreshDue();
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $this->assertSame('unknown', $order->fresh()->inventory_review);
        $this->actingAs($admin, 'web')->put('/admin/nick-orders/'.$order->id.'/refund', ['status' => 'refunded'])->assertRedirect();
        $this->assertSame('refunded', $order->fresh()->status);
        $this->postJson('/admin/nick-orders/'.$order->id.'/handover/review', ['review' => 'clear'])->assertConflict();
        $this->postJson('/admin/nick-orders/'.$order->id.'/handover/inventory', $this->inventoryFiles())->assertConflict();
        \Laravel\Passport\Passport::actingAs($buyer, ['*']);
        $this->getJson('/api/profile/orders')->assertOk()->assertJsonPath('data.0.nick.account_password', null);
    }

    public function test_new_complete_matching_warehouse_snapshot_can_clear_hold_without_releasing_a_password(): void
    {
        [$order] = $this->codedSale();
        $this->travel(16)->minutes();
        $job = AccountAutoJob::where('nick_id', $order->nick_id)->firstOrFail();
        $account = \App\Models\NroAccount::create(['user_id' => $this->seller->id, 'account_name' => $job->account_name,
            'server_game_id' => $job->server_game_id, 'status' => 'active']);
        $snapshot = \App\Models\NroAccountSnapshot::create(['account_id' => $account->id, 'captured_at' => now(),
            'catalog_version' => 'fixture', 'summary_json' => [], 'completeness_json' => ['bag' => true, 'chest' => true, 'equipped' => true],
            'data_json' => ['character' => ['id' => 99], 'equipped' => [], 'bag' => [], 'chest' => []]]);
        $account->update(['latest_snapshot_id' => $snapshot->id]);
        \App\Services\NickHandover::refreshDue();
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->assertNull($order->fresh()->handover_password);
    }

    public function test_late_inventory_is_only_used_for_matching_character_and_cannot_override_admin_or_refund(): void
    {
        [$order, $admin] = $this->codedSale();
        $job = AccountAutoJob::where('nick_id', $order->nick_id)->firstOrFail();
        $this->actingAs($this->seller, 'web')->postJson($this->web, $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors('account_name');
        $this->travelTo($order->created_at);
        $account = \App\Models\NroAccount::create(['user_id' => $this->seller->id, 'account_name' => $job->account_name,
            'server_game_id' => $job->server_game_id, 'status' => 'active']);
        $snapshot = \App\Models\NroAccountSnapshot::create(['account_id' => $account->id, 'captured_at' => now(),
            'catalog_version' => 'fixture', 'summary_json' => [], 'completeness_json' => ['bag' => true, 'chest' => true, 'equipped' => true],
            'data_json' => ['character' => ['id' => 99], 'equipped' => [], 'bag' => [], 'chest' => []]]);
        $account->update(['latest_snapshot_id' => $snapshot->id]);
        $this->travel(16)->minutes();
        \App\Services\NickHandover::refreshDue();
        $this->assertSame('unknown', $order->fresh()->inventory_review);
        $refresh = fn () => \App\Services\NickHandover::inventoryReceived($account->user_id, $account->account_name, $account->server_game_id);
        $data = $snapshot->data_json;
        $snapshot->forceFill(['created_at' => now(), 'captured_at' => now(), 'data_json' => [...$data, 'character' => ['id' => 25]]])->save();
        $refresh();
        $this->assertSame('unknown', $order->fresh()->inventory_review);
        $snapshot->update(['data_json' => $data, 'completeness_json' => ['chest' => false, 'bag' => true, 'equipped' => true]]);
        $refresh();
        $this->assertSame('waiting_admin', $order->fresh()->handover_status);
        $snapshot->update(['completeness_json' => ['chest' => true, 'bag' => true, 'equipped' => true]]);
        $refresh();
        $this->assertSame('clear', $order->fresh()->inventory_review);
        $this->actingAs($admin, 'web')->postJson('/admin/nick-orders/'.$order->id.'/handover/review',
            ['review' => 'failed'])->assertOk();
        $refresh();
        $this->assertSame('failed', $order->fresh()->inventory_review);
        $this->get('/admin/games/accounts/history?handover_status=waiting_admin')
            ->assertOk()->assertInertia(fn ($page) => $page->has('orders.data', 1)->where('stats.total_orders', 1));
        $this->get('/admin/games/accounts/history?handover_status=ready')
            ->assertOk()->assertInertia(fn ($page) => $page->has('orders.data', 0)->where('stats.total_orders', 0));
        $this->postJson('/admin/nicks/bulk-update', ['nick_ids' => [$order->nick_id], 'new_status' => 'not_sold', 'limit' => 1])
            ->assertNotFound();
        $this->assertSame('sold', DB::table('nicks')->find($order->nick_id)->status);
    }

    public function test_clean_capture_has_no_timer_and_admin_can_complete_after_confirming_current_stock(): void
    {
        [$order, $admin] = $this->codedSale(false);
        $this->assertNull($order->recheck_at);
        $base = '/admin/nick-orders/'.$order->id.'/handover';
        $this->actingAs($admin, 'web')->postJson($base.'/review', ['review' => 'clear'])->assertOk();
        $this->postJson($base.'/complete', ['confirmed' => true, 'account_password' => 'new fixture',
            'account_password_confirmation' => 'new fixture'])->assertOk();
        $this->assertSame('ready', $order->fresh()->handover_status);
    }

    public function test_ordinary_gear_and_divine_gear_count_but_destroyer_and_angel_gear_are_excluded(): void
    {
        foreach (['bag', 'equipped', 'chest'] as $section) {
            foreach ([0 => 'flagged', 555 => 'flagged', 567 => 'flagged', 650 => 'clear', 662 => 'clear',
                1048 => 'clear', 1062 => 'clear', 14 => 'clear'] as $id => $expected) {
                $data = ['bag' => [], 'equipped' => [], 'chest' => []];
                $data[$section][] = ['templateId' => $id, 'options' => [['id' => 102, 'param' => 3], ['id' => 107, 'param' => 2]]];
                $this->assertSame($expected, \App\Services\NickHandoverInventory::inspect($data), "templateId=$id");
                $data[$section][0]['options'] = [['optionId' => 107, 'param' => 2]];
                $this->assertSame('clear', \App\Services\NickHandoverInventory::inspect($data));
            }
        }
        $this->assertSame('unknown', \App\Services\NickHandoverInventory::inspect(['bag' => [], 'equipped' => []]));
    }

    public function test_selected_login_controls_endpoint_and_display_server_without_category_defaults(): void
    {
        $displayId = (int) $this->category->auto_server_id;
        $this->category->forceFill(['auto_server_game_id' => null, 'auto_server_id' => null, 'auto_server_index' => 19])->save();
        foreach ([8 => 14446, 9 => 14447, 10 => 14445] as $number => $port) {
            $id = (int) DB::table('server_game_login')->max('id') + 1;
            DB::table('server_game_login')->insert(['id' => $id, 'name' => $number.' sao', 'ip' => 'merged.invalid', 'port' => $port, 'server_id' => $displayId]);
            $job = $this->enqueue(['account_name' => 'merged-'.$number, 'server_game_id' => $id, 'server_id' => 999999, 'server_index' => 20]);
            $this->assertSame($id, (int) $job->server_game_id);
            $this->assertSame($displayId, (int) $job->server_id);
            $this->assertSame(1, (int) $job->server_index);
            $this->worker = (string) Str::uuid();
            $claim = $this->claim();
            $this->assertSame($job->id, $claim['id']);
            $this->assertSame('merged.invalid', $claim['server']['host']);
            $this->assertSame($port, $claim['server']['port']);
        }
    }

    public function test_server_is_required_and_unmapped_disabled_or_invalid_endpoints_are_rejected(): void
    {
        $payload = $this->payload(); unset($payload['server_game_id']);
        $this->postJson($this->web, $payload)->assertUnprocessable()->assertJsonValidationErrors('server_game_id');
        foreach ([['server_id' => null], ['port' => '0'], ['ip' => '']] as $bad) {
            $id = (int) DB::table('server_game_login')->max('id') + 1;
            DB::table('server_game_login')->insert([...['id' => $id, 'name' => 'Bad '.$id, 'ip' => 'test.invalid', 'port' => '14445', 'server_id' => $this->category->auto_server_id], ...$bad]);
            $this->postJson($this->web, $this->payload(['server_game_id' => $id]))->assertUnprocessable()->assertJsonValidationErrors('server_game_id');
        }
        Server::whereKey($this->category->auto_server_id)->update(['status' => false]);
        $this->postJson($this->web, $this->payload())->assertUnprocessable()->assertJsonValidationErrors('server_game_id');
        $this->assertDatabaseCount('account_auto_jobs', 0);
    }

    public function test_retry_and_edit_preserve_selected_login_and_category_server_no_longer_controls_jobs(): void
    {
        $job = $this->enqueue(); $selected = (int) $job->server_game_id;
        $this->category->forceFill(['auto_server_game_id' => null, 'auto_server_id' => null, 'auto_server_index' => 20])->save();
        $claim = $this->claim();
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', [...$this->lease($claim), 'outcome' => 'invalid_credentials'])->assertOk();
        $this->patchJson($this->web.'/'.$job->id, ['account_password' => 'corrected'])->assertOk();
        $this->postJson($this->web.'/'.$job->id.'/retry')->assertOk();
        $this->assertSame($selected, (int) $job->fresh()->server_game_id);
        $this->assertSame($selected, $this->claim()['server']['id']);
    }

    public function test_mapping_change_rejects_pending_job_until_retry_uses_new_mapping(): void
    {
        $job = $this->enqueue();
        $display = Server::create(['name' => 'Other display', 'status' => true]);
        DB::table('server_game_login')->where('id', $job->server_game_id)->update(['server_id' => $display->id]);
        $this->assertNull($this->claim());
        $this->assertSame('configuration_changed', $job->fresh()->error_code);
        $this->postJson($this->web.'/'.$job->id.'/retry')->assertOk();
        $this->assertSame((int) $display->id, (int) $job->fresh()->server_id);
        $this->assertSame($job->id, $this->claim()['id']);
    }

    public function test_same_request_id_cannot_change_login_server(): void
    {
        $payload = $this->payload(); $this->postJson($this->web, $payload)->assertCreated();
        $id = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $id, 'name' => 'Other', 'ip' => 'other.invalid', 'port' => '14445', 'server_id' => $this->category->auto_server_id]);
        $this->postJson($this->web, [...$payload, 'server_game_id' => $id])->assertConflict();
        $this->assertDatabaseCount('account_auto_jobs', 1);
    }

    public function test_admin_can_configure_shared_host_ports_and_mapping_with_permissions(): void
    {
        $body = ['name' => '8 sao test', 'ip' => 'merged.invalid', 'port' => 14446, 'server_id' => $this->category->auto_server_id];
        $this->postJson('/admin/server-game-logins', $body)->assertForbidden();
        Permission::findOrCreate('server-game-logins.manage', 'web');
        $this->seller->givePermissionTo('server-game-logins.manage');
        $this->postJson('/admin/server-game-logins', $body)->assertRedirect();
        $first = DB::table('server_game_login')->where('name', $body['name'])->first();
        $this->assertGreaterThan(0, $first->id);
        $this->postJson('/admin/server-game-logins', [...$body, 'name' => '9 sao test', 'port' => 14447])->assertRedirect();
        $second = DB::table('server_game_login')->where('name', '9 sao test')->first();
        $this->assertNotSame($first->id, $second->id);
        $this->postJson('/admin/server-game-logins', [...$body, 'name' => 'duplicate', 'ip' => 'MERGED.INVALID.'])->assertUnprocessable()->assertJsonValidationErrors('port');
        $this->putJson('/admin/server-game-logins/'.$second->id, [...$body, 'name' => '9 sao test'])->assertUnprocessable()->assertJsonValidationErrors('port');
        $this->putJson('/admin/server-game-logins/'.$second->id, [...$body, 'name' => '9 sao test', 'port' => 0])->assertUnprocessable();
        $job = $this->enqueue(['server_game_id' => $first->id]); $this->claim();
        $this->putJson('/admin/server-game-logins/'.$first->id, [...$body, 'port' => 14448])->assertUnprocessable()->assertJsonValidationErrors('server_id');
        $this->delete('/admin/server-game-logins/'.$first->id)->assertRedirect();
        $this->assertDatabaseHas('server_game_login', ['id' => $first->id]);
        $this->getJson($this->web.'/config')->assertOk()->assertJsonFragment(['id' => $first->id, 'available' => true, 'server_id' => (int) $job->server_id]);
    }

    public function test_capture_profile_is_derived_only_from_authorized_catalog_ids(): void
    {
        $profiles = [1 => 'mid', 2 => 'newborn', 10 => 'items', 21 => 'event_items'];
        foreach ([2, 10, 21, 22] as $id) {
            $category = $this->category->replicate();
            $category->id = $id; $category->name = 'Catalog '.$id; $category->slug = 'catalog-'.$id;
            $category->auto_capture_type = null;
            $category->save();
            $this->seller->categories()->attach($id, ['can_post' => true]);
        }
        $config = $this->getJson($this->web.'/config')->assertOk()->json('data.categories');
        $this->assertSame($profiles, array_column($config, 'capture_type', 'id'));
        foreach ($profiles as $id => $type) {
            $job = $this->enqueue(['category_id'=>$id, 'account_name'=>'profile-'.$id, 'capture_type'=>'forged']);
            $this->assertSame($type, $job->capture_type);
            $this->worker = (string) Str::uuid();
            $this->assertSame($type, $this->claim()['captureType']);
        }
        $this->postJson($this->web, $this->payload(['category_id'=>22]))->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->seller->categories()->detach(10);
        $this->getJson($this->web.'/config')->assertOk()->assertJsonCount(3, 'data.categories');
        $this->postJson($this->web, $this->payload(['category_id'=>10]))->assertForbidden();
    }

    public function test_auto_publish_maps_game_attributes_and_the_linked_display_server(): void
    {
        $expected = ['Hành tinh'=>'Xayda', 'Server'=>'2 sao', 'Cải trang'=>'CT Goku'];
        foreach ($expected as $name => $label) {
            $attribute = \App\Models\Attribute::create(['name'=>$name,'status'=>1]);
            $this->category->attributes()->attach($attribute->id);
            $attribute->options()->create(['option_value'=>'Khác','status'=>1]);
            $attribute->options()->create(['option_value'=>$label,'status'=>1]);
        }
        $job = $this->enqueue(); $claim = $this->claim();
        $data = $this->success($claim, [$this->upload($claim)]);
        $data['snapshot']['equipped'][] = ['itemType'=>5, 'templateId'=>999, 'quantity'=>1, 'name'=>'Cải trang Goku'];
        $id = $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $data)->assertOk()->json('data.nickId');
        $this->assertEquals($expected, json_decode(DB::table('nicks')->where('id', $id)->value('attribute_cache_json'), true));
        $this->assertSame(3, DB::table('nick_attributes')->where('nick_id', $id)->count());
    }

    public function test_category_form_ignores_legacy_capture_fields(): void
    {
        $this->seller->givePermissionTo('categories.manage');
        $this->post('/admin/games/categories', ['game_type_id' => $this->category->game_type_id, 'name' => 'Capture only', 'template' => 'default',
            'status' => 'active', 'is_public' => true, 'auto_capture_type' => 'items'])->assertRedirect();
        $this->assertDatabaseHas('categories', ['name' => 'Capture only', 'auto_capture_type' => null, 'auto_server_game_id' => null]);
    }

    public function test_same_username_can_publish_on_two_login_servers_in_one_category(): void
    {
        $first = $this->enqueue(); $claim = $this->claim(); $image = $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$first->id.'/complete', $this->success($claim, [$image]))->assertOk();
        $id = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $id, 'name' => 'Other realm', 'ip' => 'second.invalid', 'port' => '14445', 'server_id' => $first->server_id]);
        $second = $this->enqueue(['server_game_id' => $id]); $this->worker = (string) Str::uuid();
        $claim = $this->claim(); $image = $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$second->id.'/complete', $this->success($claim, [$image]))->assertOk();
        $this->assertDatabaseCount('nicks', 2);
        $this->postJson($this->web, $this->payload(['server_game_id' => $id]))->assertUnprocessable();
    }

    public function test_mapping_migration_backfills_names_and_merged_servers_without_rewriting_jobs(): void
    {
        $job = $this->enqueue(); $before = $job->getRawOriginal();
        $merged = Server::create(['name' => '10 sao', 'name_view' => 'Vũ Trụ Gộp (8910)', 'status' => true]);
        $ids = [];
        foreach ([8 => 14446, 9 => 14447, 10 => 14445] as $number => $port) {
            $id = (int) DB::table('server_game_login')->max('id') + 1; $ids[] = $id;
            DB::table('server_game_login')->insert(['id' => $id, 'name' => '  '.$number.'   sao ', 'ip' => 'merged.invalid', 'port' => $port]);
        }
        $unknown = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $unknown, 'name' => 'Unknown', 'ip' => 'unknown.invalid', 'port' => 14445]);
        $migration = require database_path('migrations/2026_12_12_000002_map_login_servers_to_display_servers.php');
        $migration->down(); $migration->up();
        foreach ($ids as $id) $this->assertDatabaseHas('server_game_login', ['id' => $id, 'server_id' => $merged->id]);
        $this->assertDatabaseHas('server_game_login', ['id' => $this->category->auto_server_game_id, 'server_id' => $this->category->auto_server_id]);
        $this->assertDatabaseHas('server_game_login', ['id' => $unknown, 'server_id' => null]);
        $this->assertSame($before, $job->fresh()->getRawOriginal());
    }

    public function test_enqueue_is_private_idempotent_encrypted_and_uses_selected_server(): void
    {
        $payload = $this->payload();
        $response = $this->postJson($this->web, $payload)->assertCreated()->assertJsonMissing(['account_password' => $payload['account_password']]);
        $id = $response->json('data.id');
        $this->postJson($this->web, $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('account_auto_jobs', 1); $this->assertDatabaseCount('nicks', 0);
        $this->assertFalse(Schema::hasTable('account_auto_images'));
        $job = AccountAutoJob::find($id);
        $this->assertSame($payload['account_password'], $job->account_password);
        $this->assertNotSame($payload['account_password'], $job->getRawOriginal('account_password'));
        $this->assertSame(1, (int) $job->server_index);
        $this->postJson($this->web, [...$payload, 'price' => 12])->assertConflict();
        $this->postJson($this->web, $this->payload())->assertUnprocessable();
        DB::table('server_game_login')->where('id', $this->category->auto_server_game_id)->update(['server_id' => null]);
        $this->postJson($this->web, $this->payload(['account_name' => 'other']))->assertUnprocessable();
    }

    public function test_hmac_claim_upload_publish_receipt_are_idempotent_and_ordered(): void
    {
        $job = $this->enqueue();
        $this->postJson($this->api.'/claim', ['workerInstance' => $this->worker])->assertUnauthorized();
        $claim = $this->claim();
        $this->assertSame('fixture.invalid', $claim['server']['host']);
        $this->assertSame(14445, $claim['server']['port']); $this->assertSame(1, $claim['server']['serverIndex']);
        $this->assertSame(' exact password ', $claim['password']);
        $this->assertSame($claim['leaseToken'], $this->claim()['leaseToken']);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/heartbeat', [...$this->lease($claim), 'message' => 'Đang chụp'])->assertOk();
        $image = $this->upload($claim);
        $this->assertSame($image, $this->upload($claim));
        $staged = Media::findOrFail($image);
        $this->assertSame($job->getMorphClass(), $staged->model_type);
        $this->assertSame('capture-images', $staged->collection_name);
        $this->assertSame('nick-staging', $staged->disk);
        $this->assertDatabaseCount('nicks', 0);
        $bad = $this->success($claim, [$image]); $bad['manifest']['listingReady'] = false;
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $bad)->assertUnprocessable();
        $this->assertDatabaseCount('nicks', 0);
        $complete = $this->success($claim, [$image]);
        $reply = $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $complete)->assertOk()->assertJsonPath('data.status', 'published');
        $nickId = $reply->json('data.nickId');
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $complete)->assertOk()->assertJsonPath('data.nickId', $nickId);
        $this->assertDatabaseCount('nicks', 1); $this->assertDatabaseCount('media', 2);
        $nick = Nick::withoutUserOwnedScope()->findOrFail($nickId);
        $this->assertNotEmpty($nick->image);
        $published = $nick->getFirstMedia('images');
        $this->assertSame('public', $published->disk);
        $this->assertSame($published->getUrl(), $nick->image);
        $this->assertFalse($published->hasCustomProperty('capture_lease_token'));
        $this->assertSame(1, $nick->getMedia('images')->count());
        $this->signed('GET', $this->api.'/jobs/'.$job->id.'/receipt?'.http_build_query($this->lease($claim)))
            ->assertOk()->assertJsonPath('data.nickId', $nickId);
        $complete['message'] = 'different';
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $complete)->assertConflict();
        $this->postJson($this->web.'/'.$job->id.'/retry')->assertConflict();
    }

    public function test_network_exhaustion_waits_for_manual_retry_and_old_lease_is_rejected(): void
    {
        $job = $this->enqueue(); $claim = $this->claim(); $oldImage = $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', [...$this->lease($claim), 'outcome' => 'network_exhausted'])
            ->assertOk()->assertJsonPath('data.status', 'waiting_retry');
        $this->assertNull($this->claim()); $this->assertDatabaseCount('nicks', 0);
        $this->patchJson($this->web.'/'.$job->id, ['account_password' => 'new-password'])->assertOk();
        $this->postJson($this->web.'/'.$job->id.'/retry')->assertOk();
        $fresh = $this->claim(); $this->assertNotSame($claim['leaseToken'], $fresh['leaseToken']);
        $this->assertSame('new-password', $fresh['password']);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $this->success($claim, [$oldImage]))->assertConflict();
        $newImage = $this->upload($fresh); $this->assertNotSame($oldImage, $newImage);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $this->success($fresh, [$oldImage]))->assertUnprocessable();
    }

    public function test_invalid_password_and_no_character_never_create_a_listing(): void
    {
        foreach (['invalid_credentials', 'no_character'] as $outcome) {
            $job = $this->enqueue(['account_name' => $outcome]); $claim = $this->claim();
            $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', [...$this->lease($claim), 'outcome' => $outcome])
                ->assertOk()->assertJsonPath('data.status', 'rejected');
        }
        $this->assertDatabaseCount('nicks', 0); $this->assertNull($this->claim());
        $this->getJson($this->web)->assertOk()->assertJsonCount(2, 'data.data');
    }

    public function test_tracking_groups_are_exclusive_and_summary_covers_all_pages(): void
    {
        $first = $this->enqueue();
        $fixture = $first->getAttributes();
        unset($fixture['id'], $fixture['active_key']);
        $add = function (string $name, string $status, ?string $error = null) use ($fixture) {
            return DB::table('account_auto_jobs')->insertGetId(array_replace($fixture, [
                'request_id' => (string) Str::uuid(), 'account_name' => $name, 'status' => $status, 'error_code' => $error,
            ]));
        };
        for ($n = 1; $n <= 25; $n++) {
            $add('queue-'.$n, 'queued');
        }
        $add('upload', 'processing');
        $badId = $add('bad-password', 'rejected', 'invalid_credentials');
        $missingId = $add('no-character', 'rejected', 'no_character');
        $retryIds = [
            $add('no-network', 'waiting_retry', 'network_exhausted'),
            $add('check-access', 'rejected', 'permission_revoked'),
            $add('no-code', 'failed'),
        ];
        $add('done', 'published');
        $add('cancel', 'cancelled');
        $expected = ['all' => 34, 'unpublished' => 32, 'active' => 27, 'credentials' => 1, 'no_character' => 1,
            'retry' => 3, 'published' => 1, 'cancelled' => 1];
        foreach ($expected as $filter => $count) {
            $response = $this->getJson($this->web.'?filter='.$filter)->assertOk()
                ->assertJsonPath('data.total', $count)->assertJsonCount(min(25, $count), 'data.data');
            $this->assertSame($expected, $response->json('summary'));
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $ids = array_column($response->json('data.data'), 'id');
            if ($filter === 'credentials') $this->assertSame([$badId], $ids);
            if ($filter === 'no_character') $this->assertSame([$missingId], $ids);
            if ($filter === 'retry') $this->assertSame(array_reverse($retryIds), $ids);
        }
        $this->getJson($this->web.'?filter=unpublished&page=3')->assertOk()
            ->assertJsonPath('data.current_page', 2)->assertJsonCount(7, 'data.data')->assertJsonPath('data.data.6.id', $first->id);
        $this->getJson($this->web.'?status=rejected')->assertOk()->assertJsonPath('data.total', 3);
        $this->getJson($this->web.'?filter=retry&status=rejected')->assertOk()->assertJsonPath('data.total', 1);
        $this->postJson($this->web.'/'.$badId.'/retry')->assertOk();
        $this->getJson($this->web.'?filter=credentials')->assertOk()->assertJsonPath('summary.active', 28)
            ->assertJsonPath('summary.credentials', 0)->assertJsonCount(0, 'data.data');
    }

    public function test_tracking_search_is_literal_scoped_and_checks_permissions_before_counting(): void
    {
        $job = $this->enqueue(['account_name' => 'one_!%name']);
        $other = $this->enqueue(['account_name' => 'one-two']);
        $other->update(['status' => 'waiting_retry', 'error_code' => 'network_exhausted']);
        $job->update(['status' => 'rejected', 'error_code' => 'invalid_credentials']);
        $this->getJson($this->web.'?q='.rawurlencode('_!%'))->assertOk()->assertJsonPath('summary.all', 1)
            ->assertJsonPath('data.data.0.id', $job->id)->assertJsonPath('data.data.0.categoryName', $this->category->name)
            ->assertJsonMissingPath('data.data.0.account_password')->assertJsonMissingPath('data.data.0.lease_token')
            ->assertJsonMissingPath('data.data.0.snapshot')->assertJsonMissingPath('data.data.0.manifest');
        $this->getJson($this->web.'?q=%23'.$job->id)->assertOk()->assertJsonPath('summary.all', 1)
            ->assertJsonPath('data.data.0.id', $job->id);
        $this->getJson($this->web.'?q=one&server_game_id='.$job->server_game_id.'&category_id='.$job->category_id.'&filter=retry')
            ->assertOk()->assertJsonPath('summary.all', 2)->assertJsonPath('summary.credentials', 1)
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.id', $other->id);
        foreach (['server_game_id', 'category_id'] as $key) {
            $this->getJson($this->web.'?'.$key.'='.($job->$key + 1))->assertOk()
                ->assertJsonPath('summary.all', 0)->assertJsonPath('data.total', 0);
        }
        $viewer = User::factory()->create();
        $viewer->assignRole('ctv')->givePermissionTo('nicks.create');
        $this->actingAs($viewer);
        foreach (['?filter=unpublished', '?q=one', '?q=%23'.$job->id.'&filter=credentials'] as $search) {
            $response = $this->getJson($this->web.$search)->assertOk()->assertJsonCount(0, 'data.data');
            $this->assertSame(0, array_sum($response->json('summary')));
        }
        $viewer->assignRole(Role::findOrCreate('admin', 'web'));
        $this->getJson($this->web.'?filter=credentials')->assertOk()->assertJsonPath('summary.all', 2)
            ->assertJsonPath('summary.credentials', 1)->assertJsonPath('data.data.0.id', $job->id);
        $this->getJson($this->web.'?filter=unknown&server_game_id=0&category_id=-1&q='.str_repeat('a', 192))
            ->assertUnprocessable()->assertJsonValidationErrors(['filter', 'server_game_id', 'category_id', 'q']);
    }

    public function test_expired_worker_cannot_publish_or_renew_and_requires_admin_retry(): void
    {
        $job = $this->enqueue(); $claim = $this->claim(); $image = $this->upload($claim);
        $this->travel(4)->minutes();
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/heartbeat', $this->lease($claim))->assertConflict();
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $this->success($claim, [$image]))->assertConflict();
        $this->assertNull($this->claim());
        $this->assertSame('waiting_retry', $job->fresh()->status); $this->assertDatabaseCount('nicks', 0);
    }

    public function test_other_sellers_cannot_read_edit_or_retry_private_jobs(): void
    {
        $job = $this->enqueue(); $other = User::factory()->create();
        $other->assignRole('ctv')->givePermissionTo('nicks.create'); $this->actingAs($other);
        $this->getJson($this->web)->assertOk()->assertJsonCount(0, 'data.data');
        $this->patchJson($this->web.'/'.$job->id, ['price' => 3])->assertNotFound();
        $this->postJson($this->web.'/'.$job->id.'/retry')->assertNotFound();
    }

    public function test_hash_invalid_image_and_future_gate_cannot_publish(): void
    {
        $job = $this->enqueue(['future_chest' => true]); $claim = $this->claim();
        $bytes = 'not a PNG';
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/images', [...$this->lease($claim), 'index' => 0,
            'sha256' => hash('sha256', $bytes), 'name' => 'avatar.png', 'base64' => base64_encode($bytes)])->assertUnprocessable();
        $image = $this->upload($claim); $complete = $this->success($claim, [$image]);
        $complete['snapshot']['taskId'] = 25;
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $complete)->assertUnprocessable();
        $complete['snapshot']['taskId'] = 24; $complete['manifest']['futureChestStatus'] = 'skipped_task_below_25';
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $complete)->assertOk();
    }

    public function test_incomplete_and_reordered_gallery_cannot_publish_and_missing_staging_recovers(): void
    {
        $job = $this->enqueue(); $claim = $this->claim();
        $first = $this->upload($claim); $second = $this->upload($claim, 1, 'quest.png');
        $payload = $this->success($claim, [$first, $second]);
        $payload['manifest']['uploadImages'][] = ['order' => 2, 'role' => 'original', 'path' => 'originals/quest.png'];
        foreach ([[$first], [$second, $first], [$first, $first]] as $ids) {
            $bad = [...$payload, 'imageIds' => $ids];
            $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $bad)->assertUnprocessable();
            $this->assertDatabaseCount('nicks', 0);
        }
        $file = Media::findOrFail($first);
        Storage::disk($file->disk)->delete($file->getPathRelativeToRoot());
        $this->assertSame($first, $this->upload($claim));
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $payload)->assertOk();
        $this->assertDatabaseCount('nicks', 1); $this->assertDatabaseCount('media', 4);
        $nick = Nick::withoutUserOwnedScope()->findOrFail($job->fresh()->nick_id);
        $this->assertSame(['avatar.png', 'quest.png'], $nick->getMedia('images')->pluck('file_name')->all());
    }

    public function test_nonce_replay_and_revoked_publish_permission_do_not_create_listings(): void
    {
        $job = $this->enqueue(); $claim = $this->claim(); $image = $this->upload($claim);
        $path = $this->api.'/jobs/'.$job->id.'/heartbeat'; $body = $this->lease($claim);
        $time = (string) time(); $nonce = bin2hex(random_bytes(16));
        $headers = ['X-Tool-Id' => 'nro-trading-v3', 'X-Tool-Timestamp' => $time, 'X-Tool-Nonce' => $nonce,
            'X-Tool-Signature' => hash_hmac('sha256', implode("\n", ['POST', $path, 'nro-trading-v3', $time, $nonce, hash('sha256', json_encode($body))]), $this->secret)];
        $this->json('POST', $path, $body, $headers)->assertOk();
        $this->json('POST', $path, $body, $headers)->assertConflict();
        $this->seller->revokePermissionTo('nicks.create');
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $this->success($claim, [$image]))->assertForbidden();
        $this->assertDatabaseCount('nicks', 0);
    }

    public function test_manual_and_automatic_pictures_share_the_existing_nick_gallery(): void
    {
        $listings = app(NickListingService::class);
        $manual = $listings->create(['user_id' => $this->seller->id, 'category_id' => $this->category->id,
            'account_name' => 'manual-fixture', 'account_password' => 'manual password', 'price' => 100000,
            'description' => '', 'listing_type' => 'normal', 'status' => 'not_sold']);
        $manualMedia = $listings->attachUpload($manual, UploadedFile::fake()->image('manual.png'), 0);
        $job = $this->enqueue(); $claim = $this->claim(); $image = $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $this->success($claim, [$image]))->assertOk();
        $automatic = Nick::withoutUserOwnedScope()->findOrFail($job->fresh()->nick_id);
        $autoMedia = $automatic->getFirstMedia('images');
        $this->assertDatabaseCount('nicks', 2);
        $this->assertSame($manualMedia->model_type, $autoMedia->model_type);
        $this->assertSame($manualMedia->collection_name, $autoMedia->collection_name);
        $this->assertSame($manualMedia->disk, $autoMedia->disk);
        $this->assertSame($autoMedia->getUrl(), $automatic->image);
        $this->assertFalse(Schema::hasTable('account_auto_images'));
    }

    public function test_physical_account_capture_guard_is_global_and_other_accounts_keep_running(): void
    {
        $first = $this->enqueue(); $firstClaim = $this->claim();
        $firstWorker = $this->worker;
        $other = User::factory()->create();
        $other->assignRole('ctv')->givePermissionTo('nicks.create');
        $loginId = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $loginId, 'name' => 'Alias', 'ip' => 'FIXTURE.INVALID.', 'port' => '14445', 'server_id' => $this->category->auto_server_id]);
        $alias = $this->category->replicate(); $alias->id = 10;
        $alias->name = 'Other owner/category, same physical server'; $alias->auto_server_game_id = $loginId; $alias->save();
        $other->categories()->attach($alias->id, ['can_post' => true]);
        $this->actingAs($other);
        $blocked = $this->enqueue(['account_name' => 'FIXTURE-ACCOUNT', 'category_id' => $alias->id, 'server_game_id' => $loginId]);
        $distinct = $this->enqueue(['account_name' => 'different-account', 'category_id' => $alias->id, 'server_game_id' => $loginId]);
        $this->worker = (string) Str::uuid();
        $this->assertSame($distinct->id, $this->claim()['id']);
        $this->worker = (string) Str::uuid(); $this->assertNull($this->claim());
        $this->assertSame('queued', $blocked->fresh()->status);
        $this->worker = $firstWorker;
        $this->signed('POST', $this->api.'/jobs/'.$first->id.'/complete', [...$this->lease($firstClaim), 'outcome' => 'failed'])->assertOk();
        $this->assertNull($first->fresh()->capture_key); $this->assertNull($first->fresh()->claim_key);
        $this->worker = (string) Str::uuid(); $this->assertSame($blocked->id, $this->claim()['id']);
    }

    public function test_upload_phase_releases_only_capture_guard_and_late_heartbeats_cannot_reacquire_it(): void
    {
        $first = $this->enqueue(); $claim = $this->claim(); $firstWorker = $this->worker;
        $other = User::factory()->create(); $other->assignRole('ctv')->givePermissionTo('nicks.create');
        $other->categories()->attach($this->category->id, ['can_post' => true]); $this->actingAs($other);
        $next = $this->enqueue();
        $this->worker = (string) Str::uuid(); $this->assertNull($this->claim());
        $this->worker = $firstWorker;
        $this->signed('POST', $this->api.'/jobs/'.$first->id.'/heartbeat', [...$this->lease($claim), 'phase' => 'upload'])
            ->assertOk()->assertJsonPath('data.phase', 'upload');
        $this->assertNull($first->fresh()->capture_key); $this->assertSame($firstWorker, $first->fresh()->claim_key);
        $this->assertSame($first->id, $this->claim()['id']);
        $this->worker = (string) Str::uuid(); $second = $this->claim();
        $this->assertSame($next->id, $second['id']); $secondKey = $next->fresh()->capture_key;
        $this->worker = $firstWorker;
        $this->signed('POST', $this->api.'/jobs/'.$first->id.'/heartbeat', [...$this->lease($claim), 'phase' => 'capture'])
            ->assertOk()->assertJsonPath('data.phase', 'upload');
        $this->assertNull($first->fresh()->capture_key); $this->assertSame($secondKey, $next->fresh()->capture_key);
    }

    public function test_held_claim_revalidates_permissions_before_returning_credentials(): void
    {
        $job = $this->enqueue(); $claim = $this->claim();
        $this->assertSame($claim['leaseToken'], $this->claim()['leaseToken']);
        $this->seller->revokePermissionTo('nicks.create');
        $this->signed('POST', $this->api.'/claim', ['workerInstance' => $this->worker])
            ->assertOk()->assertJsonPath('data', null)->assertJsonMissing(['password' => ' exact password ']);
        $this->assertSame('rejected', $job->fresh()->status);
        $this->assertSame('permission_revoked', $job->fresh()->error_code);
        $this->assertNull($job->fresh()->capture_key); $this->assertNull($job->fresh()->claim_key);
    }

    public function test_worker_claim_key_and_capture_key_have_database_unique_constraints(): void
    {
        $first = $this->enqueue(); $claim = $this->claim();
        $second = $this->enqueue(['account_name' => 'another-account']);
        foreach (['capture_key', 'claim_key'] as $key) {
            try {
                DB::transaction(fn () => $second->update([$key => $first->fresh()->getAttribute($key)]));
                $this->fail('The active '.$key.' must be unique even when requests race.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertStringContainsString($key, $error->getMessage());
            }
        }
        $this->assertSame($first->id, $this->claim()['id']);
        $this->assertSame(1, $first->fresh()->attempts);
        $this->travel(4)->minutes(); $this->worker = (string) Str::uuid();
        $this->assertSame($second->id, $this->claim()['id']);
        $this->assertNull($first->fresh()->capture_key); $this->assertNull($first->fresh()->claim_key);
    }

    private function activateCaptureSync(): string
    {
        $instance = (string) Str::uuid();
        $this->signed('POST', '/app/v3/tool/activate', ['instance' => $instance])->assertOk();
        return $instance;
    }

    private function captureSync(string $instance, int $limit, array $active = [])
    {
        return $this->signed('POST', $this->api.'/sync', compact('instance', 'limit', 'active'));
    }

    private function activeCapture(array $claim, string $phase = 'capture'): array
    {
        return ['id' => $claim['id'], 'workerInstance' => $claim['workerInstance'], 'leaseToken' => $claim['leaseToken'],
            'phase' => $phase, 'message' => 'Tiếp tục '.$phase];
    }

    public function test_future_boost_requires_opt_in_and_a_fresh_or_manually_retried_claim(): void
    {
        $normal = $this->enqueue(['allowFutureBoost' => true, 'manifest' => ['manualFutureRetry' => true]]);
        $claim = $this->claim();
        $this->assertFalse($claim['allowFutureBoost']);
        $this->assertNull($normal->fresh()->manifest);

        $this->worker = (string) Str::uuid();
        $future = $this->enqueue(['account_name' => 'boost', 'future_chest' => true]);
        $claim = $this->claim();
        $this->assertTrue($claim['allowFutureBoost']);
        $this->assertSame($claim, $this->claim());
        $this->signed('POST', $this->api.'/jobs/'.$future->id.'/complete',
            [...$this->lease($claim), 'outcome' => 'invalid_credentials'])->assertOk();
        $this->patchJson($this->web.'/'.$future->id, ['account_password' => 'corrected'])->assertOk();
        $this->assertNull($this->claim());
        $this->postJson($this->web.'/'.$future->id.'/retry')->assertOk()->assertJsonMissingPath('data.manifest');
        $again = $this->claim();
        $this->assertTrue($again['allowFutureBoost']);
        $this->assertNotSame($claim['leaseToken'], $again['leaseToken']);
        $this->assertSame($again, $this->claim());
        $this->assertSame(2, $future->fresh()->attempts);

        // A legacy lease without an explicit grant never gets one on replay.
        $future->refresh()->update(['manifest' => null]);
        $this->assertFalse($this->claim()['allowFutureBoost']);
    }

    public function test_sync_future_boost_is_not_granted_again_after_timeout_or_machine_handoff(): void
    {
        $future = $this->enqueue(['future_chest' => true]);
        $normal = $this->enqueue(['account_name' => 'normal']);
        $first = $this->activateCaptureSync();
        $jobs = $this->captureSync($first, 2)->assertOk()->json('data.jobs');
        $this->assertSame([$future->id, $normal->id], array_column($jobs, 'id'));
        $this->assertSame([true, false], array_column($jobs, 'allowFutureBoost'));
        $this->assertSame($jobs, $this->captureSync($first, 2)->assertOk()->json('data.jobs'));
        $this->travel(4)->minutes();
        $expired = $this->captureSync($first, 1)->assertOk()->json('data.jobs.0');
        $this->assertSame($future->id, $expired['id']);
        $this->assertNotSame($jobs[0]['leaseToken'], $expired['leaseToken']);
        $this->assertFalse($expired['allowFutureBoost']);
        $this->assertSame($expired, $this->captureSync($first, 1)->assertOk()->json('data.jobs.0'));

        $this->worker = $expired['workerInstance'];
        $this->signed('POST', $this->api.'/jobs/'.$future->id.'/complete',
            [...$this->lease($expired), 'outcome' => 'invalid_credentials'])->assertOk();
        $this->postJson($this->web.'/'.$future->id.'/retry')->assertOk();
        $manual = $this->captureSync($first, 2)->assertOk()->json('data.jobs');
        $claim = collect($manual)->firstWhere('id', $future->id);
        $this->assertTrue($claim['allowFutureBoost']);
        $second = $this->activateCaptureSync();
        $handoff = $this->captureSync($second, 1)->assertOk()->json('data.jobs.0');
        $this->assertSame($future->id, $handoff['id']);
        $this->assertNotSame($claim['leaseToken'], $handoff['leaseToken']);
        $this->assertFalse($handoff['allowFutureBoost']);
        $this->assertSame($handoff, $this->captureSync($second, 1)->assertOk()->json('data.jobs.0'));

        $this->worker = $handoff['workerInstance'];
        $this->signed('POST', $this->api.'/jobs/'.$future->id.'/complete',
            [...$this->lease($handoff), 'outcome' => 'network_exhausted'])->assertOk();
        $this->activateCaptureSync();
        $legacy = $this->claim();
        $this->assertSame($future->id, $legacy['id']);
        $this->assertFalse($legacy['allowFutureBoost']);
    }

    public function test_sync_claims_multiple_jobs_once_and_replays_only_unseen_captures(): void
    {
        $first = $this->enqueue(); $next = $this->enqueue(['account_name' => 'second']);
        $extra = $this->enqueue(['account_name' => 'third']);
        $instance = $this->activateCaptureSync();
        $this->postJson($this->api.'/sync', ['instance' => $instance, 'limit' => 2, 'active' => []])->assertUnauthorized();
        $this->captureSync($instance, 101)->assertUnprocessable();
        $this->captureSync($instance, 0)->assertOk()->assertJsonCount(0, 'data.jobs');
        $jobs = $this->captureSync($instance, 2)->assertOk()->assertJsonPath('data.imageBatchVersion', 1)
            ->assertJsonCount(2, 'data.jobs')->assertJsonPath('data.inactive', [])->json('data.jobs');
        $this->assertSame([$first->id, $next->id], array_column($jobs, 'id'));
        $this->assertNotSame($jobs[0]['workerInstance'], $jobs[1]['workerInstance']);
        $this->assertSame(' exact password ', $jobs[0]['password']);
        $this->assertSame($jobs, $this->captureSync($instance, 2)->assertOk()->json('data.jobs'));
        $this->assertSame(1, $first->fresh()->attempts);
        $a = $this->activeCapture($jobs[0]); $b = $this->activeCapture($jobs[1]);
        $this->captureSync($instance, 1, [$a, $a])->assertUnprocessable();
        $this->captureSync($instance, 1, [$a])->assertOk()->assertJsonPath('data.jobs.0.id', $next->id);
        $this->assertSame('queued', $extra->fresh()->status);
        $this->travel(2)->minutes();
        $this->captureSync($instance, 0, [$a, $b])->assertOk()->assertJsonPath('data.inactive', [])
            ->assertJsonCount(0, 'data.jobs')->assertJsonMissing(['password' => ' exact password ']);
        $this->travel(2)->minutes();
        $invalid = [...$a, 'leaseToken' => (string) Str::uuid()];
        $this->captureSync($instance, 2, [$invalid, $b])->assertOk()->assertJsonPath('data.inactive', [$first->id])
            ->assertJsonPath('data.jobs.0.id', $extra->id)->assertJsonCount(1, 'data.jobs');
        $this->assertSame('Tiếp tục capture', $next->fresh()->progress_message);
    }

    public function test_sync_global_capture_guard_releases_after_upload_and_rechecks_seller(): void
    {
        $first = $this->enqueue();
        $other = User::factory()->create();
        $other->assignRole('ctv')->givePermissionTo('nicks.create');
        $other->categories()->attach($this->category->id, ['can_post' => true]);
        $this->actingAs($other);
        $blocked = $this->enqueue(); $free = $this->enqueue(['account_name' => 'another']);
        $instance = $this->activateCaptureSync();
        $jobs = $this->captureSync($instance, 3)->assertOk()->json('data.jobs');
        $this->assertSame([$first->id, $free->id], array_column($jobs, 'id'));
        $this->assertSame('queued', $blocked->fresh()->status);
        $a = $this->activeCapture($jobs[0], 'upload'); $b = $this->activeCapture($jobs[1]);
        $a['message'] = 'fixture-account exact password ';
        $this->captureSync($instance, 1, [$a, $b])->assertOk()->assertJsonPath('data.jobs.0.id', $blocked->id);
        $this->assertSame('upload', $first->fresh()->phase);
        $this->assertNull($first->fresh()->capture_key);
        $this->assertStringNotContainsString('fixture-account', $first->fresh()->progress_message);
        $this->assertStringNotContainsString('password', $first->fresh()->progress_message);
        $this->captureSync($instance, 0, [$this->activeCapture($jobs[0]), $b])->assertOk();
        $this->assertSame('upload', $first->fresh()->phase);
        $this->seller->revokePermissionTo('nicks.create');
        $this->captureSync($instance, 0, [$a, $b])->assertOk()->assertJsonPath('data.inactive', [$first->id]);
        $this->assertSame('rejected', $first->fresh()->status);
        $this->assertSame('processing', $free->fresh()->status);
    }

    public function test_sync_expired_gallery_resumes_without_repeating_capture_or_publication(): void
    {
        $job = $this->enqueue(); $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->worker = $claim['workerInstance'];
        $png = UploadedFile::fake()->image('avatar.png', 10, 10)->getContent();
        $body = $this->batchBody($claim, [[0, 'avatar.png', $png]]);
        $image = $this->batch($claim, $body)->assertOk()->json('data.images.0.id');
        $path = $this->api.'/jobs/'.$job->id;
        $upload = $this->activeCapture($claim, 'upload');
        $resume = [...$this->lease($claim), 'instance' => $instance, 'captureComplete' => true];
        $this->travel(6)->minutes();
        $this->signed('POST', $path.'/heartbeat', $this->lease($claim))->assertConflict();
        $this->signed('POST', $path.'/complete', $this->success($claim, [$image]))->assertConflict();
        $this->captureSync($instance, 0, [$this->activeCapture($claim)])->assertOk()->assertJsonPath('data.inactive', [$job->id]);
        $this->assertSame('waiting_retry', $job->fresh()->status);
        $this->signed('POST', $path.'/resume-upload', [...$resume, 'leaseToken' => (string) Str::uuid()])->assertConflict();
        $this->signed('POST', $path.'/resume-upload', [...$resume, 'captureComplete' => false])->assertUnprocessable();
        $this->captureSync($instance, 1, [$upload])->assertOk()->assertJsonPath('data.inactive', [])->assertJsonCount(0, 'data.jobs');
        $this->travel(4)->minutes();
        foreach ([1, 2] as $attempt) {
            $this->signed('POST', $path.'/resume-upload', $resume)->assertOk()
                ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.phase', 'upload');
        }
        $this->assertSame(1, $job->fresh()->attempts);
        $this->assertSame($this->worker, $job->fresh()->claim_key);
        $this->assertNull($job->fresh()->capture_key);
        $this->batch($claim, $body)->assertOk()->assertJsonPath('data.images.0.id', $image);
        foreach ([1, 2] as $attempt) {
            $this->signed('POST', $path.'/complete', $this->success($claim, [$image]))->assertOk()->assertJsonPath('data.status', 'published');
        }
        $this->captureSync($instance, 1, [$upload])->assertOk()->assertJsonPath('data.inactive', [$job->id]);
        $this->signed('POST', $path.'/resume-upload', $resume)->assertConflict();
        $this->assertDatabaseCount('nicks', 1);
        $this->assertDatabaseCount('media', 2);
    }

    public function test_sync_uses_completed_local_capture_when_upload_phase_was_lost_but_no_edited_job(): void
    {
        $one = $this->enqueue(); $two = $this->enqueue(['account_name' => 'edit-me']);
        $three = $this->enqueue(['account_name' => 'retry-me']);
        $instance = $this->activateCaptureSync();
        $jobs = $this->captureSync($instance, 3)->assertOk()->json('data.jobs');
        $this->travel(4)->minutes();
        $this->assertSame('capture', $one->fresh()->phase);
        $this->getJson($this->web)->assertOk();
        $this->patchJson($this->web.'/'.$two->id, ['price' => 100])->assertOk();
        $this->postJson($this->web.'/'.$three->id.'/retry')->assertOk();
        $active = array_map(fn ($job) => $this->activeCapture($job, 'upload'), $jobs);
        $this->captureSync($instance, 3, $active)->assertOk()->assertJsonPath('data.inactive', [$two->id, $three->id])
            ->assertJsonCount(0, 'data.jobs');
        $this->assertSame('upload', $one->fresh()->phase);
        $this->assertSame('processing', $one->fresh()->status);
        $this->assertSame('queued', $three->fresh()->status);
        $next = $this->captureSync($instance, 1, [$active[0]])->assertOk()->json('data.jobs.0');
        $this->assertSame($three->id, $next['id']);
        $this->assertNotSame($jobs[2]['leaseToken'], $next['leaseToken']);
        $this->captureSync($instance, 0, [$active[2]])->assertOk()->assertJsonPath('data.inactive', [$three->id]);
    }

    public function test_sync_wont_revive_timeout_after_endpoint_change_or_revoked_rights(): void
    {
        $job = $this->enqueue(); $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->travel(4)->minutes();
        DB::table('server_game_login')->where('id', $job->server_game_id)->update(['port' => 14447]);
        $active = [$this->activeCapture($claim, 'upload')];
        $this->captureSync($instance, 1, $active)->assertOk()->assertJsonPath('data.inactive', [$job->id]);
        $this->assertSame('configuration_changed', $job->fresh()->error_code);
        $other = $this->enqueue(['account_name' => 'revoked']);
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->seller->revokePermissionTo('nicks.create');
        $this->travel(4)->minutes();
        $this->captureSync($instance, 0, [$this->activeCapture($claim, 'upload')])->assertOk()->assertJsonPath('data.inactive', [$other->id]);
        $this->assertNotSame('processing', $other->fresh()->status);
    }

    public function test_sync_machine_switch_restarts_unfinished_jobs_and_blocks_old_tool(): void
    {
        $job = $this->enqueue(); $old = $this->activateCaptureSync();
        $claim = $this->captureSync($old, 1)->assertOk()->json('data.jobs.0');
        $active = $this->activeCapture($claim, 'upload');
        $this->captureSync($old, 0, [$active])->assertOk();
        $instance = $this->activateCaptureSync();
        $this->assertSame('queued', $job->fresh()->status);
        $this->assertSame('capture', $job->fresh()->phase);
        $this->captureSync($old, 1, [$active])->assertConflict();
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/resume-upload',
            [...$active, 'instance' => $old, 'captureComplete' => true])->assertConflict();
        $this->captureSync($instance, 1, [$active])->assertOk()->assertJsonPath('data.inactive', [$job->id])
            ->assertJsonCount(0, 'data.jobs');
        $new = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->assertNotSame($claim['leaseToken'], $new['leaseToken']);
        $this->assertNotSame($claim['workerInstance'], $new['workerInstance']);
        $this->assertSame(2, $job->fresh()->attempts);
        $this->travel(4)->minutes();
        $this->captureSync($old, 0)->assertConflict();
        $this->assertSame('processing', $job->fresh()->status);
    }

    public function test_sync_keeps_distinct_login_ports_and_rejects_inactive_machine(): void
    {
        $job = $this->enqueue();
        $secondServer = $job->server_game_id + 1;
        DB::table('server_game_login')->insert(['id' => $secondServer, 'name' => 'Merged fixture',
            'ip' => 'fixture.invalid', 'port' => 14446, 'server_id' => $job->server_id]);
        $other = $this->enqueue(['server_game_id' => $secondServer]);
        $this->captureSync((string) Str::uuid(), 2)->assertConflict();
        $jobs = $this->captureSync($this->activateCaptureSync(), 2)->assertOk()->json('data.jobs');
        $this->assertSame([$job->id, $other->id], array_column($jobs, 'id'));
        $this->assertSame([14445, 14446], array_column(array_column($jobs, 'server'), 'port'));
        $this->assertNotSame($job->fresh()->capture_key, $other->fresh()->capture_key);
    }

    public function test_sync_recovers_live_capture_and_reissues_only_unacknowledged_expired_capture(): void
    {
        $live = $this->enqueue(); $missed = $this->enqueue(['account_name' => 'lost-response']);
        $instance = $this->activateCaptureSync();
        $jobs = $this->captureSync($instance, 2)->assertOk()->json('data.jobs');
        $key = $live->fresh()->capture_key;
        $this->travel(6)->minutes();
        $active = $this->activeCapture($jobs[0]);
        $this->captureSync($instance, 0, [$active])->assertOk()->assertJsonPath('data.inactive', [])
            ->assertJsonCount(0, 'data.jobs');
        $live->refresh();
        $this->assertSame('processing', $live->status);
        $this->assertSame($jobs[0]['leaseToken'], $live->lease_token);
        $this->assertSame($jobs[0]['workerInstance'], $live->claim_key);
        $this->assertSame($key, $live->capture_key);
        $this->assertSame(1, $live->attempts);
        $this->assertSame('waiting_retry', $missed->fresh()->status);
        $reply = $this->captureSync($instance, 2, [$active])->assertOk()->assertJsonCount(1, 'data.jobs')->json('data.jobs.0');
        $this->assertSame($missed->id, $reply['id']);
        $this->assertSame($jobs[1]['workerInstance'], $reply['workerInstance']);
        $this->assertNotSame($jobs[1]['leaseToken'], $reply['leaseToken']);
        $this->assertSame(2, $missed->fresh()->attempts);
        $this->captureSync($instance, 1, [$active, $this->activeCapture($jobs[1])])->assertOk()
            ->assertJsonPath('data.inactive', [$missed->id])->assertJsonCount(0, 'data.jobs');
        $this->captureSync($instance, 1, [$active, $this->activeCapture($reply)])->assertOk()
            ->assertJsonPath('data.inactive', [])->assertJsonCount(0, 'data.jobs');
    }

    public function test_sync_expired_capture_wont_steal_another_worker_account_or_disrupt_other_lanes(): void
    {
        $item = $this->enqueue(); $live = $this->enqueue(['account_name' => 'other-lane']);
        $instance = $this->activateCaptureSync();
        $jobs = $this->captureSync($instance, 2)->assertOk()->json('data.jobs');
        $key = $item->fresh()->capture_key;
        $other = User::factory()->create();
        $other->assignRole('ctv')->givePermissionTo('nicks.create');
        $other->categories()->attach($this->category->id, ['can_post' => true]);
        $this->actingAs($other);
        $duplicate = $this->enqueue();
        $this->travel(5)->minutes();
        // Simulate a legacy worker capturing the same physical account while the new app was offline.
        $legacy = $this->claim();
        $this->assertSame($duplicate->id, $legacy['id']);
        $this->assertSame($key, $duplicate->fresh()->capture_key);
        $active = [$this->activeCapture($jobs[0]), $this->activeCapture($jobs[1])];
        $this->captureSync($instance, 2, $active)->assertOk()->assertJsonPath('data.inactive', [$item->id])
            ->assertJsonCount(0, 'data.jobs');
        $this->assertSame('processing', $live->fresh()->status);
        $this->assertSame('waiting_retry', $item->fresh()->status);
        $this->assertSame($legacy['leaseToken'], $duplicate->fresh()->lease_token);
        $free = $this->enqueue(['account_name' => 'free-account']);
        $this->captureSync($instance, 2, [$active[1]])->assertOk()->assertJsonCount(1, 'data.jobs')
            ->assertJsonPath('data.jobs.0.id', $free->id);
        $this->assertSame('waiting_retry', $item->fresh()->status);
    }

    public function test_handoff_retries_network_exhausted_only_after_a_different_instance_activates(): void
    {
        $job = $this->enqueue();
        $initial = $this->activateCaptureSync();
        $claim = $this->captureSync($initial, 1)->assertOk()->json('data.jobs.0');
        $this->worker = $claim['workerInstance'];
        $oldImage = $this->upload($claim);
        $path = $this->api.'/jobs/'.$job->id.'/complete';
        $result = [...$this->lease($claim), 'outcome' => 'network_exhausted'];
        $this->signed('POST', $path, $result)->assertOk()->assertJsonPath('data.status', 'waiting_retry');
        $job->refresh();
        $this->assertNotNull($job->result_hash);
        $job->update(['snapshot' => ['previous' => true]]);
        $this->signed('POST', '/app/v3/tool/activate', ['instance' => $initial])->assertOk();
        $this->captureSync($initial, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('waiting_retry', $job->fresh()->status);
        $next = $this->activateCaptureSync();
        $job->refresh();
        $this->assertSame('queued', $job->status);
        $this->assertSame('capture', $job->phase);
        foreach (['worker_instance', 'claim_key', 'capture_key', 'lease_token', 'lease_until', 'result_hash',
            'manifest', 'snapshot', 'error_code', 'error_message'] as $field) $this->assertNull($job->$field, $field);
        $this->signed('POST', $path, $result)->assertConflict();
        $new = $this->captureSync($next, 1)->assertOk()->assertJsonPath('data.jobs.0.id', $job->id)->json('data.jobs.0');
        $this->assertNotSame($claim['leaseToken'], $new['leaseToken']);
        $this->assertNotSame($claim['workerInstance'], $new['workerInstance']);
        $this->signed('POST', $path, $this->success($claim, [$oldImage]))->assertConflict();
        $this->worker = $new['workerInstance'];
        $newImage = $this->upload($new);
        $this->assertNotSame($oldImage, $newImage);
        $this->signed('POST', $path, $this->success($new, [$newImage]))->assertOk()->assertJsonPath('data.status', 'published');
        $this->activateCaptureSync();
        $this->assertSame('published', $job->fresh()->status);
        $this->assertDatabaseCount('nicks', 1);
    }

    public function test_handoff_keeps_admin_edits_inactive_and_non_network_results_unchanged(): void
    {
        $edited = $this->enqueue();
        $initial = $this->activateCaptureSync();
        $claim = $this->captureSync($initial, 1)->assertOk()->json('data.jobs.0');
        $this->worker = $claim['workerInstance'];
        $this->signed('POST', $this->api.'/jobs/'.$edited->id.'/complete',
            [...$this->lease($claim), 'outcome' => 'network_exhausted'])->assertOk();
        $this->patchJson($this->web.'/'.$edited->id, ['price' => 700])->assertOk();
        $saved = [$edited->fresh()];
        foreach ([['waiting_retry', 'network_exhausted'], ['waiting_retry', 'manual'],
            ['waiting_retry', 'configuration_changed'], ['failed', 'network_exhausted'],
            ['rejected', 'invalid_credentials'], ['published', null]] as $i => [$status, $error]) {
            $row = $this->enqueue(['account_name' => 'keep-result-'.$i]);
            $row->update(['status' => $status, 'error_code' => $error, 'active_key' => $i === 0 ? null : $row->active_key,
                'worker_instance' => (string) Str::uuid(), 'lease_token' => (string) Str::uuid(), 'result_hash' => hash('sha256', (string) $i)]);
            $saved[] = $row->fresh();
        }
        $next = $this->activateCaptureSync();
        $this->captureSync($next, 10)->assertOk()->assertJsonCount(0, 'data.jobs');
        foreach ($saved as $row) $this->assertSame($row->getAttributes(), $row->fresh()->getAttributes());
    }
    private function captureRecoverySync(string $instance, int $limit = 10, array $override = [])
    {
        return $this->signed('POST', $this->api.'/sync', [...[
            'instance' => $instance, 'limit' => $limit, 'active' => [], 'captureRetryVersion' => 1,
        ], ...$override]);
    }

    private function transientCaptureReceipt(AccountAutoJob $job, string $instance, string $message, string $code = 'capture_failed'): array
    {
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->assertSame($job->id, $claim['id']);
        $this->worker = $claim['workerInstance'];
        $body = [...$this->lease($claim), 'outcome' => 'failed', 'message' => $message];
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $body)->assertOk();
        if ($code !== 'failed') $job->refresh()->update(['status' => 'waiting_retry', 'error_code' => $code]);
        return [$claim, $body];
    }

    public function test_capable_capture_retry_resumes_failed_receipt_after_cooldown_without_rearming_gems(): void
    {
        $job = $this->enqueue(['future_chest' => true]);
        $instance = $this->activateCaptureSync();
        [$old, $body] = $this->transientCaptureReceipt($job, $instance,
            'Game yêu cầu chờ đăng nhập rồi đóng kết nối. Hãy đăng lại sau thời gian chờ.', 'failed');
        $this->assertTrue($old['allowFutureBoost']);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertNotNull($job->fresh()->result_hash);
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->travel(59)->seconds();
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('failed', $job->fresh()->status);
        $this->travel(1)->seconds();
        $new = $this->captureRecoverySync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->assertSame($job->id, $new['id']);
        $this->assertNotSame($old['leaseToken'], $new['leaseToken']);
        $this->assertFalse($new['allowFutureBoost']);
        $this->assertTrue($job->fresh()->manifest['autoCaptureRecovery']);
        $this->assertSame(2, $job->fresh()->attempts);
        $this->assertSame($this->seller->id, $job->fresh()->user_id);
        $this->assertNull($job->fresh()->result_hash);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $body)->assertConflict();
        $this->assertSame($new, $this->captureRecoverySync($instance, 1)->assertOk()->json('data.jobs.0'));
        $this->assertSame(2, $job->fresh()->attempts);
    }

    public function test_capture_retry_capability_is_explicit_and_stopping_or_old_tools_leave_legacy_job_untouched(): void
    {
        $job = $this->enqueue();
        $instance = $this->activateCaptureSync();
        $this->transientCaptureReceipt($job, $instance,
            'Lỗi chụp: Phiên game đã thay đổi hoặc mất kết nối. Bộ ảnh chưa hoàn tất. Đã hết lượt đăng nhập lại. Xem game.log của job.');
        $this->travel(61)->seconds();
        $before = $job->fresh()->getAttributes();
        $this->captureSync($instance, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->captureRecoverySync($instance, 0)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->captureRecoverySync($instance, 1, ['captureRetryVersion' => 2])->assertUnprocessable();
        $this->captureRecoverySync($instance, 1, ['captureRetryVersion' => 0])->assertUnprocessable();
        $this->assertSame($before, $job->fresh()->getAttributes());
        $new = $this->captureRecoverySync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->assertSame($job->id, $new['id']);
        $this->assertSame('processing', $job->fresh()->status);
    }

    public function test_capture_retry_obeys_stored_and_message_countdowns_instead_of_sync_interval(): void
    {
        $job = $this->enqueue();
        $instance = $this->activateCaptureSync();
        $this->transientCaptureReceipt($job, $instance, 'Game yêu cầu chờ đăng nhập lại. Chờ 120 giây.');
        $job->refresh()->update(['manifest' => [...$job->manifest, 'loginWaitSeconds' => 180]]);
        $this->travel(120)->seconds();
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->travel(59)->seconds();
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->travel(1)->seconds();
        $this->captureRecoverySync($instance, 1)->assertOk()->assertJsonPath('data.jobs.0.id', $job->id);
    }

    public function test_capture_retry_does_not_accept_substrings_or_terminal_edited_published_and_upload_jobs(): void
    {
        $instance = $this->activateCaptureSync();
        $message = 'Game yêu cầu chờ đăng nhập rồi đóng kết nối. Hãy đăng lại sau thời gian chờ.';
        $cases = [
            ['failed', 'capture_failed', 'Không xác định. '.$message, []],
            ['waiting_retry', 'capture_failed', 'Sai tài khoản hoặc mật khẩu.', []],
            ['rejected', 'capture_failed', $message, []],
            ['failed', 'invalid_credentials', $message, []],
            ['waiting_retry', 'no_character', $message, []],
            ['waiting_retry', 'configuration_changed', $message, []],
            ['waiting_retry', 'permission_revoked', $message, []],
            ['published', 'capture_failed', $message, []],
            ['cancelled', 'capture_failed', $message, []],
            ['waiting_retry', 'capture_failed', $message, ['phase' => 'upload']],
            ['waiting_retry', 'capture_failed', $message, ['active_key' => null]],
            ['waiting_retry', 'capture_failed', $message, ['worker_instance' => null, 'lease_token' => null]],
        ];
        $saved = [];
        foreach ($cases as $index => [$status, $code, $reason, $extra]) {
            $job = $this->enqueue(['account_name' => 'do-not-revive-'.$index]);
            $this->transientCaptureReceipt($job, $instance, $message);
            $job->refresh()->update([...['status' => $status, 'error_code' => $code, 'error_message' => $reason], ...$extra]);
            $saved[] = $job->fresh();
        }
        $this->travel(61)->seconds();
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        foreach ($saved as $job) $this->assertSame($job->getAttributes(), $job->fresh()->getAttributes());
    }

    public function test_capture_retry_revalidates_owner_permissions_and_original_endpoint(): void
    {
        $one = $this->enqueue();
        $instance = $this->activateCaptureSync();
        $this->transientCaptureReceipt($one, $instance, 'Game đóng kết nối trong lúc chờ đăng nhập lại.');
        $two = $this->enqueue(['account_name' => 'endpoint-changed']);
        $this->transientCaptureReceipt($two, $instance, 'Game đóng kết nối trong lúc chờ đăng nhập lại.');
        DB::table('server_game_login')->where('id', $two->server_game_id)->update(['port' => 14447]);
        $this->travel(61)->seconds();
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('configuration_changed', $two->fresh()->error_code);
        $this->assertSame('failed', $two->fresh()->status);
        DB::table('server_game_login')->where('id', $two->server_game_id)->update(['port' => 14445]);
        $three = $this->enqueue(['account_name' => 'permission-revoked']);
        $this->transientCaptureReceipt($three, $instance, 'Game đóng kết nối trong lúc chờ đăng nhập lại.');
        $this->seller->revokePermissionTo('nicks.create');
        $this->travel(61)->seconds();
        $this->captureRecoverySync($instance)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('permission_revoked', $three->fresh()->error_code);
        $this->assertSame('rejected', $three->fresh()->status);
    }

    public function test_capture_retry_keeps_other_active_capture_lease_and_does_not_rearm_zero_attempt_legacy_job(): void
    {
        $job = $this->enqueue(['future_chest' => true]);
        $instance = $this->activateCaptureSync();
        $this->transientCaptureReceipt($job, $instance, 'Đã thử hết proxy và IP máy.', 'network_exhausted');
        // A legacy receipt can have a zero attempt counter. Explicit auto recovery
        // must not turn that into a fresh/manual permission to spend another gem.
        $job->refresh()->update(['attempts' => 0, 'manifest' => [...$job->manifest, 'manualFutureRetry' => true]]);
        $busy = $this->enqueue(['account_name' => 'live-other-account']);
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->travel(61)->seconds();
        $new = $this->captureRecoverySync($instance, 1, ['active' => [$this->activeCapture($claim)]])
            ->assertOk()->assertJsonPath('data.inactive', [])->json('data.jobs.0');
        $this->assertSame($job->id, $new['id']);
        $this->assertFalse($new['allowFutureBoost']);
        $this->assertSame($claim['leaseToken'], $busy->fresh()->lease_token);
        $this->assertSame(1, $busy->fresh()->attempts);
    }

    public function test_server_pause_keeps_accounts_queued_until_the_twenty_minute_deadline(): void
    {
        $this->freezeTime();
        $job = $this->enqueue();
        $instance = $this->activateCaptureSync();
        $paused = [['host' => 'FIXTURE.INVALID.', 'port' => 14445, 'until' => now()->addMinutes(20)->toIso8601String()]];
        $this->captureRecoverySync($instance, 1, ['pausedServers' => $paused])->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('queued', $job->fresh()->status);
        $this->assertSame(0, $job->fresh()->attempts);
        $this->travel(1199)->seconds();
        $this->captureRecoverySync($instance, 1, ['pausedServers' => $paused])->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->travel(1)->seconds();
        $claim = $this->captureRecoverySync($instance, 1, ['pausedServers' => $paused])->assertOk()->json('data.jobs.0');
        $this->assertSame($job->id, $claim['id']);
        $this->assertSame(1, $job->fresh()->attempts);
    }

    public function test_server_pause_covers_endpoint_aliases_but_allows_other_ports(): void
    {
        $original = $this->enqueue();
        $display = $original->server_id;
        $aliasId = (int) DB::table('server_game_login')->max('id') + 1;
        DB::table('server_game_login')->insert(['id' => $aliasId, 'name' => 'Alias fixture', 'ip' => 'fixture.invalid', 'port' => '14445', 'server_id' => $display]);
        $alias = $this->enqueue(['account_name' => 'paused-alias', 'server_game_id' => $aliasId]);
        $otherId = $aliasId + 1;
        DB::table('server_game_login')->insert(['id' => $otherId, 'name' => 'Other port fixture', 'ip' => 'fixture.invalid', 'port' => '14446', 'server_id' => $display]);
        $other = $this->enqueue(['account_name' => 'other-port', 'server_game_id' => $otherId]);
        $instance = $this->activateCaptureSync();
        $claim = $this->captureRecoverySync($instance, 3, ['pausedServers' => [
            ['host' => 'fixture.invalid', 'port' => 14445, 'until' => now()->addMinutes(20)->toIso8601String()],
        ]])->assertOk()->assertJsonCount(1, 'data.jobs')->json('data.jobs.0');
        $this->assertSame($other->id, $claim['id']);
        $this->assertSame('queued', $original->fresh()->status);
        $this->assertSame('queued', $alias->fresh()->status);
    }

    public function test_server_pause_renews_active_capture_without_replaying_it_as_new_work(): void
    {
        $job = $this->enqueue();
        $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $queued = $this->enqueue(['account_name' => 'wait-after-active']);
        $pause = [['host' => 'fixture.invalid', 'port' => 14445, 'until' => now()->addMinutes(20)->toIso8601String()]];
        $this->captureRecoverySync($instance, 2, ['active' => [$this->activeCapture($claim)], 'pausedServers' => $pause])
            ->assertOk()->assertJsonPath('data.inactive', [])->assertJsonCount(0, 'data.jobs');
        $this->assertSame($claim['leaseToken'], $job->fresh()->lease_token);
        $this->assertSame('processing', $job->fresh()->status);
        $this->assertSame('queued', $queued->fresh()->status);
        $this->captureRecoverySync($instance, 2, ['pausedServers' => $pause])->assertOk()->assertJsonCount(0, 'data.jobs');
    }

    public function test_server_pause_payload_is_bounded_and_unknown_endpoints_do_not_stop_the_queue(): void
    {
        $job = $this->enqueue();
        $instance = $this->activateCaptureSync();
        $pause = ['host' => 'unknown.invalid', 'port' => 14445, 'until' => now()->addMinutes(20)->toIso8601String()];
        foreach ([array_fill(0, 101, $pause), [['host' => 'bad/path', 'port' => 14445, 'until' => $pause['until']]],
            [['host' => 'fixture.invalid', 'port' => 0, 'until' => $pause['until']]],
            [['host' => 'fixture.invalid', 'port' => 14445, 'until' => 'not-a-date']]] as $invalid) {
            $this->captureRecoverySync($instance, 1, ['pausedServers' => $invalid])->assertUnprocessable();
        }
        $claim = $this->captureRecoverySync($instance, 1, ['pausedServers' => [$pause]])->assertOk()->json('data.jobs.0');
        $this->assertSame($job->id, $claim['id']);
    }
    private function publishedRefreshFixture(array $override = []): array
    {
        $job = $this->enqueue($override); $claim = $this->claim(); $image = $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $this->success($claim, [$image]))->assertOk();
        return [$job->fresh(), Nick::withoutUserOwnedScope()->findOrFail($job->fresh()->nick_id)];
    }

    public function test_image_refresh_keeps_same_nick_and_replaces_only_its_gallery_after_complete(): void
    {
        [$original, $nick] = $this->publishedRefreshFixture();
        $before = $nick->getAttributes(); $old = $nick->getMedia('images')->first();
        $payload = ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]];
        $this->postJson($this->web.'/refresh-images/preview', $payload)->assertOk()->assertJsonPath('data.eligible_count', 1);
        $created = $this->postJson($this->web.'/refresh-images', $payload)->assertCreated()->json('data.jobs.0');
        $job = AccountAutoJob::findOrFail($created['id']);
        $this->assertSame($nick->id, $job->image_refresh_nick_id);
        $this->assertSame(99, $job->expected_character_id);
        $this->assertSame('published', $original->fresh()->status);
        $this->assertSame($old->id, $nick->fresh()->getMedia('images')->first()->id);
        $this->postJson($this->web.'/refresh-images', $payload)->assertCreated()->assertJsonPath('data.replayed', true);
        $this->assertDatabaseCount('account_auto_jobs', 2);
        $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->assertJsonPath('data.jobs.0.expectedCharacterId', 99)
            ->assertJsonPath('data.jobs.0.imageRefreshNickId', $nick->id)->json('data.jobs.0');
        $this->worker = $claim['workerInstance']; $image = $this->upload($claim);
        $body = $this->success($claim, [$image]);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $body)->assertUnprocessable();
        $this->assertSame($before, $nick->fresh()->getAttributes());
        $body['manifest']['frameQualityVersion'] = 1; $body['manifest']['frameQualityVerified'] = true;
        foreach ([1, 2] as $_) $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $body)
            ->assertOk()->assertJsonPath('data.nickId', $nick->id)->assertJsonPath('data.imageRefreshNickId', $nick->id);
        $current = $nick->fresh();
        $this->assertSame(1, $current->getMedia('images')->count());
        $this->assertNotSame($old->id, $current->getMedia('images')->first()->id);
        $this->assertNotSame($before['image'], $current->image);
        foreach (array_diff(array_keys($before), ['image', 'updated_at']) as $key) $this->assertSame($before[$key], $current->getRawOriginal($key), $key);
        $this->assertSame($original->getAttributes(), $original->fresh()->getAttributes());
        $this->assertDatabaseCount('nicks', 1);
        $this->assertSame($nick->id, $job->fresh()->nick_id);
    }

    public function test_image_refresh_rejects_wrong_character_and_sold_target_without_changing_gallery(): void
    {
        [$original, $nick] = $this->publishedRefreshFixture(); $before = $nick->getAttributes();
        $jobId = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->json('data.jobs.0.id');
        $claim = $this->claim(); $image = $this->upload($claim); $body = $this->success($claim, [$image]);
        $body['manifest']['frameQualityVersion'] = 1; $body['manifest']['frameQualityVerified'] = true;
        $body['snapshot']['id'] = $body['manifest']['characterId'] = 100;
        $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', $body)->assertUnprocessable();
        $this->assertSame($before, $nick->fresh()->getAttributes());
        $nick->update(['status' => 'sold']);
        $body['snapshot']['id'] = $body['manifest']['characterId'] = 99;
        $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', $body)->assertConflict();
        $this->assertSame($before['image'], $nick->fresh()->image);
        $this->assertDatabaseCount('nicks', 1);
    }

    public function test_image_refresh_preview_skips_unavailable_and_unowned_ids_and_binds_batch_receipt(): void
    {
        [$source, $nick] = $this->publishedRefreshFixture();
        $unknown = $nick->id + 9000;
        $this->postJson($this->web.'/refresh-images/preview', ['nick_ids' => [$nick->id, $unknown]])->assertForbidden();
        Permission::findOrCreate('nicks.auto.bulk', 'web'); $this->seller->givePermissionTo('nicks.auto.bulk');
        $this->postJson($this->web.'/refresh-images/preview', ['nick_ids' => [$nick->id, $unknown]])->assertOk()
            ->assertJsonPath('data.eligible_count', 1)->assertJsonPath('data.rows.1.eligible', false);
        $other = User::factory()->create(); $other->assignRole('ctv')->givePermissionTo('nicks.create');
        $this->actingAs($other)->postJson($this->web.'/refresh-images/preview', ['nick_ids' => [$nick->id]])->assertOk()
            ->assertJsonPath('data.eligible_count', 0)->assertDontSee($nick->account_name);
        $this->actingAs($this->seller);
        $request = (string) Str::uuid();
        $this->postJson($this->web.'/refresh-images', ['request_id' => $request, 'nick_ids' => [$nick->id]])->assertCreated();
        $this->postJson($this->web.'/refresh-images', ['request_id' => $request, 'nick_ids' => [$unknown]])->assertConflict();
        $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])->assertConflict();
        $this->postJson($this->web.'/refresh-images/preview', ['nick_ids' => array_fill(0, 201, $nick->id)])->assertUnprocessable();
        $this->assertDatabaseCount('account_auto_jobs', 2);
    }

    public function test_image_refresh_recovers_encrypted_code_secret_without_exposing_it(): void
    {
        $this->enableCodes();
        [$source, $nick] = $this->publishedRefreshFixture(['account_password' => 'null1']);
        $response = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->assertDontSee('private fixture');
        $job = AccountAutoJob::findOrFail($response->json('data.jobs.0.id'));
        $this->assertSame(' private fixture ', $job->account_password);
        $this->assertSame('null1', $job->password_code);
        $this->assertNotSame(' private fixture ', $job->getRawOriginal('account_password'));
        $this->assertSame($source->handover_login_password, $job->account_password);
        $this->assertSame('', \App\Helpers\AccountEncrypt::decrypt($nick->account_password));
    }

    public function test_blank_legacy_upload_only_recovers_with_explicit_prefix_and_capability_after_120_seconds(): void
    {
        $this->freezeTime(); $job = $this->enqueue(['future_chest' => true]); $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->assertTrue($claim['allowFutureBoost']);
        $this->worker = $claim['workerInstance']; $this->upload($claim);
        $body = [...$this->lease($claim), 'outcome' => 'failed', 'message' => 'Ảnh game trống hoặc chưa vẽ được nội dung. Tự chụp lại.'];
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', $body)->assertOk();
        $this->assertSame('upload', $job->fresh()->phase);
        $this->travel(119)->seconds();
        $this->captureRecoverySync($instance, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->travel(1)->seconds();
        $this->captureSync($instance, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $new = $this->captureRecoverySync($instance, 1)->assertOk()->json('data.jobs.0');
        $this->assertSame($job->id, $new['id']);
        $this->assertNotSame($claim['leaseToken'], $new['leaseToken']);
        $this->assertSame('capture', $job->fresh()->phase);
        $this->assertFalse($new['allowFutureBoost']);
        $this->assertTrue($job->fresh()->manifest['autoCaptureRecovery']);
    }

    public function test_other_upload_failure_is_not_automatically_retried_as_blank_image(): void
    {
        $job = $this->enqueue(); $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0'); $this->worker = $claim['workerInstance'];
        $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', [...$this->lease($claim), 'outcome' => 'failed', 'message' => 'Lỗi tải ảnh khác.'])->assertOk();
        $this->travel(121)->seconds();
        $this->captureRecoverySync($instance, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('failed', $job->fresh()->status);
    }
    public function test_image_refresh_removes_new_files_on_later_failure_and_keeps_old_gallery(): void
    {
        [$source, $nick] = $this->publishedRefreshFixture();
        $old = $nick->getMedia('images')->first(); $oldPath = $old->getPathRelativeToRoot();
        $jobId = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->json('data.jobs.0.id');
        $claim = $this->claim(); $image = $this->upload($claim); $body = $this->success($claim, [$image]);
        $body['manifest']['frameQualityVersion'] = 1; $body['manifest']['frameQualityVerified'] = true;
        $beforeFiles = Storage::disk('public')->allFiles();
        AccountAutoJob::saving(function ($row) {
            if ($row->image_refresh_nick_id && $row->status === 'published') throw new \RuntimeException('fixture save failure after media copy');
        });
        $this->withoutExceptionHandling();
        try {
            $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', $body);
            $this->fail('Expected the injected job save failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('fixture save failure after media copy', $error->getMessage());
        }
        $this->assertSame($beforeFiles, Storage::disk('public')->allFiles());
        Storage::disk('public')->assertExists($oldPath);
        $this->assertSame($old->id, $nick->fresh()->getMedia('images')->first()->id);
        $this->assertSame('processing', AccountAutoJob::findOrFail($jobId)->status);
        $this->assertDatabaseCount('nicks', 1);
    }

    public function test_image_refresh_sold_before_sync_is_never_assigned(): void
    {
        [$source, $nick] = $this->publishedRefreshFixture();
        $jobId = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->json('data.jobs.0.id');
        $oldImage = $nick->image; $nick->update(['status' => 'sold']);
        $instance = $this->activateCaptureSync();
        $this->captureSync($instance, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $job = AccountAutoJob::findOrFail($jobId);
        $this->assertSame('failed', $job->status); $this->assertSame('image_refresh_unavailable', $job->error_code);
        $this->assertNull($job->active_key); $this->assertNull($job->capture_key);
        $this->assertSame($oldImage, $nick->fresh()->image);
    }
    public function test_blank_upload_with_network_exhausted_code_is_not_reclassified_as_capture_failure(): void
    {
        $job = $this->enqueue(); $instance = $this->activateCaptureSync();
        $claim = $this->captureSync($instance, 1)->assertOk()->json('data.jobs.0'); $this->worker = $claim['workerInstance'];
        $this->upload($claim);
        $this->signed('POST', $this->api.'/jobs/'.$job->id.'/complete', [...$this->lease($claim), 'outcome' => 'network_exhausted',
            'message' => 'Ảnh game trống hoặc chưa vẽ được nội dung.'])->assertOk();
        $this->travel(121)->seconds();
        $this->captureRecoverySync($instance, 1)->assertOk()->assertJsonCount(0, 'data.jobs');
        $this->assertSame('waiting_retry', $job->fresh()->status);
    }
    public function test_image_refresh_cleanup_keeps_cached_old_urls_for_15_minutes_and_only_deletes_exact_retired_media(): void
    {
        $this->freezeTime();
        [$source, $nick] = $this->publishedRefreshFixture();
        $old = $nick->getMedia('images')->first(); $oldPath = $old->getPathRelativeToRoot();
        $jobId = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->json('data.jobs.0.id');
        $claim = $this->claim(); $image = $this->upload($claim); $body = $this->success($claim, [$image]);
        $body['manifest']['frameQualityVersion'] = 1; $body['manifest']['frameQualityVerified'] = true;
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\CleanupRefreshedNickImages::class]);
        $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', $body)->assertOk();
        $fresh = $nick->fresh()->getMedia('images')->first(); $newPath = $fresh->getPathRelativeToRoot();
        Storage::disk('public')->assertExists($oldPath); Storage::disk('public')->assertExists($newPath);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\CleanupRefreshedNickImages::class,
            fn ($job) => $job->nickId === $nick->id && $job->mediaIds === [$old->id]
                && $job->notBefore === now()->addMinutes(15)->timestamp && $job->connection === 'nick-media');
        $cleanup = new \App\Jobs\CleanupRefreshedNickImages($nick->id, [$old->id, $fresh->id, $image], now()->addMinutes(15)->timestamp);
        $cleanup->handle(); Storage::disk('public')->assertExists($oldPath);
        $this->travel(899)->seconds(); $cleanup->handle(); Storage::disk('public')->assertExists($oldPath);
        $this->travel(1)->seconds(); $cleanup->handle(); Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($newPath);
        $this->assertNotNull(Media::find($image));
        $this->assertSame($fresh->id, $nick->fresh()->getMedia('images')->first()->id);
        $cleanup->handle(); Storage::disk('public')->assertExists($newPath);
    }

    public function test_image_refresh_cleanup_queue_outage_does_not_fail_publication_or_delete_old_files(): void
    {
        [$source, $nick] = $this->publishedRefreshFixture();
        $oldPath = $nick->getMedia('images')->first()->getPathRelativeToRoot();
        $jobId = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->json('data.jobs.0.id');
        $claim = $this->claim(); $image = $this->upload($claim); $body = $this->success($claim, [$image]);
        $body['manifest']['frameQualityVersion'] = 1; $body['manifest']['frameQualityVerified'] = true;
        \Illuminate\Support\Facades\Bus::partialMock()->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('fixture queue unavailable'));
        $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', $body)->assertOk()->assertJsonPath('data.nickId', $nick->id);
        Storage::disk('public')->assertExists($oldPath);
        $this->assertSame('published', AccountAutoJob::findOrFail($jobId)->status);
        $this->assertSame(1, $nick->fresh()->getMedia('images')->count());
    }
    public function test_image_refresh_retry_reloads_current_encrypted_nick_password_and_keeps_target_and_character(): void
    {
        [$source, $nick] = $this->publishedRefreshFixture();
        $jobId = $this->postJson($this->web.'/refresh-images', ['request_id' => (string) Str::uuid(), 'nick_ids' => [$nick->id]])
            ->assertCreated()->json('data.jobs.0.id');
        $claim = $this->claim();
        $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', [...$this->lease($claim), 'outcome' => 'invalid_credentials'])->assertOk();
        $newPassword = ' corrected fixture password ';
        $nick->update(['account_password' => \App\Helpers\AccountEncrypt::encrypt($newPassword)]);
        $this->postJson($this->web.'/'.$jobId.'/retry')->assertOk()->assertDontSee($newPassword);
        $refreshed = AccountAutoJob::findOrFail($jobId);
        $this->assertSame($newPassword, $refreshed->account_password);
        $this->assertNotSame($newPassword, $refreshed->getRawOriginal('account_password'));
        $this->assertSame($nick->id, $refreshed->image_refresh_nick_id); $this->assertSame(99, $refreshed->expected_character_id);
        $newClaim = $this->claim();
        $this->assertSame($newPassword, $newClaim['password']);
        $this->assertSame($nick->id, $newClaim['imageRefreshNickId']); $this->assertSame(99, $newClaim['expectedCharacterId']);
        $this->signed('POST', $this->api.'/jobs/'.$jobId.'/complete', [...$this->lease($newClaim), 'outcome' => 'failed'])->assertOk();
        $nick->update(['status' => 'sold']);
        $this->postJson($this->web.'/'.$jobId.'/retry')->assertConflict();
        $this->assertSame('failed', AccountAutoJob::findOrFail($jobId)->status);
        $this->assertDatabaseCount('account_auto_jobs', 2);
    }
}
