<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('account_auto_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('image_refresh_nick_id')->nullable()->index();
            $table->unsignedInteger('expected_character_id')->nullable();
        });
    }
    public function down(): void {
        Schema::table('account_auto_jobs', fn (Blueprint $table) => $table->dropColumn(['image_refresh_nick_id', 'expected_character_id']));
    }
};