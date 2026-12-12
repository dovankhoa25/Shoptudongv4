<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class NroWorkerKey
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->hasHeader('X-Tool-Signature')) {
            return app(\App\Http\Middleware\VersionThree\TradingHmac::class)->handle($request, function ($r) use ($next) {
                $hash=hash('sha256','unified:'.config('trading_v3.tool_id').':'.config('trading_v3.hmac_secret'));
                $key=DB::table('nro_worker_keys')->where('token_hash',$hash)->first();
                if(!$key){
                    DB::table('nro_worker_keys')->insertOrIgnore(['name'=>'Unified tool HMAC','token_hash'=>$hash,'created_at'=>now(),'updated_at'=>now()]);
                    $key=DB::table('nro_worker_keys')->where('token_hash',$hash)->first();
                }
                abort_unless($key && !$key->revoked_at,401);
                $r->attributes->set('nro_worker_key_id',$key->id);
                if (\Illuminate\Support\Facades\Cache::add('nro:key-seen:'.$key->id,true,20)) DB::table('nro_worker_keys')->where('id',$key->id)->update(['last_used_at'=>now()]);
                return $next($r);
            });
        }
        $token = $request->bearerToken();
        abort_unless(is_string($token) && strlen($token) >= 40, 401);
        $key = DB::table('nro_worker_keys')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
        abort_unless($key, 401);
        $request->attributes->set('nro_worker_key_id', $key->id);
        if (\Illuminate\Support\Facades\Cache::add('nro:key-seen:'.$key->id,true,20)) DB::table('nro_worker_keys')->where('id',$key->id)->update(['last_used_at'=>now()]);
        return $next($request);
    }
}
