<?php
namespace Tests\Feature;
use Tests\TestCase;
use App\Models\{CarotRecharge,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
class UnifiedToolTest extends TestCase {
 use RefreshDatabase;
 private string $secret='unified-tool-test-secret-at-least-32-characters';
 protected function setUp():void {parent::setUp();$this->assertSame(':memory:',config('database.connections.sqlite.database'));config(['trading_v3.enabled'=>true,'trading_v3.hmac_secret'=>$this->secret,'trading_v3.tool_id'=>'nro-trading-v3']);}
 private function signed(string $method,string $path,array $data=[]) {
  $body=$method==='GET'?'':json_encode($data);$time=(string)time();$nonce=bin2hex(random_bytes(16));
  $headers=['Accept'=>'application/json','X-Tool-Id'=>'nro-trading-v3','X-Tool-Timestamp'=>$time,'X-Tool-Nonce'=>$nonce,
   'X-Tool-Signature'=>hash_hmac('sha256',implode("\n",[$method,$path,'nro-trading-v3',$time,$nonce,hash('sha256',$body)]),$this->secret)];
  return $method==='GET'?$this->get($path,$headers):$this->json($method,$path,$data,$headers);
 }
 public function test_common_hmac_authenticates_all_three_modules_and_takeover_is_idempotent():void {
  $id=(string)Str::uuid();$this->signed('POST','/app/v3/tool/activate',['instance'=>$id])->assertOk();
  $this->signed('POST','/app/v3/tool/activate',['instance'=>$id])->assertOk();$this->assertDatabaseCount('unified_tool_sessions',1);
  $this->signed('GET','/app/v3/carot/recharges/pending')->assertOk();
  $this->signed('POST','/app/v3/account-auto/claim',['workerInstance'=>(string)Str::uuid()])->assertOk();
  $this->signed('POST','/app/nro-worker/claim',['workerInstance'=>(string)Str::uuid(),'protocolVersion'=>5,'types'=>['delivery']])->assertOk();
  $this->assertDatabaseCount('nro_worker_keys',1);
  $this->postJson('/app/v3/tool/activate',['instance'=>(string)Str::uuid()])->assertUnauthorized();
 }
 public function test_carot_attempt_survives_machine_change_and_cannot_regress_or_change_provider():void {
  $user=User::factory()->create();$order=CarotRecharge::create(['user_id'=>$user->id,'account_name'=>'fixture','server_id'=>1,'amount'=>10000,'carot'=>10,'status'=>'pending']);
  $url='/app/v3/carot/recharges/'.$order->id.'/attempt';$key=(string)Str::uuid();$provider=str_repeat('a',64);$now=now()->toISOString();
  $j=['OrderId'=>$order->id,'AttemptKey'=>$key,'State'=>0,'BaselineHistoryId'=>100,'SubmissionStartedAtUtc'=>$now,'UpdatedAtUtc'=>$now];
  $body=['action'=>'save','attemptKey'=>$key,'providerKey'=>$provider,'journal'=>$j];
  $this->signed('POST',$url,$body)->assertOk();$this->signed('POST',$url,$body)->assertOk();
  $this->signed('GET',$url.'?providerKey='.$provider)->assertOk()->assertJsonPath('data.AttemptKey',$key);
  $this->signed('GET',$url.'?providerKey='.str_repeat('b',64))->assertStatus(409);
  $this->signed('POST',$url,[...$body,'attemptKey'=>(string)Str::uuid()])->assertStatus(409);
  $this->signed('POST',$url,[...$body,'journal'=>[...$j,'State'=>2,'TransactionCode'=>'12345']])->assertOk();
  $this->signed('POST',$url,$body)->assertStatus(409);
  $this->signed('POST',$url,['action'=>'clear','attemptKey'=>$key,'providerKey'=>$provider])->assertStatus(409);
  $this->signed('POST','/app/v3/carot/recharges/'.$order->id.'/success',['transaction_code'=>'12345','message'=>'Fixture success'])->assertOk();
  $this->signed('POST','/app/v3/carot/recharges/'.$order->id.'/success',['transaction_code'=>'12345','message'=>'Replay'])->assertOk();
  $this->assertDatabaseCount('carot_tool_attempts',1);$this->assertSame('success',$order->fresh()->status);
 }
}
