<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nick_password_codes', fn (Blueprint $t) => $t->text('secret')->nullable());
        Schema::table('account_auto_jobs', fn (Blueprint $t) => $t->text('handover_login_password')->nullable());
        Schema::table('nick_orders', function (Blueprint $t) {
            $t->string('auto_handover_phase', 20)->nullable()->index();
            $t->text('handover_candidate')->nullable();
            $t->uuid('handover_change_id')->nullable()->unique();
            $t->timestamp('handover_started_at')->nullable();
            $t->uuid('auto_worker_instance')->nullable();
            $t->timestamp('auto_polled_at')->nullable();
            $t->timestamp('auto_inventory_at')->nullable();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('nick_orders')->whereNotNull('handover_change_id')->exists()
            || \Illuminate\Support\Facades\DB::table('nick_password_codes')->whereNotNull('secret')->exists()
            || \Illuminate\Support\Facades\DB::table('account_auto_jobs')->whereNotNull('handover_login_password')->exists()) {
            throw new RuntimeException('Còn dữ liệu bàn giao hoặc mật khẩu đã lưu. Không thể gỡ cấu trúc.');
        }
        Schema::table('nick_orders', function (Blueprint $t) {
            $t->dropColumn(['auto_handover_phase', 'handover_candidate', 'handover_change_id',
                'handover_started_at', 'auto_worker_instance', 'auto_polled_at', 'auto_inventory_at']);
        });
        Schema::table('account_auto_jobs', fn (Blueprint $t) => $t->dropColumn('handover_login_password'));
        Schema::table('nick_password_codes', fn (Blueprint $t) => $t->dropColumn('secret'));
    }
};
