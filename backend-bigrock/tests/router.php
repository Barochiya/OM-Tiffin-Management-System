<?php
declare(strict_types=1);
require dirname(__DIR__).'/router.php';
final class RouterMemoryStore extends OMT\Store {
    public array $records=[],$events=[],$outcomes=[],$attempts=[];
    public function claimOutbox(string $key):?array {
        if (($this->outcomes[$key]??'pending')!=='pending') return null;
        $this->outcomes[$key]='processing';
        $this->attempts[$key]=($this->attempts[$key]??0)+1;
        return ['id'=>$key,'payload'=>$this->events[$key]];
    }
    public function deferModificationOutbox(array $event):bool {
        if ($this->attempts[$event['id']]>=3) return false;
        $this->outcomes[$event['id']]='pending';
        return true;
    }
    public function finishOutbox(array $event,array $notification):void {
        $this->outcomes[$event['id']]=$notification['status'];
    }
    public function queue(string $key,array $payload):void{if(isset($this->events[$key]))throw new RuntimeException("Duplicate");$this->events[$key]=$payload;}
    public function __construct(){}
    public function prepareWalletCollections():void{}
    public function prepareCollections(array $names):void{}
    public function delete(string $collection,string $id):bool{unset($this->records[$collection][$id]);return true;}
    public function all(string $collection):array{return array_values($this->records[$collection]??[]);}
    public function get(string $collection,string $id):?array{return $this->records[$collection][$id]??null;}
    public function transaction(callable $fn):mixed{return $fn($this);}
    public function put(string $collection,array $doc,bool $insert=false):array{$doc['_id']??=bin2hex(random_bytes(12));$this->records[$collection][$doc['_id']]=$doc;return $doc;}
}
function check(bool $v):void{if(!$v)throw new RuntimeException('Assertion failed');}
function rejected(callable $fn,int $status):void{try{$fn();}catch(OMT\HttpError $e){check($e->status===$status);return;}throw new RuntimeException('Expected HTTP '.$status);}
$s=new RouterMemoryStore();$id='507f1f77bcf86cd799439011';$cid='507f1f77bcf86cd799439012';$other='507f1f77bcf86cd799439013';$bill='507f1f77bcf86cd799439014';
$settings=['JWT_SECRET'=>'synthetic-admin-secret-key','CUSTOMER_JWT_SECRET'=>'synthetic-customer-secret-key','migration'=>['writesEnabled'=>false]];
$s->put('admins',['_id'=>$id,'name'=>'Synthetic','email'=>'test@example.invalid','password'=>password_hash('test',PASSWORD_BCRYPT)],true);
$s->put('customeraccounts',['_id'=>$cid,'customer'=>$cid,'userId'=>'OMT-TEST','loginEnabled'=>true,'isFirstLogin'=>false,'passwordHash'=>'must-not-leak'],true);
$s->put('tiffins',['_id'=>$cid,'customerName'=>'Synthetic','status'=>'Active'],true);
$s->put('bills',['_id'=>$bill,'customer'=>$other,'totalAmount'=>100],true);
$r=new OMT\Router($s,$settings);$admin=OMT\signToken(['id'=>$id],$settings['JWT_SECRET'],3600);$customer=OMT\signToken(['id'=>$cid,'type'=>'customer'],$settings['CUSTOMER_JWT_SECRET'],3600);
rejected(fn()=>$r->dispatch('GET','/api/payments'),401);
rejected(fn()=>$r->dispatch('GET','/api/payments',[],[],$customer),401);
rejected(fn()=>$r->dispatch('GET','/api/customer-portal/bills/'.$bill,[],[],$customer),404);
check($r->dispatch('GET','/api/customer-portal/profile',[],[],$customer)[0]===200);
rejected(fn()=>$r->dispatch('GET','/api/wallets/'.$other,[],[],$customer),401);
rejected(fn()=>$r->dispatch('POST','/api/wallets/'.$cid.'/adjustments',[],[],$customer),401);
rejected(fn()=>$r->dispatch('GET','/api/customer-portal/wallet'),401);
check($r->dispatch('GET','/api/customer-portal/wallet',['customer'=>$other],[],$customer)[1]['data']['active']===false);
$a=$s->get('customeraccounts',$cid);$a['isFirstLogin']=true;$s->put('customeraccounts',$a);rejected(fn()=>$r->dispatch('GET','/api/customer-portal/profile',[],[],$customer),403);
rejected(fn()=>$r->dispatch('POST','/api/customer-auth/change-password',[],['newPassword'=>'test-password','confirmPassword'=>'test-password'],$customer),503);
$writeSettings=$settings;$writeSettings['migration']['writesEnabled']=true;$writeRouter=new OMT\Router($s,$writeSettings);
check($writeRouter->dispatch('POST','/api/customer-auth/change-password',[],['newPassword'=>'test-password','confirmPassword'=>'test-password'],$customer)[1]['customer']['isFirstLogin']===false);
check($r->dispatch('GET','/api/customer-portal/profile',[],[],$customer)[0]===200);
check($r->dispatch('GET','/api/website-settings')[0]===200);
rejected(fn()=>$r->dispatch('POST','/api/website-orders/public',[],[]),503);
rejected(fn()=>$r->dispatch('PUT','/api/website-settings',[],['websiteEnabled'=>false],$admin),503);
rejected(fn()=>$r->dispatch('POST','/api/payment-gateway/create-order',[],['amount'=>1],$admin),404);
rejected(fn()=>$r->dispatch('POST','/api/admin/register',[],[]),404);
check($r->dispatch('POST','/api/admin/login',[],['email'=>'test@example.invalid','password'=>'test'])[0]===200);
file_put_contents(dirname(__DIR__,2).'/implemented-routes.json',json_encode($r->inventory(),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
echo 'PASS API routing: admin/customer separation, customer ownership, first-login restriction, read-only staging, public settings, disabled Razorpay and closed registration. '.count($r->inventory()).' candidate routes registered.'.PHP_EOL;

rejected(fn()=>$r->dispatch('GET','/api/payments/delivery-status'),401);
rejected(fn()=>$r->dispatch('GET','/api/payments/delivery-status',[],[],$customer),401);
$s->put('payments',['_id'=>'507f1f77bcf86cd799439099','customer'=>$cid,'paymentDate'=>'2026-10-15','receiptNo'=>'TEST-RECEIPT'],true);
$receiptStatus=$r->dispatch('GET','/api/payments/delivery-status',[],[],$admin);check($receiptStatus[0]===200&&$receiptStatus[1]['data'][0]['status']==='unknown');
echo "PASS receipt delivery report is admin-only and never invents historical delivery confirmation.\n";

rejected(fn()=>$r->dispatch('GET','/api/wallets',[],[],$customer),401);
check($r->dispatch('GET','/api/wallets',[],[],$admin)[0]===200);
echo "PASS wallet list is admin-only.\n";

rejected(fn()=>$r->dispatch('GET','/api/employees'),401);rejected(fn()=>$r->dispatch('GET','/api/employees',[],[],$customer),401);rejected(fn()=>$r->dispatch('POST','/api/employees',[],[],$admin),503);echo "PASS employee records are admin-only and staging writes remain blocked.\n";

rejected(fn()=>$r->dispatch('GET','/api/employee-notification-settings'),401);rejected(fn()=>$r->dispatch('GET','/api/employee-notification-settings',[],[],$customer),401);check($r->dispatch('GET','/api/employee-notification-settings',[],[],$admin)[1]['data']['enabled']===true);rejected(fn()=>$r->dispatch('PUT','/api/employee-notification-settings',[],[],$admin),503);echo "PASS employee message settings admin-only, read defaults, staging writes blocked.\n";

rejected(fn()=>$writeRouter->dispatch('GET','/api/website-orders/configuration'),401);
rejected(fn()=>$writeRouter->dispatch('GET','/api/website-orders/public/status',['mobileNumber'=>'0000000000']),403);
rejected(fn()=>$writeRouter->dispatch('POST','/api/website-orders/public'),403);
$checkout=new OMT\WebsiteCheckout($s,new DateTimeImmutable('2026-12-15T09:00:00+05:30'));
$area=['name'=>'Fixture','id'=>'fixture','lat'=>20,'lng'=>70,'radius'=>500,'feePaise'=>1000,'minimumPaise'=>100,'freeAbovePaise'=>20000];
$window=['lead'=>0,'meal'=>'Lunch','open'=>'08:00','cutoff'=>'10:00','from'=>'12:00','by'=>'13:00','capacity'=>3];
$config=['version'=>0,'areas'=>[$area],'windows'=>[$window],'holidays'=>[]];
$writeRouter->dispatch('PUT','/api/website-orders/configuration',[],$config,$admin);
rejected(fn()=>$checkout->save($config,$id),409);
$s->put('websitemenus',['_id'=>$bill,'mealType'=>'Lunch','name'=>'Synthetic','price'=>75.25,'isAvailable'=>true]);
$gps=['lat'=>20,'lng'=>70,'accuracy'=>10,'timestamp'=>strtotime('2026-12-15T09:00:00+05:30')];
$body=['version'=>1,'area'=>'fixture','deliveryAddress'=>'Fixture address','gps'=>$gps,'orderDate'=>'2026-12-15',
    'items'=>[['menuItemId'=>$bill,'quantity'=>2,'mealType'=>'Lunch','price'=>0]],'totalAmount'=>0];
rejected(fn()=>$checkout->quote($body),403);
$s->put('websitesettings',['onlineOrdersEnabled'=>true],true);
(function()use($s,$body,$bill,$config,$id){
    $db=clone $s;
    $at=fn($time)=>new OMT\WebsiteCheckout($db,new DateTimeImmutable('2026-12-15T'.$time.'+05:30'));
    $slot=function($time)use($at){
        $c=$at($time);
        return $c->availability($c->settings(false)[1]['data'])['availability']['2026-12-15']['Lunch'];
    };
    foreach(['07:59:59'=>'early','08:00:00'=>'open','09:59:59'=>'open','10:00:00'=>'cutoff','10:00:01'=>'cutoff'] as $time=>$expected){
        check($slot($time)['state']===$expected);
        $cart=['gps'=>['timestamp'=>strtotime('2026-12-15T'.$time.'+05:30')]+$body['gps']]+$body;
        if ($expected==='open') check($at($time)->quote($cart)[0]===200);
        else rejected(fn()=>$at($time)->quote($cart),409);
    }
    $c=$at('09:00:00');
    $view=fn()=>$c->availability($c->settings(false)[1]['data'])['availability'];
    check($view()['2026-12-16']['Lunch']['state']==='unscheduled');
    $c->save(['version'=>1,'windows'=>[['open'=>'09:15']+$config['windows'][0],['lead'=>1]+$config['windows'][0]]]+$config,$id);
    check($slot('09:00:00')['state']==='early'&&$view()['2026-12-16']['Lunch']['state']==='open');
    $c->save(['version'=>2,'holidays'=>['2026-12-15']]+$config,$id);
    check($slot('09:00:00')['state']==='closed');
    rejected(fn()=>$c->quote(['version'=>3]+$body),400);
    $c->save(['version'=>3,'exceptions'=>[['meal'=>'Lunch','date'=>'2026-12-15','capacity'=>1]]]+$config,$id);
    $db->put('websiteorders',['orderStatus'=>'Confirmed','serviceDate'=>'2026-12-15','items'=>[['quantity'=>1,'mealType'=>'Lunch']]],true);
    check($slot('09:00:00')['state']==='sold');
    rejected(fn()=>$c->quote(['version'=>4]+$body),400);
    echo "PASS public server slots, exact opening and cutoff, tomorrow policy, holiday, admin change and sold out.\n";
})();
check($checkout->quote($body)[1]['data']['totalPaise']===16050);
check($checkout->quote(['gps'=>['lat'=>21]+$gps]+$body)[0]===200);
foreach ([['area'=>'other'],['gps'=>null],['gps'=>array_replace($gps,['lat'=>91])],['orderDate'=>'2026-12-17'],
    ['items'=>[array_replace($body['items'][0],['quantity'=>4])]]] as $bad) rejected(fn()=>$checkout->quote($bad+$body),400);
rejected(fn()=>$checkout->quote(['orderDate'=>'2026-12-16']+$body),409);
check(!$s->all('websiteorders')&&!$checkout->settings(false)[1]['data']['accepting']);
echo "PASS quote prices, GPS, dates, capacity, switch, admin configuration and closed checkout.\n";

$expense=$s->put('businessexpenses',['status'=>'active','revision'=>1],true);
$path='/api/expenses/'.$expense['_id'].'/receipts';
$png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';
rejected(fn()=>$writeRouter->dispatch('POST',$path,[],['content'=>$png,'revision'=>1]),401);
rejected(fn()=>$writeRouter->dispatch('POST',$path,[],['content'=>base64_encode('<script>'),'revision'=>1],$admin),400);
$meta=$writeRouter->dispatch('POST',$path,[],['content'=>$png,'revision'=>1],$admin)[1]['data'];
rejected(fn()=>$writeRouter->dispatch('GET',$path.'/'.$meta['id']),401);
check($writeRouter->dispatch('GET',$path.'/'.$meta['id'],[],[],$admin)[1]['data']['content']===$png);
echo "PASS restricted supplier receipt upload and readback.\n";

$now=new DateTimeImmutable('2026-12-15T09:00:00+05:30');
$secret=str_repeat('synthetic-website-key',2);
$opts=$writeSettings+['websiteCheckout'=>['adminPhone'=>'919000000001','accountId'=>'fixture','webhookSecret'=>$secret],
    'META_APP_SECRET'=>'synthetic-meta-secret','WHATSAPP_PHONE_NUMBER_ID'=>'123'];
$engine=new OMT\WebsiteFulfillment($s,$opts,$now);
$checkout->save(['version'=>1,'areas'=>[['freeAbovePaise'=>null]+$area],'windows'=>[['lead'=>1]+$window],'holidays'=>[]],$id);
$s->put('websitemenus',['_id'=>$bill,'mealType'=>'Lunch','name'=>'Meal','price'=>120,'isAvailable'=>true]);
$s->put('websitemenus',['_id'=>$other,'mealType'=>'Both','name'=>'Extra','itemKind'=>'extra','price'=>10,'isAvailable'=>true]);
$cart=['version'=>2,'customerName'=>'Fixture','consent'=>true,'orderDate'=>'2026-12-16','items'=>[$body['items'][0],['menuItemId'=>$other]+$body['items'][0]]]+$body;
$quote=$checkout->quote($cart)[1]['data'];
check($quote['quantity']===2&&$quote['totalPaise']===27000);
$cart['digest']=$quote['digest'];
$guest=['verifiedUntil'=>$now->getTimestamp()+300,'phone'=>'919000000002'];
$key=bin2hex(random_bytes(16));
rejected(fn()=>$engine->reserve($cart,[],$key),403);
rejected(fn()=>$engine->reserve(['deliveryAddress'=>'Another address']+$cart,$guest,$key),409);
$order=$engine->reserve($cart,$guest,$key);
$oid=$order['_id'];
check($engine->reserve($cart,$guest,$key)===$order);
// A second request while the gateway is binding cannot create another payment.
rejected(fn()=>$engine->reserve($cart,$guest,bin2hex(random_bytes(16))),409);
rejected(fn()=>$engine->reserve($cart,['phone'=>'919000000003']+$guest,bin2hex(random_bytes(16))),400);
rejected(fn()=>$engine->transition($oid,'Delivered','admin'),409);
$gateway=['id'=>'order_mock','receipt'=>$oid,'currency'=>'INR','amount'=>27000,'notes'=>['purpose'=>'website-order']];
rejected(fn()=>$engine->bind($oid,['notes'=>['purpose'=>'wallet']]+$gateway),409);
$engine->bind($oid,$gateway);
$retry=['items'=>array_reverse($cart['items']),'gps'=>['lat'=>20.00001]+$cart['gps']]+$cart;
$retry['digest']=$checkout->quote($retry,$guest['phone'])[1]['data']['digest'];
$reused=$engine->reserve($retry,$guest,bin2hex(random_bytes(16)));
check($reused['_id']===$oid&&$reused['gatewayOrder']==='order_mock'&&$reused['expires']===$order['expires']);
check(count($s->all('websiteorders'))===1);
$distinct=clone $s;
$single=['items'=>[['quantity'=>1]+$cart['items'][0]]]+$cart;
$single['digest']=(new OMT\WebsiteCheckout($distinct,$now))->quote($single)[1]['data']['digest'];
$separate=(new OMT\WebsiteFulfillment($distinct,$opts,$now))->reserve($single,$guest,bin2hex(random_bytes(16)));
check($separate['_id']!==$oid&&count($distinct->all('websiteorders'))===2);
$expired=clone $s;
$later=$now->modify('+10 minutes');
$fresh=['gps'=>['timestamp'=>$later->getTimestamp()]+$cart['gps']]+$cart;
$next=(new OMT\WebsiteFulfillment($expired,$opts,$later))->reserve($fresh,['verifiedUntil'=>$later->getTimestamp()+60]+$guest,bin2hex(random_bytes(16)));
check($next['_id']!==$oid);
$payment=['id'=>'pay_mock','order_id'=>'order_mock','amount'=>27000,'currency'=>'INR','status'=>'captured','captured'=>true,'fee'=>637,'tax'=>97];
$capture=function($engine,$changes=[],$type='payment.captured')use($now,$secret,$payment){
    $raw=json_encode(['account_id'=>'fixture','created_at'=>$now->getTimestamp(),'event'=>$type,'payload'=>['payment'=>['entity'=>$changes+$payment]]]);
    return $engine->webhook($raw,['x-razorpay-signature'=>hash_hmac('sha256',$raw,$secret)]);
};
rejected(fn()=>$engine->webhook('{}',[]),401);
rejected(fn()=>$engine->webhook('{}',['x-razorpay-signature'=>str_repeat('0',64)]),401);
rejected(fn()=>$capture($engine,['captured'=>false]),409);
rejected(fn()=>$capture($engine,['status'=>'authorized']),409);
$shared=clone $s;
$sharedGateway=['accountId'=>'fixture','environment'=>'live'];
$sharedEngine=new OMT\WebsiteFulfillment($shared,['razorpayWallet'=>$sharedGateway]+$opts,$now);
$shared->put('wallettopups',['gateway'=>'razorpay','gatewayEnvironment'=>'live','gatewayAccountId'=>'fixture',
    'gatewayOrderId'=>'order_wallet','gatewayPaymentId'=>'pay_wallet','amountPaise'=>27000]);
$shared->put('razorpaybilllinks',['account'=>'fixture','environment'=>'live','orderId'=>'order_bill','linkId'=>'plink_bill','amount'=>30000]);
$shared->put('payments',['gatewayPaymentId'=>'pay_bill','gatewayLinkId'=>'plink_bill','amount'=>270]);
$shared->put('wallettopups',['gateway'=>'razorpay','gatewayEnvironment'=>'test','gatewayAccountId'=>'fixture',
    'gatewayOrderId'=>'order_test','gatewayPaymentId'=>'pay_test','amountPaise'=>27000]);
$beforeShared=[$shared->records,$shared->events];
$otherRefund=function($kind,$status,$account='fixture')use($secret,$sharedEngine,$now){
    $raw=json_encode(['account_id'=>$account,'created_at'=>$now->getTimestamp(),'event'=>'refund.'.$status,
        'payload'=>['refund'=>['entity'=>['payment_id'=>'pay_'.$kind,'id'=>'rfnd_example','status'=>$status,'amount'=>1000,'currency'=>'INR']]]]);
    return $sharedEngine->webhook($raw,['x-razorpay-signature'=>hash_hmac('sha256',$raw,$secret)]);
};
foreach(['wallet','bill'] as $kind) {
    for($i=0;$i<2;$i++) {
        check($capture($sharedEngine,['id'=>'pay_'.$kind,'order_id'=>'order_'.$kind])[0]===204);
        foreach(['created','processed','failed'] as $status) check($otherRefund($kind,$status)[0]===204);
    }
}
foreach(['unknown','test'] as $kind) {
    rejected(fn()=>$capture($sharedEngine,['id'=>'pay_'.$kind,'order_id'=>'order_'.$kind]),409);
    rejected(fn()=>$otherRefund($kind,'processed'),409);
}
rejected(fn()=>$capture($sharedEngine,['id'=>'pay_wallet','order_id'=>'order_wallet','amount'=>1]),409);
rejected(fn()=>$otherRefund('bill','processed','different'),403);
check($beforeShared===[$shared->records,$shared->events]);
echo "PASS signed shared-merchant capture and refund isolation without writes.\n";
$mismatch=clone $s;
check($capture(new OMT\WebsiteFulfillment($mismatch,$opts,$now),['amount'=>100])[1]['data']['review']);
check(isset($mismatch->get('websiteorders',$oid)['captureExceptions']['pay_mock'])&&!$mismatch->events);
$capture($engine,['status'=>'failed','captured'=>false],'payment.failed');
check($s->get('websiteorders',$oid)['paymentStatus']==='Attempt failed');
check(!$s->events);
// Keep three individually captured website orders live in the same isolated store.
(function()use($s,$opts,$admin,$capture,$oid,$now){
    $db=clone $s;
    $today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $api=new OMT\Router($db,$opts);
    $hook=new OMT\Webhook($db,$opts);
    $engine=new OMT\WebsiteFulfillment($db,$opts,$now);
    $read=fn($id)=>$db->get('websiteorders',$id);
    $base=$read($oid);
    foreach ([1,2,3] as $n) {
        $id=$ids[$n]=bin2hex(random_bytes(12));
        $token=bin2hex(random_bytes(32));
        $tracks[$id]=$id.'.'.$token;
        $db->put('websiteorders',['_id'=>$id,'gatewayOrder'=>'order_'.$n,'customerName'=>'Guest '.$n,
            'mobileNumber'=>'91900000001'.$n,'serviceDate'=>$today,'trackingHash'=>hash('sha256',$token),
            'trackingExpires'=>time()+600]+$base);
        $capture($engine,['order_id'=>'order_'.$n,'id'=>'pay_'.$n]);
        $p=$db->events["web:$id:admin"];
        check($p['to']==='919000000001'&&$p['components'][0]['parameters'][0]['text']===$id);
        foreach ([1,2] as $i) $buttons[$id][$i]=$p['components'][$i]['parameters'][0]['payload'];
        $o=$read($id);
        $o['notices']['admin']=['status'=>'accepted','messageId'=>'wamid.'.$id];
        $db->put('websiteorders',$o);
    }
    [1=>$a,2=>$b,3=>$c]=$ids;
    $click=function($id,$action,$event,$override=[])use($buttons,$hook,$opts){
        $m=$override+['id'=>$event,'timestamp'=>time(),'from'=>'919000000001','type'=>'button',
            'context'=>['id'=>'wamid.'.$id],'button'=>['payload'=>$buttons[$id][$action]]];
        $value=['metadata'=>['phone_number_id'=>'123'],'messages'=>[$m]];
        $body=['object'=>'whatsapp_business_account','entry'=>[['changes'=>[['value'=>$value]]]]];
        $raw=json_encode($body);
        $hook->authenticate($raw,'sha256='.hash_hmac('sha256',$raw,$opts['META_APP_SECRET']));
        check($hook->receive($body)[0]===200);
    };
    $put=fn($id,$state)=>$api->dispatch('PUT','/api/website-orders/'.$id,[],['orderStatus'=>$state],$admin);
    $track=fn($id)=>$api->dispatch('POST','/api/website-orders/public/status',[],['tracking'=>$tracks[$id]])[1]['data'];
    $initial=$db->records['websiteorders'];
    $db->events=[];
    foreach ([['from'=>'919000000011'],['context'=>[]],['context'=>['id'=>'wamid.'.$b]],
        ['button'=>['payload'=>$buttons[$b][1]]],['button'=>['text'=>$buttons[$a][1]]],
        ['button'=>['payload'=>'qa-130-no-action-1']],['button'=>['text'=>'Out for Delivery']],
        ['timestamp'=>time()-1800]] as $i=>$bad) $click($a,1,'bad'.$i,$bad);
    check(!$db->events&&$initial===$db->records['websiteorders']);
    $click($a,2,'early');
    check($read($a)['orderStatus']==='Confirmed'&&str_contains(end($db->events)['message'],'No change'));
    $click($a,1,'dispatch');
    check($track($a)['orderStatus']==='Out for Delivery'&&$initial[$b]===$read($b)&&$initial[$c]===$read($c));
    $saved=$db->events;
    $click($a,2,'early');
    $click($a,1,'dispatch');
    check($db->events===$saved&&$read($a)['orderStatus']==='Out for Delivery');
    $click($a,1,'again');
    rejected(fn()=>$put($b,'Delivered'),409);
    $put($b,'Out for Delivery');
    $click($a,2,'done',['type'=>'interactive','interactive'=>['button_reply'=>['id'=>$buttons[$a][2]]]]);
    $click($a,2,'done-again');
    check($track($b)['orderStatus']==='Out for Delivery'&&$initial[$c]===$read($c));
    $put($b,'Delivered');
    rejected(fn()=>$put($b,'Delivered'),409);
    $click($c,1,'third');
    $put($c,'Delivered');
    $customers=$replies=0;
    foreach ($db->events as $p) {
        $id=$p['documentId'];
        $o=$read($id);
        if ($p['kind']==='website-action-reply') {
            check($engine->replyEligible($p)&&$p['to']==='919000000001'&&str_contains($p['message'],$id));
            $replies++;
            continue;
        }
        check($engine->eligible($p)&&$p['to']===$o['mobileNumber']&&$p['languageCode']==='en_GB');
        check($p['templateName']===($p['notice']==='out'?'om_tiffin_out_for_delivery':'om_tiffin_delivered'));
        check(array_column($p['components'][0]['parameters'],'text')===[$o['customerName'],$o['quote']['meal'],$today]);
        $customers++;
    }
    check($customers===6&&$replies===6);
    foreach ($ids as $id) {
        $o=$api->dispatch('GET','/api/website-orders/'.$id,[],[],$admin)[1]['data'];
        check($o['orderStatus']==='Delivered'&&$track($id)['orderStatus']==='Delivered');
        check(abs(time()-strtotime($o['deliveredAt']))<10&&end($o['history'])['at']===$o['deliveredAt']);
        check(isset($db->events["web:$id:out"],$db->events["web:$id:delivered"]));
    }
    require_once dirname(__DIR__).'/outbox.php';
    $opts['migration']+=['workersEnabled'=>true,'externalMessagesEnabled'=>true];
    $calls=[];
    $worker=new OMT\OutboxWorker($db,$opts,function($p)use(&$calls,$a,$b,$c){
        $key=$p['documentId'].':'.($p['notice']??'reply');
        $calls[$key]=($calls[$key]??0)+1;
        if ($key==="$a:delivered"&&$calls[$key]===1) return ['status'=>'failed','httpStatus'=>429];
        if ($key==="$b:delivered") return ['status'=>'failed','httpStatus'=>400];
        if ($key==="$c:delivered") throw new RuntimeException('Ambiguous network result');
        return ['status'=>'accepted','messageId'=>'mock-'.$key];
    });
    $keys=array_keys($db->events);
    $results=$worker->runApproved($keys);
    check($results["web:$a:delivered"]==='retry_pending'&&$results["web:$b:delivered"]==='failed');
    check($results["web:$c:delivered"]==='unknown'&&$results["web:$a:out"]==='accepted');
    check($worker->runApproved($keys)["web:$a:delivered"]==='accepted');
    check(array_unique(array_values($worker->runApproved($keys)))===['not-claimed']);
    check($calls["$a:delivered"]===2&&$calls["$b:delivered"]===1&&$calls["$c:delivered"]===1);
    echo "PASS isolated worker acceptance, throttling retry, terminal failure and ambiguous outcome without resend.\n";
    echo "PASS three concurrent website orders, signed replies, replay, strict transitions, isolated targets, admin and guest tracking.\n";
})();
$late=clone $s;
check($capture(new OMT\WebsiteFulfillment($late,$opts,$now->modify('+11 minutes')))[1]['data']['review']&&!$late->events);
$capture($engine);
check($capture($engine)[1]['data']['duplicate']&&count($s->events)===2);
$adminPayload=$s->events["web:$oid:admin"];
check(count($adminPayload['components'][0]['parameters'])===11&&$engine->eligible($adminPayload));
check(count($s->events["web:$oid:confirmed"]['components'][0]['parameters'])===8);
$read=fn()=>$s->get('websiteorders',$oid);
$paid=$read();
$paid['notices']['admin']=['status'=>'accepted','messageId'=>'wamid.fixture'];
$s->put('websiteorders',$paid);
$delivery=new OMT\Webhook($s,$opts);
foreach(['sent','delivered','read','read','failed','sent'] as $status) {
    $value=['metadata'=>['phone_number_id'=>'123'],'statuses'=>[['id'=>'wamid.fixture','status'=>$status]]];
    $delivery->receive(['object'=>'whatsapp_business_account','entry'=>[['changes'=>[['value'=>$value]]]]]);
}
check($read()['notices']['admin']['status']==='read');
$tomorrow=new OMT\WebsiteFulfillment($s,$opts,$now->modify('+1 day'));
$s->put('employees',['_id'=>$cid,'name'=>'Fixture','joiningDate'=>'2026-12-01']);
$tomorrow->assign($oid,['employee'=>$cid],'fixture');
check(count($tomorrow->assigned($cid)[1]['data'])===1&&!$tomorrow->assigned($id)[1]['data']);
rejected(fn()=>$writeRouter->dispatch('PUT','/api/website-orders/'.$oid.'/assignment'),401);
$reply=fn($i)=>$adminPayload['components'][$i]['parameters'][0]['payload'];
$tomorrow->button($guest['phone'],'wamid.fixture',$reply(2),'event0',$now->modify('+1 day')->getTimestamp());
$tomorrow->button('919000000001','wrong',$reply(2),'event1',$now->modify('+1 day')->getTimestamp());
check($read()['orderStatus']==='Confirmed');
$tomorrow->button('919000000001','wamid.fixture',$reply(1),'event2',$now->modify('+1 day')->getTimestamp());
check($read()['orderStatus']==='Out for Delivery');
$tomorrow->button('919000000001','wamid.fixture',$reply(2),'event3',$now->modify('+1 day')->getTimestamp());
$tomorrow->button('919000000001','wamid.fixture',$reply(2),'event3',$now->modify('+1 day')->getTimestamp());
check($read()['orderStatus']==='Delivered'&&count($s->events)===6&&$s->events["web:$oid:delivered"]['templateName']==='om_tiffin_delivered');
rejected(fn()=>$writeRouter->dispatch('DELETE','/api/website-orders/'.$oid,[],[],$admin),409);
check(!$tomorrow->assigned($cid)[1]['data']);
$clean=new RouterMemoryStore();
$clean->put('websiteorders',$read());
$report=(new OMT\Expenses($clean))->report(['year'=>2026,'month'=>12])[1]['data'];
$days=array_column($report['daily'],null,'date');
check($days['2026-12-15']['paymentReceivedPaise']===27000&&$days['2026-12-15']['websiteRevenuePaise']===0);
check($days['2026-12-16']['websiteRevenuePaise']===27000&&$days['2026-12-16']['paymentReceivedPaise']===0);
check($report['summary']['websiteAdvanceChangePaise']===0&&$report['summary']['totalQty']===2&&$report['gatewayCosts'][0]['basePaise']===540);
echo "PASS synthetic prepaid capture, reservations, late review, template actions, replay and INR 270 across cycles.\n";

$gs=new RouterMemoryStore();
$gs->put('websitesettings',['onlineOrdersEnabled'=>true],true);
foreach($s->all('websitemenus') as $menu) $gs->put('websitemenus',$menu);
$gc=new OMT\WebsiteCheckout($gs,$now);
$gc->save(['ownerConfirmed'=>true,'pricing'=>'Fixture','refund'=>'Fixture','cancellation'=>'Fixture','version'=>0,'areas'=>[['freeAbovePaise'=>null]+$area],'windows'=>[['lead'=>1]+$window],'holidays'=>[]],$id);
$mock=$opts;
$mock['migration']=['writesEnabled'=>true,'workersEnabled'=>true,'externalMessagesEnabled'=>true];
$mock['JWT_SECRET']=str_repeat('x',40);
$mock['WHATSAPP_ACCESS_TOKEN']='synthetic';
$mock['razorpayWallet']=['keyId'=>'rzp_live_fixture','keySecret'=>'mock','accountId'=>'acc_fixture','webhookSecret'=>str_repeat('w',32),'environment'=>'live','liveVerified'=>true];
$mock['websiteCheckout']=['webhookSecret'=>str_repeat('s',32),'accountId'=>'acc_fixture','paymentVerified'=>true,'templatesVerified'=>true,'policiesApproved'=>true,'guestVerified'=>true,'launchApproved'=>true]+$mock['websiteCheckout'];
$gwallet=new OMT\Wallet($gs);
$gatewayCalls=0;
$mockGateway=new OMT\RazorpayWallet($gs,$gwallet,new OMT\WalletTopUps($gs,$gwallet,$mock),$mock,
    function($path,$data)use(&$gatewayCalls){$gatewayCalls++;check($path==='/orders'&&$data['amount']===27000);return ['id'=>'order_guest']+$data;});
$guestFlow=new OMT\WebsiteGuest($gs,$mock,$mockGateway,$gc,new OMT\WebsiteFulfillment($gs,$mock,$now));
$input=['mobileNumber'=>'9000000002','version'=>1]+$cart;
$input['digest']=$gc->quote($input)[1]['data']['digest'];
$issued=$guestFlow->request($input,'192.0.2.1')[1]['data'];
check($issued['expiresInSeconds']===600);
$challenge=$issued['challenge'];
rejected(fn()=>$guestFlow->request($input,'192.0.2.1'),429);
$code=current($gs->events)['components'][0]['parameters'][0]['text'];
$input['challenge']=$challenge;
$challengeId=substr($challenge,0,24);
$original=$gs->get('websitechallenges',$challengeId);
check(abs($original['expires']-time()-600)<5);
$gs->put('websitechallenges',['expires'=>time()]+$original);
rejected(fn()=>$guestFlow->start(['code'=>$code]+$input),403);
$gs->put('websitechallenges',$original);
for($i=0;$i<5;$i++) rejected(fn()=>$guestFlow->start(['code'=>'000000']+$input),403);
rejected(fn()=>$guestFlow->start(['code'=>$code]+$input),403);
check(!$gs->all('websiteorders')&&$gatewayCalls===0);
$gs->put('websitechallenges',['times'=>array_fill(0,4,time()-61)]+$original);
rejected(fn()=>$guestFlow->request($input,'192.0.2.1'),429);
$gs->put('websitechallenges',$original);
$sourceId=substr(hash_hmac('sha256','website-guest:source'.hash_hmac('sha256','website-guest:192.0.2.1',$mock['JWT_SECRET']),$mock['JWT_SECRET']),0,24);
$sourceRow=$gs->get('websitechallenges',$sourceId);
$gs->put('websitechallenges',['times'=>array_fill(0,12,time()-61)]+$sourceRow);
rejected(fn()=>$guestFlow->request(['mobileNumber'=>'9000000003']+$input,'192.0.2.1'),429);
$gs->put('websitechallenges',$sourceRow);
rejected(fn()=>$guestFlow->start(['code'=>'000000']+$input),403);
$session=$guestFlow->start(['code'=>$code]+$input)[1]['data'];
rejected(fn()=>$guestFlow->start(['code'=>$code]+$input),403);
check($session['amount']===27000&&count($gs->all('websiteorders'))===1);
$gs->put('websitechallenges',['times'=>[time()-61]]+$gs->get('websitechallenges',$challengeId));
$again=$guestFlow->request($input,'192.0.2.1')[1]['data']['challenge'];
$otp=end($gs->events);
check($otp['languageCode']==='en_GB'&&$otp['templateName']==='om_tiffin_customer_otp');
$second=$guestFlow->start(['code'=>$otp['components'][0]['parameters'][0]['text'],'challenge'=>$again]+$input)[1]['data'];
check($second['orderId']===$session['orderId']&&$gatewayCalls===1&&count($gs->all('websiteorders'))===1);
foreach([$session,$second] as $tab)check($guestFlow->track($tab,false,true)[1]['data']['orderId']===$session['orderId']);
$beforeChange=$gs->get('websitemenus',$bill);
$gs->put('websitemenus',['isAvailable'=>false]+$beforeChange);
rejected(fn()=>$guestFlow->track($session,false,true),403);
$gs->put('websitemenus',['price'=>150]+$beforeChange);
rejected(fn()=>$guestFlow->track($session,false,true),409);
$gs->put('websitemenus',$beforeChange);
check($gatewayCalls===1&&count($gs->all('websiteorders'))===1);
check(!isset($guestFlow->options(false)[1]['data']['checks']));
check(!in_array(false,$guestFlow->options(true)[1]['data']['checks'],true));
foreach(['guestVerified','templatesVerified','paymentVerified','policiesApproved','launchApproved','webhookSecret','accountId','adminPhone'] as $required) {
    $missing=$mock;
    unset($missing['websiteCheckout'][$required]);
    $closed=new OMT\WebsiteGuest($gs,$missing,$mockGateway,$gc,new OMT\WebsiteFulfillment($gs,$missing,$now));
    check(!$closed->ready()&&!$closed->options(false)[1]['data']['accepting']);
}
echo "PASS pending payment reuse, expiry, separate cart, OTP limits, template delivery and fail-closed prerequisites.\n";
$gs->put('websitesettings',['onlineOrdersEnabled'=>false]+$gs->all('websitesettings')[0]);
rejected(fn()=>$guestFlow->request($input,'192.0.2.1'),403);
rejected(fn()=>$guestFlow->track(['tracking'=>$session['tracking'].'x']),403);
rejected(fn()=>$guestFlow->track($session,true),409);
$track=$guestFlow->track($session)[1]['data'];
check(!isset($track['gps'])&&!isset($track['mobileNumber'])&&$track['paymentStatus']==='Pending');
check(!$gs->all('wallettransactions')&&!$gs->all('customeraccounts'));
echo "PASS mock guest OTP cooldown, one-use verification, price, payment binding, OFF tracking isolation and unpaid PDF rejection.\n";

rejected(fn()=>$writeRouter->dispatch('PUT','/api/website-settings',[],['onlineOrdersEnabled'=>true],$admin),409);
$menuInput=['name'=>'Synthetic','mealType'=>'Lunch','price'=>12.34,'minQty'=>2,'maxQty'=>3,'validFrom'=>'2026-12-15','validUntil'=>'2026-12-15'];
$created=$writeRouter->dispatch('POST','/api/website-menu',[],$menuInput,$admin)[1]['data'];
check($created['revision']===1);
$menuPath='/api/website-menu/'.$created['_id'];
rejected(fn()=>$writeRouter->dispatch('PUT',$menuPath,[],$menuInput,$admin),409);
rejected(fn()=>$writeRouter->dispatch('POST','/api/website-menu',[],['minQty'=>4]+$menuInput,$admin),400);
$terms=['version'=>2,'ownerConfirmed'=>true,'pricing'=>'Final','cancellation'=>'Fixture A','refund'=>'Fixture B']+$config;
$blocked=['date'=>'2026-12-15','meal'=>'Lunch','capacity'=>0];
rejected(fn()=>$checkout->save(['refund'=>'']+$terms,$id),400);
$state=$writeRouter->dispatch('PUT','/api/website-orders/configuration',[],['exceptions'=>[$blocked]]+$terms,$admin)[1]['data'];
check(!$state['accepting']&&$state['checks']['Owner confirmation and policies']&&str_contains($checkout->policy(),'Fixture B'));
$line=['menuItemId'=>$created['_id'],'quantity'=>2,'mealType'=>'Lunch'];
rejected(fn()=>$checkout->quote(['version'=>3,'items'=>[$line]]+$body),400);
$checkout->save(['version'=>3,'exceptions'=>[],'areas'=>[['active'=>false]+$area]]+$terms,$id);
check(!$checkout->settings(false)[1]['data']['configured']&&!$checkout->settings(false)[1]['data']['areas']);
$checkout->save(['version'=>4]+$terms,$id);
$probe=['version'=>5,'items'=>[$line]]+$body;
check($checkout->quote($probe)[1]['data']['subtotalPaise']===2468);
foreach ([[['quantity'=>1]+$line],[$line,$line]] as $bad) rejected(fn()=>$checkout->quote(['items'=>$bad]+$probe),400);
echo "PASS owner settings, policies, stale revisions, switch lock, meal closures, inactive areas and quantity limits.",PHP_EOL;

$refundStore=clone $clean;
$reviews=new OMT\WebsiteFulfillment($refundStore,$opts,$now);
$decision=function($action,$amount=5000)use($reviews,$refundStore,$oid,$id){
    return $reviews->review($oid,['action'=>$action,'reason'=>'Fixture reason','amountPaise'=>$amount,
        'revision'=>count($refundStore->get('websiteorders',$oid)['history'])],$id)[1]['data'];
};
rejected(fn()=>$decision('Cancel'),409);
rejected(fn()=>$decision('Request',27001),400);
check($decision('Request')['refundStatus']==='Requested'&&$decision('Reject')['refundStatus']==='Rejected');
$decision('Request');
check($decision('Approve')['refundStatus']==='Approved');
$eventRefund=function($status,$amount=5000,$key='rfnd_fixture')use($reviews,$secret,$now){
    $raw=json_encode(['account_id'=>'fixture','event'=>'refund.'.$status,'created_at'=>$now->modify('+2 days')->getTimestamp(),
        'payload'=>['refund'=>['entity'=>['id'=>$key,'payment_id'=>'pay_mock','status'=>$status,'currency'=>'INR','amount'=>$amount]]]]);
    return $reviews->webhook($raw,['x-razorpay-signature'=>hash_hmac('sha256',$raw,$secret)]);
};
$eventRefund('created');
check($refundStore->get('websiteorders',$oid)['refundStatus']==='Pending');
$eventRefund('processed');
check($eventRefund('processed')[1]['data']['duplicate']&&$eventRefund('created')[1]['data']['duplicate']);
rejected(fn()=>$eventRefund('processed',23000,'rfnd_more'),409);
$net=(new OMT\Expenses($refundStore))->report(['year'=>2026,'month'=>12])[1]['data']['summary'];
check($net['websiteRefundPaise']===5000&&$net['websiteRevenuePaise']===22000&&$net['websiteReceiptsPaise']===27000&&$net['cashOutflowPaise']===5000);
$eventRefund('processed',22000,'rfnd_more');
check($refundStore->get('websiteorders',$oid)['refundStatus']==='Refunded'&&$refundStore->get('websiteorders',$oid)['orderStatus']==='Delivered');
echo "PASS audited refund decisions, signed partial and full refunds, replay, net earnings and gross cash.",PHP_EOL;

$plain=new RouterMemoryStore();
$plain->put('websitesettings',['onlineOrdersEnabled'=>true]);
$plain->put('websitemenus',['_id'=>$bill,'name'=>'Fixture','mealType'=>'Both','price'=>70,'isAvailable'=>true]);
$simple=new OMT\WebsiteCheckout($plain,$now);
$businessArea=array_diff_key($area,array_flip(['lat','lng','radius']));
$slots=[$window,['lead'=>1]+$window,['meal'=>'Dinner']+$window,['meal'=>'Dinner','lead'=>1]+$window];
$simple->save(['areas'=>[$businessArea],'windows'=>$slots]+$config,$id);
foreach(['Lunch','Dinner'] as $meal){
    $request=['items'=>[['mealType'=>$meal]+$body['items'][0]]]+$body;
    foreach(['2026-12-15','2026-12-16'] as $day) check($simple->quote(['orderDate'=>$day]+$request)[0]===200);
    foreach(['07:59','10:00'] as $hour) {
        $clock=new DateTimeImmutable('2026-12-15T'.$hour.':00+05:30');
        rejected(fn()=>(new OMT\WebsiteCheckout($plain,$clock))->quote(['gps'=>['timestamp'=>$clock->getTimestamp()]+$gps]+$request),409);
    }
}
$simple->save(['version'=>1,'areas'=>[]]+$config,$id);
check(!$simple->settings(true)[1]['data']['config']['areas']&&$plain->all('websiteorderconfig')[0]['areas'][0]['archived']);
$settingsPath='/api/website-orders/configuration';
$fixture=new RouterMemoryStore();
$fixture->put('admins',$s->get('admins',$id));
$ordersRouter=new OMT\Router($fixture,['migration'=>['writesEnabled'=>true]]+$settings);
$full=['version'=>0,'windows'=>$slots,'holidays'=>['2026-12-24'],'exceptions'=>[$blocked],
    'areas'=>[['feePaise'=>0]+$businessArea],'ownerConfirmed'=>false]+$terms;
$savedSettings=$ordersRouter->dispatch('PUT',$settingsPath,[],$full,$admin)[1]['data'];
check(!$savedSettings['enabled']&&!$savedSettings['accepting']);
foreach (['windows','areas','exceptions','holidays','pricing','refund','cancellation','ownerConfirmed'] as $field) {
    check($savedSettings['config'][$field]==($field==='areas'?[['active'=>true]+$full['areas'][0]]:$full[$field]));
}
$blank=['version'=>1,'areas'=>[],'windows'=>[],'holidays'=>[],'exceptions'=>[],'pricing'=>'','refund'=>'','cancellation'=>'','ownerConfirmed'=>false];
rejected(fn()=>$ordersRouter->dispatch('PUT',$settingsPath,[],$blank,$admin),400);
$partial=['version'=>1]+$full;
unset($partial['refund']);
rejected(fn()=>$ordersRouter->dispatch('PUT',$settingsPath,[],$partial,$admin),400);
check(count($fixture->all('websiteorderconfigaudit'))===1);
check((new OMT\Router($fixture,$settings))->dispatch('GET',$settingsPath,[],[],$admin)[1]['data']===$savedSettings);
echo "PASS verified order settings read-back and blank/partial write protection.",PHP_EOL;
echo "PASS area names only, required GPS, both meals, both days, opening and cutoff enforcement and archival.",PHP_EOL;

$recoveryStore=new RouterMemoryStore();
$recoveryRouter=new OMT\Router($recoveryStore,['migration'=>['writesEnabled'=>true]]+$settings);
$recoveryStore->put('admins',['_id'=>$id,'name'=>'Fixture']);
$recoveryStore->put('tiffins',['_id'=>$cid,'customerName'=>'Fixture']);
$endpoint='/api/legal-recovery';
rejected(fn()=>$recoveryRouter->dispatch('GET',$endpoint),401);
rejected(fn()=>$recoveryRouter->dispatch('GET',$endpoint,[],[],$customer),401);
$sample=['customer'=>$cid,'month'=>10,'year'=>2026,'cycle'=>1,'totalAmount'=>200,'paidAmount'=>30,'pendingAmount'=>170,'status'=>'Partial'];
foreach([$bill,$other,$cid] as $ref)$recoveryStore->put('bills',['_id'=>$ref,'invoiceNo'=>$ref,'carriedForward'=>$ref===$cid]+$sample);
$recoveryStore->records['bills'][$bill]['dueDate']='2020-01-01';
$people=$recoveryRouter->dispatch('GET',$endpoint,[],[],$admin)[1]['data']['customers'];
check(count($people)===1&&count($people[0]['bills'])===2&&$people[0]['bills'][0]['days']>30&&$people[0]['bills'][1]['days']===null);
$change=fn($input)=>$recoveryRouter->dispatch('POST',$endpoint,[],$input,$admin)[1]['data'];
$input=['action'=>'draft','customer'=>$cid,'ids'=>[$bill,$other],'days'=>7,'language'=>'gu'];
$before=$recoveryStore->all('bills');
$draft=$change($input);
check($draft['amount']===34000&&$recoveryStore->all('bills')===$before);
rejected(fn()=>$change($input),409);
$verify=['id'=>$draft['_id'],'revision'=>1,'action'=>'verify'];
check($change($verify)['status']==='Draft');
rejected(fn()=>$change(['action'=>'send']+$verify),403);
$recoveryStore->records['bills'][$bill]=['status'=>'Paid','paidAmount'=>200,'pendingAmount'=>0]+$recoveryStore->records['bills'][$bill];
rejected(fn()=>$change($verify),409);
check($change(['action'=>'cancel']+$verify)['status']==='Cancelled Draft');
check(!$recoveryStore->events);
$extraInput=['name'=>'Additional side','recommended'=>true,'itemKind'=>'extra','photo'=>'/menu/item.jpg']+$menuInput;
$extraItem=$writeRouter->dispatch('POST','/api/website-menu',[],$extraInput,$admin)[1]['data'];
check($extraItem['recommended']===true);
$extraPath='/api/website-menu/'.$extraItem['_id'];
$updated=$writeRouter->dispatch('PUT',$extraPath,[],['revision'=>1,'photo'=>'/menu/replaced.webp']+$extraInput,$admin)[1]['data'];
check($updated['photo']==='/menu/replaced.webp');
check($writeRouter->dispatch('PUT',$extraPath,[],['revision'=>2,'photo'=>'']+$extraInput,$admin)[1]['data']['photo']==='');
rejected(fn()=>$writeRouter->dispatch('POST','/api/website-menu',[],['photo'=>'data:image/jpeg;base64,PHNjcmlwdD4=']+$extraInput,$admin),400);
echo "PASS recovery drafts, access, carry exclusion, stale balances, send block, extra recommendations and photos.",PHP_EOL;
$newSide=['name'=>'Side','category'=>'Extras','servingQty'=>1,'unit'=>'Piece','mealType'=>'Both','price'=>8,'itemKind'=>'extra'];
$batch=$writeRouter->dispatch('POST','/api/website-menu',[],['items'=>[$newSide]],$admin)[1]['data'];
$sideId=array_key_first($batch);
$sideRoute='/api/website-menu/'.$sideId;
check($s->get('websitemenus',$sideId)['category']==='Extras');
rejected(fn()=>$writeRouter->dispatch('POST','/api/website-menu',[],['name'=>' SIDE ']+$newSide,$admin),409);
rejected(fn()=>$writeRouter->dispatch('DELETE',$sideRoute,[],['revision'=>1]),401);
rejected(fn()=>$writeRouter->dispatch('DELETE',$sideRoute,[],['revision'=>0],$admin),409);
$writeRouter->dispatch('PUT',$sideRoute,[],['revision'=>1,'active'=>false]+$newSide,$admin);
$visible=fn()=>array_column($writeRouter->dispatch('GET','/api/website-menu/public')[1]['data'],'_id');
check(!in_array($sideId,$visible(),true));
$writeRouter->dispatch('DELETE',$sideRoute,[],['revision'=>2],$admin);
check(!$s->get('websitemenus',$sideId));
$history=$s->all('websiteorders');
check($writeRouter->dispatch('DELETE','/api/website-menu/'.$bill,[],['revision'=>0],$admin)[1]['data']['archived']);
check($history===$s->all('websiteorders') && !in_array($bill,$visible(),true) && !$s->get('websitemenus',$bill)['active']);
echo "PASS menu batch, duplicate, visibility, stale delete and historical order preservation.",PHP_EOL;

foreach(['/assets','/sample','/issue','/preview'] as $route){
    $method=$route==='/assets'?'GET':'POST';
    rejected(fn()=>$recoveryRouter->dispatch($method,$endpoint.$route,[],[],$customer),401);
}
$assets=$recoveryRouter->dispatch('GET',$endpoint.'/assets',[],[],$admin)[1]['data'];
check($assets['revision']===0&&$assets['sources']['signature']==='none');
$assetRequest=fn($body)=>$recoveryRouter->dispatch('POST',$endpoint.'/assets',[],$body,$admin);
rejected(fn()=>$assetRequest(['revision'=>0,'sources'=>['signature'=>'invoice','stamp'=>'none']]),409);
$assetRequest(['revision'=>0,'sources'=>['signature'=>'none','stamp'=>'none']]);
check(count($recoveryStore->all('recoveryassetaudit'))===1&&!$recoveryStore->all('documentdesigns'));
$sampleRequest=fn($body)=>$recoveryRouter->dispatch('POST',$endpoint.'/sample',[],$body,$admin);
foreach(['gu','hi','en'] as $language){
    rejected(fn()=>$sampleRequest(['language'=>$language,'to'=>'919000000000']),400);
    rejected(fn()=>$sampleRequest(['language'=>$language]),403);
    rejected(fn()=>$sampleRequest(['language'=>$language]),403);
}
rejected(fn()=>$recoveryRouter->dispatch('POST',$endpoint.'/preview',[],['sample'=>true,'language'=>'fr'],$admin),400);
rejected(fn()=>$recoveryRouter->dispatch('POST',$endpoint.'/issue',[],['confirm'=>true,'id'=>$draft['_id'],'legalReview'=>true],$admin),403);
check(!$recoveryStore->all('recoverypdfs')&&!$recoveryStore->events&&!isset($draft['number']));
echo "PASS private assets, missing invoice source, audit, blocked sample overrides and duplicate attempts, language and issuance gates.",PHP_EOL;

rejected(fn()=>$recoveryRouter->dispatch('GET',$endpoint.'/templates/hi',[],[],$customer),401);
rejected(fn()=>$recoveryRouter->dispatch('GET',$endpoint.'/templates/fr',[],[],$admin),400);
$notices=new OMT\RecoveryDocuments($recoveryStore,new OMT\LegalRecovery($recoveryStore));
foreach(['gu'=>['1174597102103674','om_payment_recovery_notice_gujarati'],
         'hi'=>['1044579791288716','_om_payment_recovery_notice_hindi'],
         'en'=>['2339404223502508','om_payment_recovery_notice_english']] as $lang=>[$templateId,$templateName]){
    $template=['id'=>$templateId,'name'=>$templateName,'language'=>'en_US','status'=>'APPROVED',
        'category'=>'UTILITY','parameter_format'=>'POSITIONAL','components'=>[
            ['type'=>'HEADER','format'=>'DOCUMENT'],['type'=>'BODY','text'=>'Wrong body'],['type'=>'FOOTER','text'=>'OM TIFFIN SERVICE']]];
    $read=fn($row)=>$notices->templateStatus($lang,fn($name)=>['data'=>[$row]])[1]['data'];
    $info=$read($template);
    check($info['status']==='Approved'&&!$info['matches']&&!$info['sendEnabled']&&$info['locale']==='en_US');
    check($info['expected']===($lang==='en'?'en_US':$lang));
    check($read(['id'=>'0']+$template)['status']==='Not Found');
    check($read(['status'=>'PENDING']+$template)['status']==='In Review');
    check($notices->templateStatus($lang,fn()=>null)[1]['data']['status']==='Unverified');
    $template['language']=$info['expected'];
    $template['components'][1]['text']=explode("\n\nOM TIFFIN SERVICE",(new ReflectionClass($notices))->getConstant('MESSAGES')[$lang])[0];
    check($read($template)['matches']&&!$read($template)['sendEnabled']);
    $template['language']='en_US';
    check($read($template)['matches']===($lang==='en'));
}
check(!$recoveryStore->events);
echo "PASS provider identity, language, body, status and no dispatch.",PHP_EOL;

// Website checkout uses synthetic provider responses. Never send or settle money here.
(function() {
    $s=new RouterMemoryStore();
    $a=str_repeat('a',24);$b=str_repeat('b',24);$ref=str_repeat('c',24);
    $cfg=['JWT_SECRET'=>'synthetic-admin-secret-key','CUSTOMER_JWT_SECRET'=>'synthetic-customer-secret-key','migration'=>['writesEnabled'=>true],
        'websiteCheckout'=>['accountId'=>'acc_fixture'],'razorpayWallet'=>['accountId'=>'acc_fixture','environment'=>'live',
        'keyId'=>'rzp_live_fixture','keySecret'=>'mock','webhookSecret'=>str_repeat('s',32)]];
    $router=new OMT\Router($s,$cfg);
    foreach ([$a,$b] as $i=>$id) {
        $s->put('customeraccounts',['_id'=>$id,'customer'=>$id,'loginEnabled'=>true,'isFirstLogin'=>false]);
        $s->put('tiffins',['_id'=>$id,'phone'=>'900000000'.$i]);
        $tokens[] = OMT\signToken(['id'=>$id,'type'=>'customer'],$cfg['CUSTOMER_JWT_SECRET'],3600);
    }
    [$first,$second]=$tokens;
    $path='/customer-portal/website-orders';
    rejected(fn()=>$router->dispatch('GET','/website-orders/offers',[],[],$first),401);
    rejected(fn()=>$router->dispatch('GET','/website-orders/'.$ref.'/receipt',[],[],$second),401);
    rejected(fn()=>$router->dispatch('GET',$path),401);
    $router->dispatch('PUT',$path.'/addresses',[],['version'=>0,'addresses'=>['Sample address']],$first);
    check($router->dispatch('GET',$path,[],[],$second)[1]['data']['book']['addresses']===[]);
    $tracking=str_repeat('f',64);
    $q=['meal'=>'Lunch','areaName'=>'Sector 2','subtotalPaise'=>10000,'feePaise'=>3000,'totalPaise'=>13000,
        'items'=>[['id'=>$a,'quantity'=>1,'unitPaise'=>10000,'linePaise'=>10000,'name'=>'Sample tiffin']]];
    $payment=['id'=>'pay_example','amount'=>13000,'order_id'=>'order_sample','currency'=>'INR','status'=>'captured','captured'=>true,
        'fee'=>306,'tax'=>46,'created_at'=>time(),'at'=>gmdate(DATE_ATOM)];
    $o=['_id'=>$ref,'channel'=>'web-prepaid','paymentStatus'=>'Paid','orderStatus'=>'Confirmed','capture'=>$payment,
        'quote'=>$q,'gatewayOrder'=>'order_sample','mobileNumber'=>'919000000000','customerName'=>'Sample','serviceDate'=>'2026-12-21',
        'consent'=>true,'trackingHash'=>hash('sha256',$tracking),'trackingExpires'=>time()+60,'items'=>$q['items']];
    $s->put('websiteorders',$o);
    $proof=['tracking'=>$ref.'.'.$tracking];
    rejected(fn()=>$router->dispatch('POST',$path.'/link',[],$proof,$second),403);
    rejected(fn()=>$router->dispatch('POST',$path.'/link',[],['tracking'=>'invalid'],$first),403);
    $router->dispatch('POST',$path.'/link',[],$proof,$first);
    check(count($router->dispatch('GET',$path,[],[],$first)[1]['data']['orders'])===1);
    check(!$router->dispatch('GET',$path,[],[],$second)[1]['data']['orders']);
    rejected(fn()=>$router->dispatch('GET',$path.'/'.$ref.'/receipt',[],[],$second),404);
    $s->put('websitereceipts',['_id'=>$ref,'content'=>base64_encode('fixture'),'sha256'=>hash('sha256','fixture')]);
    check($router->dispatch('GET',$path.'/'.$ref.'/receipt',[],[],$first)[0]===200);
    $w=new OMT\Wallet($s);
    $gateway=new OMT\RazorpayWallet($s,$w,new OMT\WalletTopUps($s,$w,$cfg),$cfg,
        fn($url,$body)=>$url==='/payments/pay_example'?$payment:['items'=>[],'count'=>0]);
    rejected(fn()=>$router->dispatch('POST','/website-orders/list'),401);
    rejected(fn()=>$router->dispatch('POST','/website-orders/list',[],[],$first),401);
    $online=new OMT\OnlinePayments($s,$cfg);
    $online->sync($gateway,$a);
    check(count($s->all(OMT\OnlinePayments::PAYMENTS))===1);
    OMT\OnlinePayments::website($s,$cfg,$o,$payment);
    $report=$online->report(['purpose'=>'website','search'=>$ref]);
    check(count($report['transactions'])===1&&$report['summary']['websitePaise']===13000&&$report['summary']['billPaise']===0);
    $row=$report['transactions'][0];
    check($row['feeExcludingTaxPaise']===260&&$row['taxPaise']===46&&$row['expectedNetPaise']===12694&&$row['settlementStatus']==='pending');
    check($online->report(['basis'=>'settlement'])['total']===0);
    echo "PASS website backfill, duplicate capture, fees, pending settlement, ownership, address isolation and receipt authorization.\n";
    $now=new DateTimeImmutable('2026-12-21 12:00:00 Asia/Kolkata');
    $offers=new OMT\WebsiteOffers($s,$now);
    $base=$offers->admin()[1]['data'];
    check(!array_filter(array_intersect_key($base['policy'],array_flip(['wallet','coupons','cashback','combine']))));
    $p=['wallet'=>true,'coupons'=>true,'cashback'=>true]+$base['policy'];
    $offers->manage(['action'=>'policy','revision'=>0,'policy'=>$p],$a);
    $coupon=['code'=>'sample','name'=>'Sample','active'=>true,'type'=>'percent','value'=>10,'start'=>'2026-12-20T00:00','end'=>'2026-12-22T00:00','uses'=>1];
    $offers->manage(['action'=>'save','revision'=>1,'coupon'=>$coupon],$a);
    rejected(fn()=>$offers->manage(['action'=>'save','revision'=>2,'coupon'=>$coupon],$a),409);
    $request=['_member'=>$a,'coupon'=>'Sample'];
    $quote=$offers->price($q,$request,null);
    check($quote['totalPaise']===12000&&$quote['promotion']['earn']===450);
    rejected(fn()=>$offers->price($q,['redeem'=>true]+$request,null),409);
    $order=['_id'=>str_repeat('d',24),'member'=>$a,'quote'=>$quote,'expires'=>$now->getTimestamp()+500,'orderStatus'=>'Pending','paymentStatus'=>'Pending']+$o;
    unset($order['capture']);
    $s->put('websiteorders',$order);$offers->record($order);
    rejected(fn()=>$offers->price($q,['_member'=>$b]+$request,null),409);
    $order['paymentStatus']='Attempt failed';$s->put('websiteorders',$order);$offers->record($order);
    check($offers->price($q,$request,null)['totalPaise']===12000);
    $order['capture']=['amount'=>12000];$order['paymentStatus']='Paid';$order['orderStatus']='Confirmed';
    $s->put('websiteorders',$order);$offers->record($order);
    check($offers->wallet($a)['pending']===450);
    $order['orderStatus']='Delivered';$order['deliveredAt']=$now->format(DATE_ATOM);
    $s->put('websiteorders',$order);$offers->record($order);$offers->record($order);
    check($offers->wallet($a)['available']===450&&$offers->wallet($b)['available']===0);
    $use=['_member'=>$a,'redeem'=>true];
    $next=$offers->price($q,$use,null);
    check($next['totalPaise']===12550&&$next['promotion']['earn']===478);
    $hold=['_id'=>str_repeat('e',24),'quote'=>$next,'orderStatus'=>'Pending','paymentStatus'=>'Pending']+$order;
    unset($hold['capture'],$hold['deliveredAt']);
    $s->put('websiteorders',$hold);$offers->record($hold);
    rejected(fn()=>$offers->price($q,$use,null),409);
    check((new OMT\WebsiteOffers($s,$now->modify('+11 minutes')))->wallet($a)['available']===450);
    check((new OMT\WebsiteOffers($s,$now->modify('+10 days')))->wallet($a)['expired']===450);
    $hold['orderStatus']='Confirmed';$hold['paymentStatus']='Paid';$hold['capture']=['amount'=>12550];
    $s->put('websiteorders',$hold);$offers->record($hold);
    $order['refundedPaise']=6000;$offers->record($order);
    check($offers->wallet($a)['outstanding']===225);
    $order['refundedPaise']=12000;$offers->record($order);
    check($offers->wallet($a)['outstanding']===450);
    $hold['orderStatus']='Cancelled';$s->put('websiteorders',$hold);$offers->record($hold);
    check($offers->wallet($a)['outstanding']===0&&$offers->wallet($a)['available']===0);
    check(!$s->all('wallets')&&!$s->events);
    echo "PASS coupon contention, failed and expired holds, delivery credit, redemption, reversal and cancellation.\n";
})();

(function(){
$s=new RouterMemoryStore();
$today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$s->put('websitemenus',['_id'=>'d','photo'=>'/menu/dinner.webp']);
for($i=1;$i<=27;$i++){
 $state=['Delivered','Confirmed','Out for Delivery'][($i-1)%3];
 $s->put('websiteorders',['_id'=>sprintf('%024d',$i),'channel'=>'web-prepaid','orderStatus'=>$state,'paymentStatus'=>'Paid','customerName'=>($i>=25?'Sample ':'Fixture ').$i,'ownerTest'=>$i===1,
 'createdAt'=>sprintf('2026-12-21T12:00:%02dZ',$i),'serviceDate'=>$today,'quote'=>['meal'=>'Dinner','from'=>'19:00','by'=>'19:30','areaName'=>'Sector 2','totalPaise'=>13000,'feePaise'=>3000],
 'deliveryAddress'=>'Example address','gps'=>['lat'=>0,'lng'=>0],'capture'=>['id'=>'pay_sample'.$i,'amount'=>13000],'history'=>[],'trackingHash'=>'PRIVATE','actions'=>['PRIVATE'],
 'items'=>[['id'=>'d','name'=>'Regular Dinner Tiffin','quantity'=>1,'unitPaise'=>10000,'linePaise'=>10000]],
 'notices'=>['confirmed'=>['status'=>'Delivered','id'=>'PRIVATE'],'admin'=>['status'=>'Read']]+($state==='Confirmed'?[]:['out'=>['status'=>'Sent']])]);
}
$c=new OMT\Catalog($s);

$page=fn($q)=>$c->orderPage($q)[1]['data'];
$r=$page(['page'=>2]);
check($r['total']===26&&count($r['orders'])===12&&$r['counts']['Delivered']===8&&$r['revenue']===104000);
check(!str_contains(json_encode($r),'PRIVATE')&&$r['photos']['d']==='/menu/dinner.webp');
check($page(['page'=>10])['page']===3&&$page(['archived'=>true])['total']===1);
check($page(['search'=>'sample','filter'=>'Delivered','date'=>$today,'area'=>'Sector 2','meal'=>'Dinner','payment'=>'Paid'])['total']===1);
check(!$page(['meal'=>'Lunch'])['total']&&!$s->events);
echo "PASS order pages, counts, filters, redaction and owner isolation.\n";
})();

(function(){
    $s=new RouterMemoryStore();
    $now=new DateTimeImmutable('2026-12-21 10:00 Asia/Kolkata');
    $offers=new OMT\WebsiteOffers($s,$now);
    $a=str_repeat('a',24);$b=str_repeat('b',24);
    foreach([$a,$b] as $n=>$id)$s->put('tiffins',['_id'=>$id,'phone'=>'900000000'.$n]);
    $save=fn($body)=>$offers->manage($body+['revision'=>$offers->admin()[1]['data']['revision']],$b)[1]['data'];
    $toggle=fn($enabled)=>$save(['action'=>'wallet','enabled'=>$enabled]);
    $q=['meal'=>'Dinner','subtotalPaise'=>10000,'feePaise'=>3000,'totalPaise'=>13000,'items'=>[['id'=>'menu','linePaise'=>10000]]];
    $member=['_member'=>$a];
    check(!$offers->enabled()&&$offers->price($q,$member,null)===$q);
    $policy=$toggle(true)['policy'];
    check($policy['cashback']&&!$policy['special']&&!$policy['coupons']&&!$policy['combine']);
    rejected(fn()=>$offers->manage(['action'=>'wallet','revision'=>0,'enabled'=>false],$b),409);
    $quote=$offers->price($q,$member,null);
    check($quote['promotion']['earn']===500&&$quote['promotion']['days']===10);
    $o=['_id'=>'one','member'=>$a,'channel'=>'web-prepaid','paymentStatus'=>'Paid','orderStatus'=>'Confirmed','capture'=>['amount'=>13000],'quote'=>$quote];
    $s->put('websiteorders',$o);$offers->record($o);
    check($offers->wallet($a)['pending']===500&&$offers->wallet($a)['available']===0);
    $toggle(false);
    $o['deliveredAt']=$now->format(DATE_ATOM);$o['orderStatus']='Delivered';
    $s->put('websiteorders',$o);$offers->record($o);$offers->record($o);
    $off=(new OMT\WebsiteOffers($s,$now))->wallet($a);
    check(!$off['enabled']&&$off['available']===500&&$off['next']==='2026-12-31'&&$off['earned']===500);
    check($offers->price($q,$member,null)===$q&&$offers->wallet($b)['available']===0);
    rejected(fn()=>$offers->price($q,$member+['redeem'=>true],null),409);
    $historical=['_id'=>'old','quote'=>$q]+$o;
    $offers->record($historical);
    $on=$toggle(true);
    check(array_column($on['walletHistory'],'enabled')===[true,false,true]&&$on['walletHistory'][0]['actor']===$b);
    $offers->record($historical);
    check($offers->wallet($a)['history']===$off['history']);
    $offers->adjust(['amount'=>2500,'member'=>$a,'reason'=>'Fixture'],$b);
    $r=$offers->price($q,$member+['redeem'=>true],null);
    check($r['promotion']['redeemed']===2000&&$r['totalPaise']===11000&&$r['promotion']['earn']===400);
    $save(['action'=>'policy','policy'=>['special'=>true]+$policy]);
    $special=$offers->price($q,$member,null)['promotion'];
    check($special['earn']===1000&&$special['days']===5);
    $save(['action'=>'policy','policy'=>['coupons'=>true]+$policy]);
    $v=['name'=>'Isolated','customers'=>$a,'active'=>true,'start'=>'2026-12-20T00:00','end'=>'2026-12-22T00:00','value'=>1500,'minimum'=>10000];
    $row=$save(['action'=>'save','coupon'=>$v])['coupons'][0];
    $use=['coupon'=>$row['code']]+$member;
    check(strlen($row['code'])===12&&$offers->price($q,$use,null)['totalPaise']===11500);
    rejected(fn()=>$offers->price($q,['coupon'=>$row['code']],null),409);
    rejected(fn()=>$offers->price($q,['_member'=>$b]+$use,null),409);
    rejected(fn()=>$offers->price(['subtotalPaise'=>9999]+$q,$use,null),409);
    rejected(fn()=>(new OMT\WebsiteOffers($s,$now->modify('+1 day')))->price($q,$use,null),409);
    $edit=fn($changes)=>$save(['action'=>'save','id'=>$row['id'],'coupon'=>$changes+$row]);
    $edit(['type'=>'percent','value'=>20,'cap'=>500]);
    check($offers->price($q,$use,null)['totalPaise']===12500);
    $edit(['type'=>'delivery']);
    check($offers->price($q,$use,null)['totalPaise']===10000);
    $edit(['active'=>false]);
    rejected(fn()=>$offers->price($q,$use,null),409);
    $toggle(false);
    check((new OMT\WebsiteOffers($s,$now->modify('+10 days')))->wallet($a)['expired']===3000);
    $toggle(true);
    check(!(new OMT\WebsiteOffers($s,$now->modify('+10 days')))->wallet($a)['available']);
    check(!$s->all('wallets')&&!$s->events);
    echo "PASS website rewards switch, audit, confirmed delivery, history, expiry, customer isolation, redemption cap and coupon rules.\n";
})();

(function() use ($writeSettings) {
    $store = new RouterMemoryStore();
    $credentials = ['email'=>'fixture@example.invalid','password'=>'test'];
    $store->put('admins', ['name'=>'Synthetic','email'=>$credentials['email'],'password'=>password_hash('test', PASSWORD_BCRYPT)], true);
    foreach (['Z','B','C','D','E','I'] as $i=>$name) {
        $ids[$name] = $store->put('tiffins', [
            'customerName'=>$name, 'status'=>$name==='I'?'Inactive':'Active',
            'createdAt'=>"2026-01-0".($i+1), 'barcode'=>'OMT-90000'.($i+1), 'phone'=>'9999999999'
        ], true)['_id'];
    }
    $history = $store->put('dailyentries', ['customer'=>$ids['C'],'lunchQty'=>2], true);
    $login = fn($r) => $r->dispatch('POST','/api/admin/login',[],$credentials)[1]['token'];
    $router = new OMT\Router($store,$writeSettings);
    $token = $login($router);
    $expect = function($names) use (&$router,&$token) {
        $rows = $router->dispatch('GET','/api/tiffins',['dailyEntry'=>'1'],[],$token)[1]['data'];
        check(implode('',array_column($rows,'customerName')) === $names);
        check(count(array_unique(array_column($rows,'_id'))) === count($rows));
    };
    $edit = fn($name,$data) => $router->dispatch('PUT','/api/tiffins/'.$ids[$name],[],$data,$token);
    $expect('ZBCDE');
    check(!$store->all('dailyentryorder'));
    $edit('C',['status'=>'Inactive']);
    $expect('ZBDE');
    $edit('C',['status'=>'Active']);
    $expect('ZBDEC');
    $router->dispatch('POST','/api/tiffins',[],['customerName'=>'F','phone'=>'9999999998','address'=>'Test'],$token);
    $expect('ZBDECF');
    $edit('B',['status'=>'Active','address'=>'Changed']);
    $expect('ZBDECF');
    $edit('I',['status'=>'Active']);
    $edit('C',['status'=>'Inactive']);
    $edit('C',['status'=>'Active']);
    $expect('ZBDEFIC');
    $edit('D',['status'=>'Inactive']);
    $store->put('tiffins',['customerName'=>'Missing','status'=>'Active'],true);
    $before=$store->records;
    $labels=$router->dispatch('GET','/api/barcodes/customers/active',['existingOnly'=>'1'],[],$token)[1]['items'];
    check(count($labels)===6 && $before===$store->records);
    check(implode('',array_map(fn($l)=>$l['customer']['customerName'],$labels))==='ZBEFIC');
    rejected(fn()=>$router->dispatch('GET','/api/special-orders'),401);
    rejected(fn()=>$router->dispatch('GET','/api/announcements/templates'),401);
    foreach (['campaign-preview','campaign-confirm','campaign-audience'] as $path)
        rejected(fn()=>$router->dispatch('POST','/api/announcements/'.$path),401);
    rejected(fn()=>$router->dispatch('GET','/api/whatsapp-inbox',['directory'=>1]),401);
    foreach ($labels as $label) {
        $found=$router->dispatch('GET','/api/barcodes/lookup/'.$label['barcode'],[],[],$token)[1]['customer'];
        check($found['_id']===$label['customer']['_id'] && $found['status']==='Active');
    }
    $restored = new RouterMemoryStore();
    $restored->records=json_decode(json_encode($store->records),true);
    unset($token);
    $router=new OMT\Router($restored,$writeSettings);
    $token=$login($router);
    $expect('ZBEFICMissing');
    check($restored->all('dailyentries')===[$history]);
    echo "PASS Daily Entry activation order, new session, unchanged history and assigned barcode lookup.\n";
})();
