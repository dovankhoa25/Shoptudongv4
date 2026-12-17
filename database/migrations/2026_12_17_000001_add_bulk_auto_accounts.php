<?php

use App\Enums\Permission as Ability;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Spatie\Permission\Models\{Permission, Role};
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        // Only receipts and job IDs are stored here. Credentials stay encrypted in account_auto_jobs.
        Schema::create('account_auto_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->char('fingerprint', 64);
            $table->json('job_ids');
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate(Ability::NicksAutoBulk->value, 'web');
        foreach (Role::where('guard_name', 'web')->whereIn('name', ['admin', 'super-admin'])->get() as $role) {
            $role->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table('account_auto_batches')->exists()) {
            throw new RuntimeException('Còn biên nhận đăng hàng loạt. Không thể xóa dữ liệu chống tạo trùng.');
        }
        Schema::dropIfExists('account_auto_batches');
        Permission::where('guard_name', 'web')->where('name', Ability::NicksAutoBulk->value)->first()?->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
