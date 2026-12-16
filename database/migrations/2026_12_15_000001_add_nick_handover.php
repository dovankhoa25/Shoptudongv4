<?php

use App\Enums\Permission as Ability;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nick_password_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code', 5);
            $table->string('password_hash');
            $table->timestamps();
            $table->unique(['user_id', 'code']);
        });
        Schema::table('account_auto_jobs', function (Blueprint $table) {
            $table->string('password_code', 5)->nullable();
        });
        Schema::table('nicks', function (Blueprint $table) {
            $table->boolean('requires_handover')->default(false);
        });
        Schema::table('nick_orders', function (Blueprint $table) {
            $table->string('handover_status', 20)->default('ready');
            $table->string('inventory_review', 20)->nullable();
            $table->timestamp('recheck_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('handed_over_at')->nullable();
            $table->unsignedBigInteger('handed_over_by')->nullable();
            $table->text('handover_password')->nullable();
            $table->index(['handover_status', 'status', 'recheck_at'], 'nick_handover_due');
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate(Ability::NickPasswordCodes->value, 'web');
        foreach (Role::where('guard_name', 'web')->whereIn('name', ['admin', 'super-admin'])->get() as $role) {
            $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('nicks')->where('requires_handover', true)->exists()
            || \Illuminate\Support\Facades\DB::table('account_auto_jobs')->whereNotNull('password_code')->exists()
            || \Illuminate\Support\Facades\DB::table('nick_password_codes')->exists()) {
            throw new RuntimeException('Còn dữ liệu bàn giao hoặc mã mật khẩu. Không thể gỡ cấu trúc an toàn.');
        }
        Schema::table('nick_orders', function (Blueprint $table) {
            $table->dropIndex('nick_handover_due');
            $table->dropColumn(['handover_status', 'inventory_review', 'recheck_at', 'reviewed_at',
                'reviewed_by', 'handed_over_at', 'handed_over_by', 'handover_password']);
        });
        Schema::table('nicks', fn (Blueprint $table) => $table->dropColumn('requires_handover'));
        Schema::table('account_auto_jobs', fn (Blueprint $table) => $table->dropColumn('password_code'));
        Schema::dropIfExists('nick_password_codes');
        Permission::where('guard_name', 'web')->where('name', Ability::NickPasswordCodes->value)->first()?->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
