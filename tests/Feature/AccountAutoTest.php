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
    use RefreshDatabase;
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
}
