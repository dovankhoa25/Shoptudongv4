<?php

use App\Enums\Permission as Ability;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('carot_recharges', function (Blueprint $table) {
            $table->unsignedBigInteger('charge_amount')->nullable();
            $table->string('provider_topup_id', 191)->nullable()->unique();
            $table->decimal('provider_balance_after', 18, 2)->nullable();
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate(Ability::CarotRechargesManage->value, 'web');
        foreach (Role::where('guard_name', 'web')->whereIn('name', ['admin', 'super-admin'])->get() as $role)
            $role->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('carot_recharges')->whereNotNull('charge_amount')->orWhereNotNull('provider_topup_id')
            ->orWhereNotNull('provider_balance_after')->exists())
            throw new RuntimeException('Còn dữ liệu giá hoặc biên nhận nạp. Không thể xóa dữ liệu thanh toán.');
        Schema::table('carot_recharges', function (Blueprint $table) {
            $table->dropUnique(['provider_topup_id']);
            $table->dropColumn(['charge_amount', 'provider_topup_id', 'provider_balance_after']);
        });
        Permission::where('guard_name', 'web')->where('name', Ability::CarotRechargesManage->value)->first()?->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
