<?php

namespace App\Services;

use App\Models\{AccountAutoJob, ServerGameLogin, User};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AccountAutoSync
{
    // Request-scoped only. Re-evaluate posted accounts and privileges on every sync.
    private array $owners = [];
    private array $categories = [];
    private array $endpoints = [];
    private array $pausedServerIds = [];

    public function __construct(private readonly AccountAutoService $service) {}

    public function run(string $instance, int $limit, array $active, int $captureRetryVersion = 0, array $pausedServers = []): array
    {
        return DB::transaction(function () use ($instance, $limit, $active, $captureRetryVersion, $pausedServers) {
            $this->verifyMachine($instance);
            $this->pausedServerIds = $this->resolvePausedServers($pausedServers);

            $active = array_column($active, null, 'id');
            $ids = array_map('intval', array_keys($active));
            $inactive = [];
            if ($ids) {
                $held = AccountAutoJob::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($ids as $id) {
                    $job = $held->get($id);
                    if (!$job || !$this->renew($instance, $job, $active[$id])) $inactive[] = $id;
                }
            }
            if ($limit > 0 && $captureRetryVersion === 1) $this->recoverTransientCaptures($ids);
            $jobs = $limit > 0 ? $this->available($instance, $limit, $ids) : [];
            return ['jobs' => $jobs, 'inactive' => $inactive,
                'imageBatchVersion' => 1, 'imageBatchMaxBytes' => AccountAutoImages::limit()];
        }, 3);
    }


    // Opt-in for tools that keep retrying transient captures. Old clients keep
    // their existing manual-review behavior and terminal receipts.
    private const TRANSIENT_CAPTURE_PREFIXES = [
        'Ảnh game trống hoặc chưa vẽ được nội dung.',
        'Game yêu cầu chờ đăng nhập rồi đóng kết nối.',
        'Game đóng kết nối trong lúc chờ đăng nhập lại.',
        'Game yêu cầu chờ đăng nhập hơn 300 giây.',
        'Game yêu cầu chờ đăng nhập lại.',
        'Game vẫn yêu cầu chờ hoặc đã đóng phiên khi chờ đăng nhập.',
        'Game vẫn từ chối đăng nhập tạm thời sau 3 lần thử lại trên cùng kết nối.',
        'Lỗi chụp: Phiên game đã thay đổi hoặc mất kết nối.',
        'Phiên game đã thay đổi hoặc mất kết nối.',
        'Đã thử hết proxy và IP máy.',
        'Không mở được kết nối tới server game qua ',
    ];

    private function recoveryDue(AccountAutoJob $job): bool
    {
        if (!Str::startsWith((string) $job->error_message, self::TRANSIENT_CAPTURE_PREFIXES) || !$job->updated_at) return false;
        $blankImage = Str::startsWith((string) $job->error_message, 'Ảnh game trống hoặc chưa vẽ được nội dung.');
        if ($blankImage && !in_array($job->error_code, ['failed', 'capture_failed'], true)) return false;
        $seconds = $blankImage ? 120 : 60;
        foreach (['retryAfterSeconds', 'loginWaitSeconds'] as $field) {
            $stored = $job->manifest[$field] ?? null;
            if (is_int($stored) || is_string($stored) && ctype_digit($stored)) {
                if ((int) $stored > 86400) return false;
                $seconds = max($seconds, (int) $stored);
            }
        }
        if (preg_match_all('/(?<![0-9])([0-9]{1,6})\\s*(?:giây|seconds?)/ui', (string) $job->error_message, $matches)) {
            foreach ($matches[1] as $value) {
                if ((int) $value > 86400) return false;
                $seconds = max($seconds, (int) $value);
            }
        }
        return $job->updated_at->copy()->addSeconds($seconds)->lte(now());
    }

    private function recoverTransientCaptures(array $active): void
    {
        $after = 0;
        do {
            $ids = AccountAutoJob::whereIn('status', ['waiting_retry', 'failed'])
                ->whereIn('error_code', ['capture_failed', 'network_exhausted', 'failed'])
                ->where(function ($query) {
                    foreach (self::TRANSIENT_CAPTURE_PREFIXES as $prefix) {
                        $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix).'%';
                        $query->orWhereRaw("error_message LIKE ? ESCAPE '!'", [$pattern]);
                    }
                })
                ->where(fn ($phase) => $phase->where('phase', 'capture')->orWhere(fn ($upload) =>
                    $upload->where('phase', 'upload')->where('error_message', 'like', 'Ảnh game trống hoặc chưa vẽ được nội dung.%')))->whereNull('nick_id')
                ->whereNotNull('active_key')->where('active_key', '<>', '')
                ->whereNotNull('worker_instance')->whereNotNull('lease_token')
                ->whereNull('claim_key')->whereNull('capture_key')
                ->where('updated_at', '<=', now()->subSeconds(60))
                ->whereNotIn('id', $active)->where('id', '>', $after)
                ->orderBy('id')->limit(100)->pluck('id');
            foreach ($ids as $id) {
                $after = $id;
                $job = AccountAutoJob::whereKey($id)->lockForUpdate()->first();
                if (!$job || !in_array($job->status, ['waiting_retry', 'failed'], true)
                    || !in_array($job->error_code, ['capture_failed', 'network_exhausted', 'failed'], true)
                    || !($job->phase === 'capture' || $job->phase === 'upload' && Str::startsWith((string) $job->error_message, 'Ảnh game trống hoặc chưa vẽ được nội dung.')) || $job->nick_id !== null || !$job->active_key
                    || !$job->worker_instance || !$job->lease_token || $job->claim_key !== null || $job->capture_key !== null
                    || !$this->recoveryDue($job)) continue;
                // Validate the original claim fingerprint before clearing its receipt.
                // Account ownership, role, category, endpoint and credentials must still match.
                if (!$this->configuration($job)) continue;
                $job->forceFill(['status' => 'queued', 'worker_instance' => null, 'lease_token' => null,
                    'lease_until' => null, 'claim_key' => null, 'capture_key' => null, 'result_hash' => null,
                    'manifest' => ['autoCaptureRecovery' => true], 'snapshot' => null, 'phase' => 'capture',
                    'error_code' => null, 'error_message' => null,
                    'progress_message' => 'Tool sẽ tự thử lại lượt chụp sau lỗi tạm thời.'])->save();
            }
        } while ($ids->count() === 100);
    }

    private function verifyMachine(string $instance): void
    {
        // Same lock and order as activation. A replaced tool may not touch any job.
        $current = DB::table('unified_tool_sessions')->where('tool_id', config('trading_v3.tool_id'))
            ->lockForUpdate()->value('instance');
        abort_unless($current === $instance, 409, 'Phiên tool đã thay đổi. Hãy kiểm tra máy đang chạy.');
        $this->owners = $this->categories = $this->endpoints = [];
        $this->service->expired();
    }

    public function resumeUpload(string $instance, int $id, array $credentials): array
    {
        return DB::transaction(function () use ($instance, $id, $credentials) {
            $this->verifyMachine($instance);

            $job = AccountAutoJob::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($this->renew($instance, $job, [...$credentials, 'phase' => 'upload']),
                409, 'Lượt tải ảnh đã thay đổi hoặc không còn quyền đăng.');
            return $this->service->receipt($job);
        }, 3);
    }

    private function timedOut(AccountAutoJob $job): bool
    {
        return $job->status === 'waiting_retry' && $job->error_code === 'worker_timeout'
            && $job->lease_until?->isPast() && $job->lease_token && $job->active_key
            && $job->claim_key === null && $job->capture_key === null
            && $job->nick_id === null && $job->result_hash === null;
    }

    private function renew(string $instance, AccountAutoJob $job, array $row): bool
    {
        if ($job->worker_instance !== $this->worker($instance, $job->id)
            || $job->worker_instance !== $row['workerInstance']
            || !hash_equals((string) $job->lease_token, $row['leaseToken'])
            || $job->nick_id !== null || $job->result_hash !== null || !$job->active_key
            || !in_array($job->phase, ['capture', 'upload'], true)) return false;

        // The signed upload phase confirms that this worker already saved its
        // capture, even when it could not send the last capture-to-upload update.
        // A still-running capture can continue with the same token only if
        // the physical account is free. Never reverse an upload to capture.
        $resume = $this->timedOut($job) && ($row['phase'] === 'upload' || $job->phase === 'capture');
        if (!$resume && ($job->status !== 'processing' || $job->claim_key !== $job->worker_instance
            || !$job->lease_until?->isFuture())) return false;
        $endpoint = $this->configuration($job);
        if (!$endpoint) return false;
        if ($resume) {
            // The unique keys are checked atomically by the savepoint below.
            $job->forceFill(['status' => 'processing', 'claim_key' => $job->worker_instance,
                'capture_key' => $row['phase'] === 'capture' ? $this->service->captureKey($job, $endpoint) : null,
                'error_code' => null, 'error_message' => null]);
        }
        $lateCapture = $job->phase === 'upload' && $row['phase'] === 'capture';
        $this->service->phase($job, $row['phase']);
        if (!$lateCapture) {
            $message = $row['message'] ?? ($row['phase'] === 'upload' ? 'Đang gửi ảnh.' : 'Đang chụp acc.');
            $job->progress_message = Str::limit($this->service->safeMessage($job, $message), 250, '');
        }
        $job->lease_until = now()->addMinutes(AccountAutoService::LEASE_MINUTES);
        try {
            if ($resume) DB::transaction(fn () => $job->save());
            else $job->save();
        } catch (QueryException $error) {
            if (!$resume || !$this->guardConflict($error)) throw $error;
            return false;
        }
        return true;
    }

    private function worker(string $instance, int $id): string
    {
        return Uuid::uuid5($instance, 'account-auto/'.$id)->toString();
    }

    // Publication replaces the private claim hash and boost grant with gallery metadata.
    private function fingerprint(AccountAutoJob $job, ServerGameLogin $endpoint): string
    {
        return hash('sha256', json_encode([
            (int) $job->id, (int) $job->user_id, $job->request_id, $job->worker_instance, $job->lease_token,
            $job->account_name, $job->getRawOriginal('account_password'), $job->description, (int) $job->price,
            (int) $job->category_id, $job->capture_type, $job->future_chest, (int) $job->server_game_id,
            $this->service->captureKey($job, $endpoint), (int) $job->server_id,
            ...($job->image_refresh_nick_id ? [(int) $job->image_refresh_nick_id, (int) $job->expected_character_id] : []),
        ], JSON_THROW_ON_ERROR));
    }

    private function configuration(AccountAutoJob $job): ?ServerGameLogin
    {
        try {
            if ($job->image_refresh_nick_id) {
                try { app(AccountAutoImageRefresh::class)->assertTarget($job); }
                catch (\Symfony\Component\HttpKernel\Exception\HttpException|ModelNotFoundException $error) {
                    $job->update(['status' => 'failed', 'capture_key' => null, 'claim_key' => null, 'active_key' => null,
                        'error_code' => 'image_refresh_unavailable', 'error_message' => 'Tin đích không còn đủ điều kiện chụp lại ảnh.']);
                    return null;
                }
            }
            $owner = $this->owners[$job->user_id] ??= User::findOrFail($job->user_id);
            NickPasswordCodes::checkJob($owner, $job);
            $this->categories[$owner->id][$job->category_id] ??= $this->service->category($owner, $job->category_id);
            $endpoint = $this->endpoints[$job->server_game_id] ??= $this->service->loginServer($job->server_game_id);
            if (AccountAutoService::TYPES[$job->category_id] === $job->capture_type
                && (int) $endpoint->server_id === (int) $job->server_id
                && hash_equals((string) $job->active_key, $this->service->activeKey($owner, $job->getAttributes()))
                && ($job->status === 'queued'
                    || hash_equals((string) ($job->manifest['claimHash'] ?? ''), $this->fingerprint($job, $endpoint)))) {
                return $endpoint;
            }
        } catch (ModelNotFoundException|ValidationException) {
            // Invalid settings affect this row only. Other accounts may still be ready.
        } catch (HttpException $error) {
            if ($error->getStatusCode() !== 403) throw $error;
            $job->update(['status' => 'rejected', 'capture_key' => null, 'claim_key' => null,
                'error_code' => 'permission_revoked', 'error_message' => 'Người đăng không còn quyền hoặc đã bị khóa.']);
            return null;
        }
        $job->update(['status' => 'failed', 'capture_key' => null, 'claim_key' => null,
            'error_code' => 'configuration_changed', 'error_message' => 'Cấu hình đăng acc đã thay đổi. Kiểm tra rồi đăng lại.']);
        return null;
    }

    private function guardConflict(QueryException $error): bool
    {
        return in_array((string) $error->getCode(), ['23000', '23505'], true)
            && (str_contains($error->getMessage(), 'capture_key') || str_contains($error->getMessage(), 'claim_key'));
    }

    private function assign(AccountAutoJob $job, string $worker): ?array
    {
        $endpoint = $this->configuration($job);
        if (!$endpoint) return null;
        $grant = $this->service->futureBoostGrant($job);
        $job->forceFill(['status' => 'processing', 'worker_instance' => $worker, 'claim_key' => $worker,
            'capture_key' => $this->service->captureKey($job, $endpoint), 'phase' => 'capture',
            'lease_token' => (string) Str::uuid(), 'lease_until' => now()->addMinutes(AccountAutoService::LEASE_MINUTES),
            'attempts' => $job->attempts + 1, 'error_code' => null, 'error_message' => null, 'progress_message' => 'Tool đã nhận acc.']);
        $job->manifest = ['claimHash' => $this->fingerprint($job, $endpoint), ...$grant];
        $job->save();
        return $this->service->claimData($job, $endpoint);
    }

    private function tryAssign(AccountAutoJob $job, string $worker): ?array
    {
        // A busy physical account must not roll back other renewals or
        // prevent an unrelated account from starting in the same sync.
        try {
            return DB::transaction(fn () => $this->assign($job, $worker));
        } catch (QueryException $error) {
            if (!$this->guardConflict($error)) throw $error;
            return null;
        }
    }

    /** Pause claims for login endpoints, including aliases sharing one IP/port. */
    private function resolvePausedServers(array $pauses): array
    {
        $endpoints = [];
        foreach ($pauses as $pause) {
            if (\Illuminate\Support\Carbon::parse($pause['until'])->lte(now())) continue;
            $host = strtolower(rtrim(trim($pause['host']), '.'));
            $endpoints[$host.':'.(int) $pause['port']] = true;
        }
        if (!$endpoints) return [];
        return ServerGameLogin::query()->whereIn('port', array_unique(array_column($pauses, 'port')))
            ->get(['id', 'ip', 'port'])
            ->filter(fn ($server) => isset($endpoints[strtolower(rtrim(trim((string) $server->ip), '.')).':'.(int) $server->port]))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
    private function available(string $instance, int $limit, array $active): array
    {
        $out = [];
        // A lost sync response must replay the same capture with the same lease.
        // Uploads remain journal-owned, never return their credentials as new work.
        $unseen = AccountAutoJob::where('phase', 'capture')->whereNotIn('server_game_id', $this->pausedServerIds)
            ->where(fn ($q) => $q->where('status', 'processing')->orWhere(fn ($retry) =>
                $retry->where('status', 'waiting_retry')->where('error_code', 'worker_timeout')))
            ->whereNotIn('id', $active)->orderBy('id')->get(['id', 'worker_instance']);
        foreach ($unseen as $item) {
            $worker = $this->worker($instance, $item->id);
            if ($worker !== $item->worker_instance) continue;
            $job = AccountAutoJob::whereKey($item->id)->lockForUpdate()->first();
            if (!$job || $job->phase !== 'capture' || !$job->lease_token || $job->worker_instance !== $worker
                || $job->nick_id !== null || $job->result_hash !== null || !$job->active_key) continue;
            if ($this->timedOut($job)) {
                // No live lane acknowledged this capture. Revalidate the old
                // fingerprint, then issue a fresh lease and image namespace.
                $claim = $this->tryAssign($job, $worker);
                if (!$claim) continue;
            } else {
                if ($job->status !== 'processing' || !$job->lease_until?->isFuture() || $job->claim_key !== $worker) continue;
                $endpoint = $this->configuration($job);
                if (!$endpoint) continue;
                $job->update(['lease_until' => now()->addMinutes(AccountAutoService::LEASE_MINUTES)]);
                $claim = $this->service->claimData($job, $endpoint);
            }
            $out[] = ['workerInstance' => $worker, ...$claim];
            if (count($out) >= $limit) return $out;
        }

        $after = 0;
        do {
            $ids = AccountAutoJob::where('status', 'queued')->whereNotIn('server_game_id', $this->pausedServerIds)->whereNotIn('id', $active)
                ->where('id', '>', $after)->orderBy('id')->limit(100)->pluck('id');
            foreach ($ids as $id) {
                $after = $id;
                $worker = $this->worker($instance, $id);
                $job = AccountAutoJob::whereKey($id)->lockForUpdate()->first();
                if (!$job || $job->status !== 'queued' || $job->nick_id !== null || $job->result_hash !== null) continue;
                $claim = $this->tryAssign($job, $worker);
                if (!$claim) continue;
                $out[] = ['workerInstance' => $worker, ...$claim];
                if (count($out) >= $limit) return $out;
            }
        } while ($ids->count() === 100);
        return $out;
    }
}
