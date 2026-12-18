<?php

namespace App\Services;

use App\Helpers\AccountEncrypt;
use App\Jobs\CleanupRefreshedNickImages;
use App\Enums\Permission;
use App\Models\{AccountAutoJob, Nick, NickOrder, User};
use App\Support\ApiCache;
use Illuminate\Support\Facades\{Bus, DB, Log, Validator};
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Re-capture is a new job; publication replaces only the gallery of one existing listing. */
final class AccountAutoImageRefresh
{
    public function __construct(private readonly AccountAutoService $service) {}

    private function authorize(User $actor, bool $bulk = false): void
    {
        abort_unless(!$actor->isLocked() && ($actor->hasRole('super-admin') || $actor->can('nicks.create') || $actor->can('nicks.manage')), 403);
        if ($bulk) abort_unless($actor->hasRole('super-admin') || $actor->can(Permission::NicksAutoBulk->value), 403, 'Bạn chưa có quyền xử lý đăng tự động hàng loạt.');
    }

    public function input(array $input): array
    {
        $v = Validator::make($input, [
            'request_id' => 'sometimes|uuid', 'nick_ids' => 'required|array|list|min:1|max:200',
            'nick_ids.*' => 'required|integer|min:1|distinct',
        ])->validate();
        $v['nick_ids'] = array_map('intval', $v['nick_ids']);
        sort($v['nick_ids']);
        return $v;
    }

    private function target(User $actor, int $id): Nick
    {
        return Nick::withoutUserOwnedScope()->whereKey($id)
            ->when(!$actor->canViewAllAdminData(), fn ($q) => $q->where('user_id', $actor->id))->firstOrFail();
    }

    private function saleAvailable(Nick $nick): void
    {
        abort_unless($nick->status === 'not_sold', 409, 'Tin không còn ở trạng thái chưa bán.');
        abort_if(NickOrder::where('nick_id', $nick->id)->whereNotIn('status', ['cancelled', 'failed'])->exists(),
            409, 'Tin đã có đơn mua hoặc bàn giao; không chụp lại.');
        NickHandover::ensureAvailable($nick->user_id, $nick->account_name);
    }

    private function source(Nick $nick): AccountAutoJob
    {
        $source = AccountAutoJob::where('nick_id', $nick->id)->whereNull('image_refresh_nick_id')
            ->where('status', 'published')->where('user_id', $nick->user_id)->where('account_name', $nick->account_name)
            ->where('category_id', $nick->category_id)->orderBy('id')->first();
        abort_unless($source, 409, 'Tin chưa có job đăng tự động gốc để chụp lại.');
        abort_unless((int) ($source->snapshot['id'] ?? 0) > 0, 409, 'Job gốc chưa có ID nhân vật xác nhận.');
        return $source;
    }

    private function prepared(User $actor, int $id, ?int $ignoreJobId = null): array
    {
        $nick = $this->target($actor, $id); $this->saleAvailable($nick);
        $source = $this->source($nick); $owner = User::findOrFail($nick->user_id);
        $this->service->category($owner, $nick->category_id);
        $endpoint = $this->service->loginServer($source->server_game_id);
        abort_unless((int) $endpoint->server_id === (int) $source->server_id, 409, 'Liên kết server của job gốc đã thay đổi.');
        $secret = $source->password_code !== null ? $source->handover_login_password : AccountEncrypt::decrypt($nick->account_password);
        abort_unless(is_string($secret) && $secret !== '', 409, 'Chưa đọc được mật khẩu đã lưu để chụp lại.');
        if ($source->password_code !== null) {
            abort_unless(hash_equals($source->account_password, NickPasswordCodes::fingerprint($owner->id, $secret)), 409, 'Mật khẩu bàn giao không khớp job gốc.');
            NickPasswordCodes::validateCode($owner, $nick->category_id, $source->password_code, $secret);
        }
        $key = $this->service->activeKey($owner, $source->getAttributes());
        abort_if(AccountAutoJob::where('active_key', $key)->when($ignoreJobId !== null, fn ($q) => $q->where('id', '!=', $ignoreJobId))->exists(), 409, 'Acc đã có job đang xử lý.');
        return compact('nick', 'source', 'owner', 'secret', 'key');
    }

    public function retryPassword(User $actor, AccountAutoJob $job): string
    {
        $this->authorize($actor);
        $this->assertTarget($job);
        $p = $this->prepared($actor, (int) $job->image_refresh_nick_id, (int) $job->id);
        $source = $p['source'];
        abort_unless((int) ($source->snapshot['id'] ?? 0) === (int) $job->expected_character_id
            && (int) $source->server_game_id === (int) $job->server_game_id
            && (int) $source->server_id === (int) $job->server_id
            && $source->capture_type === $job->capture_type && $source->password_code === $job->password_code,
            409, 'Dữ liệu gốc không còn khớp lượt chụp lại.');
        return $p['secret'];
    }
    public function preview(User $actor, array $input): array
    {
        $v = $this->input($input); $this->authorize($actor, count($v['nick_ids']) > 1); $rows = [];
        foreach ($v['nick_ids'] as $id) {
            try {
                $p = $this->prepared($actor, $id);
                $rows[] = ['nick_id' => $id, 'account_name' => $p['nick']->account_name, 'source_job_id' => $p['source']->id,
                    'eligible' => true, 'reason' => null];
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $rows[] = ['nick_id' => $id, 'eligible' => false, 'reason' => 'Không tìm thấy tin trong phạm vi được phép.'];
            } catch (ValidationException $error) {
                $rows[] = ['nick_id' => $id, 'eligible' => false, 'reason' => collect($error->errors())->flatten()->first()];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $rows[] = ['nick_id' => $id, 'eligible' => false, 'reason' => $error->getMessage() ?: 'Tin không đủ điều kiện chụp lại.'];
            } catch (\RuntimeException) {
                $rows[] = ['nick_id' => $id, 'eligible' => false, 'reason' => 'Không đọc được thông tin đăng nhập đã lưu.'];
            }
        }
        return ['rows' => $rows, 'eligible_count' => count(array_filter($rows, fn ($r) => $r['eligible']))];
    }

    public function create(User $actor, array $input): array
    {
        $v = $this->input($input); $this->authorize($actor, count($v['nick_ids']) > 1);
        $request = strtolower(Validator::make($input, ['request_id' => 'required|uuid'])->validate()['request_id']);
        $fingerprint = hash('sha256', json_encode(['image-refresh/v1', $v['nick_ids']], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($actor, $v, $request, $fingerprint) {
            // Lock listings first, matching purchase's listing -> user lock order.
            Nick::withoutUserOwnedScope()->whereIn('id', $v['nick_ids'])->orderBy('id')->lockForUpdate()->get();
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $receipt = DB::table('account_auto_batches')->where('user_id', $actor->id)->where('request_id', $request)->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->fingerprint, $fingerprint), 409, 'Mã yêu cầu đã dùng với danh sách khác.');
                $ids = json_decode($receipt->job_ids, true, 512, JSON_THROW_ON_ERROR);
                return ['count' => count($ids), 'jobs' => AccountAutoJob::whereIn('id', $ids)->get(['id', 'image_refresh_nick_id', 'status'])->toArray(), 'replayed' => true];
            }
            $jobs = [];
            foreach ($v['nick_ids'] as $id) {
                $p = $this->prepared($actor, $id); extract($p);
                User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
                $job = AccountAutoJob::create([
                    'user_id' => $owner->id, 'request_id' => Uuid::uuid5($request, 'refresh-images/'.$id)->toString(),
                    'account_name' => $nick->account_name, 'account_password' => $secret, 'password_code' => $source->password_code,
                    'category_id' => $nick->category_id, 'price' => $nick->price, 'description' => $nick->description,
                    'server_game_id' => $source->server_game_id, 'server_id' => $source->server_id, 'server_index' => $source->server_index,
                    'capture_type' => $source->capture_type, 'future_chest' => $source->future_chest,
                    'image_refresh_nick_id' => $id, 'expected_character_id' => (int) $source->snapshot['id'],
                    'active_key' => $key, 'status' => 'queued', 'phase' => 'capture', 'manifest' => ['autoCaptureRecovery' => true],
                    'progress_message' => 'Chờ chụp lại ảnh cho tin #'.$id.'.',
                ]);
                $jobs[] = $job->only(['id', 'image_refresh_nick_id', 'status']);
            }
            DB::table('account_auto_batches')->insert(['user_id' => $actor->id, 'request_id' => $request,
                'fingerprint' => $fingerprint, 'job_ids' => json_encode(array_column($jobs, 'id'), JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            return ['count' => count($jobs), 'jobs' => $jobs, 'replayed' => false];
        }, 3);
    }

    public function assertTarget(AccountAutoJob $job, bool $lock = false): Nick
    {
        abort_unless($job->image_refresh_nick_id && (int) $job->expected_character_id > 0, 409, 'Thiếu đích hoặc ID nhân vật của lượt chụp lại.');
        $nick = Nick::withoutUserOwnedScope()->whereKey($job->image_refresh_nick_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($nick && (int) $nick->user_id === (int) $job->user_id && (int) $nick->category_id === (int) $job->category_id
            && $nick->account_name === $job->account_name, 409, 'Tin đích không còn khớp job chụp lại.');
        $this->saleAvailable($nick);
        return $nick;
    }

    /** SQL rollback does not undo the files written by Media::copy(). */
    public static function discardUncommitted(\Illuminate\Support\Collection $copies): void
    {
        if ($copies->isEmpty()) return;
        try {
            // A commit can succeed before a later callback throws. Never delete
            // a file while its media row exists, or if the writer cannot confirm.
            $existing = Media::withoutGlobalScopes()->useWritePdo()
                ->whereKey($copies->keys()->all())->pluck('id')->flip();
        } catch (\Throwable) {
            return;
        }
        foreach ($copies as $id => $media) {
            if ($existing->has($id)) continue;
            try {
                app(\Spatie\MediaLibrary\MediaCollections\Filesystem::class)->removeAllFiles($media);
            } catch (\Throwable) {
                // Preserve the original error and the caller's retry policy.
            }
        }
    }

    public function publish(AccountAutoJob $job, array $v, \Illuminate\Support\Collection $copies): Nick
    {
        $nick = $this->assertTarget($job, true);
        abort_unless((int) ($v['snapshot']['id'] ?? 0) === (int) $job->expected_character_id, 422, 'Nhân vật không khớp tin cần cập nhật ảnh.');
        abort_unless(($v['manifest']['frameQualityVersion'] ?? null) === 1 && ($v['manifest']['frameQualityVerified'] ?? null) === true,
            422, 'Bộ ảnh chụp lại cần tool mới có kiểm tra ảnh trống.');
        [, $images] = $this->service->validateSuccess($job, $v);
        $old = $nick->getMedia('images');
        try {
            foreach ($v['imageIds'] as $position => $id) {
                $media = AccountAutoImages::withImageLimit(fn () => app(NickListingService::class)->copyImage($nick, $images->get($id), $position));
                $copies->put($media->getKey(), $media);
            }
        } catch (\Throwable $error) {
            // A copy may have written a file before it returned its media row.
            try {
                $extra = $nick->media()->where('collection_name', 'images')->whereNotIn('id', $old->pluck('id'))->get();
                foreach ($extra as $media) $copies->put($media->getKey(), $media);
            } catch (\Throwable) {
                // A deadlock may have already aborted the transaction.
            }
            throw $error;
        }
        // Hide old rows atomically, retaining their URLs through the storefront cache grace.
        Media::whereIn('id', $old->pluck('id'))->update(['collection_name' => 'image-refresh-retired']);
        $retiredIds = $old->pluck('id')->map(fn ($id) => (int) $id)->all();
        DB::afterCommit(function () use ($nick, $retiredIds) {
            $due = now()->addMinutes(15);
            try {
                Bus::dispatch((new CleanupRefreshedNickImages((int) $nick->id, $retiredIds, $due->timestamp))->delay($due));
            } catch (\Throwable $error) {
                // Publication is committed. A missing queue must retain old images safely.
                try { Log::warning('Retired nick image cleanup was not queued.', ['nick_id' => $nick->id, 'error_type' => $error::class]); } catch (\Throwable) {}
            }
        });
        if ($job->password_code !== null) {
            $job->handover_login_password = $job->account_password;
            $job->account_password = NickPasswordCodes::fingerprint($job->user_id, $job->account_password);
        }
        $job->forceFill(['status' => 'published', 'nick_id' => $nick->id, 'active_key' => null, 'capture_key' => null, 'claim_key' => null,
            'error_code' => null, 'error_message' => null, 'progress_message' => 'Đã cập nhật ảnh tin #'.$nick->id.'.',
            'manifest' => \Illuminate\Support\Arr::only($v['manifest'], ['schemaVersion', 'imageSource', 'captureType', 'characterId', 'uploadImages', 'listingReady', 'frameQualityVersion', 'frameQualityVerified']),
            'snapshot' => ['id' => (int) $job->expected_character_id]])->save();
        DB::afterCommit(fn () => ApiCache::clearGroups(['public:nick', 'public:catalog']));
        return $nick;
    }
}
