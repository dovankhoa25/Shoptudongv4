<?php
namespace App\Services;

use App\Models\NroAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class NroAccountRegistration
{
    public function validate(User $user, array $input): array
    {
        abort_unless($user->can('nro-accounts.manage'), 403);
        $v = Validator::make($input, [
            'username' => 'required|string|max:141', 'password' => 'required|string|max:64',
            'serverId' => 'required|integer|exists:servers,id', 'serverGameId' => 'required|integer|exists:server_game_login,id', 'usageType' => 'sometimes|in:warehouse',
        ])->validate();
        $v['username'] = trim($v['username']);
        NroShopService::require($v['username'] !== '', 'Tài khoản không được để trống.');
        return $v;
    }

    public function available(string $username, int $serverGameId, ?int $exceptId = null): void
    {
        DB::table('server_game_login')->where('id', $serverGameId)->lockForUpdate()->firstOrFail();
        $duplicates = NroAccount::withTrashed()->where('account_name', $username)->where(function ($q) use ($serverGameId) {
            $q->where('server_game_id', $serverGameId)->orWhere(fn ($legacy) => $legacy->whereNull('server_game_id')->where('server', 'login'.$serverGameId));
        })->where('status', '!=', 'sold')->where(fn($q)=>$q->whereNull('deleted_at')->orWhere('status','!=','archived'));
        if ($exceptId !== null) $duplicates->where('id', '!=', $exceptId);
        NroShopService::require(!$duplicates->lockForUpdate()->first(), 'Acc trên server này vẫn đang được quản lý hoặc chưa bán. Chỉ thêm lại sau khi acc đã bán hoặc được xóa khỏi kho.');
    }

    public function create(User $user, array $input): NroAccount
    {
        $v = $this->validate($user, $input);
        return DB::transaction(function () use ($user, $v) {
            $this->available($v['username'], (int) $v['serverGameId']);
            $account = NroAccount::create(['user_id' => $user->id, 'account_name' => $v['username'], 'game_password' => $v['password'],
                'server' => 'login'.$v['serverGameId'], 'server_index' => 0, 'server_id' => $v['serverId'], 'server_game_id' => $v['serverGameId'], 'usage_type' => 'warehouse', 'status' => 'active',
                'auto_publish' => false]);
            DB::table('nro_worker_jobs')->insert(['account_id' => $account->id, 'type' => 'snapshot', 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]);
            return $account;
        });
    }
}
