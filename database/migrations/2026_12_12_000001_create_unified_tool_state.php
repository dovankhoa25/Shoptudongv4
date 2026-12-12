<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if(!Schema::hasTable('carot_tool_attempts')) Schema::create('carot_tool_attempts',function(Blueprint $t){
   $t->foreignId('order_id')->primary()->constrained('carot_recharges');$t->string('provider_key',64);$t->uuid('attempt_key');$t->json('journal');$t->timestamps();
  });
  if(!Schema::hasTable('unified_tool_sessions')) Schema::create('unified_tool_sessions',function(Blueprint $t){
   $t->string('tool_id',100)->primary();$t->uuid('instance')->nullable();$t->timestamps();
  });
 }
 public function down(): void {Schema::dropIfExists('carot_tool_attempts');Schema::dropIfExists('unified_tool_sessions');}
};
