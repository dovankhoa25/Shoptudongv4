<?php

namespace App\Http\Controllers\AppAuto\VersionThree;

use App\Http\Controllers\Controller;
use App\Models\AccountAutoJob;
use App\Services\AccountAutoService;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountAutoController extends Controller
{
    private function credentials(Request $r): array
    {
        return $r->validate(['workerInstance' => 'required|uuid', 'leaseToken' => 'required|uuid']);
    }

    public function claim(Request $r, AccountAutoService $service)
    {
        $v = $r->validate(['workerInstance' => 'required|uuid']);
        $service->expired();
        // Do not lock an entire queued batch. The two UNIQUE active keys close
        // races between individual candidate transactions and simultaneous claims.
        $data = $this->held($v['workerInstance'], $service);
        if (!$data) {
            $after = 0;
            do {
            $ids = AccountAutoJob::where('status', 'queued')->where('id', '>', $after)->orderBy('id')->limit(100)->pluck('id');
            foreach ($ids as $id) {
                $after = $id;
                try {
                    $data = DB::transaction(function () use ($id, $v, $service) {
                        $job = AccountAutoJob::whereKey($id)->lockForUpdate()->first();
                        if (!$job || $job->status !== 'queued') return null;
                        $endpoint = $this->claimConfiguration($job, $service);
                        if (!$endpoint) return null;
                        $job->forceFill(['status' => 'processing', 'worker_instance' => $v['workerInstance'],
                            'claim_key' => $v['workerInstance'], 'capture_key' => $service->captureKey($job, $endpoint),
                            'phase' => 'capture', 'lease_token' => (string) Str::uuid(),
                            'lease_until' => now()->addMinutes(AccountAutoService::LEASE_MINUTES), 'attempts' => $job->attempts + 1,
                            'error_code' => null, 'error_message' => null, 'progress_message' => 'Tool đã nhận acc.'])->save();
                        return $this->claimData($job, $endpoint);
                    }, 3);
                } catch (QueryException $e) {
                    if (!$this->guardConflict($e)) throw $e;
                    // A concurrent request with this same claim UUID may have won.
                    $data = $this->held($v['workerInstance'], $service);
                }
                if ($data) break;
            }
            } while (!$data && $ids->count() === 100);
        }
        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'no-store');
    }

    private function guardConflict(QueryException $error): bool
    {
        return in_array((string) $error->getCode(), ['23000', '23505'], true)
            && (str_contains($error->getMessage(), 'capture_key') || str_contains($error->getMessage(), 'claim_key'));
    }

    private function held(string $worker, AccountAutoService $service): ?array
    {
        return DB::transaction(function () use ($worker, $service) {
            $job = AccountAutoJob::where('status', 'processing')->where('worker_instance', $worker)
                ->where('lease_until', '>', now())->orderBy('id')->lockForUpdate()->first();
            if (!$job) return null;
            $endpoint = $this->claimConfiguration($job, $service);
            return $endpoint ? $this->claimData($job, $endpoint) : null;
        }, 3);
    }

    private function claimConfiguration(AccountAutoJob $job, AccountAutoService $service): ?object
    {
        try {
            return $service->validateClaim($job);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $job->update(['status' => 'failed', 'capture_key' => null, 'claim_key' => null,
                'error_code' => 'configuration_changed', 'error_message' => 'Danh mục hoặc người đăng không còn tồn tại.']);
        } catch (ValidationException $e) {
            $job->update(['status' => 'failed', 'capture_key' => null, 'claim_key' => null,
                'error_code' => 'configuration_changed', 'error_message' => collect($e->errors())->flatten()->first()]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $job->update(['status' => 'rejected', 'capture_key' => null, 'claim_key' => null,
                'error_code' => 'permission_revoked', 'error_message' => 'Người đăng không còn quyền hoặc đã bị khóa.']);
        }
        return null;
    }

    private function claimData(AccountAutoJob $job, object $endpoint): array
    {
        return ['id' => $job->id, 'leaseToken' => $job->lease_token, 'username' => $job->account_name, 'password' => $job->account_password,
            'categoryId' => $job->category_id, 'captureType' => $job->capture_type, 'futureChest' => $job->future_chest, 'phase' => $job->phase,
            'server' => ['id' => $job->server_game_id, 'host' => $endpoint->ip, 'port' => (int) $endpoint->port,
                'serverIndex' => $job->server_index, 'name' => $endpoint->name]];
    }

    public function heartbeat(Request $r, int $id, AccountAutoService $service)
    {
        $v = [...$this->credentials($r), ...$r->validate(['message' => 'nullable|string|max:250', 'phase' => 'sometimes|in:capture,upload'])];
        $data = DB::transaction(function () use ($id, $service, $v) {
            $job = AccountAutoJob::whereKey($id)->lockForUpdate()->firstOrFail();
            $service->assertLease($job, $v);
            $service->phase($job, $v['phase'] ?? null);
            $job->update(['lease_until' => now()->addMinutes(AccountAutoService::LEASE_MINUTES),
                'progress_message' => $service->safeMessage($job, $v['message'] ?? 'Tool đang chụp acc.')]);
            return $service->receipt($job);
        });
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function image(Request $r, int $id, AccountAutoService $service)
    {
        $v = [...$this->credentials($r), ...$r->validate(['index' => 'required|integer|min:0|max:199',
            'sha256' => 'required|string|regex:/^[a-f0-9]{64}$/D', 'name' => 'required|string|max:255',
            'base64' => 'required|string|max:27962028'])];
        $bytes = base64_decode($v['base64'], true);
        abort_unless(is_string($bytes) && strlen($bytes) > 0 && strlen($bytes) <= AccountAutoService::MAX_IMAGE_BYTES
            && hash_equals($v['sha256'], hash('sha256', $bytes)), 422, 'Ảnh sai nội dung hoặc checksum.');
        $size = @getimagesizefromstring($bytes);
        abort_unless($size && ($size['mime'] ?? null) === 'image/png' && $size[0] <= 16384 && $size[1] <= 16384
            && (int) $size[0] * (int) $size[1] <= 40000000, 422, 'Ảnh phải là PNG hợp lệ, tối đa 40 triệu pixel.');
        $name = basename(str_replace('\\', '/', $v['name']));
        abort_unless($name === $v['name'] && str_ends_with(strtolower($name), '.png'), 422, 'Tên ảnh không hợp lệ.');
        $data = DB::transaction(function () use ($id, $service, $v, $bytes, $name) {
            $job = AccountAutoJob::whereKey($id)->lockForUpdate()->firstOrFail();
            $service->assertLease($job, $v);
            $service->phase($job, 'upload');
            $job->save();
            $existing = $job->media()->where('collection_name', 'capture-images')
                ->where('custom_properties->capture_lease_token', $v['leaseToken'])
                ->where('custom_properties->position', (int) $v['index'])->first();
            if ($existing) {
                abort_unless(hash_equals((string) $existing->getCustomProperty('sha256'), $v['sha256'])
                    && $existing->file_name === $name && $existing->disk === 'nick-staging', 409, 'Vị trí ảnh đã có nội dung khác.');
                // Recreate an interrupted/missing staging file without allocating a second gallery position.
                if (!Storage::disk($existing->disk)->exists($existing->getPathRelativeToRoot()))
                    abort_unless(Storage::disk($existing->disk)->put($existing->getPathRelativeToRoot(), $bytes), 503, 'Chưa khôi phục được ảnh. Hãy gửi lại.');
                return ['id' => $existing->id];
            }
            $media = $job->addMediaFromString($bytes)->usingName($name)->usingFileName($name)
                ->withCustomProperties(['capture_lease_token' => $v['leaseToken'], 'position' => (int) $v['index'], 'sha256' => $v['sha256']])
                ->withProperties(['order_column' => (int) $v['index'] + 1])->toMediaCollection('capture-images', 'nick-staging');
            return ['id' => $media->id];
        }, 3);
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function complete(Request $r, int $id, AccountAutoService $service)
    {
        $v = [...$this->credentials($r), ...$r->validate([
            'outcome' => 'required|in:success,network_exhausted,invalid_credentials,no_character,failed',
            'message' => 'nullable|string|max:1000', 'manifest' => 'required_if:outcome,success|nullable|array',
            'snapshot' => 'required_if:outcome,success|nullable|array', 'imageIds' => 'required_if:outcome,success|array|max:200',
            'imageIds.*' => 'required|integer|min:1',
        ])];
        $v['imageIds'] ??= [];
        $data = DB::transaction(function () use ($id, $service, $v) {
            $job = AccountAutoJob::whereKey($id)->lockForUpdate()->firstOrFail();
            $service->assertLease($job, $v, true);
            $hash = hash('sha256', json_encode(\Illuminate\Support\Arr::except($v, ['workerInstance', 'leaseToken']), JSON_THROW_ON_ERROR));
            if ($job->status !== 'processing') {
                abort_unless($job->result_hash && hash_equals($job->result_hash, $hash), 409, 'Lượt xử lý đã kết thúc với kết quả khác hoặc đã hết hạn.');
                return $service->receipt($job);
            }
            $service->assertLease($job, $v);
            if ($v['outcome'] === 'success') {
                $service->publish($job, $v);
            } else {
                $status = match ($v['outcome']) {
                    'network_exhausted' => 'waiting_retry', 'invalid_credentials', 'no_character' => 'rejected', default => 'failed',
                };
                $fallback = match ($v['outcome']) {
                    'network_exhausted' => 'Đã thử hết proxy và IP máy. Chờ admin đăng lại.',
                    'invalid_credentials' => 'Sai tài khoản hoặc mật khẩu. Sửa thông tin rồi đăng lại.',
                    'no_character' => 'Acc chưa tạo nhân vật trên server đã chọn. Kiểm tra rồi đăng lại.',
                    default => 'Chụp chưa hoàn tất. Kiểm tra rồi đăng lại.',
                };
                $job->update(['status' => $status, 'error_code' => $v['outcome'], 'error_message' => $service->safeMessage($job, $v['message'] ?? $fallback)]);
            }
            $job->forceFill(['result_hash' => $hash, 'capture_key' => null, 'claim_key' => null])->save();
            return $service->receipt($job);
        }, 3);
        return response()->json(['success' => true, 'data' => $data]);
    }

    public function receipt(Request $r, int $id, AccountAutoService $service)
    {
        $v = $this->credentials($r); $service->expired();
        $job = AccountAutoJob::findOrFail($id); $service->assertLease($job, $v, true);
        return response()->json(['success' => true, 'data' => $service->receipt($job)])->header('Cache-Control', 'no-store');
    }
}
