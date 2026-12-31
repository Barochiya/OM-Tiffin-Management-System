<?php
declare(strict_types=1);
// Settled bills are never sent, unclear amounts are reviewed, and the attachment is the server's own PDF.
// Synthetic records and an injected sender only.
require __DIR__.'/announcements.php';
require_once dirname(__DIR__).'/outbox.php';
final class BillDeliveryStore extends OMT\Store {
    public array $data=[],$events=[];
    public function __construct() {}
    public function all(string $c):array { return array_values($this->data[$c]??[]); }
    public function get(string $c,string $id):?array { return $this->data[$c][$id]??null; }
    public function put(string $c,array $d,bool $insert=false):array { $d['_id']??=bin2hex(random_bytes(12)); return $this->data[$c][$d['_id']]=$d; }
    public function prepareCollections(array $names):void {}
    public function transaction(callable $f):mixed {
        $old=[$this->data,$this->events];
        try { return $f($this); } catch(Throwable $e) { [$this->data,$this->events]=$old; throw $e; }
    }
    public function queue(string $key,array $payload):void { $this->events[$key]??=['status'=>'pending','payload'=>$payload]; }
    public function claimOutbox(string $key):?array {
        if (($this->events[$key]['status']??'')!=='pending') return null;
        $this->events[$key]['status']='processing';
        return ['id'=>$key,'event_key'=>$key,'payload'=>$this->events[$key]['payload']];
    }
    public function finishOutbox(array $event,array $n):void {
        $this->events[$event['id']]['status']=$n['status'];
        $p=$event['payload'];
        if (($p['documentType']??'')==='bill') {
            $bill=$this->get('bills',$p['documentId']);
            $bill['whatsappDelivery']=array_replace($bill['whatsappDelivery'],['status'=>$n['status']==='accepted'?'sent':$n['status'],'reason'=>$n['error']??'']);
            $this->put('bills',$bill);
        }
    }
}
$temporary=sys_get_temp_dir().DIRECTORY_SEPARATOR.'omt-bill-delivery-'.bin2hex(random_bytes(6));
mkdir($temporary);
$script=$temporary.'/render.php';
file_put_contents($script,'<?php $in=stream_get_contents(STDIN);file_put_contents(__DIR__."/last.json",$in);echo "%PDF-",hash("sha256",$in);');
$s=new BillDeliveryStore();
$documents=new OMT\Documents($s,new OMT\PdfRenderer(PHP_BINARY,$script));
$notifications=new OMT\DocumentNotifications($s,$documents,$temporary);
$calls=[];
$worker=new OMT\OutboxWorker($s,['migration'=>['workersEnabled'=>true,'externalMessagesEnabled'=>true]],function($payload)use(&$calls){$calls[]=$payload;return ['status'=>'accepted','messageId'=>'synthetic-'.count($calls)];});
$error=function(callable $f):string { try { $f(); } catch(OMT\HttpError $e) { return $e->getMessage(); } return ''; };
$n=0;
$make=function(array $bill,array $payments=[])use($s,&$n) {
    $n++;$customer=sprintf('%024x',$n);
    $s->put('tiffins',['_id'=>$customer,'customerName'=>'Sample '.$n,'phone'=>(string)(9000000000+$n),'whatsappConsent'=>true],true);
    $bill=$s->put('bills',$bill+['_id'=>sprintf('%024x',1000+$n),'customer'=>$customer,'invoiceNo'=>'SYN-'.$n,'year'=>2026,'month'=>12,'cycle'=>'2','totalAmount'=>500,'paidAmount'=>0,'pendingAmount'=>500,'status'=>'Pending'],true);
    foreach ($payments as $paise) $s->put('payments',['customer'=>$customer,'bill'=>$bill['_id'],'status'=>'Success','amount'=>$paise/100,'amountAppliedPaise'=>$paise],true);
    return $bill;
};
$settled=['paidAmount'=>500,'pendingAmount'=>0,'status'=>'Paid'];
$zero=OMT\BillDues::SETTLED;$review=OMT\BillDues::REVIEW;

// 1-3. Paid by payment, prepaid, and adjusted from the wallet.
foreach ([$make($settled,[50000]),$make($settled+['walletAppliedPaise'=>50000]),$make($settled+['walletAppliedPaise'=>20000],[30000]),$make(['pendingAmount'=>'0.00']+$settled,[50000])] as $bill) {
    $before=$bill;
    check($error(fn()=>$notifications->retry($bill['_id']))===$zero,'Settled bill refused');
    check($s->get('bills',$bill['_id'])===$before,'Bill itself is untouched');
    $skip=$s->get('billmessageskips',$bill['_id']);
    check($skip['reason']===$zero&&$skip['stage']==='before queueing','Reason recorded');
    $documents->bill($bill['_id']);
}
check(!$s->events&&!$calls,'Nothing queued for settled bills');

// 4-5. Partly paid and unpaid bills go out as before.
$partial=$make(['paidAmount'=>200,'pendingAmount'=>300,'status'=>'Partial'],[20000]);$unpaid=$make([]);
foreach ([[$partial,'300'],[$unpaid,'500']] as [$bill,$amount]) {
    $key=$notifications->retry($bill['_id'])[1]['data']['eventKey'];
    $payload=$s->events[$key]['payload'];
    check($payload['templateName']==='om_tiffin_bill'&&$payload['languageCode']==='en_GB'&&$payload['components'][0]['parameters'][2]['text']===$amount&&count($payload['components'][0]['parameters'])===4,'Same template');
    check(hash_file('sha256',$payload['attachment']['path'])===$payload['attachment']['sha256']&&json_decode(file_get_contents($temporary.'/last.json'),true)['data']['invoiceNo']===$bill['invoiceNo'],'Server PDF attached');
    // 7. A second click while queued, and a second delivery run, send nothing more.
    check($error(fn()=>$notifications->retry($bill['_id']))==='Skipped: notification already queued or awaiting confirmation.','Already queued');
    check($worker->runApproved([$key])[$key]==='accepted'&&$worker->runApproved([$key])[$key]==='not-claimed','Sent once');
    check($error(fn()=>$notifications->retry($bill['_id'],''))==='Skipped: this bill was just sent by another request. Refresh to send it again.','One confirmation sends once');
    foreach (['sent','delivered','read'] as $status) {
        $now=$s->get('bills',$bill['_id']);$now['whatsappDelivery']['status']=$status;$s->put('bills',$now);
        $seen=OMT\DocumentNotifications::sendKey($now);
        $again=$notifications->resend($bill['_id'],['sendKey'=>$seen])[1]['data']['eventKey'];
        check($again!==$seen&&$error(fn()=>$notifications->resend($bill['_id'],['sendKey'=>$seen]))!=='','A new confirmation sends again, a repeat of it does not');
        check($worker->runApproved([$again])[$again]==='accepted','Sent again');
    }
    check($s->get('billmessageskips',$bill['_id'])===null&&$s->get('bills',$bill['_id'])['whatsappDelivery']['status']==='sent'
        &&array_diff_key($s->get('bills',$bill['_id']),['whatsappDelivery'=>1])===$bill,'Stored bill unchanged');
}
check(count($calls)===8&&count($s->all('bills'))===6,'Two bills, one first message and three resends each');
// An attempt without confirmation can be sent again by an admin, never by the worker.
$unsure=$s->get('bills',$unpaid['_id']);$unsure['whatsappDelivery']=['status'=>'pending','failedAt'=>'2026-12-31T00:00:00.000Z']+$unsure['whatsappDelivery'];$s->put('bills',$unsure);
$key=$notifications->resend($unpaid['_id'],['sendKey'=>OMT\DocumentNotifications::sendKey($unsure)])[1]['data']['eventKey'];
check($worker->runApproved([$key])[$key]==='accepted','Unconfirmed attempt sent again');
array_splice($calls,2);
// A recorded refusal is returned, so the surrounding request transaction keeps the record.
$gone=$make($settled,[50000]);
$reply=$s->transaction(fn()=>$notifications->resend($gone['_id'],['sendKey'=>'']));
check($reply[0]===409&&$reply[1]['message']===$zero&&$s->get('billmessageskips',$gone['_id'])['reason']===$zero,'Skip record kept');

// 6. Paid after queueing, and paid in part after queueing.
$late=$make([]);$key=$notifications->retry($late['_id'])[1]['data']['eventKey'];
$s->put('payments',['customer'=>$late['customer'],'bill'=>$late['_id'],'status'=>'Success','amount'=>500,'amountAppliedPaise'=>50000],true);
$s->put('bills',$settled+$s->get('bills',$late['_id']));
check($worker->runApproved([$key])[$key]==='cancelled'&&$s->get('bills',$late['_id'])['whatsappDelivery']['reason']===$zero&&$s->get('billmessageskips',$late['_id'])['stage']==='before sending','Rechecked before sending');
$changed=$make([]);$key=$notifications->retry($changed['_id'])[1]['data']['eventKey'];
$s->put('payments',['customer'=>$changed['customer'],'bill'=>$changed['_id'],'status'=>'Success','amount'=>100,'amountAppliedPaise'=>10000],true);
$s->put('bills',['paidAmount'=>100,'pendingAmount'=>400,'status'=>'Partial']+$s->get('bills',$changed['_id']));
check($worker->runApproved([$key])[$key]==='cancelled'&&$s->get('billmessageskips',$changed['_id'])===null,'An outdated amount is not sent');
check($notifications->retry($changed['_id'])[1]['data']['queued'],'It can be sent again with the new amount');

// 8. Missing or contradictory amounts are neither zero nor sent.
foreach ([['pendingAmount'=>null],['pendingAmount'=>'abc'],['pendingAmount'=>0],['pendingAmount'=>-5],['totalAmount'=>null,'pendingAmount'=>0],['pendingAmount'=>0,'status'=>'Paid'],['status'=>'Paid']] as $bad) {
    $bill=$make($bad);
    check($error(fn()=>$notifications->retry($bill['_id']))===$review&&$s->get('billmessageskips',$bill['_id'])['reason']===$review,'Needs review');
}
check(count($calls)===2,'No unclear bill was sent');

// Bulk review: both cycles, month end, and one send per bill of the cycle.
foreach (['1','2'] as $cycle) {
    $b=new BillDeliveryStore();$s2=$s;$s=$b;
    $s->put('prices',['lunch'=>100],true);
    $entry=fn($customer,$day)=>$s->put('dailyentries',['date'=>$day.'T00:00:00.000Z','customer'=>$customer,'lunchQty'=>1],true);
    foreach (['open','missing'] as $k=>$name) $s->put('tiffins',['_id'=>sprintf('%024x',50+$k),'customerName'=>$name,'phone'=>(string)(9100000000+$k),'whatsappConsent'=>true],true);
    $first=sprintf('%024x',50);$second=sprintf('%024x',51);
    foreach (['2026-12-01','2026-12-15','2026-12-16','2026-12-31'] as $day) $entry($first,$day);
    $s->put('bills',['_id'=>sprintf('%024x',60),'customer'=>$second,'invoiceNo'=>'PAID','year'=>2026,'month'=>12,'cycle'=>$cycle,'totalAmount'=>100,'paidAmount'=>100,'pendingAmount'=>0,'status'=>'Paid'],true);
    $bulk=new OMT\DocumentNotifications($s,new OMT\Documents($s,new OMT\PdfRenderer(PHP_BINARY,$script)),$temporary);
    $period=['year'=>2026,'month'=>12,'cycle'=>$cycle];
    $view=$bulk->all($period+['prepareOnly'=>true])[1];
    $made=$s->first('bills',fn($x)=>$x['customer']===$first);
    check($made['totalAmount']==200&&count($made['dailyDetails'])===2,'Cycle '.$cycle.' covers its first and last day');
    check($view['completed']===1&&$view['skipped']===1&&$view['skippedCustomers'][0]['reason']===$zero&&$view['failed']===0,'Bulk review');
    check(count($s->all('bills'))===2&&!$s->events,'The settled bill is kept');
    $run=$bulk->all($period)[1];check($run['queued']===1&&count($s->events)===1,'Only the payable bill is queued');
    $made=$s->get('bills',$made['_id']);$made['whatsappDelivery']['status']='delivered';$s->put('bills',$made);
    $queued=$bulk->all($period+['prepareOnly'=>true])[1]['completedCustomers'][0];
    check($queued['sendKey']===OMT\DocumentNotifications::sendKey($made),'Review carries the latest send');
    $again=$bulk->all($period)[1];check($again['queued']===1&&$again['skipped']===1&&count($s->events)===2,'A repeated bulk run sends the unpaid bill again');
    check($error(fn()=>$bulk->resend($made['_id'],['sendKey'=>$queued['sendKey']]))!==''&&count($s->events)===2,'An older confirmation sends nothing');
    $during=$bulk->all($period)[1];check($during['queued']===0&&count($s->events)===2,'Nothing more while queued');
    check(count($s->all('bills'))===2&&array_diff_key($s->get('bills',$made['_id']),['whatsappDelivery'=>1])===array_diff_key($made,['whatsappDelivery'=>1]),'Same invoice');
    // Generate Bill reuses the stored invoice and only reports later meals.
    $billing=new OMT\Billing($s);$stored=$s->all('bills');
    $entry($first,$cycle==='1'?'2026-12-05':'2026-12-20');
    $reply=$billing->generate($period+['customer'=>$first,'reuse'=>true])[1];
    check($reply['reused']&&$reply['changedDays']===1&&$reply['data']['invoiceNo']===$made['invoiceNo']&&$reply['data']['totalAmount']==200&&$s->all('bills')===$stored,'Stored invoice reused');
    $s=$s2;
}

// The saved stamp and signature reach the bill; receipts keep their own payload.
$sent=fn()=>json_decode(file_get_contents($temporary.'/last.json'),true);
$s->put('documentdesigns',['key'=>'documents','bill'=>['signatureImage'=>'bill-signature'],'receipt'=>[]],true);
$documents->bill($unpaid['_id']);check($sent()['images']===['stamp'=>'','signature'=>'bill-signature'],'Bill signature kept without other assets');
$assets=$s->put('recoveryassets',['sources'=>['signature'=>'upload','stamp'=>'upload'],'uploads'=>['signature'=>'saved-signature','stamp'=>'saved-stamp']],true);
$documents->bill($unpaid['_id']);check($sent()['images']===['stamp'=>'saved-stamp','signature'=>'saved-signature'],'Original saved images');
$s->put('recoveryassets',['sources'=>['signature'=>'invoice','stamp'=>'none']]+$assets);
$documents->bill($unpaid['_id']);check($sent()['images']===['stamp'=>'','signature'=>'bill-signature'],'A disabled stamp stays off');
$payment=$s->all('payments')[0];$documents->receipt($payment['_id']);check(!isset($sent()['images'])&&$sent()['type']==='receipt','Receipts unchanged');
$receipt=$notifications->receipt(['paymentId'=>$payment['_id'],'renderPdf'=>true])[1]['data'];
check($s->events[$receipt['eventKey']]['payload']['templateName']==='om_tiffin_payment_receipt','A settled payment still gets its receipt');

foreach (glob($temporary.'/*') as $file) unlink($file);
rmdir($temporary);
echo "PASS settled bills skipped at queueing and sending, unclear amounts reviewed, partial and unpaid bills sent once per confirmation and resent on a new one, stored invoice reused, both cycles, saved stamp and signature. Synthetic only.\n";
