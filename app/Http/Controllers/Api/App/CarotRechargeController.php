<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\App\UpdateCarotRechargeRequest;
use App\Http\Resources\Api\AppCarotRechargeResource as CarotRechargeResource;
use App\Models\CarotRecharge;
use App\Models\CarotToolAttempt;
use App\Services\CarotManualResolution;
use App\Services\CarotSettlement;
use App\Services\UserRealtimeNotifier;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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

        $v3 = $request->attributes->get('unified_hmac_verified') === true;
        $withAttempts = $v3 && $request->boolean('include_attempts') && $request->filled('provider_key');
        $watch = $request->validate([
            ...($withAttempts ? ['provider_key' => ['required', 'string', 'size:64']] : []),
            ...($withAttempts ? ['after_id' => ['sometimes', 'integer', 'min:0']] : []),
            'watch_ids' => ['sometimes', 'array', 'list', 'max:100'],
            'watch_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $watchIds = array_map('intval', $watch['watch_ids'] ?? []);
        $limit = min(100, max(1, (int) $request->get('limit', 20)));

        $recharges = CarotRecharge::where('status', CarotRecharge::STATUS_PENDING)
            // Inline recovery only needs structured data, never dealer HTML or free-form messages.
            ->when($withAttempts, fn ($query) => $query->select([
                'id', 'transaction_code', 'provider_topup_id', 'provider_balance_after', 'charge_amount',
                'account_name', 'server_id', 'amount', 'carot', 'status', 'processed_at', 'created_at', 'updated_at',
            ])->selectRaw('NULL as message, NULL as api_response'))
            // A full page of held orders must not hide new payments. Older clients
            // keep their original ordering and never see a different API shape.
            ->when(isset($watch['after_id']),
                fn ($query) => $query->where('id', '>', (int) $watch['after_id']),
                fn ($query) => $query->oldest())
            ->orderBy('id')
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
            ...($v3 ? ['supports_success_batch' => true] : []),
            ...($withAttempts ? ['attempts' => $this->attempts($recharges->modelKeys(), $watch['provider_key'])] : []),
            'data' => CarotRechargeResource::collection($recharges)->resolve(),
            'pricing' => app(\App\Services\CarotPricing::class)->data()['prices'],
            'admin_resolutions' => $adminResolutions,
        ])->header('Cache-Control', 'no-store');
    }

    private function attempts(array $ids, string $provider): array
    {
        $rows = CarotToolAttempt::whereIn('order_id', $ids)
            ->get(['order_id', 'provider_key', 'attempt_key', 'journal'])->keyBy('order_id');
        $result = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if (! $row) {
                $result[] = ['id' => $id, 'journal' => null];

                continue;
            }
            if (! hash_equals($row->provider_key, $provider)) {
                $result[] = ['id' => $id, 'code' => 'provider_mismatch'];

                continue;
            }
            $journal = $row->journal;
            if (! is_array($journal) || ($journal['OrderId'] ?? null) !== $id
                || ($journal['AttemptKey'] ?? null) !== $row->attempt_key
                || ! in_array($journal['State'] ?? null, [0, 1, 2], true)
                || ! isset($journal['BaselineHistoryId'], $journal['SubmissionStartedAtUtc'], $journal['UpdatedAtUtc'])
                || (isset($journal['ReceiptContext']) && ($journal['ReceiptContext']['ProviderKey'] ?? null) !== $provider)) {
                $result[] = ['id' => $id, 'code' => 'invalid_journal'];

                continue;
            }
            // Never expose a raw response, credentials, or free-form provider text in the pending poll.
            $safe = Arr::only($journal, [
                'OrderId', 'AttemptKey', 'State', 'BaselineHistoryId', 'SubmissionStartedAtUtc', 'UpdatedAtUtc',
                'TransactionCode', 'ProviderTopupId', 'ProviderBalanceAfter', 'ResubmissionCount', 'PreviousAttemptKey',
            ]);
            if (isset($journal['ReceiptContext'])) {
                $safe['ReceiptContext'] = Arr::only($journal['ReceiptContext'], [
                    'Account', 'Server', 'Denomination', 'Quantity', 'ProviderKey', 'ShopCode', 'ChargedAmount', 'BackendKey',
                ]);
            }
            $result[] = ['id' => $id, 'journal' => $safe];
        }

        return $result;
    }

    public function markSuccess(Request $request, int $id): JsonResponse
    {
        if (! $this->isAuthorizedApp($request)) {
            return $this->unauthorizedResponse();
        }

        return $this->applySuccess($id, $request->all(), $request->attributes->get('unified_hmac_verified') === true);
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
                $response = $this->applySuccess($id, $item, true);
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

    private function applySuccess(int $id, array $fields, bool $v3): JsonResponse
    {
        try {
            $result = DB::transaction(function () use ($fields, $id, $v3) {
                $recharge = CarotRecharge::whereKey($id)->lockForUpdate()->firstOrFail();

                if (CarotManualResolution::wasResolved($recharge)) {
                    return CarotManualResolution::resolvedResponse($recharge);
                }
                if (! $this->canUpdateToStatus($recharge, CarotRecharge::STATUS_SUCCESS)) {
                    return $this->invalidStatusResponse($recharge);
                }
                if ($v3 && isset($fields['attempt_key'])) {
                    $key = Validator::make($fields, ['attempt_key' => ['required', 'uuid']])->validate()['attempt_key'];
                    // Same lock order as attempt replacement and manual settlement.
                    $current = CarotToolAttempt::whereKey($id)->lockForUpdate()->value('attempt_key');
                    if ($current !== $key) {
                        return response()->json([
                            'success' => false, 'code' => 'attempt_key_conflict',
                            'message' => 'Lượt nạp đã thay đổi. Cần kiểm tra nhật ký của đơn trước khi cập nhật.',
                        ], 409);
                    }
                }
                // A stale callback must reach a manual resolution before checking receipt uniqueness.
                $fields = Validator::make($fields, UpdateCarotRechargeRequest::rulesFor($id))->validate();
                $oldStatus = $recharge->status;
                $this->updateStatus($recharge, CarotRecharge::STATUS_SUCCESS, $fields);

                return [
                    'recharge' => $recharge->fresh(),
                    'status_changed' => $oldStatus !== CarotRecharge::STATUS_SUCCESS,
                ];
            });
        } catch (ValidationException|UniqueConstraintViolationException $error) {
            $providerId = $fields['provider_topup_id'] ?? $fields['transaction_code'] ?? null;
            if (is_string($providerId) && $providerId !== '' && mb_strlen($providerId) <= 191) {
                $other = CarotRecharge::where('provider_topup_id', $providerId)->whereKeyNot($id)->value('id');
                if ($other !== null) {
                    $message = 'ID TOPUP đã gắn với đơn khác. Cần đối chiếu trước khi cập nhật.';
                    $field = isset($fields['provider_topup_id']) ? 'provider_topup_id' : 'transaction_code';

                    return response()->json([
                        'success' => false, 'message' => $message, 'errors' => [$field => [$message]],
                        ...($v3 ? ['code' => 'provider_topup_id_conflict', 'conflicting_order_id' => (int) $other] : []),
                    ], 422);
                }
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
