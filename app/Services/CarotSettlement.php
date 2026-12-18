<?php

namespace App\Services;

use App\Models\{CarotRecharge, CarotRechargeStatistic, Transaction, User};

final class CarotSettlement
{
    /** Caller holds the order lock inside a transaction. */
    public function refund(CarotRecharge $recharge, ?User $actor = null): int
    {
        $key = "carot-recharge-refund:{$recharge->id}";
        abort_if(Transaction::withoutUserOwnedScope()->where('idempotency_key', $key)->lockForUpdate()->exists(),
            409, 'Đơn đã có giao dịch hoàn tiền. Cần kiểm tra lịch sử trước khi xử lý.');
        $user = User::whereKey($recharge->user_id)->lockForUpdate()->firstOrFail();
        $amount = $recharge->chargedAmount();
        $before = (int) $user->balance;
        abort_if($amount < 1 || $before > TransactionService::MAX_BALANCE - $amount, 422, 'Số tiền hoàn vượt giới hạn số dư.');
        $after = $before + $amount;
        $user->update(['balance' => $after]);
        TransactionService::log(
            userId: $user->id, type: 'carot_recharge_refund', amount: $amount,
            description: 'Hoàn tiền đơn nạp Carot #'.$recharge->id, performedBy: $actor?->id,
            related: $recharge, relatedId: $recharge->id, oldBalance: $before, newBalance: $after,
            idempotencyKey: $key,
            metadata: ['source' => $actor ? 'admin' : 'app', 'status' => $recharge->status,
                'transaction_code' => $recharge->transaction_code],
        );
        return $after;
    }

    public function adjustStatistics(CarotRecharge $recharge, string $oldStatus, string $newStatus): void
    {
        $periods = [
            CarotRechargeStatistic::TYPE_DAILY => $recharge->created_at->copy()->startOfDay()->toDateString(),
            CarotRechargeStatistic::TYPE_MONTHLY => $recharge->created_at->copy()->startOfMonth()->toDateString(),
            CarotRechargeStatistic::TYPE_YEARLY => $recharge->created_at->copy()->startOfYear()->toDateString(),
        ];
        foreach ($periods as $type => $date) {
            foreach ([null, $recharge->user_id] as $userId) {
                foreach ([null, $recharge->server_id] as $serverId) {
                    $stat = CarotRechargeStatistic::whereDate('stat_date', $date)->firstOrCreate([
                        'type' => $type, 'user_id' => $userId, 'server_id' => $serverId,
                    ], ['stat_date' => $date]);
                    if ($oldStatus === CarotRecharge::STATUS_SUCCESS) {
                        $stat->decrement('success_transactions');
                        $stat->decrement('total_amount', $recharge->chargedAmount());
                        $stat->decrement('total_carot', $recharge->carot);
                    }
                    if ($oldStatus === CarotRecharge::STATUS_FAILED) $stat->decrement('failed_transactions');
                    if ($newStatus === CarotRecharge::STATUS_SUCCESS) {
                        $stat->increment('success_transactions');
                        $stat->increment('total_amount', $recharge->chargedAmount());
                        $stat->increment('total_carot', $recharge->carot);
                    }
                    if ($newStatus === CarotRecharge::STATUS_FAILED) $stat->increment('failed_transactions');
                }
            }
        }
    }
}
