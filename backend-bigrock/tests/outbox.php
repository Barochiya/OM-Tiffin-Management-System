<?php
declare(strict_types=1);
require dirname(__DIR__).'/outbox.php';
final class OutboxTestStore extends OMT\Store {
    public array $events=[],$records=[];public bool $failCompletion=false;public function __construct(){}
    public function all(string $collection):array{return array_values($this->records[$collection]??[]);}
    public function get(string $collection,string $id):?array{return $this->records[$collection][$id]??null;}
    public function transaction(callable $f):mixed{return $f($this);}
    public function prepareCollections(array $names):void{}
    public function put(string $collection,array $document,bool $insert=false):array{return $this->records[$collection][$document['_id']]=$document;}
    public function claimOutbox(string $key):?array{if(($this->events[$key]['status']??null)!=='pending')return null;$this->events[$key]['status']='processing';return ['id'=>$key,'event_key'=>$key,'payload'=>$this->events[$key]['payload']];}
    public function finishOutbox(array $event,array $result):void{if($this->failCompletion)throw new RuntimeException('Synthetic database interruption');$this->events[$event['id']]['status']=$result['status'];}
}
function check(bool $v):void{if(!$v)throw new RuntimeException('Outbox assertion failed');}
$s=new OutboxTestStore();foreach(['approved','unapproved','timeout','crash']as $key)$s->events[$key]=['status'=>'pending','payload'=>['synthetic'=>$key]];
$calls=0;$sender=function($payload)use(&$calls){$calls++;if(($payload['synthetic']??null)==='timeout')throw new RuntimeException('Synthetic lost response');return ['status'=>'accepted','messageId'=>'synthetic-provider-id'];};
$blocked=new OMT\OutboxWorker($s,['migration'=>['workersEnabled'=>false,'externalMessagesEnabled'=>false]],$sender);
try{$blocked->runApproved(['approved']);throw new RuntimeException('Expected gate');}catch(OMT\HttpError $e){check($e->status===503);}check($calls===0);
$settings=['migration'=>['workersEnabled'=>true,'externalMessagesEnabled'=>true]];$worker=new OMT\OutboxWorker($s,$settings,$sender);
check($worker->runApproved(['approved','approved'])['approved']==='accepted');check($calls===1);check($s->events['unapproved']['status']==='pending');
check($worker->runApproved(['approved'])['approved']==='not-claimed');check($calls===1);
check($worker->runApproved(['timeout'])['timeout']==='unknown');check($calls===2);check($worker->runApproved(['timeout'])['timeout']==='not-claimed');check($calls===2);
$s->failCompletion=true;try{$worker->runApproved(['crash']);}catch(RuntimeException){}check($s->events['crash']['status']==='processing');check($calls===3);
$s->failCompletion=false;check($worker->runApproved(['crash'])['crash']==='not-claimed');check($calls===3);
$s->records['customerotps']['expired']=['expiresAt'=>gmdate('c',time()-1),'usedAt'=>null];$s->events['expired']=['status'=>'pending','payload'=>['kind'=>'customer-otp','otpId'=>'expired']];check($worker->runApproved(['expired'])['expired']==='failed');check($calls===3);
$s->records['customerotps']['superseded']=['expiresAt'=>gmdate('c',time()+600),'usedAt'=>gmdate('c')];$s->events['superseded']=['status'=>'pending','payload'=>['kind'=>'customer-otp','otpId'=>'superseded']];check($worker->runApproved(['superseded'])['superseded']==='failed');check($calls===3);
echo "PASS outbox: disabled gates, exact approved keys only, repeated keys, lost acknowledgement and bookkeeping crash never automatically resend. Injected synthetic sender; no network calls.\n";

$s->events['receipt-render-failure']=['status'=>'pending','payload'=>['kind'=>'receipt-auto','documentType'=>'receipt','documentId'=>'missing']];
check($worker->runApproved(['receipt-render-failure'])['receipt-render-failure']==='failed');check($calls===3);
check($worker->runApproved(['receipt-render-failure'])['receipt-render-failure']==='not-claimed');check($calls===3);
echo "PASS receipt rendering failure records failure without calling the provider or resending.\n";

$s->records['tiffins']['demo']=['_id'=>'demo','phone'=>'9999999999'];
$s->records['customeraccounts']['account']=['customer'=>'demo','userId'=>'OMT-TEST','loginEnabled'=>true];
$login=['kind'=>'login-id','customerId'=>'demo','accountId'=>'account','userId'=>'OMT-TEST','to'=>'9999999999'];
$s->events['login-good']=['status'=>'pending','payload'=>$login];$before=$calls;
check($worker->runApproved(['login-good'])['login-good']==='accepted');check($calls===$before+1);
unset($s->records['tiffins']['demo']);$s->events['login-deleted']=['status'=>'pending','payload'=>$login];
check($worker->runApproved(['login-deleted'])['login-deleted']==='failed');check($calls===$before+1);
echo "PASS customer Login ID recipient/account validation and deleted demo never sends.\n";

$s->records['tiffins']['demo']=['_id'=>'demo','phone'=>'9999999999'];$s->records['customeraccounts']['account']['lastLoginAt']=gmdate('c');
$s->events['bulk-logged-before-send']=['status'=>'pending','payload'=>[...$login,'pendingLoginOnly'=>true]];$before=$calls;
check($worker->runApproved(['bulk-logged-before-send'])['bulk-logged-before-send']==='failed');check($calls===$before);
$s->events['manual-lost-id']=['status'=>'pending','payload'=>[...$login,'pendingLoginOnly'=>false]];
check($worker->runApproved(['manual-lost-id'])['manual-lost-id']==='accepted');check($calls===$before+1);
echo "PASS login-ID bulk delivery rechecks login history at dispatch; explicit manual recovery remains allowed. Mock sender only.\n";

require_once dirname(__DIR__).'/router.php';
$s=new OutboxTestStore();
$calls=0;
$worker=new OMT\OutboxWorker($s,$settings,$sender);
$s->records['tiffins']['demo']=['_id'=>'demo','phone'=>'9999999999','customerName'=>'Customer','status'=>'Inactive'];
$s->records['bills']['one']=['_id'=>'one','customer'=>'demo','totalAmount'=>100,'pendingAmount'=>100,'paidAmount'=>0,'status'=>'Pending','whatsappDelivery'=>['eventKey'=>'one']];
$payload=['kind'=>'document-template','to'=>'9999999999','documentType'=>'bill','documentId'=>'one','expectedDue'=>10000];
$s->events['one']=['status'=>'pending','payload'=>$payload];
check($worker->runApproved(['one','one'])['one']==='accepted' && $calls===1);
$s->events['two']=['status'=>'pending','payload'=>$payload];
$s->records['bills']['one']['whatsappDelivery']['eventKey']='two';
$s->records['bills']['one']['status']='Paid';
check($worker->runApproved(['two'])['two']==='cancelled' && $calls===1);
$free=['kind'=>'inbox-reply','mode'=>'reply','chat'=>'c-demo-919999999999','to'=>'919999999999','name'=>'Customer'];
$s->records['whatsappmessages']['one']=['_id'=>'one','direction'=>'incoming','phoneNumber'=>'9999999999','whatsappTimestamp'=>gmdate('c',time()-86400)];
$s->events['closed']=['status'=>'pending','payload'=>$free];
check($worker->runApproved(['closed'])['closed']==='failed' && $calls===1);
$s->records['whatsappmessages']['one']['whatsappTimestamp']=gmdate('c');
$s->events['open']=['status'=>'pending','payload'=>$free];
check($worker->runApproved(['open'])['open']==='accepted' && $calls===2);
echo "PASS mock dispatch, inactive payable, duplicate claim, payment before send and window expiry.\n";
