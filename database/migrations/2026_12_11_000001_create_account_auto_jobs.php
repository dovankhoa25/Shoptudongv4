<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $t) {
            $t->string('auto_capture_type', 24)->nullable();
            // Legacy login catalog has an unkeyed signed integer id; keep its schema intact.
            $t->integer('auto_server_game_id')->nullable()->index();
            $t->foreignId('auto_server_id')->nullable()->constrained('servers')->nullOnDelete();
            $t->unsignedTinyInteger('auto_server_index')->default(1);
        });
        Schema::create('account_auto_jobs', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->uuid('request_id'); $t->foreignId('category_id')->constrained()->restrictOnDelete();
            $t->string('account_name', 255); $t->text('account_password');
            $t->unsignedBigInteger('price'); $t->text('description')->nullable();
            $t->string('capture_type', 24); $t->boolean('future_chest')->default(false);
            $t->integer('server_game_id')->index();
            $t->foreignId('server_id')->constrained('servers')->restrictOnDelete();
            $t->unsignedTinyInteger('server_index')->default(1);
            $t->string('status', 32)->default('queued')->index();
            $t->string('active_key', 64)->nullable()->unique();
            $t->uuid('worker_instance')->nullable(); $t->uuid('lease_token')->nullable();
            $t->timestamp('lease_until')->nullable()->index(); $t->unsignedInteger('attempts')->default(0);
            $t->string('error_code', 64)->nullable(); $t->string('error_message', 1000)->nullable();
            $t->string('progress_message', 250)->nullable(); $t->json('manifest')->nullable(); $t->json('snapshot')->nullable();
            $t->string('result_hash', 64)->nullable();
            $t->foreignId('nick_id')->nullable()->constrained('nicks')->nullOnDelete();
            $t->timestamps(); $t->unique(['user_id', 'request_id']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('account_auto_jobs');
        Schema::table('categories', function (Blueprint $t) {
            $t->dropIndex(['auto_server_game_id']); $t->dropColumn('auto_server_game_id');
            $t->dropConstrainedForeignId('auto_server_id');
            $t->dropColumn(['auto_capture_type', 'auto_server_index']);
        });
    }
};
