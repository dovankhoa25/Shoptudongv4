<?php
namespace App\Http\Controllers\AppAuto\VersionThree;
use App\Http\Controllers\Controller;
use App\Services\UnifiedToolHandoff;
use Illuminate\Http\Request;
class UnifiedToolController extends Controller {
 public function activate(Request $r,UnifiedToolHandoff $handoff) {
  $v=$r->validate(['instance'=>'required|uuid']);
  $changed=$handoff->activate((string)config('trading_v3.tool_id'),$v['instance']);
  $r->attributes->set('nro_maintenance_accounts',$changed);
  $orders=$changed?\Illuminate\Support\Facades\DB::table('item_orders')->whereIn('account_id',$changed)->whereNotIn('status',['completed','refunded'])->pluck('id')->all():[];
  if($orders)try{app(\App\Services\NroRealtimePublisher::class)->push($orders,'tool-handoff');}catch(\Throwable $e){report($e);}
  return response()->json(['ok'=>true,'resumedAccounts'=>count($changed)])->header('Cache-Control','no-store');
 }
}
