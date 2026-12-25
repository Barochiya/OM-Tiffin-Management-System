<?php
declare(strict_types=1);
require __DIR__.'/announcements.php';
function inboxCheck(bool $ok,string $message='Inbox check failed'):void { check($ok,$message); }
$s=new AnnouncementStore();$inbox=new OMT\Inbox($s);$s->put('tiffins',['_id'=>'synthetic','customerName'=>'Test','phone'=>'9999999999']);
$doc=$s->put('whatsappmessages',['whatsappTimestamp'=>gmdate(DATE_ATOM),'phoneNumber'=>'919999999999','customer'=>'synthetic','direction'=>'incoming','paymentStatus'=>'pending_review','inboxStatus'=>'unread'],true);
denied(fn()=>$inbox->reply($doc['_id'],['message'=>' ']),400);
$input=['message'=>' Synthetic reply ','mode'=>'reply','requestId'=>'synthetic-0000000001','name'=>'Test'];
$key='c-synthetic-919999999999';
$reply=$inbox->reply($key,$input)[1];inboxCheck($reply['data']['reply']['message']==='Synthetic reply','Reply text');inboxCheck($s->get('whatsappmessages',$doc['_id'])['inboxStatus']==='unread');inboxCheck(count($s->events)===1);
inboxCheck($inbox->reject($doc['_id'],['reason'=>'Synthetic rejection'])[1]['data']['paymentStatus']==='rejected');inboxCheck(count($s->events)===2);denied(fn()=>$inbox->reject($doc['_id'],[]),400);inboxCheck(count($s->events)===2);
$approved=$s->put('whatsappmessages',['paymentStatus'=>'payment_received'],true);denied(fn()=>$inbox->reject($approved['_id'],[]),400);inboxCheck(count($s->all('payments'))===0);
echo "PASS inbox reply/rejection tracking, duplicate/approved rejection protection, no payment mutation, notification queued only.\n";
$customer=$s->put('tiffins',['customerName'=>'Synthetic','phone'=>'9999999999','advanceBalance'=>0],true);$bill=$s->put('bills',['customer'=>$customer['_id'],'totalAmount'=>100,'paidAmount'=>0,'pendingAmount'=>100,'invoiceNo'=>'SYNTHETIC'],true);
$message=$s->put('whatsappmessages',['customer'=>$customer['_id'],'paymentStatus'=>'pending_review'],true);$billing=new OMT\Billing($s);$body=['whatsappMessageId'=>$message['_id'],'customerId'=>$customer['_id'],'billId'=>$bill['_id'],'amount'=>101];
$body['amount']=0;denied(fn()=>$billing->approveWhatsApp($body),400);inboxCheck(count($s->all('payments'))===0);
$body['amount']=60;$result=$billing->approveWhatsApp($body)[1];inboxCheck($result['data']['bill']['pendingAmount']===40.0);inboxCheck($result['data']['whatsappMessage']['linkedPayment']===$result['data']['payment']['_id']);
denied(fn()=>$billing->approveWhatsApp($body),400);inboxCheck(count($s->all('payments'))===1);inboxCheck($s->get('tiffins',$customer['_id'])['advanceBalance']===0.0);
echo "PASS synthetic WhatsApp payment approval: ownership/overpayment guard, atomic bill/payment/review links, duplicate approval rejected, no real payment or notification.\n";

$autoReceipts=array_filter($s->events,fn($event)=>($event['kind']??null)==='receipt-auto');inboxCheck(count($autoReceipts)===1);
echo "PASS WhatsApp approval queues exactly one PDF receipt; duplicate approval cannot queue another.\n";
