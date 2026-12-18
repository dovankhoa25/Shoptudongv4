<?php

namespace App\Services;

use App\Models\{AccountAutoJob, Nick, NickOrder, ServerGameLogin, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Only the shop's completed, paid alias sales can reach a password-change permit. */
final class NickHandoverAutomation
{
    public static function active(string $instance): void
    {
        $session = DB::table('unified_tool_sessions')->where('tool_id', config('trading_v3.tool_id'))
            ->lockForUpdate()->first();
        abort_unless($session && hash_equals((string) $session->instance, $instance), 409,
            'Tool này chưa kết nối hoặc máy khác đã tiếp quản.');
    }

    private static function context(NickOrder $order): array
    {
        abort_unless($order->status === 'completed' && $order->price > 0, 409, 'Đơn chưa thanh toán hoặc đã kết thúc.');
        abort_unless(DB::table('transactions')->where('idempotency_key', "nick-purchase:{$order->nick_id}:buyer:{$order->buyer_id}")
            ->where('user_id', $order->buyer_id)->where('type', 'buy_nick')->where('amount', -$order->price)
            ->where('related_type', Nick::class)->where('related_id', $order->nick_id)->exists(),
            409, 'Chưa đối chiếu được giao dịch thanh toán của đơn này.');
        $nick = Nick::withoutUserOwnedScope()->whereKey($order->nick_id)->lockForUpdate()->firstOrFail();
        abort_unless($nick->requires_handover && $nick->status === 'sold'
            && (int) $nick->category_id === 1 && (int) $nick->user_id === (int) $order->seller_id,
            409, 'Đơn không thuộc luồng bàn giao mã mật khẩu.');
        $job = AccountAutoJob::where('nick_id', $nick->id)->whereNull('image_refresh_nick_id')->where('user_id', $order->seller_id)
            ->where('account_name', $nick->account_name)->where('category_id', 1)->where('status', 'published')->first();
        abort_unless($job && in_array($job->password_code, NickPasswordCodes::CODES, true)
            && (int) ($job->snapshot['id'] ?? 0) > 0, 409, 'Thiếu dữ liệu gốc của acc đã bán.');
        $server = ServerGameLogin::with('displayServer')->whereKey($job->server_game_id)->first();
        abort_unless($server?->canAutoPublish(), 409, 'Server đăng nhập không còn khả dụng.');
        return [$nick, $job, $server];
    }

    private static function credential(AccountAutoJob $job): string
    {
        $password = $job->handover_login_password ?? NickPasswordCodes::secret($job->user_id, $job->password_code);
        abort_unless(is_string($password) && $password !== ''
            && hash_equals($job->account_password, NickPasswordCodes::fingerprint($job->user_id, $password)),
            409, 'Mật khẩu gốc chưa có bản mã hóa. Cần CTV lưu lại đúng mã mật khẩu hoặc admin xử lý.');
        return $password;
    }

    public static function forumCode(string $name): string
    {
        $name = preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($name)));
        if (preg_match('/^(?:vutru)?(1[0-5]|[1-9])sao$/D', $name, $m)) {
            return match ((int) $m[1]) {13 => '15', 14 => '17', 15 => '19', default => (string) (int) $m[1]};
        }
        return match ($name) {
            'super1', 'supper1' => '13', 'super2', 'supper2' => '14',
            'super3', 'supper3' => '18', 'vip2' => '16', default => '',
        };
    }

    private static function endpoint(ServerGameLogin $server): array
    {
        return ['id' => (int) $server->id, 'host' => $server->ip, 'port' => (int) $server->port,
            'name' => $server->name, 'forumCode' => self::forumCode((string) $server->name)];
    }

    private static function notify(NickOrder $order, string $status): void
    {
        $buyerId = (int) $order->buyer_id;
        $orderId = (int) $order->id;
        DB::afterCommit(static function () use ($buyerId, $orderId, $status): void {
            try {
                app(UserRealtimeNotifier::class)->orderStatus($buyerId, 'nick', $orderId, $status);
            } catch (\Throwable $error) {
                report($error);
            }
        });
    }

    private static function admin(NickOrder $order, string $review = 'failed'): array
    {
        $order->forceFill(['auto_handover_phase' => 'admin', 'handover_status' => 'waiting_admin',
            'inventory_review' => $review, 'reviewed_at' => now(), 'auto_polled_at' => now()])->save();
        self::notify($order, 'failed');
        return ['id' => $order->id, 'action' => 'admin', 'status' => 'waiting_admin', 'phase' => 'admin'];
    }

    public static function sync(string $instance, int $limit, bool $enabled): array
    {
        return DB::transaction(function () use ($instance, $limit, $enabled) {
            self::active($instance);
            if (!$enabled) return ['jobs' => [], 'inactive' => []];
            $ids = NickOrder::where('status', 'completed')->where('handover_status', 'preparing')
                ->whereNull('reviewed_by')->where(fn ($q) => $q->whereNull('auto_handover_phase')
                    ->orWhereIn('auto_handover_phase', ['inspect', 'ready_change', 'verify_change']))
                ->where(fn ($q) => $q->whereNull('recheck_at')->orWhere('recheck_at', '<=', now()))
                ->orderBy('auto_polled_at')->orderBy('id')->limit($limit)->pluck('id');
            $jobs = [];
            foreach ($ids as $id) {
                $order = NickOrder::whereKey($id)->lockForUpdate()->first();
                if (!$order || $order->status !== 'completed' || $order->handover_status !== 'preparing') continue;
                try {
                    [$nick, $job, $server] = self::context($order);
                    if ($order->auto_handover_phase !== 'verify_change' && self::warehouseBusy($job)) continue;
                    $password = self::credential($job);
                    if (self::forumCode((string) $server->name) === '') {
                        self::admin($order, 'unknown');
                        continue;
                    }
                    $phase = $order->auto_handover_phase ?? 'inspect';
                    if ($phase === 'ready_change' && $order->handover_started_at === null
                        && (!$order->auto_inventory_at || $order->auto_inventory_at->lt(now()->subMinutes(3)))) {
                        $phase = 'inspect';
                        $order->forceFill(['handover_candidate' => null, 'handover_change_id' => null]);
                    }
                    $order->forceFill(['auto_handover_phase' => $phase, 'auto_worker_instance' => $instance, 'auto_polled_at' => now()])->save();
                    $jobs[] = ['id' => (int) $order->id, 'orderId' => (int) $order->id, 'sellerId' => (int) $order->seller_id,
                        'mode' => 'handover', 'paid' => true, 'orderStatus' => 'completed', 'passwordCode' => $job->password_code,
                        'username' => $nick->account_name, 'password' => $password,
                        'server' => self::endpoint($server), 'characterId' => (int) $job->snapshot['id'],
                        'phase' => $phase, 'changeId' => $order->handover_change_id, 'newPassword' => $order->handover_candidate,
                        'createdAt' => $order->created_at->toISOString(), 'paidAt' => $order->created_at->toISOString(),
                        'recheckAt' => $order->recheck_at?->toISOString()];
                } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Contracts\Encryption\DecryptException) {
                    self::admin($order, 'unknown');
                }
            }
            return ['jobs' => $jobs, 'inactive' => []];
        }, 3);
    }

    private static function owned(int $id, string $instance, bool $terminalReceipt = false): NickOrder
    {
        self::active($instance);
        $order = NickOrder::whereKey($id)->lockForUpdate()->firstOrFail();
        abort_unless($order->status === 'completed' && (int) $order->price > 0
            && ($order->auto_worker_instance === $instance || ($terminalReceipt && $order->handover_status === 'ready')),
            409, 'Đơn không còn thuộc lượt tool hiện tại.');
        return $order;
    }

    private static function candidate(): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyz';
        $alphabet = $letters.'0123456789';
        $password = $letters[random_int(0, 25)].(string) random_int(0, 9);
        for ($length = random_int(7, 12); strlen($password) < $length;) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        // Shuffle using the same cryptographic RNG used to build the password.
        for ($i = strlen($password) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$password[$i], $password[$j]] = [$password[$j], $password[$i]];
        }
        return $password;
    }

    public static function inventory(int $id, array $data): array
    {
        return DB::transaction(function () use ($id, $data) {
            $order = self::owned($id, $data['instance']);
            [, $job] = self::context($order);
            abort_unless($order->handover_status === 'preparing' && $order->reviewed_by === null, 409, 'Đơn đã chuyển admin hoặc đã bàn giao.');
            if ($order->auto_handover_phase === 'verify_change') {
                return ['id' => $id, 'action' => 'change', 'changeId' => $order->handover_change_id, 'newPassword' => $order->handover_candidate];
            }
            abort_unless($order->auto_handover_phase === 'inspect' || $order->auto_handover_phase === 'ready_change', 409);
            if ($order->recheck_at?->isFuture()) {
                return ['id' => $id, 'action' => 'wait', 'recheckAt' => $order->recheck_at->toISOString()];
            }
            $at = CarbonImmutable::parse($data['capturedAt'])->setTimezone(config('app.timezone'));
            abort_unless($at->gt($order->created_at) && $at->lte(now()->addSeconds(90))
                && (!$order->recheck_at || $at->gte($order->recheck_at))
                && (!$order->auto_inventory_at || $at->gte($order->auto_inventory_at))
                && (int) $data['characterId'] === (int) $job->snapshot['id'], 422, 'Dữ liệu kho đã cũ hoặc sai nhân vật.');
            $review = NickHandoverInventory::inspect($data, $data['completeness']);
            if ($order->handover_change_id && $review === 'clear') {
                $order->forceFill(['auto_inventory_at' => $at, 'reviewed_at' => now()])->save();
                return ['id' => $id, 'action' => 'change', 'changeId' => $order->handover_change_id, 'newPassword' => $order->handover_candidate];
            }
            if ($order->handover_change_id) {
                $order->forceFill(['handover_candidate' => null, 'handover_change_id' => null, 'auto_handover_phase' => 'inspect']);
            }
            $order->forceFill(['auto_inventory_at' => $at, 'inventory_review' => $review, 'reviewed_at' => now()])->save();
            if ($review === 'unknown') return self::admin($order, 'unknown');
            if ($review === 'flagged') {
                if ($order->recheck_at !== null) return self::admin($order, 'still_flagged');
                $order->forceFill(['recheck_at' => now()->addMinutes(15)])->save();
                return ['id' => $id, 'action' => 'wait', 'recheckAt' => $order->recheck_at->toISOString()];
            }
            $password = self::candidate();
            while (NickPasswordCodes::isShared($order->seller_id, $password)
                || hash_equals($job->account_password, NickPasswordCodes::fingerprint($order->seller_id, $password))) $password = self::candidate();
            $order->forceFill(['auto_handover_phase' => 'ready_change', 'handover_candidate' => $password,
                'handover_change_id' => (string) Str::uuid(), 'recheck_at' => null])->save();
            return ['id' => $id, 'action' => 'change', 'changeId' => $order->handover_change_id, 'newPassword' => $password];
        }, 3);
    }

    public static function startChange(int $id, array $data): array
    {
        return DB::transaction(function () use ($id, $data) {
            $order = self::owned($id, $data['instance']);
            [$nick, $job, $server] = self::context($order);
            abort_unless($order->handover_status === 'preparing' && $order->reviewed_by === null
                && in_array($order->auto_handover_phase, ['ready_change', 'verify_change'], true)
                && $order->handover_change_id && hash_equals($order->handover_change_id, $data['changeId'])
                && $order->handover_candidate && self::forumCode((string) $server->name) !== '', 409, 'Lượt đổi mật khẩu không còn hợp lệ.');
            $action = $order->handover_started_at === null ? 'change' : 'verify';
            if ($action === 'change') {
                if (self::warehouseBusy($job)) return ['id' => $id, 'action' => 'wait', 'recheckAt' => now()->addMinute()->toISOString()];
                $revoked = self::warehouseChange($order, $job);
                if ($revoked !== null) return $revoked;
                abort_unless($order->inventory_review === 'clear' && $order->auto_inventory_at
                    && $order->auto_inventory_at->gte(now()->subMinutes(3)), 409, 'Cần kiểm tra lại kho trước khi đổi mật khẩu.');
                $order->forceFill(['handover_started_at' => now(), 'auto_handover_phase' => 'verify_change'])->save();
            }
            $grantAt = now();
            $expires = $grantAt->copy()->addMinutes(3)->toISOString();
            return ['action' => $action, 'permit' => [
                'id' => (int) $order->id, 'orderId' => (int) $order->id, 'sellerId' => (int) $order->seller_id,
                'mode' => 'handover', 'paid' => true, 'orderStatus' => 'completed', 'passwordCode' => $job->password_code,
                'username' => $nick->account_name, 'password' => self::credential($job),
                'characterId' => (int) $job->snapshot['id'], 'changeId' => $order->handover_change_id,
                'newPassword' => $order->handover_candidate, 'server' => self::endpoint($server),
                'action' => $action, 'grantAt' => $grantAt->toISOString(), 'expiresAt' => $expires, 'validUntil' => $expires,
            ]];
        }, 3);
    }

    private static function warehouseBusy(AccountAutoJob $job): bool
    {
        $accounts = \App\Models\NroAccount::where('user_id', $job->user_id)->where('account_name', $job->account_name)
            ->where('server_game_id', $job->server_game_id)->lockForUpdate()->pluck('id');
        if ($accounts->isEmpty()) return false;
        if (DB::table('nro_worker_jobs')->whereIn('account_id', $accounts)
            ->whereIn('status', ['queued', 'processing', 'review'])->exists()) return true;
        return DB::table('nro_delivery_sessions as sessions')->join('item_orders as orders', 'orders.id', '=', 'sessions.order_id')
            ->whereIn('orders.account_id', $accounts)->whereNotIn('orders.status', NroOrderFlow::TERMINAL)
            ->whereIn('sessions.status', NroOrderFlow::ACTIVE_SESSIONS)->exists();
    }

    /** Warehouse observations arriving after the scan can revoke an unused change permit. */
    private static function warehouseChange(NickOrder $order, AccountAutoJob $job): ?array
    {
        $accounts = \App\Models\NroAccount::where('user_id', $job->user_id)->where('account_name', $job->account_name)
            ->where('server_game_id', $job->server_game_id)->where('status', 'active')->lockForUpdate()->limit(2)->get();
        if ($accounts->count() === 0) return null;
        if ($accounts->count() !== 1) return self::admin($order, 'unknown');
        $account = $accounts[0];
        $snapshot = \App\Models\NroAccountSnapshot::whereKey($account->latest_snapshot_id)
            ->where('account_id', $account->id)->lockForUpdate()->first();
        if (!$snapshot || !$snapshot->captured_at || !$order->auto_inventory_at
            || $snapshot->captured_at->lt($order->auto_inventory_at)) return null;
        $review = (int) ($snapshot->data_json['character']['id'] ?? 0) === (int) $job->snapshot['id']
            ? NickHandoverInventory::inspect($snapshot->data_json, $snapshot->completeness_json ?? []) : 'unknown';
        if ($review === 'clear') return null;
        $order->forceFill(['handover_candidate' => null, 'handover_change_id' => null, 'auto_handover_phase' => 'inspect',
            'inventory_review' => $review])->save();
        if ($review === 'unknown') return self::admin($order, 'unknown');
        if ($order->recheck_at !== null) return self::admin($order, 'still_flagged');
        $order->forceFill(['recheck_at' => now()->addMinutes(15)])->save();
        return ['id' => $order->id, 'action' => 'wait', 'recheckAt' => $order->recheck_at->toISOString()];
    }

    public static function complete(int $id, array $data): array
    {
        return DB::transaction(function () use ($id, $data) {
            $order = self::owned($id, $data['instance'], true);
            [, $job] = self::context($order);
            $changeId = $data['changeId'] ?? null;
            if ($order->handover_status === 'ready') {
                abort_unless($data['outcome'] === 'changed' && is_string($changeId)
                    && hash_equals((string) $order->handover_change_id, $changeId), 409, 'Đơn đã có kết quả khác.');
                return ['id' => $id, 'status' => 'ready', 'phase' => 'ready'];
            }
            abort_unless($order->handover_status === 'preparing' && $order->reviewed_by === null, 409, 'Đơn đang chờ admin xử lý.');
            if ($data['outcome'] === 'changed') {
                abort_unless($order->auto_handover_phase === 'verify_change' && $order->handover_started_at
                    && is_string($changeId) && hash_equals((string) $order->handover_change_id, $changeId)
                    && $order->handover_candidate, 409, 'Thiếu xác nhận đúng lần đổi mật khẩu.');
                $order->forceFill(['handover_password' => $order->handover_candidate, 'handover_candidate' => null,
                    'handed_over_at' => now(), 'handed_over_by' => null, 'handover_status' => 'ready',
                    'auto_handover_phase' => 'ready', 'recheck_at' => null])->save();
                $job->forceFill(['handover_login_password' => null])->save();
                self::notify($order, 'completed');
                return ['id' => $id, 'status' => 'ready', 'phase' => 'ready'];
            }
            // Raw provider messages can contain credentials. Store a fixed public reason only.
            return self::admin($order, $data['outcome'] === 'unknown' ? 'unknown' : 'failed');
        }, 3);
    }
}
