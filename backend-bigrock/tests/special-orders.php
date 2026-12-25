<?php
declare(strict_types=1);
require __DIR__.'/announcements.php';
$s=new AnnouncementStore();
$orders=new OMT\SpecialOrders($s);
$save=fn($action,$order=[],$extra=[])=>$orders->save(['action'=>$action,'id'=>$order['_id']??null,'revision'=>$order['revision']??null,
    'requestId'=>bin2hex(random_bytes(12)),...$extra],'admin')[1]['data'];
$details=['name'=>'Example','mobile'=>'9000000001','address'=>'Sample','validUntil'=>'2099-10-10','eventAt'=>'2099-10-10T13:00',
    'items'=>[['quantity'=>100,'unit'=>'box','rate'=>100,'description'=>'Meals']],'discount'=>5,'discountType'=>'percent','delivery'=>500];
$q=$save('quote',[],compact('details'));
check($q['details']['total']===1000000 && !$q['paymentStatus'],'Quote calculation');
denied(fn()=>$save('convert',$q),409);
$q=$save('edit',$q,compact('details'));
$q=$save('sent',$q);
$q=$save('accept',$q);
$pay=fn($o,$amount,$ref)=>$save('payment',$o,['payment'=>['method'=>'UPI','verified'=>true,'date'=>'2026-01-01T10:00','amount'=>$amount,'reference'=>$ref]]);
$q=$pay($q,3000,'advance');
$invoice=$save('convert',$q);
denied(fn()=>$save('convert',$q),409);
denied(fn()=>$save('convert',$invoice),409);
check($invoice['quotation']===$q['quotation'] && $invoice['received']===300000 && $invoice['due']===700000,'Advance once');
$invoice=$pay($invoice,2000,'second');
check($invoice['paymentStatus']==='Partially Paid' && $invoice['due']===500000,'Part payment');
denied(fn()=>$pay($invoice,100,'second'),409);
denied(fn()=>$pay($invoice,5001,'excess'),409);
denied(fn()=>$pay($invoice,-1,'negative'),400);
$invoice=$pay($invoice,5000,'final');
check($invoice['paymentStatus']==='Fully Paid' && $invoice['due']===0 && count(array_unique(array_column($invoice['payments'],'receipt')))===3,'Final payment');
$days=[];
foreach (['2026-01-01',(new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d')] as $date)
    $days[$date]=['specialRevenuePaise'=>0,'specialReceiptsPaise'=>0,'paymentReceivedPaise'=>0];
$orders->addToDays($days);
check(array_sum(array_column($days,'specialRevenuePaise'))===1000000 && array_sum(array_column($days,'paymentReceivedPaise'))===1000000,'Revenue and collections');
denied(fn()=>$save('bill',[],['details'=>$details]),409);
$details['event']='Different event';
$bill=$save('bill',[],compact('details'));
denied(fn()=>$save('bill',[],['details'=>$details]),409);
check($save('cancel',$bill,['reason'=>'Event cancelled'])['paymentStatus']==='Cancelled','Unpaid cancellation');
check(!array_intersect(array_keys($s->data),['tiffins','bills','payments','dailyentries','wallettransactions'])&&!$s->events,'Storage isolation');
$def=['name'=>'om_tiffin_quotation','status'=>'APPROVED','language'=>'en_GB','category'=>'UTILITY','components'=>[['type'=>'HEADER','format'=>'DOCUMENT'],['type'=>'BODY','text'=>'Your requested quote {{1}} is attached.']]];
OMT\SpecialOrders::verifyTemplate($def,$def['name'],1,true);
foreach ([['category'=>'MARKETING'],['status'=>'PENDING'],['components'=>[]]] as $override)
    denied(fn()=>OMT\SpecialOrders::verifyTemplate($override+$def,$def['name'],1,true),409);
echo "PASS quotation lifecycle, advance, conversion, immutable receipts, partial/excess/duplicate controls, revenue and collection separation, Utility approval guard.\n";

$menu=['description'=>'Lunch','quantity'=>100,'unit'=>'tiffin','rate'=>100,'meal'=>'Lunch','pricing'=>'package',
    'included'=>array_map(fn($name,$quantity)=>compact('quantity')+['description'=>$name,'unit'=>'portion'],['Roti','Sabji','Dal','Rice'],[6,2,1,1])];
$extra=['description'=>'Extra roti','quantity'=>20,'unit'=>'piece','rate'=>8,'meal'=>'Lunch','pricing'=>'extra'];
$details=array_replace($details,['items'=>[$menu,$extra],'delivery'=>0,'discount'=>0]);
denied(fn()=>$save('quote',[],['details'=>$details]),400);
$details['menuConfirmed']=true;
$details['items'][0]['included'][0]['rate']=8;
denied(fn()=>$save('quote',[],['details'=>$details]),400);
unset($details['items'][0]['included'][0]['rate']);
$before=$days;
$q=$save('quote',[],compact('details'));
check($q['details']['total']===1016000 && !$q['paymentStatus'],'Package contents free');
$q=$save('accept',$save('sent',$q));
$zero=array_map(fn()=>['specialRevenuePaise'=>0,'specialReceiptsPaise'=>0,'paymentReceivedPaise'=>0],$days);
$check=$zero;$orders->addToDays($check);
check($check===$before,'Accepted quote has no accounting effect');
$q=$pay($q,3000,'advance2');
$check=$zero;$orders->addToDays($check);
check(array_sum(array_column($check,'specialRevenuePaise'))===1000000 && array_sum(array_column($check,'specialReceiptsPaise'))===1300000,'Advance only');
$i=$save('convert',$q);
check($i['details']===$q['details'] && $i['due']===716000 && $i['payments']===$q['payments'],'Conversion preserves menu and payment');
$check=$zero;$orders->addToDays($check);
check(array_sum(array_column($check,'specialRevenuePaise'))===2016000 && array_sum(array_column($check,'specialReceiptsPaise'))===1300000,'Conversion recognizes once');
echo "PASS menu and extra pricing, conversion and accounting isolation.\n";

$s->put('admins',['_id'=>'admin','name'=>'Fixture Admin','email'=>'not-shown@example.invalid'],true);
$example=$save('quote',[],['details'=>array_replace($details,['name'=>'Archive fixture'])]);
$example=$save('reject',$example);
$visible=array_column($orders->list()[1]['data']['orders'],null,'_id')[$example['_id']];
check($visible['history'][0]['actorName']==='Fixture Admin','Resolve name from authorized admin data');
$original=$s->get('specialorders',$example['_id']);
$before=$s->all('specialorderdeliveries');
$s->put('specialorders',$original+['archivedAt'=>gmdate(DATE_ATOM)]);
check(!in_array($example['_id'],array_column($orders->list()[1]['data']['orders'],'_id'),true)
    && $s->get('specialorders',$example['_id'])['history']===$original['history']
    && $s->all('specialorderdeliveries')===$before,'Archived fixture is hidden without losing audit records');
