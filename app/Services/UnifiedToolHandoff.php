<?php
namespace App\Services;
use App\Models\{AccountAutoJob,NroAccount};
use Illuminate\Support\Facades\DB;
class UnifiedToolHandoff {
 public function activate(string $tool,string $instance): array {
  return DB::transaction(function()use($tool,$instance){
   DB::table('unified_tool_sessions')->insertOrIgnore(['tool_id'=>$tool,'instance'=>null,'created_at'=>now(),'updated_at'=>now()]);
   $host=DB::table('unified_tool_sessions')->where('tool_id',$tool)->lockForUpdate()->first();
   // First activation and retries must be distinguishable without a cache TTL.
   if($host->instance===$instance)return [];
   $changed=[];
   foreach(DB::table('nro_worker_jobs')->whereIn('status',['processing','review'])->orderBy('account_id')->orderBy('id')->get() as $candidate){
    NroAccount::whereKey($candidate->account_id)->lockForUpdate()->first();
    $job=DB::table('nro_worker_jobs')->where('id',$candidate->id)->lockForUpdate()->first();
    if(!$job || !in_array($job->status,['processing','review']))continue;
    $orderStatus=$job->order_id?(string)DB::table('item_orders')->where('id',$job->order_id)->value('status'):null;
    if($job->order_id && NroOrderFlow::terminal($orderStatus)){NroOrderFlow::closeExecution($job->order_id,$orderStatus);continue;}
    DB::table('nro_worker_jobs')->where('id',$job->id)->update(['lease_until'=>now()->subSecond()]);
    if($job->type==='snapshot'){
     DB::table('nro_worker_jobs')->where('id',$job->id)->update(['status'=>'queued','worker_instance'=>null,'worker_key_id'=>null,'lease_token'=>null,'lease_until'=>null,'updated_at'=>now()]);
    }else{
     // begin-round already persisted the immutable checkpoint. Keep old tokens for late receipts.
     app(NroDeliveryLifecycle::class)->recover($job);
    }
    $changed[]=(int)$job->account_id;
   }
   if($changed)NroAccount::whereIn('id',$changed)->update(['delivery_activity'=>null]);
   // Native captures are repeatable. Each new claim gets a new media namespace; published jobs remain final.
   // Only another activated instance can retry a connection failure. An
   // admin edit clears the worker and lease, leaving the old error code.
   $retryCodes = $host->instance === null ? ['worker_timeout'] : ['worker_timeout', 'network_exhausted'];
   AccountAutoJob::whereNotNull('active_key')->where('active_key', '<>', '')->whereNull('nick_id')
    ->where(fn($q) => $q->where('status', 'processing')
     ->orWhere(fn($retry) => $retry->where('status', 'waiting_retry')->whereIn('error_code', $retryCodes)
      ->whereNotNull('worker_instance')->whereNotNull('lease_token')))
    ->update(['status'=>'queued','worker_instance'=>null,'lease_token'=>null,'lease_until'=>null,'claim_key'=>null,'capture_key'=>null,
      'result_hash'=>null,'manifest'=>null,'snapshot'=>null,'phase'=>'capture','error_code'=>null,'error_message'=>null,
      'progress_message'=>'Tool mới sẽ tiếp tục xử lý.','updated_at'=>now()]);
   DB::table('unified_tool_sessions')->where('tool_id',$tool)->update(['instance'=>$instance,'updated_at'=>now()]);
   return array_values(array_unique($changed));
  },3);
 }
}
