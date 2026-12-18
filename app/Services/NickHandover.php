<?php

namespace App\Services;

use App\Models\{AccountAutoJob, Nick, NickOrder, NroAccount, NroAccountSnapshot, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NickHandover
{
    public static function canManage(User $user): bool
    {
        return !$user->isLocked() && $user->canViewAllAdminData()
            && ($user->hasRole('super-admin') || $user->can('nicks.manage'));
    }

    public static function ensureAvailable(int $owner, string $account, ?int $server = null): void
    {
        $blocked = AccountAutoJob::where('user_id', $owner)->where('account_name', $account)
            ->whereNotNull('password_code')->where('status', 'published')
            ->when($server !== null, fn ($q) => $q->where('server_game_id', $server))
            ->whereIn('nick_id', NickOrder::select('nick_id')->where('seller_id', $owner)
                ->where('status', 'completed')->whereIn('handover_status', ['preparing', 'waiting_admin']))
            ->exists();
        if ($blocked) {
            throw ValidationException::withMessages(['account_name' => 'Acc này còn đơn chưa bàn giao. Hãy xử lý đơn trước khi đăng lại.']);
        }
    }

    /** The published capture identifies the character. Only post-sale observations decide a hold. */
    public static function start(Nick $nick): array
    {
        if (!$nick->requires_handover) return ['handover_status' => 'ready'];
        $job = self::capture($nick);
        abort_unless($job && $job->password_code !== null && (int) $nick->category_id === 1,
            409, 'Chưa xác định được dữ liệu bàn giao. Vui lòng liên hệ shop.');
        return ['handover_status' => 'preparing', 'auto_handover_phase' => 'inspect'];
    }

    private static function capture(Nick $nick): ?AccountAutoJob
    {
        return AccountAutoJob::where('nick_id', $nick->id)->whereNull('image_refresh_nick_id')->where('status', 'published')
            ->where('user_id', $nick->user_id)->where('account_name', $nick->account_name)
            ->where('category_id', $nick->category_id)->first();
    }

    public static function reason(NickOrder $order): ?string
    {
        if ($order->status !== 'completed' || $order->handover_status === 'ready') return null;
        if ($order->auto_handover_phase === 'verify_change') return 'Tool đang xác minh mật khẩu mới trước khi bàn giao.';
        if ($order->auto_handover_phase === 'ready_change') return 'Đã kiểm tra kho. Tool đang chuẩn bị đổi mật khẩu.';
        if ($order->auto_handover_phase === 'inspect' && $order->inventory_review === null) return 'Chờ tool kiểm tra đồ sau khi mua.';
        return match ($order->inventory_review) {
            'clear' => 'Đã kiểm tra kho. Xác nhận mật khẩu mới để bàn giao.',
            'flagged' => 'Phát hiện trang bị từ 3 sao. Kiểm tra lại sau 15 phút.',
            'still_flagged' => 'Vẫn còn trang bị từ 3 sao sau 15 phút. Cần admin xử lý.',
            'failed' => 'Bàn giao chưa thành công. Cần admin xử lý.',
            'unknown' => 'Chưa đủ dữ liệu kho mới. Cần kiểm tra lại trước khi bàn giao.',
            default => 'Chờ kiểm tra đồ sau khi mua. Dùng dữ liệu mới của đúng nhân vật và server đăng nhập.',
        };
    }

    private static function pending(NickOrder $order): void
    {
        abort_unless($order->status === 'completed'
            && in_array($order->handover_status, ['preparing', 'waiting_admin'], true),
            409, 'Đơn đã kết thúc hoặc đã bàn giao.');
        abort_if($order->auto_handover_phase === 'verify_change', 409, 'Tool đang xác minh lần đổi mật khẩu. Chờ kết quả trước khi xử lý.');
        abort_if($order->recheck_at?->isFuture(), 409, 'Chưa đủ 15 phút để kiểm tra lại.');
    }

    public static function review(NickOrder $order, string $result, ?int $admin): void
    {
        self::pending($order);
        $secondLook = $order->recheck_at !== null || $order->inventory_review === 'still_flagged';
        if ($result === 'flagged' && $secondLook) $result = 'still_flagged';
        $escalate = in_array($result, ['still_flagged', 'failed', 'unknown'], true);
        $order->forceFill([
            'inventory_review' => $result,
            'auto_handover_phase' => $admin !== null ? 'admin' : $order->auto_handover_phase,
            'reviewed_by' => $admin, 'reviewed_at' => now(),
            'recheck_at' => $result === 'flagged' ? now()->addMinutes(15) : ($escalate ? $order->recheck_at : null),
            'handover_status' => $escalate ? 'waiting_admin' : 'preparing',
        ])->save();
    }

    public static function reviewCapture(NickOrder $order, User $admin, array $manifest, array $snapshot): void
    {
        self::pending($order);
        abort_if($order->inventory_review === 'clear', 409, 'Đơn đã được kiểm tra. Hãy tải lại để xem kết quả.');
        $nick = Nick::withoutUserOwnedScope()->whereKey($order->nick_id)->lockForUpdate()->firstOrFail();
        abort_unless($nick->requires_handover && $nick->status === 'sold' && (int) $nick->category_id === 1
            && (int) $nick->user_id === (int) $order->seller_id, 409, 'Tin bán đã thay đổi.');
        $job = self::capture($nick);
        abort_unless($job?->password_code !== null, 409, 'Thiếu dữ liệu gốc của tin.');
        $latest = self::warehouseSnapshot($job, true);
        $review = NickHandoverCapture::inspect($order, $job, $manifest, $snapshot, $latest?->captured_at);
        self::review($order, $review, $admin->id);
    }

    public static function complete(NickOrder $order, User $admin, string $password): bool
    {
        self::pending($order);
        abort_unless($order->inventory_review === 'clear', 409, 'Cần xác nhận đã kiểm tra đủ kho trước khi bàn giao.');
        $nick = Nick::withoutUserOwnedScope()->whereKey($order->nick_id)->lockForUpdate()->firstOrFail();
        abort_unless($nick->requires_handover && $nick->status === 'sold'
            && (int) $nick->user_id === (int) $order->seller_id, 409, 'Tin bán đã thay đổi.');
        $job = self::capture($nick);
        abort_unless($job?->password_code !== null, 409, 'Thiếu dữ liệu gốc của tin.');
        // Re-read under the warehouse lock even when a post-commit notification was lost.
        $latest = self::warehouseSnapshot($job, true);
        if ($order->reviewed_by === null || self::newerThanAdminReview($order, $latest)) {
            $current = self::inspectWarehouse($order, $job, $latest);
            if ($current !== 'clear') {
                self::review($order, $current, null);
                return false; // Persist the changed review before returning HTTP 409.
            }
        }
        NickPasswordCodes::rejectShared($order->seller_id, $password);
        if (hash_equals($job->account_password, NickPasswordCodes::fingerprint($order->seller_id, $password))) {
            throw ValidationException::withMessages(['account_password' => 'Mật khẩu bàn giao phải khác mật khẩu lúc đăng.']);
        }
        // Bind the new secret to this sale, never to a mutable or relisted nick.
        $order->forceFill(['handover_password' => $password, 'handed_over_by' => $admin->id,
            'handed_over_at' => now(), 'handover_status' => 'ready', 'recheck_at' => null,
            'auto_handover_phase' => 'ready', 'handover_candidate' => null, 'handover_change_id' => null])->save();
        return true;
    }

    /**
     * A fresh inventory may arrive just after the scheduler had to escalate for missing data.
     * A newer observation may revoke a clear review. Never resume a rejected or finished sale.
     */
    public static function inventoryReceived(int $seller, string $account, int $server): void
    {
        $orders = NickOrder::where('seller_id', $seller)->where('status', 'completed')
            ->whereIn('handover_status', ['preparing', 'waiting_admin'])->whereNull('auto_handover_phase')
            ->where(fn ($q) => $q->whereNull('reviewed_by')->orWhere('inventory_review', 'clear'))
            ->where(fn ($q) => $q->whereNull('inventory_review')->orWhereIn('inventory_review', ['flagged', 'unknown', 'clear']))
            ->whereIn('nick_id', AccountAutoJob::select('nick_id')->whereNotNull('password_code')
                ->where('user_id', $seller)->where('account_name', $account)->where('server_game_id', $server));
        foreach ($orders->pluck('id') as $id) {
            DB::transaction(function () use ($id) {
                $order = NickOrder::whereKey($id)->lockForUpdate()->first();
                if (!$order || $order->status !== 'completed'
                    || !in_array($order->handover_status, ['preparing', 'waiting_admin'], true)
                    || !in_array($order->inventory_review, [null, 'flagged', 'unknown', 'clear'], true)
                    || ($order->reviewed_by !== null && $order->inventory_review !== 'clear')
                    || $order->recheck_at?->isFuture()) return;
                $result = self::freshReview($order);
                if ($result !== $order->inventory_review && ($result !== 'unknown' || $order->inventory_review === 'clear')) {
                    self::review($order, $result, null);
                }
            }, 3);
        }
    }

    public static function refreshDue(): void
    {
        NickOrder::where('status', 'completed')->where('handover_status', 'preparing')->whereNull('auto_handover_phase')
            ->where(fn ($q) => $q->where('recheck_at', '<=', now())
                ->orWhere(fn ($q) => $q->whereNull('recheck_at')->whereNull('reviewed_at')
                    ->where('created_at', '<=', now()->subMinutes(15))))
            ->select('id')->chunkById(50, function ($orders) {
                foreach ($orders as $row) {
                    try {
                        DB::transaction(function () use ($row) {
                            $order = NickOrder::whereKey($row->id)->lockForUpdate()->first();
                            if (!$order || $order->status !== 'completed' || $order->handover_status !== 'preparing'
                                || $order->recheck_at?->isFuture()) return;
                            if ($order->inventory_review === 'clear') return;
                            $result = self::freshReview($order);
                            self::review($order, $result, null);
                        }, 3);
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            });
    }

    /** Consume only data already collected for the same seller, login server and character. */
    private static function freshReview(NickOrder $order): string
    {
        $nick = Nick::withoutUserOwnedScope()->find($order->nick_id);
        if (!$nick?->requires_handover || $nick->status !== 'sold'
            || (int) $nick->user_id !== (int) $order->seller_id) return 'unknown';
        $job = self::capture($nick);
        if (!$job?->password_code) return 'unknown';
        $latest = self::warehouseSnapshot($job);
        if ($order->inventory_review === 'clear' && $order->reviewed_by !== null
            && !self::newerThanAdminReview($order, $latest)) return 'clear';

        return self::inspectWarehouse($order, $job, $latest);
    }

    private static function newerThanAdminReview(NickOrder $order, ?NroAccountSnapshot $snapshot): bool
    {
        // Database timestamps have second precision. Do not miss a change in the same second.
        return $snapshot && $order->reviewed_at && $snapshot->created_at?->gte($order->reviewed_at)
            && $snapshot->captured_at?->gte($order->reviewed_at);
    }

    private static function warehouseSnapshot(AccountAutoJob $job, bool $lock = false): ?NroAccountSnapshot
    {
        $accounts = NroAccount::where('user_id', $job->user_id)->where('account_name', $job->account_name)
            ->where('server_game_id', $job->server_game_id)->where('status', 'active')
            ->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get(['id', 'latest_snapshot_id']);
        if ($accounts->count() !== 1 || !$accounts[0]->latest_snapshot_id) return null;

        return NroAccountSnapshot::whereKey($accounts[0]->latest_snapshot_id)->where('account_id', $accounts[0]->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    private static function inspectWarehouse(NickOrder $order, AccountAutoJob $job, ?NroAccountSnapshot $snapshot): string
    {
        $character = filter_var($job->snapshot['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$character || $character < 1 || !$snapshot || !$snapshot->captured_at || !$snapshot->created_at
            || !$order->created_at || $snapshot->captured_at->lte($order->created_at) || $snapshot->created_at->lte($order->created_at)
            || $snapshot->captured_at->isFuture() || $snapshot->created_at->isFuture()
            || ($order->recheck_at && ($snapshot->captured_at->lt($order->recheck_at) || $snapshot->created_at->lt($order->recheck_at)))
            || filter_var($snapshot->data_json['character']['id'] ?? null, FILTER_VALIDATE_INT) !== $character) return 'unknown';

        return NickHandoverInventory::inspect($snapshot->data_json, $snapshot->completeness_json ?? []);
    }
}
