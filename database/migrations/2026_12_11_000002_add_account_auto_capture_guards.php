<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('account_auto_jobs', function (Blueprint $t) {
            // Nullable unique keys serialize active captures across categories/owners
            // without changing the unkeyed legacy login-server catalog.
            $t->string('capture_key', 64)->nullable()->unique();
            $t->uuid('claim_key')->nullable()->unique();
            $t->string('phase', 24)->default('capture');
        });
    }

    public function down(): void
    {
        Schema::table('account_auto_jobs', function (Blueprint $t) {
            $t->dropUnique(['capture_key']);
            $t->dropUnique(['claim_key']);
            $t->dropColumn(['capture_key', 'claim_key', 'phase']);
        });
    }
};
