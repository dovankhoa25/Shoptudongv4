<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\UpdateCarotRechargeRequest;
use App\Http\Resources\Api\AppCarotRechargeResource as CarotRechargeResource;
use App\Models\CarotRecharge;
use App\Models\CarotRechargeStatistic;
use App\Models\User;
use App\Services\TransactionService;
use App\Services\UserRealtimeNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CarotRechargeController extends Controller
{
    public function __construct(private readonly UserRealtimeNotifier $realtime) {}

    public function pending(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedApp($request)) {
            return $this->unauthorizedResponse();
        }

        $limit = min(100, max(1, (int) $request->get('limit', 20)));

        $recharges = CarotRecharge::where('status', CarotRecharge::STATUS_PENDING)
            ->oldest()
            ->limit($limit)
            ->get();

        return response()->json([
            'success' => true,
            'data' => CarotRechargeResource::collection($recharges)->resolve(),
            'pricing' => app(\App\Services\CarotPricing::class)->data()['prices'],
        ]);
    }

    public function markSuccess(UpdateCarotRechargeRequest $request, int $id): JsonResponse
    {
        if (! $this->isAuthorizedApp($request)) {
            return $this->unauthorizedResponse();
        }

        try {
        $result = DB::transaction(function () use ($request, $id) {
            $recharge = CarotRecharge::where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->canUpdateToStatus($recharge, CarotRecharge::STATUS_SUCCESS)) {
                return [
                    'success' => false,
                    'recharge' => $recharge,
                ];
            }

            $oldStatus = $recharge->status;
            $this->updateStatus($recharge, CarotRecharge::STATUS_SUCCESS, $request);

            return [
                'success' => true,
                'recharge' => $recharge->fresh(),
                'status_changed' => $oldStatus !== CarotRecharge::STATUS_SUCCESS,
            ];
        });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $error) {
            $providerId = $request->input('provider_topup_id') ?: $request->input('transaction_code');
            if ($providerId && CarotRecharge::where('provider_topup_id', $providerId)->whereKeyNot($id)->exists())
                return response()->json(['success' => false, 'message' => 'ID TOPUP đã gắn với đơn khác. Cần đối chiếu trước khi cập nhật.'], 409);
            throw $error;
        }

        if (! $result['success']) {
            return $this->invalidStatusResponse($result['recharge']);
        }

        if ($result['status_changed']) {
            $this->realtime->orderStatus(
                userId: (int) $result['recharge']->user_id,
                orderType: 'carot',
                orderId: (int) $result['recharge']->id,
                status: CarotRecharge::STATUS_SUCCESS,
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Cap nhat don nap carot thanh cong',
            'data' => (new CarotRechargeResource($result['recharge']))->resolve(),
        ]);
    }

    public function markFailed(UpdateCarotRechargeRequest $request, int $id): JsonResponse
    {
        if (! $this->isAuthorizedApp($request)) {
            return $this->unauthorizedResponse();
        }

        $result = DB::transaction(function () use ($request, $id) {
            $recharge = CarotRecharge::where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->canUpdateToStatus($recharge, CarotRecharge::STATUS_FAILED)) {
                return [
                    'success' => false,
                    'recharge' => $recharge,
                ];
            }

            $oldStatus = $recharge->status;
            $this->updateStatus($recharge, CarotRecharge::STATUS_FAILED, $request);

            $refundedBalance = null;
            if ($oldStatus === CarotRecharge::STATUS_PENDING) {
                $refundedBalance = $this->refundUser($recharge);
            }

            return [
                'success' => true,
                'recharge' => $recharge->fresh(),
                'status_changed' => $oldStatus !== CarotRecharge::STATUS_FAILED,
                'refunded_balance' => $refundedBalance,
            ];
        });

        if (! $result['success']) {
            return $this->invalidStatusResponse($result['recharge']);
        }

        if ($result['status_changed']) {
            $this->realtime->orderStatus(
                userId: (int) $result['recharge']->user_id,
                orderType: 'carot',
                orderId: (int) $result['recharge']->id,
                status: CarotRecharge::STATUS_FAILED,
            );
        }

        if ($result['refunded_balance'] !== null) {
            $this->realtime->balanceChanged(
                userId: (int) $result['recharge']->user_id,
                amount: $result['recharge']->chargedAmount(),
                balance: (int) $result['refunded_balance'],
                message: 'Đã hoàn '.number_format($result['recharge']->chargedAmount()).' VNĐ cho đơn nạp Carot thất bại.',
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Cap nhat don nap carot that bai',
            'data' => (new CarotRechargeResource($result['recharge']))->resolve(),
        ]);
    }

    private function canUpdateToStatus(CarotRecharge $recharge, string $newStatus): bool
    {
        return in_array($recharge->status, [CarotRecharge::STATUS_PENDING, $newStatus], true);
    }

    private function updateStatus(
        CarotRecharge $recharge,
        string $newStatus,
        UpdateCarotRechargeRequest $request
    ): void {
        $oldStatus = $recharge->status;

        if ($oldStatus === $newStatus) {
            $recharge->update($this->statusPayload($newStatus, $request, false, $recharge));

            return;
        }

        $recharge->update($this->statusPayload($newStatus, $request, true, $recharge));

        $this->adjustStatistics($recharge, $oldStatus, $newStatus);
    }

    private function statusPayload(
        string $status,
        UpdateCarotRechargeRequest $request,
        bool $includeStatus = true,
        ?CarotRecharge $recharge = null
    ): array {
        $payload = [
            'message' => $request->message ?? $this->defaultMessage($status),
            'processed_at' => $recharge?->processed_at ?? now(),
        ];

        if ($request->exists('api_response')) $payload['api_response'] = $request->api_response;

        if ($includeStatus) {
            $payload['status'] = $status;
        }

        if ($status === CarotRecharge::STATUS_SUCCESS) {
            // transaction_code is accepted only as an old-tool alias; shop order codes remain stable.
            $id = $request->input('provider_topup_id') ?: $request->input('transaction_code');
            if ($id !== null && $id !== '') {
                $id = (string) $id;
                abort_if($recharge?->provider_topup_id !== null && $recharge->provider_topup_id !== $id, 409, 'ID TOPUP đã xác nhận không được thay đổi.');
                $payload['provider_topup_id'] = $id;
            }
            if ($request->input('provider_balance_after') !== null) {
                $balance = number_format((float) $request->input('provider_balance_after'), 2, '.', '');
                abort_if($recharge?->provider_balance_after !== null && $recharge->provider_balance_after !== $balance,
                    409, 'Số dư sau nạp đã xác nhận không được thay đổi.');
                $payload['provider_balance_after'] = $balance;
            }
        }

        return $payload;
    }

    private function refundUser(CarotRecharge $recharge): int
    {
        $user = User::where('id', $recharge->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        $oldBalance = $user->balance;
        $newBalance = $oldBalance + $recharge->chargedAmount();

        $user->update([
            'balance' => $newBalance,
        ]);

        TransactionService::log(
            userId: $user->id,
            type: 'carot_recharge_refund',
            amount: $recharge->chargedAmount(),
            description: 'Hoan tien don nap carot that bai #'.$recharge->id,
            performedBy: null,
            related: $recharge,
            relatedId: $recharge->id,
            oldBalance: $oldBalance,
            newBalance: $newBalance,
            idempotencyKey: "carot-recharge-refund:{$recharge->id}",
            metadata: [
                'source' => 'app',
                'status' => $recharge->status,
                'transaction_code' => $recharge->transaction_code,
            ],
        );

        return (int) $newBalance;
    }

    private function adjustStatistics(CarotRecharge $recharge, string $oldStatus, string $newStatus): void
    {
        foreach ($this->statPeriods($recharge) as $type => $statDate) {
            foreach ([null, $recharge->user_id] as $userId) {
                foreach ([null, $recharge->server_id] as $serverId) {
                    $stat = CarotRechargeStatistic::whereDate('stat_date', $statDate)->firstOrCreate([
                        'type' => $type,
                        'user_id' => $userId,
                        'server_id' => $serverId,
                    ], ['stat_date' => $statDate]);

                    if ($oldStatus === CarotRecharge::STATUS_SUCCESS) {
                        $stat->decrement('success_transactions');
                        $stat->decrement('total_amount', $recharge->chargedAmount());
                        $stat->decrement('total_carot', $recharge->carot);
                    }

                    if ($oldStatus === CarotRecharge::STATUS_FAILED) {
                        $stat->decrement('failed_transactions');
                    }

                    if ($newStatus === CarotRecharge::STATUS_SUCCESS) {
                        $stat->increment('success_transactions');
                        $stat->increment('total_amount', $recharge->chargedAmount());
                        $stat->increment('total_carot', $recharge->carot);
                    }

                    if ($newStatus === CarotRecharge::STATUS_FAILED) {
                        $stat->increment('failed_transactions');
                    }
                }
            }
        }
    }

    private function statPeriods(CarotRecharge $recharge): array
    {
        $date = $recharge->created_at;

        return [
            CarotRechargeStatistic::TYPE_DAILY => $date->copy()->startOfDay()->toDateString(),
            CarotRechargeStatistic::TYPE_MONTHLY => $date->copy()->startOfMonth()->toDateString(),
            CarotRechargeStatistic::TYPE_YEARLY => $date->copy()->startOfYear()->toDateString(),
        ];
    }

    private function isAuthorizedApp(Request $request): bool
    {
        if ($request->attributes->get('unified_hmac_verified') === true) return true;
        $appKey = config('services.carot_app_key');

        return $appKey && hash_equals($appKey, (string) $request->header('X-App-Key'));
    }

    private function unauthorizedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized app',
        ], 401);
    }

    private function invalidStatusResponse(CarotRecharge $recharge): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Trang thai don nap carot khong cho phep cap nhat',
            'data' => (new CarotRechargeResource($recharge))->resolve(),
        ], 409);
    }

    private function defaultMessage(string $status): string
    {
        return match ($status) {
            CarotRecharge::STATUS_SUCCESS => 'App da nap carot thanh cong',
            CarotRecharge::STATUS_FAILED => 'App nap carot that bai',
            default => 'App da cap nhat don nap carot',
        };
    }
}
