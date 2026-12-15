<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('server_game_login', fn (Blueprint $t) => $t->foreignId('server_id')->nullable()->constrained('servers')->nullOnDelete());
        // Never equate IDs across these catalogs: 8/9/10 share one display server.
        $normalize = static fn ($name) => mb_strtolower(trim(preg_replace('/\\s+/u', ' ', (string) $name)));
        $servers = DB::table('servers')->get()->groupBy(fn ($s) => $normalize($s->name));
        foreach (DB::table('server_game_login')->get() as $login) {
            if (DB::table('server_game_login')->where('id', $login->id)->count() !== 1) continue;
            $name = $normalize($login->name);
            if (in_array($name, ['8 sao', '9 sao'], true)) $name = '10 sao';
            $matching = $servers->get($name, collect());
            $legacy = DB::table('categories')->where('auto_server_game_id', $login->id)->whereNotNull('auto_server_id')->distinct()->pluck('auto_server_id');
            // Ambiguous legacy configuration remains unmapped for the admin to resolve.
            $target = $matching->count() === 1 ? (int) $matching->first()->id : null;
            if ($legacy->count() > 1 || ($target && $legacy->count() === 1 && (int) $legacy[0] !== $target)) continue;
            if (!$target && $legacy->count() === 1 && DB::table('servers')->where('id', $legacy[0])->exists()) $target = (int) $legacy[0];
            if ($target) DB::table('server_game_login')->where('id', $login->id)->update(['server_id' => $target]);
        }
        // Existing jobs and legacy category columns are deliberately preserved.
    }
    public function down(): void
    {
        Schema::table('server_game_login', fn (Blueprint $t) => $t->dropConstrainedForeignId('server_id'));
    }
};
