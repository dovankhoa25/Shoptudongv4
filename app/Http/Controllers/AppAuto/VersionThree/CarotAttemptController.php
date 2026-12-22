<?php

namespace App\Http\Controllers\AppAuto\VersionThree;

use App\Http\Controllers\Controller;
use App\Models\CarotRecharge;
use App\Models\CarotToolAttempt;
use App\Services\CarotManualResolution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CarotAttemptController extends Controller
{
    public function show(Request $request, int $id): JsonResponse
    {
        $input = $request->validate(['providerKey' => 'required|string|size:64']);
        $order = CarotRecharge::findOrFail($id);
        if (CarotManualResolution::wasResolved($order)) {
            return CarotManualResolution::resolvedResponse($order);
        }

        $row = CarotToolAttempt::find($id);
        abort_if($row && ! hash_equals($row->provider_key, $input['providerKey']), 409,
            'Đơn dùng tài khoản nhà cung cấp khác. Hãy dùng lại tài khoản đã nạp.');

        return response()->json(['data' => $row?->journal])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'providerKey' => 'required|string|size:64',
            'action' => 'required|in:save,clear',
            'attemptKey' => 'required|uuid',
            'journal' => 'required_if:action,save|array',
            'journal.OrderId' => 'required_if:action,save|integer',
            'journal.AttemptKey' => 'required_if:action,save|uuid',
            'journal.State' => 'required_if:action,save|integer|between:0,2',
            'journal.BaselineHistoryId' => 'required_if:action,save|integer|min:0',
            'journal.SubmissionStartedAtUtc' => 'required_if:action,save|date',
            'journal.UpdatedAtUtc' => 'required_if:action,save|date',
            'journal.TransactionCode' => 'nullable|string|max:255',
            'journal.ProviderTopupId' => 'nullable|string|max:191',
            'journal.ProviderBalanceAfter' => 'nullable|numeric|min:0|max:9999999999999999.99',
            'journal.Message' => 'nullable|string|max:4000',
            'journal.ResubmissionCount' => 'nullable|integer:strict|between:0,1',
            'journal.PreviousAttemptKey' => 'nullable|uuid',
            'journal.ReceiptContext' => 'nullable|array',
            'journal.ReceiptContext.Account' => 'required_with:journal.ReceiptContext|string|max:255',
            'journal.ReceiptContext.Server' => 'required_with:journal.ReceiptContext|string|max:32',
            'journal.ReceiptContext.Denomination' => 'required_with:journal.ReceiptContext|numeric|min:1',
            'journal.ReceiptContext.Quantity' => 'required_with:journal.ReceiptContext|integer|min:1',
            'journal.ReceiptContext.ProviderKey' => 'required_with:journal.ReceiptContext|string|size:64',
            'journal.ReceiptContext.ShopCode' => 'nullable|string|max:255',
            'journal.ReceiptContext.ChargedAmount' => 'nullable|numeric|min:0',
            'journal.ReceiptContext.BackendKey' => 'nullable|string|size:64',
        ]);

        return DB::transaction(function () use ($id, $input) {
            $order = CarotRecharge::whereKey($id)->lockForUpdate()->firstOrFail();
            if (CarotManualResolution::wasResolved($order)) {
                return CarotManualResolution::resolvedResponse($order);
            }
            abort_unless($order->status === CarotRecharge::STATUS_PENDING, 409, 'Đơn đã kết thúc.');
            $row = CarotToolAttempt::whereKey($id)->lockForUpdate()->first();
            $old = $row?->journal;
            abort_if($row && (! hash_equals($row->provider_key, $input['providerKey'])
                || ! is_array($old) || ($old['AttemptKey'] ?? null) !== $row->attempt_key
                || ($old['OrderId'] ?? null) !== $id), 409, 'Lượt nạp đã thay đổi.');

            if ($input['action'] === 'clear') {
                abort_if($row && $row->attempt_key !== $input['attemptKey'], 409, 'Lượt nạp đã thay đổi.');
                abort_if(($old['State'] ?? 0) === 2, 409, 'Không xóa kết quả đã nạp.');
                $row?->delete();
            } else {
                $journal = $this->mergeJournal($input, $order, $old);
                $row ??= new CarotToolAttempt(['order_id' => $id, 'provider_key' => $input['providerKey']]);
                $row->attempt_key = $input['attemptKey'];
                $row->journal = $journal;
                $row->save();
            }

            return response()->json(['ok' => true]);
        }, 3);
    }

    private function mergeJournal(array $input, CarotRecharge $order, ?array $old): array
    {
        // Explicit allowlist. The tool also sends its local raw provider response.
        $journal = Arr::only($input['journal'], [
            'OrderId', 'AttemptKey', 'State', 'BaselineHistoryId', 'SubmissionStartedAtUtc', 'UpdatedAtUtc',
            'TransactionCode', 'ProviderTopupId', 'ProviderBalanceAfter', 'Message', 'ResubmissionCount',
            'PreviousAttemptKey', 'ReceiptContext',
        ]);
        abort_unless($journal['OrderId'] === $order->id, 422);
        abort_unless($journal['AttemptKey'] === $input['attemptKey'], $old ? 409 : 422, 'Lượt nạp đã thay đổi.');
        // The desktop model uses a non-nullable counter. Omit an unknown
        // value so older journal data deserializes with its default of zero.
        if (! isset($journal['ResubmissionCount'])) {
            unset($journal['ResubmissionCount']);
        }
        if (isset($journal['ReceiptContext'])) {
            $context = Arr::only($journal['ReceiptContext'], [
                'Account', 'Server', 'Denomination', 'Quantity', 'ProviderKey', 'ShopCode', 'ChargedAmount', 'BackendKey',
            ]);
            abort_unless($context && hash_equals($input['providerKey'], $context['ProviderKey'])
                && strcasecmp($context['Account'], $order->account_name) === 0
                && $context['Server'] === (string) $order->server_id
                && $context['Denomination'] == $order->amount, 409, 'Dữ liệu đối soát không khớp đơn.');
            $journal['ReceiptContext'] = $context;
        }
        if (isset($old['ReceiptContext'])) {
            abort_if(isset($journal['ReceiptContext']) && $old['ReceiptContext'] != $journal['ReceiptContext'],
                409, 'Không được đổi thông tin đối soát.');
            $journal['ReceiptContext'] = $old['ReceiptContext'];
        }
        $retry = $journal['ResubmissionCount'] ?? 0;
        $previousKey = $journal['PreviousAttemptKey'] ?? null;
        if (! $old) {
            abort_if($retry !== 0 || $previousKey !== null, 409, 'Không tìm thấy lượt nạp trước.');

            return $journal;
        }

        if ($old['AttemptKey'] !== $input['attemptKey']) {
            // Replace under the same order lock. Never leave an empty journal
            // between the first ambiguous attempt and its only allowed retry.
            abort_unless($retry === 1 && $previousKey === $old['AttemptKey']
                && ($old['ResubmissionCount'] ?? 0) === 0 && ! isset($old['PreviousAttemptKey'])
                && in_array($old['State'], [0, 1], true) && $journal['State'] === 0
                && ! isset($old['ProviderTopupId']) && ! isset($old['TransactionCode']) && ! isset($old['ProviderBalanceAfter'])
                && ! isset($journal['ProviderTopupId']) && ! isset($journal['TransactionCode']) && ! isset($journal['ProviderBalanceAfter'])
                && $order->providerTopupId() === null && $order->provider_balance_after === null,
                409, 'Lượt nạp đã thay đổi hoặc đã thử lại.');
            $journal['PreviousAttempt'] = Arr::only($old, [
                'AttemptKey', 'State', 'BaselineHistoryId', 'SubmissionStartedAtUtc', 'UpdatedAtUtc', 'Message',
            ]);

            return $journal;
        }

        abort_unless($old['BaselineHistoryId'] === $journal['BaselineHistoryId']
            && $old['SubmissionStartedAtUtc'] === $journal['SubmissionStartedAtUtc']
            && $journal['State'] >= $old['State'], 409, 'Nhật ký không được lùi trạng thái.');
        if (isset($old['PreviousAttemptKey'])) {
            abort_if($previousKey !== null && $previousKey !== $old['PreviousAttemptKey'], 409, 'Lượt nạp trước đã thay đổi.');
            $journal['PreviousAttemptKey'] = $old['PreviousAttemptKey'];
            $journal['ResubmissionCount'] = $old['ResubmissionCount'];
            $journal['PreviousAttempt'] = $old['PreviousAttempt'];
        } else {
            abort_if($retry !== 0 || $previousKey !== null, 409, 'Lượt nạp đã thay đổi.');
        }
        foreach (['ProviderTopupId', 'ProviderBalanceAfter'] as $field) {
            if (isset($old[$field])) {
                abort_if(isset($journal[$field]) && (string) $journal[$field] !== (string) $old[$field],
                    409, 'Biên nhận đã xác nhận không được thay đổi.');
                $journal[$field] = $old[$field];
            }
        }

        return $journal;
    }
}
