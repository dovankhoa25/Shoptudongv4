<?php

namespace App\Services;

use App\Models\NroAccount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class NroClaimMaintenance
{
    public function run(bool $snapshots = true): array
    {
        // A delivery-only claim must not consume the next inventory refresh window.
        $expire = Cache::add('nro:maintenance:next', true, 15);
        $refresh = $snapshots && Cache::add('nro:maintenance:stock', true, 15);
        if (!$expire && !$refresh) return [];

        $lock = Cache::lock('nro:maintenance:lock', 30);
        $finished = false;
        try {
            $changed = $lock->get(function () use ($expire, $refresh) {
                $accounts = $expire ? app(NroDeliveryLifecycle::class)->expire() : [];
                if ($refresh) $this->queueStaleStock();
                return $accounts;
            });
            $finished = is_array($changed);
            return $finished ? $changed : [];
        } finally {
            if (!$finished) {
                if ($expire) Cache::forget('nro:maintenance:next');
                if ($refresh) Cache::forget('nro:maintenance:stock');
            }
        }
    }

    private function queueStaleStock(): void
    {
        // Keep the retry delay for scans only. Finished deliveries must not delay a required scan.
        $eligible = NroAccount::where('usage_type', 'warehouse')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('publish_status')->orWhere('publish_status', '!=', 'login_blocked'))
            ->whereNull('last_synced_at')->where('snapshot_failures', '<', 3)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('nro_worker_jobs as j')
                ->whereColumn('j.account_id', 'nro_accounts.id')
                ->whereIn('j.status', ['queued', 'processing', 'review']))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('nro_worker_jobs as s')
                ->whereColumn('s.account_id', 'nro_accounts.id')
                ->where('s.type', 'snapshot')->where('s.updated_at', '>', now()->subMinutes(2)));

        foreach ((clone $eligible)->orderBy('id')->limit(10)->pluck('id') as $id) {
            DB::transaction(function () use ($eligible, $id) {
                // Serialize with manual scans, account edits and receipt requests.
                if (!NroAccount::whereKey($id)->lockForUpdate()->first(['id'])) return;
                if (!(clone $eligible)->whereKey($id)->exists()) return;
                DB::table('nro_worker_jobs')->insert([
                    'account_id' => $id, 'type' => 'snapshot', 'status' => 'queued',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        }
    }
}
