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

    public function __construct(private readonly AccountAutoService $service) {}

    public function run(string $instance, int $limit, array $active): array
    {
        return DB::transaction(function () use ($instance, $limit, $active) {
            $this->verifyMachine($instance);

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
            $jobs = $limit > 0 ? $this->available($instance, $limit, $ids) : [];
            return ['jobs' => $jobs, 'inactive' => $inactive,
                'imageBatchVersion' => 1, 'imageBatchMaxBytes' => AccountAutoImages::limit()];
        }, 3);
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
            // Laravel trims incoming messages; the stored password itself must retain its exact spaces.
            $text = $this->service->safeMessage($job, $message);
            $password = trim((string) $job->account_password);
            if ($password !== '') $text = str_replace($password, '[hidden]', $text);
            $job->progress_message = Str::limit($text, 250, '');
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

    // The unpublished manifest stores only a hash until normal publication
    // replaces it with gallery metadata. Never persist a duplicate password.
    private function fingerprint(AccountAutoJob $job, ServerGameLogin $endpoint): string
    {
        return hash('sha256', json_encode([
            (int) $job->id, (int) $job->user_id, $job->request_id, $job->worker_instance, $job->lease_token,
            $job->account_name, $job->getRawOriginal('account_password'), $job->description, (int) $job->price,
            (int) $job->category_id, $job->capture_type, $job->future_chest, (int) $job->server_game_id,
            $this->service->captureKey($job, $endpoint), (int) $job->server_id,
        ], JSON_THROW_ON_ERROR));
    }

    private function configuration(AccountAutoJob $job): ?ServerGameLogin
    {
        try {
            $owner = $this->owners[$job->user_id] ??= User::findOrFail($job->user_id);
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
        $job->forceFill(['status' => 'processing', 'worker_instance' => $worker, 'claim_key' => $worker,
            'capture_key' => $this->service->captureKey($job, $endpoint), 'phase' => 'capture',
            'lease_token' => (string) Str::uuid(), 'lease_until' => now()->addMinutes(AccountAutoService::LEASE_MINUTES),
            'attempts' => $job->attempts + 1, 'error_code' => null, 'error_message' => null, 'progress_message' => 'Tool đã nhận acc.']);
        $job->manifest = ['claimHash' => $this->fingerprint($job, $endpoint)];
        $job->save();
        return $this->claimData($job, $endpoint);
    }

    private function claimData(AccountAutoJob $job, ServerGameLogin $endpoint): array
    {
        return ['id' => $job->id, 'leaseToken' => $job->lease_token, 'username' => $job->account_name, 'password' => $job->account_password,
            'categoryId' => $job->category_id, 'captureType' => $job->capture_type, 'futureChest' => $job->future_chest, 'phase' => $job->phase,
            'server' => ['id' => $job->server_game_id, 'host' => $endpoint->ip, 'port' => (int) $endpoint->port,
                'serverIndex' => $job->server_index, 'name' => $endpoint->name]];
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

    private function available(string $instance, int $limit, array $active): array
    {
        $out = [];
        // A lost sync response must replay the same capture with the same lease.
        // Uploads remain journal-owned, never return their credentials as new work.
        $unseen = AccountAutoJob::where('phase', 'capture')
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
                $claim = $this->claimData($job, $endpoint);
            }
            $out[] = ['workerInstance' => $worker, ...$claim];
            if (count($out) >= $limit) return $out;
        }

        $after = 0;
        do {
            $ids = AccountAutoJob::where('status', 'queued')->whereNotIn('id', $active)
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
