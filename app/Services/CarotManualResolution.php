<?php

namespace App\Services;

use App\Models\{CarotRecharge, CarotToolAttempt, User};
use Illuminate\Database\Query\Builder;
use Illuminate\Http\{Exceptions\HttpResponseException, JsonResponse};
use Illuminate\Support\Facades\DB;

final class CarotManualResolution
{
    public static function audits(CarotRecharge $order): Builder
    {
        return DB::table('audit_logs')->where('target_type', CarotRecharge::class)
            ->where('target_id', $order->id)->whereIn('action', ['carot.manual.complete', 'carot.manual.refund']);
    }

    public static function wasResolved(CarotRecharge $order): bool
    {
        return $order->status !== CarotRecharge::STATUS_PENDING && self::audits($order)->exists();
    }

    public static function resolvedData(CarotRecharge $order): array
    {
        return ['id' => (int) $order->id, 'status' => $order->status, 'message' => $order->message,
            'provider_topup_id' => $order->providerTopupId(),
            'provider_balance_after' => $order->provider_balance_after === null ? null : (float) $order->provider_balance_after];
    }

    public static function resolvedResponse(CarotRecharge $order): JsonResponse
    {
        return response()->json(['success' => false, 'code' => 'order_resolved',
            'message' => 'Admin đã kết thúc đơn. Tool giữ nhật ký và không gửi nạp lại.',
            'data' => self::resolvedData($order),
        ], 409);
    }

    private static function confirmedReceipt(CarotRecharge $order): ?string
    {
        if ($order->status !== CarotRecharge::STATUS_PENDING || $order->providerTopupId() !== null
            || !$order->relationLoaded('toolAttempt')) {
            return null;
        }
        $journal = $order->toolAttempt?->journal;
        if (($journal['State'] ?? null) !== 2) {
            return null;
        }
        // TransactionCode is the legacy name for the same provider receipt in the tool journal.
        $id = $journal['ProviderTopupId'] ?? $journal['TransactionCode'] ?? null;
        return is_string($id) && strlen($id) <= 191 && ctype_digit($id) ? $id : null;
    }

    /** Resolve a page of pending receipts with at most one lookup on the unique TOPUP index. */
    public static function loadReceiptOwners(iterable $orders, bool $lock = false): void
    {
        $candidates = [];
        $ids = [];
        foreach ($orders as $order) {
            $receipt = self::confirmedReceipt($order);
            if ($receipt !== null) {
                $candidates[] = [$order, $receipt];
                $ids[] = $receipt;
            }
        }
        if (!$ids) {
            return;
        }
        $owners = CarotRecharge::whereIn('provider_topup_id', array_unique($ids))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'provider_topup_id'])->keyBy('provider_topup_id');
        foreach ($candidates as [$order, $receipt]) {
            $order->setRelation('receiptOwner', $owners->get($receipt));
        }
    }

    public static function context(CarotRecharge $order): array
    {
        $attempt = $order->relationLoaded('toolAttempt') ? $order->toolAttempt : null;
        $journal = $attempt?->journal;
        $valid = is_array($journal) && ($journal['OrderId'] ?? null) === (int) $order->id
            && is_string($journal['AttemptKey'] ?? null) && $journal['AttemptKey'] === $attempt->attempt_key
            && is_int($journal['State'] ?? null) && in_array($journal['State'], [0, 1, 2], true);
        $state = !$attempt ? 'none' : (!$valid ? 'invalid' : match ($journal['State']) {
            0 => 'submitting', 1 => 'ambiguous', 2 => 'confirmed',
        });
        $conflict = [];
        if ($state === 'confirmed' && ($receipt = self::confirmedReceipt($order)) !== null) {
            if (!$order->relationLoaded('receiptOwner')) {
                self::loadReceiptOwners([$order]);
            }
            $owner = $order->getRelation('receiptOwner');
            if ($owner && $owner->id !== $order->id && $owner->provider_topup_id === $receipt) {
                $conflict = ['conflicting_order_id' => (int) $owner->id, 'conflicting_provider_topup_id' => $receipt];
            }
        }
        return ['state' => $state,
            ...$conflict,
            'can_resolve' => $order->status === CarotRecharge::STATUS_PENDING && ($state === 'ambiguous' || $conflict !== []),
            'submitted_at' => $valid && is_string($journal['SubmissionStartedAtUtc'] ?? null) ? $journal['SubmissionStartedAtUtc'] : null,
            'message' => $valid && is_string($journal['Message'] ?? null) ? mb_substr($journal['Message'], 0, 1000) : null];
    }

    /** Money, terminal status and audit are committed together under the order lock. */
    public function resolve(int $id, User $actor, array $input, ?string $ip, ?string $userAgent): array
    {
        $payload = ['action' => $input['action'], 'message' => trim($input['message']),
            'provider_topup_id' => isset($input['provider_topup_id']) ? trim($input['provider_topup_id']) : null,
            'provider_balance_after' => isset($input['provider_balance_after'])
                ? number_format((float) $input['provider_balance_after'], 2, '.', '') : null];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($id, $actor, $payload, $hash, $ip, $userAgent) {
            $order = CarotRecharge::whereKey($id)->lockForUpdate()->firstOrFail();
            $attempt = CarotToolAttempt::where('order_id', $id)->lockForUpdate()->first();
            $order->setRelation('toolAttempt', $attempt);
            $audit = self::audits($order)->first();
            if ($audit) {
                $meta = json_decode($audit->meta ?? '{}', true);
                if (is_array($meta) && hash_equals((string) ($meta['request_hash'] ?? ''), $hash)) {
                    return ['recharge' => $order, 'replayed' => true, 'refunded_balance' => null];
                }
                throw new HttpResponseException(self::resolvedResponse($order));
            }
            // Recheck ownership under lock, even if the admin opened the form before a concurrent update.
            self::loadReceiptOwners([$order], true);
            $context = self::context($order);
            abort_unless($context['can_resolve'], 409,
                'Chỉ xử lý đơn đang chờ đối soát hoặc có ID TOPUP đã gắn với đơn khác.');
            $old = $order->only(['status', 'message', 'processed_at', 'provider_topup_id', 'provider_balance_after']);
            if ($payload['action'] === 'refund') {
                abort_if($order->providerTopupId() !== null, 409, 'Đơn đã có ID TOPUP. Cần đối chiếu trước khi hoàn tiền.');
                $status = CarotRecharge::STATUS_FAILED;
                $message = 'Admin đã xác nhận hoàn tiền. '.$payload['message'];
            } else {
                $status = CarotRecharge::STATUS_SUCCESS;
                $message = 'Admin đã xác nhận nạp thành công. '.$payload['message'];
                if ($payload['provider_topup_id'] !== null) {
                    abort_if($order->provider_topup_id !== null && $order->provider_topup_id !== $payload['provider_topup_id'],
                        409, 'ID TOPUP đã xác nhận không được thay đổi.');
                    abort_if(CarotRecharge::where('provider_topup_id', $payload['provider_topup_id'])->whereKeyNot($id)->exists(),
                        409, 'ID TOPUP đã gắn với đơn khác.');
                    $order->provider_topup_id = $payload['provider_topup_id'];
                }
                if ($payload['provider_balance_after'] !== null) {
                    abort_if($order->provider_balance_after !== null && $order->provider_balance_after !== $payload['provider_balance_after'],
                        409, 'Số dư sau nạp đã xác nhận không được thay đổi.');
                    $order->provider_balance_after = $payload['provider_balance_after'];
                }
            }
            $order->status = $status;
            $order->message = $message;
            $order->processed_at ??= now();
            $order->save();
            $settlement = app(CarotSettlement::class);
            $settlement->adjustStatistics($order, CarotRecharge::STATUS_PENDING, $status);
            $balance = $payload['action'] === 'refund' ? $settlement->refund($order, $actor) : null;
            DB::table('audit_logs')->insert([
                'user_id' => $actor->id, 'action' => 'carot.manual.'.$payload['action'],
                'target_type' => CarotRecharge::class, 'target_id' => $id,
                'old_values' => json_encode($old, JSON_THROW_ON_ERROR),
                'new_values' => json_encode($order->only(['status', 'message', 'processed_at', 'provider_topup_id', 'provider_balance_after']), JSON_THROW_ON_ERROR),
                'meta' => json_encode(['request_hash' => $hash, 'provider_checked' => true,
                    'comment' => $payload['message'], 'refund_amount' => $payload['action'] === 'refund' ? $order->chargedAmount() : 0,
                    'tool_attempt_key' => $attempt->attempt_key, 'tool_state' => $attempt->journal['State'],
                    ...array_intersect_key($context, array_flip(['conflicting_order_id', 'conflicting_provider_topup_id'])),
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $ip, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 2000),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return ['recharge' => $order->fresh(['user', 'toolAttempt']), 'replayed' => false, 'refunded_balance' => $balance];
        }, 3);
    }
}
