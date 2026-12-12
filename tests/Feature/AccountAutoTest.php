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
        DB::table('server_game_login')->insert(['id' => $loginId, 'name' => 'SV2 fixture', 'ip' => 'fixture.invalid', 'port' => '14445']);
        $game = GameType::create(['name' => 'Auto account fixture']);
        $this->category = Category::create(['game_type_id' => $game->id, 'name' => 'Auto category', 'template' => 'default',
            'status' => 'active', 'is_public' => true, 'auto_capture_type' => 'mid', 'auto_server_game_id' => $loginId,
            'auto_server_id' => $server->id, 'auto_server_index' => 2]);
        $this->seller->categories()->attach($this->category->id, ['can_post' => true]);
        $this->actingAs($this->seller);
    }

    private function payload(array $override = []): array
    {
        return [...['request_id' => (string) Str::uuid(), 'account_name' => 'fixture-account', 'account_password' => ' exact password ',
            'price' => 100000, 'description' => '', 'category_id' => $this->category->id, 'future_chest' => false], ...$override];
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

    private function success(array $claim, array $imageIds): array
    {
        return [...$this->lease($claim), 'outcome' => 'success', 'message' => 'Đã chụp.', 'imageIds' => $imageIds,
            'manifest' => ['schemaVersion' => 4, 'status' => 'complete', 'error' => null, 'warnings' => [],
                'imageSource' => 'native_game_framebuffer', 'captureType' => 'mid', 'listingReady' => true, 'characterId' => 99,
                'taskId' => 24, 'futureChestStatus' => 'not_requested', 'uploadImages' => [['order' => 1, 'role' => 'main', 'path' => 'avatar.png']]],
            'snapshot' => ['id' => 99, 'name' => 'fixtureChar', 'power' => 40000000000, 'gender' => 2,
                'captureType' => 'mid', 'taskId' => 24, 'equipped' => [], 'bag' => [], 'chest' => [], 'discipleEquipped' => [], 'futureChest' => []]];
    }

    public function test_enqueue_is_private_idempotent_encrypted_and_uses_category_server(): void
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
        $this->assertSame(2, (int) $job->server_index);
        $this->postJson($this->web, [...$payload, 'price' => 12])->assertConflict();
        $this->postJson($this->web, $this->payload())->assertUnprocessable();
        $this->category->update(['auto_server_game_id' => null]);
        $this->postJson($this->web, $this->payload(['account_name' => 'other']))->assertUnprocessable();
    }

    public function test_hmac_claim_upload_publish_receipt_are_idempotent_and_ordered(): void
    {
        $job = $this->enqueue();
        $this->postJson($this->api.'/claim', ['workerInstance' => $this->worker])->assertUnauthorized();
        $claim = $this->claim();
        $this->assertSame('fixture.invalid', $claim['server']['host']);
        $this->assertSame(14445, $claim['server']['port']); $this->assertSame(2, $claim['server']['serverIndex']);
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
        DB::table('server_game_login')->insert(['id' => $loginId, 'name' => 'Alias', 'ip' => 'FIXTURE.INVALID.', 'port' => '14445']);
        $alias = $this->category->replicate();
        $alias->name = 'Other owner/category, same physical server'; $alias->auto_server_game_id = $loginId; $alias->save();
        $other->categories()->attach($alias->id, ['can_post' => true]);
        $this->actingAs($other);
        $blocked = $this->enqueue(['account_name' => 'FIXTURE-ACCOUNT', 'category_id' => $alias->id]);
        $distinct = $this->enqueue(['account_name' => 'different-account', 'category_id' => $alias->id]);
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
}
