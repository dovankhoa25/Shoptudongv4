<?php

namespace App\Services;

use App\Models\{AccountAutoJob, Category, Nick, ServerGameLogin, User};
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Storage, Validator};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountAutoService
{
    // These are existing catalog IDs. Never accept the capture profile from the browser.
    public const TYPES = [1 => 'mid', 2 => 'newborn', 10 => 'items', 21 => 'event_items'];
    public const LEASE_MINUTES = 3;
    public const MAX_IMAGES = 200;
    public const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    public function category(User $user, int $id): Category
    {
        $category = Category::findOrFail($id);
        app(NickPublicationService::class)->assertCanPost($user, $category);
        if ($category->status !== 'active' || !isset(self::TYPES[$category->id])) {
            throw ValidationException::withMessages(['category_id' => 'Danh mục này không hỗ trợ đăng tự động. Vui lòng chọn lại danh mục.']);
        }
        return $category;
    }

    public function loginServer(int $id): ServerGameLogin
    {
        $rows = ServerGameLogin::with('displayServer')->where('id', $id)->get();
        $server = $rows->first();
        if ($rows->count() !== 1 || !$server?->canAutoPublish())
            throw ValidationException::withMessages(['server_game_id' => 'Server đăng nhập chưa có IP/port hợp lệ, chưa liên kết server hiển thị hoặc server hiển thị đang tắt. Nhờ admin kiểm tra cấu hình server game.']);
        return $server;
    }

    public function input(User $user, array $data, bool $editing = false): array
    {
        $v = Validator::make($data, [
            'request_id' => [$editing ? 'sometimes' : 'required', 'uuid'],
            'account_name' => 'required|string|max:191',
            'account_password' => [$editing ? 'sometimes' : 'required', 'string', 'min:1', 'max:64'],
            'capture_password' => 'sometimes|required|string|max:64',
            'price' => 'required|integer|min:1|max:9999999999',
            'description' => 'nullable|string|max:10000', 'category_id' => 'required|integer|exists:categories,id',
            'future_chest' => 'sometimes|boolean',
            'server_game_id' => 'required|integer|exists:server_game_login,id',
        ])->validate();
        $v['account_name'] = trim($v['account_name']);
        if ($v['account_name'] === '') throw ValidationException::withMessages(['account_name' => 'Nhập tài khoản game.']);
        // Preserve the exact password, including spaces; never trim or normalize it.
        $category = $this->category($user, (int) $v['category_id']);
        if (isset($v['account_password'])) {
            $password = $v['account_password'];
            $v['password_code'] = null;
            if (in_array($password, NickPasswordCodes::CODES, true)) {
                abort_unless(NickPasswordCodes::allowed($user), 403);
                $secret = $v['capture_password'] ?? NickPasswordCodes::secret($user->id, $password);
                if ($secret === null) throw ValidationException::withMessages(['account_password' => 'Mã mật khẩu cũ chưa có bản mã hóa. Hãy lưu lại mã trong cấu hình trước khi đăng.']);
                NickPasswordCodes::validateCode($user, $category->id, $password, $secret);
                $v['password_code'] = $password;
                $v['account_password'] = $secret;
            } else {
                NickPasswordCodes::rejectShared($user->id, $password);
            }
        }
        unset($v['capture_password']);
        $server = $this->loginServer((int) $v['server_game_id']);
        if (($v['future_chest'] ?? false) && self::TYPES[$category->id] !== 'mid')
            throw ValidationException::withMessages(['future_chest' => 'Chụp rương tương lai chỉ dùng cho acc tầm trung.']);
        return [...$v, 'description' => $v['description'] ?? '', 'future_chest' => (bool) ($v['future_chest'] ?? false),
            'capture_type' => self::TYPES[$category->id], 'server_game_id' => $server->id,
            // Compatibility field for tool 1.4; its socket uses the explicit IP/port.
            'server_id' => $server->server_id, 'server_index' => 1];
    }

    public function activeKey(User $user, array $v): string
    {
        return hash('sha256', $user->id.'|'.$v['server_game_id'].'|'.mb_strtolower($v['account_name']));
    }

    public function create(User $user, array $input): AccountAutoJob
    {
        $v = $this->input($user, $input);
        return DB::transaction(function () use ($user, $v) {
            // Serializing the owner's submissions makes both idempotency and duplicate detection deterministic.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $existing = AccountAutoJob::where('user_id', $user->id)->where('request_id', $v['request_id'])->first();
            if ($existing) {
                $expected = $existing->password_code !== null && $existing->status === 'published'
                    ? NickPasswordCodes::fingerprint($user->id, $v['account_password']) : $v['account_password'];
                abort_unless($existing->account_name === $v['account_name'] && $existing->account_password === $expected
                    && $existing->password_code === $v['password_code']
                    && (int) $existing->category_id === (int) $v['category_id'] && (int) $existing->price === (int) $v['price']
                    && $existing->description === $v['description'] && $existing->future_chest === $v['future_chest']
                    && (int) $existing->server_game_id === (int) $v['server_game_id'] && (int) $existing->server_id === (int) $v['server_id'], 409, 'Mã yêu cầu đã dùng với nội dung khác.');
                return $existing;
            }
            $this->assertAvailable($user, $v);
            $key = $this->activeKey($user, $v);
            return AccountAutoJob::create([...Arr::except($v, ['request_id']), 'request_id' => $v['request_id'], 'user_id' => $user->id,
                'status' => 'queued', 'active_key' => $key]);
        });
    }

    public function assertAvailable(User $user, array $v): void
    {
        NickHandover::ensureAvailable($user->id, $v['account_name'], $v['server_game_id']);
        if (AccountAutoJob::where('active_key', $this->activeKey($user, $v))->exists())
            throw ValidationException::withMessages(['account_name' => 'Acc này đang chờ xử lý. Hãy sửa hoặc đăng lại dòng đã có.']);
        if (AccountAutoJob::where('user_id', $user->id)->where('server_game_id', $v['server_game_id'])->where('account_name', $v['account_name'])
            ->where('status', 'published')->whereHas('nick', fn ($q) => $q->where('status', 'not_sold'))->exists())
            throw ValidationException::withMessages(['account_name' => 'Acc này đã có tin đang bán.']);
    }

    public function expired(): void
    {
        AccountAutoJob::where('status', 'processing')->where('lease_until', '<', now())->update([
            'status' => 'waiting_retry', 'error_code' => 'worker_timeout',
            'error_message' => 'Tool mất kết nối hoặc hết thời gian xử lý. Kiểm tra rồi bấm đăng lại.',
            'capture_key' => null, 'claim_key' => null, 'updated_at' => now(),
        ]);
    }

    public function captureKey(AccountAutoJob $job, object $endpoint): string
    {
        // Realm identity is the socket endpoint, not the catalog row ID or owner.
        $host = rtrim(mb_strtolower(trim((string) $endpoint->ip)), '.');
        return hash('sha256', $host.'|'.(int) $endpoint->port.'|'.mb_strtolower(trim($job->account_name)));
    }

    public function validateClaim(AccountAutoJob $job): object
    {
        if ($job->image_refresh_nick_id) app(AccountAutoImageRefresh::class)->assertTarget($job);
        $owner = User::find($job->user_id);
        if (!$owner) throw ValidationException::withMessages(['account' => 'Người đăng không còn tồn tại.']);
        NickPasswordCodes::checkJob($owner, $job);
        $category = $this->category($owner, $job->category_id);
        $endpoint = $this->loginServer((int) $job->server_game_id);
        if (self::TYPES[$category->id] !== $job->capture_type || (int) $endpoint->server_id !== (int) $job->server_id)
            throw ValidationException::withMessages(['server_game_id' => 'Kiểu chụp hoặc liên kết server đã thay đổi. Hãy cập nhật và đăng lại.']);
        return $endpoint;
    }

    // Called under the job lock, before assigning the new lease. Automatic handoff
    // clears the manifest but keeps attempts. Only an explicit retry re-arms the grant.
    public function futureBoostGrant(AccountAutoJob $job): array
    {
        if (!$job->future_chest || $job->capture_type !== 'mid') return [];

        $fresh = (int) $job->attempts === 0 && $job->manifest === null;
        $manual = ($job->manifest['manualFutureRetry'] ?? false) === true;

        $automatic = ($job->manifest['autoCaptureRecovery'] ?? false) === true;
        return ['allowFutureBoost' => !$automatic && $job->status === 'queued' && ($fresh || $manual),
            ...($automatic ? ['autoCaptureRecovery' => true] : [])];
    }

    public function claimData(AccountAutoJob $job, object $endpoint): array
    {
        return ['id' => $job->id, 'leaseToken' => $job->lease_token, 'username' => $job->account_name, 'password' => $job->account_password,
            'imageRefreshNickId' => $job->image_refresh_nick_id ? (int) $job->image_refresh_nick_id : null, 'expectedCharacterId' => (int) ($job->expected_character_id ?? 0), 'categoryId' => $job->category_id, 'captureType' => $job->capture_type, 'futureChest' => $job->future_chest, 'phase' => $job->phase,
            'allowFutureBoost' => $job->future_chest && $job->capture_type === 'mid' && ($job->manifest['allowFutureBoost'] ?? false) === true,
            'server' => ['id' => $job->server_game_id, 'host' => $endpoint->ip, 'port' => (int) $endpoint->port,
                'serverIndex' => $job->server_index, 'name' => $endpoint->name]];
    }

    public function phase(AccountAutoJob $job, ?string $phase): void
    {
        // Upload is a monotonic transition. A delayed capture heartbeat must not
        // reacquire an account that another lane has already started capturing.
        if ($phase === 'upload' || $job->phase === 'upload') {
            $job->forceFill(['phase' => 'upload', 'capture_key' => null]);
        }
    }

    public function assertLease(AccountAutoJob $job, array $v, bool $terminal = false): void
    {
        abort_unless($job->worker_instance === ($v['workerInstance'] ?? null)
            && hash_equals((string) $job->lease_token, (string) ($v['leaseToken'] ?? '')), 409, 'Lượt xử lý đã thay đổi.');
        if (!$terminal || !in_array($job->status, ['published', 'waiting_retry', 'rejected', 'failed'], true))
            abort_unless($job->status === 'processing' && $job->lease_until?->isFuture(), 409, 'Lượt xử lý đã hết hạn.');
    }

    public function safeMessage(AccountAutoJob $job, ?string $message): string
    {
        $password = (string) $job->account_password;
        $message = str_replace([$password, trim($password), $job->account_name], '[hidden]', (string) $message);
        return Str::limit(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $message) ?: '', 950, '');
    }

    public function receipt(AccountAutoJob $job): array
    {
        return ['id' => $job->id, 'status' => $job->status, 'phase' => $job->phase, 'nickId' => $job->nick_id, 'imageRefreshNickId' => $job->image_refresh_nick_id ? (int) $job->image_refresh_nick_id : null,
            'imageBatchVersion' => 1, 'imageBatchMaxBytes' => AccountAutoImages::limit(),
            'errorCode' => $job->error_code, 'errorMessage' => $job->error_message];
    }

    public function validateSuccess(AccountAutoJob $job, array $v): array
    {
        $manifest = $v['manifest']; $snapshot = $v['snapshot'];
        abort_unless(($manifest['status'] ?? null) === 'complete' && ($manifest['imageSource'] ?? null) === 'native_game_framebuffer'
            && ($manifest['listingReady'] ?? null) === true && empty($manifest['error']) && empty($manifest['warnings'])
            && ($manifest['captureType'] ?? null) === $job->capture_type, 422, 'Bộ ảnh chưa hoàn chỉnh hoặc sai kiểu chụp.');
        abort_unless(is_numeric($snapshot['id'] ?? null) && (int) $snapshot['id'] > 0 && is_string($snapshot['name'] ?? null)
            && trim($snapshot['name']) !== '' && is_numeric($snapshot['power'] ?? null)
            && in_array($snapshot['gender'] ?? null, [0, 1, 2], true)
            && (int) ($manifest['characterId'] ?? 0) === (int) $snapshot['id'], 422, 'Thiếu thông tin nhân vật đã đăng nhập.');
        abort_unless(($snapshot['captureType'] ?? null) === $job->capture_type, 422, 'Snapshot không khớp kiểu chụp.');
        if ($job->future_chest && $job->capture_type === 'mid' && (int) ($snapshot['taskId'] ?? -1) >= 25)
            abort_unless(($manifest['futureChestStatus'] ?? null) === 'read', 422, 'Chưa chụp được rương tương lai đã yêu cầu.');
        $uploads = $manifest['uploadImages'] ?? [];
        abort_unless(is_array($uploads) && array_is_list($uploads) && count($uploads) >= 1 && count($uploads) <= self::MAX_IMAGES
            && array_is_list($v['imageIds'])
            && count($uploads) === count($v['imageIds']) && count(array_unique($v['imageIds'])) === count($v['imageIds']), 422, 'Danh sách ảnh đăng chưa đầy đủ hoặc bị lặp.');
        // Draft photos use the same Media table as manual listings, on a private disk
        // until the normal Nick/images publication path accepts the entire gallery.
        $images = $job->media()->where('collection_name', 'capture-images')
            ->where('custom_properties->capture_lease_token', $job->lease_token)->get()->keyBy('id');
        // Position zero in the ordered manifest is the cover, independent of filename and transfer order.
        abort_unless($images->count() === count($uploads), 422, 'Bộ ảnh chưa đủ.');
        foreach ($v['imageIds'] as $position => $id) {
            $entry = $uploads[$position];
            $path = $entry['path'] ?? null;
            abort_unless(is_string($path) && (!isset($entry['order']) || $entry['order'] === $position + 1)
                && !preg_match('~(^/|\\\\|(?:^|/)(?:\.\.?|parts)(?:/|$))~i', $path), 422, 'Thứ tự hoặc đường dẫn ảnh không hợp lệ.');
            $image = $images->get($id);
            abort_unless($image && (int) $image->getCustomProperty('position') === $position
                && AccountAutoImages::fileName(basename($path)) === $image->file_name
                && $image->disk === 'nick-staging' && Storage::disk($image->disk)->exists($image->getPathRelativeToRoot()),
                422, 'Ảnh còn thiếu, sai thứ tự hoặc thuộc lượt xử lý cũ.');
        }
        return [$uploads, $images];
    }

    /** Track image replacements through the final job save, including transaction retries. */
    public function completeTransaction(\Closure $complete): array
    {
        $copies = collect();
        try {
            return DB::transaction(function () use ($complete, &$copies) {
                if ($copies->isNotEmpty()) {
                    AccountAutoImageRefresh::discardUncommitted($copies);
                    $copies = collect();
                }
                return $complete($copies);
            }, 3);
        } catch (\Throwable $error) {
            AccountAutoImageRefresh::discardUncommitted($copies);
            throw $error;
        }
    }

    public function publish(AccountAutoJob $job, array $v, \Illuminate\Support\Collection $copies): Nick
    {
        $owner = User::findOrFail($job->user_id);
        NickPasswordCodes::checkJob($owner, $job);
        $category = $this->category($owner, $job->category_id);
        $endpoint = $this->loginServer((int) $job->server_game_id);
        abort_unless(self::TYPES[$category->id] === $job->capture_type && (int) $endpoint->server_id === (int) $job->server_id,
            422, 'Kiểu chụp hoặc liên kết server đã thay đổi. Yêu cầu đăng lại.');
        NickHandover::ensureAvailable($owner->id, $job->account_name, $job->server_game_id);
        if ($job->image_refresh_nick_id) return app(AccountAutoImageRefresh::class)->publish($job, $v, $copies);
        [$uploads, $images] = $this->validateSuccess($job, $v);
        abort_if(Nick::withoutUserOwnedScope()->where('user_id', $job->user_id)->where('category_id', $job->category_id)
            ->where('account_name', $job->account_name)->where('status', 'not_sold')
            // A category can now contain the same username on different login servers.
            // Keep the conservative duplicate guard for manual listings with no known server.
            ->whereNotIn('id', AccountAutoJob::whereNotNull('nick_id')->where('server_game_id', '!=', $job->server_game_id)->select('nick_id'))
            ->lockForUpdate()->exists(), 409, 'Acc đã có tin đang bán.');
        $snapshot = $this->snapshot($v['snapshot']);
        $listings = app(NickListingService::class);
        $nick = $listings->create(['user_id' => $job->user_id, 'category_id' => $job->category_id,
            'account_name' => $job->account_name,
            'requires_handover' => $job->password_code !== null,
            'account_password' => $job->password_code !== null ? '' : $job->account_password,
            'price' => $job->price, 'description' => $job->description ?? '', 'listing_type' => 'normal', 'status' => 'not_sold']);
        $attributeData = ['character' => ['gender' => $snapshot['gender'], 'power' => $snapshot['power']]];
        foreach (['equipped', 'bag', 'chest', 'futureChest'] as $location)
            $attributeData[$location === 'futureChest' ? 'collectionChest' : $location] = array_map(fn ($item) => [...$item, 'type' => $item['itemType'] ?? null], $snapshot[$location] ?? []);
        $attributes = app(NroNickAttributeService::class);
        $preview = $attributes->previewData($attributeData, $category, $job->server_id);
        $attributes->sync($nick, $preview, null);
        foreach ($v['imageIds'] as $position => $id) {
            $source = $images->get($id);
            AccountAutoImages::withImageLimit(fn () => $listings->copyImage($nick, $source, $position));
        }
        if ($job->password_code !== null) {
            // Keep the exact per-account secret encrypted for its eventual paid handover.
            $job->handover_login_password = $job->account_password;
            $job->account_password = NickPasswordCodes::fingerprint($job->user_id, $job->account_password);
        }
        $job->forceFill(['status' => 'published', 'nick_id' => $nick->id, 'manifest' => Arr::only($v['manifest'],
            ['schemaVersion', 'imageSource', 'coverMethod', 'captureType', 'characterId', 'taskId', 'futureChestStatus', 'listingReady', 'selectedItemCount', 'uploadImages']),
            'snapshot' => $snapshot, 'active_key' => null, 'capture_key' => null, 'claim_key' => null,
            'error_code' => null, 'error_message' => null, 'progress_message' => null])->save();
        return $nick;
    }

    private function snapshot(array $data): array
    {
        $safe = Arr::only($data, ['name', 'id', 'captureType', 'taskId', 'power', 'potential', 'hp', 'ki', 'damage', 'gender', 'critical', 'armor', 'futureChestStatus', 'futureChestCapacity']);
        foreach (['equipped', 'bag', 'chest', 'discipleEquipped', 'futureChest'] as $key) {
            if (!is_array($data[$key] ?? null) || !array_is_list($data[$key])) {
                $safe['incomplete'][] = $key;
            }
            $safe[$key] = array_map(function ($item) {
                $result = Arr::only($item, ['slot', 'templateId', 'itemType', 'selectedDetail', 'name', 'quantity']);
                if (!is_array($item['options'] ?? null)) $result['incomplete'] = true;
                $result['options'] = array_map(fn ($o) => Arr::only($o, ['id', 'param', 'text']), $item['options'] ?? []);
                return $result;
            }, $data[$key] ?? []);
        }
        $safe['disciple'] = isset($data['disciple']) ? Arr::only($data['disciple'], ['name', 'power', 'potential', 'hp', 'ki', 'damage']) : null;
        $safe['collection'] = array_map(fn ($c) => Arr::only($c, ['id', 'name', 'level', 'amount', 'maxAmount', 'equipped']), $data['collection'] ?? []);
        return $safe;
    }
}
