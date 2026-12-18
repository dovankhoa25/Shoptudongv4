<?php
namespace App\Http\Controllers\AppAuto\VersionThree;
use App\Http\Controllers\Controller;
use App\Models\CarotRecharge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class CarotAttemptController extends Controller {
 public function show(Request $r,int $id) {
  $v=$r->validate(['providerKey'=>'required|string|size:64']);
  $order=CarotRecharge::findOrFail($id);
  if(\App\Services\CarotManualResolution::wasResolved($order)) return \App\Services\CarotManualResolution::resolvedResponse($order);
  $row=DB::table('carot_tool_attempts')->where('order_id',$id)->first();
  abort_if($row && !hash_equals($row->provider_key,$v['providerKey']),409,'Đơn dùng tài khoản nhà cung cấp khác; hãy dùng lại tài khoản đã nạp.');
  return response()->json(['data'=>$row?json_decode($row->journal,true):null])->header('Cache-Control','no-store');
 }
 public function store(Request $r,int $id) {
  $v=$r->validate(['providerKey'=>'required|string|size:64','action'=>'required|in:save,clear','attemptKey'=>'required|uuid',
   'journal'=>'required_if:action,save|array','journal.OrderId'=>'required_if:action,save|integer',
   'journal.AttemptKey'=>'required_if:action,save|uuid','journal.State'=>'required_if:action,save|integer|between:0,2',
   'journal.BaselineHistoryId'=>'required_if:action,save|integer|min:0',
   'journal.SubmissionStartedAtUtc'=>'required_if:action,save|date','journal.UpdatedAtUtc'=>'required_if:action,save|date',
   'journal.TransactionCode'=>'nullable|string|max:255','journal.ProviderTopupId'=>'nullable|string|max:191',
   'journal.ProviderBalanceAfter'=>'nullable|numeric|min:0|max:9999999999999999.99','journal.Message'=>'nullable|string|max:4000']);
  return DB::transaction(function()use($id,$v){
   $order=CarotRecharge::whereKey($id)->lockForUpdate()->firstOrFail();
   if(\App\Services\CarotManualResolution::wasResolved($order)) return \App\Services\CarotManualResolution::resolvedResponse($order);
   abort_unless($order->status==='pending',409,'Đơn đã kết thúc.');
   $row=DB::table('carot_tool_attempts')->where('order_id',$id)->lockForUpdate()->first();
   abort_if($row && (!hash_equals($row->provider_key,$v['providerKey']) || $row->attempt_key!==$v['attemptKey']),409,'Lượt nạp đã thay đổi.');
   if($v['action']==='clear') {
    abort_if($row && (json_decode($row->journal,true)['State']??0)===2,409,'Không xóa kết quả đã nạp.');
    DB::table('carot_tool_attempts')->where('order_id',$id)->delete();
   }else{
    $j=\Illuminate\Support\Arr::only($v['journal'],['OrderId','AttemptKey','State','BaselineHistoryId','SubmissionStartedAtUtc','UpdatedAtUtc','TransactionCode','ProviderTopupId','ProviderBalanceAfter','Message']);
    abort_unless($j['OrderId']===$id && $j['AttemptKey']===$v['attemptKey'],422);
    if($row){$old=json_decode($row->journal,true);abort_unless($old['BaselineHistoryId']===$j['BaselineHistoryId'] && $old['SubmissionStartedAtUtc']===$j['SubmissionStartedAtUtc'] && $j['State']>=$old['State'],409,'Nhật ký không được lùi trạng thái.');
     foreach(['ProviderTopupId','ProviderBalanceAfter'] as $field)if(isset($old[$field])){
      abort_if(isset($j[$field]) && (string)$j[$field] !== (string)$old[$field],409,'Biên nhận đã xác nhận không được thay đổi.');
      $j[$field]=$old[$field];
     }
    }
    DB::table('carot_tool_attempts')->updateOrInsert(['order_id'=>$id],['provider_key'=>$v['providerKey'],'attempt_key'=>$v['attemptKey'],'journal'=>json_encode($j),'created_at'=>$row?->created_at??now(),'updated_at'=>now()]);
   }
   return response()->json(['ok'=>true]);
  },3);
 }
}
