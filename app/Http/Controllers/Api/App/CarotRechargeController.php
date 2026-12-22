<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\UpdateCarotRechargeRequest;
use App\Http\Resources\Api\AppCarotRechargeResource as CarotRechargeResource;
use App\Models\CarotRecharge;
use App\Services\CarotManualResolution;
use App\Services\CarotSettlement;
use App\Services\UserRealtimeNotifier;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class CarotRechargeController extends Controller
{
    public function __construct(private readonly UserRealtimeNotifier $realtime) {}

    public function pending(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedApp($request)) {
            return $this->unauthorizedResponse();
        }

        $watch = $request->validate([
            'watch_ids' => ['sometimes', 'array', 'list', 'max:100'],
            'watch_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $watchIds = array_map('intval', $watch['watch_ids'] ?? []);
        $limit = min(100, max(1, (int) $request->get('limit', 20)));

        $recharges = CarotRecharge::where('status', CarotRecharge::STATUS_PENDING)
            ->oldest()
            ->limit($limit)
            ->get();

        // Reuse the regular pending poll to stop jobs resolved during a local cooldown.
        // No audit/order lookup is performed when an older tool sends no watch list.
        $adminResolutions = [];
        if ($watchIds !== []) {
            $adminResolutions = CarotRecharge::whereKey($watchIds)
                ->whereIn('status', [CarotRecharge::STATUS_SUCCESS, CarotRecharge::STATUS_FAILED, CarotRecharge::STATUS_CANCELLED])
                ->whereExists(function ($query) {
                    $query->selectRaw('1')->from('audit_logs')
                        ->whereColumn('audit_logs.target_id', 'carot_recharges.id')
                        ->where('audit_logs.target_type', CarotRecharge::class)
                        ->whereIn('audit_logs.action', ['carot.manual.complete', 'carot.manual.refund']);
                })->orderBy('id')->get(['id', 'status', 'message', 'transaction_code', 'provider_topup_id', 'provider_balance_after'])
                ->map(fn (CarotRecharge $order) => CarotManualResolution::resolvedData($order))->all();
        }

        return response()->json([
            'success' => true,
            ...($request->attributes->get('unified_hmac_verified') === true ? ['supports_success_batch' => true] : []),
            'data' => CarotRechargeResource::collection($recharges)->resolve(),
            'pricing' => app(\App\Services\CarotPricing::class)->data()['prices'],
            'admin_resolutions' => $adminResolutions,
        ]);
    }

    public function markSuccess(UpdateCarotRechargeRequest $request, int $id): JsonResponse
    {
        if (! $this->isAuthorizedApp($request)) {
            return $this->unauthorizedResponse();
        }

        return $this->applySuccess($id, $request->validated());
    }

    public function markSuccessBatch(Request $request): JsonResponse
    {
        if ($request->attributes->get('unified_hmac_verified') !== true) {
            return $this->unauthorizedResponse();
        }

        // An invalid or duplicate ID cannot be acknowledged unambiguously.
        // Validate all identifiers before the first write, then commit each order independently.
        $request->validate([
            'items' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'items.*.id' => ['required', 'integer:strict', 'min:1', 'distinct'],
        ]);
        $results = [];
        foreach ($request->input('items') as $item) {
            $id = (int) $item['id'];
            try {
                $response = $this->applySuccess($id, $item, validateItem: true);
                $result = ['http_status' => $response->getStatusCode(), ...$response->getData(true)];
            } catch (ValidationException $error) {
                $result = ['http_status' => 422, 'success' => false, 'message' => $error->getMessage(), 'errors' => $error->errors()];
            } catch (ModelNotFoundException) {
                $result = ['http_status' => 404, 'success' => false, 'message' => 'Không tìm thấy đơn nạp Carot.'];
            } catch (HttpExceptionInterface $error) {
                $result = ['http_status' => $error->getStatusCode(), 'success' => false, 'message' => $error->getMessage()];
            } catch (Throwable $error) {
                report($error);
                $result = ['http_status' => 500, 'success' => false, 'message' => 'Chưa lưu được biên nhận. Vui lòng gửi lại kết quả đơn này.'];
            }
            $results[] = ['id' => $id, ...$result];
        }

        return response()->json(['success' => true, 'results' => $results]);
    }

    private function applySuccess(int $id, array $fields, bool $validateItem = false): JsonResponse
    {
        try {
            $result = DB::transaction(function () use ($fields, $id, $validateItem) {
                $recharge = CarotRecharge::whereKey($id)->lockForUpdate()->firstOrFail();

                if (CarotManualResolution::wasResolved($recharge)) {
                    return CarotManualResolution::resolvedResponse($recharge);
                }
                if (! $this->canUpdateToStatus($recharge, CarotRecharge::STATUS_SUCCESS)) {
                    return $this->invalidStatusResponse($recharge);
                }
                if ($validateItem) {
                    $fields = Validator::make($fields, UpdateCarotRechargeRequest::rulesFor($id))->validate();
                }
                $oldStatus = $recharge->status;
                $this->updateStatus($recharge, CarotRecharge::STATUS_SUCCESS, $fields);

                return [
                    'recharge' => $recharge->fresh(),
                    'status_changed' => $oldStatus !== CarotRecharge::STATUS_SUCCESS,
                ];
            });
        } catch (UniqueConstraintViolationException $error) {
            $providerId = $fields['provider_topup_id'] ?? $fields['transaction_code'] ?? null;
            if ($providerId && CarotRecharge::where('provider_topup_id', $providerId)->whereKeyNot($id)->exists()) {
                return response()->json(['success' => false, 'message' => 'ID TOPUP đã gắn với đơn khác. Cần đối chiếu trước khi cập nhật.'], 409);
            }
            throw $error;
        }

        if ($result instanceof JsonResponse) {
            return $result;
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

            if (CarotManualResolution::wasResolved($recharge)) {
                throw new HttpResponseException(CarotManualResolution::resolvedResponse($recharge));
            }

            if (! $this->canUpdateToStatus($recharge, CarotRecharge::STATUS_FAILED)) {
                return [
                    'success' => false,
                    'recharge' => $recharge,
                ];
            }

            $oldStatus = $recharge->status;
            $this->updateStatus($recharge, CarotRecharge::STATUS_FAILED, $request->validated());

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
        array $fields
    ): void {
        $oldStatus = $recharge->status;

        if ($oldStatus === $newStatus) {
            $recharge->update($this->statusPayload($newStatus, $fields, false, $recharge));

            return;
        }

        $recharge->update($this->statusPayload($newStatus, $fields, true, $recharge));

        $this->adjustStatistics($recharge, $oldStatus, $newStatus);
    }

    private function statusPayload(
        string $status,
        array $fields,
        bool $includeStatus = true,
        ?CarotRecharge $recharge = null
    ): array {
        $payload = [
            'message' => $fields['message'] ?? $this->defaultMessage($status),
            'processed_at' => $recharge?->processed_at ?? now(),
        ];

        if (array_key_exists('api_response', $fields)) {
            $payload['api_response'] = $fields['api_response'];
        }

        if ($includeStatus) {
            $payload['status'] = $status;
        }

        if ($status === CarotRecharge::STATUS_SUCCESS) {
            // transaction_code is accepted only as an old-tool alias; shop order codes remain stable.
            $id = $fields['provider_topup_id'] ?? $fields['transaction_code'] ?? null;
            if ($id !== null && $id !== '') {
                $id = (string) $id;
                abort_if($recharge?->provider_topup_id !== null && $recharge->provider_topup_id !== $id, 409, 'ID TOPUP đã xác nhận không được thay đổi.');
                $payload['provider_topup_id'] = $id;
            }
            if (isset($fields['provider_balance_after'])) {
                $balance = number_format((float) $fields['provider_balance_after'], 2, '.', '');
                abort_if($recharge?->provider_balance_after !== null && $recharge->provider_balance_after !== $balance,
                    409, 'Số dư sau nạp đã xác nhận không được thay đổi.');
                $payload['provider_balance_after'] = $balance;
            }
        }

        return $payload;
    }

    private function refundUser(CarotRecharge $recharge): int
    {
        return app(CarotSettlement::class)->refund($recharge);
    }

    private function adjustStatistics(CarotRecharge $recharge, string $oldStatus, string $newStatus): void
    {
        app(CarotSettlement::class)->adjustStatistics($recharge, $oldStatus, $newStatus);
    }

    private function isAuthorizedApp(Request $request): bool
    {
        if ($request->attributes->get('unified_hmac_verified') === true) {
            return true;
        }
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
