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
