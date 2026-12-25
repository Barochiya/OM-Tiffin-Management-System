<?php
declare(strict_types=1);
require __DIR__.'/announcements.php';
$s=new AnnouncementStore();
$a=new OMT\Announcements($s,str_repeat('s',64),$lookup);
foreach (['Lunch','Dinner','Both','Lunch','Dinner','Both'] as $i=>$meal) {
    $s->put('tiffins',['_id'=>'person'.$i,'customerName'=>'Person '.$i,'status'=>$i<3?'Active':'Inactive','phone'=>'900000000'.$i,'mealType'=>$meal,'whatsappConsent'=>true],true);
}
foreach (['lunch'=>2,'dinner'=>2,'both'=>3,'active'=>3,'all'=>6] as $mode=>$size)
    check($a->audienceCounts($mode)[1]['data']['eligibleRecipients']===$size,$mode);
$draft=['audience'=>'custom','selectedIds'=>['person4'],'templateType'=>'service','message'=>'Your requested delivery is scheduled for noon.'];
$confirmation=$a->preview($draft,'admin')[1]['data']['confirmation'];
denied(fn()=>$a->sendConfirmed(['selectedIds'=>['person1'],'confirmation'=>$confirmation]+$draft,'admin'),409);
$a->sendConfirmed($draft+compact('confirmation'),'admin');
check(count($s->events)===1 && reset($s->events)['to']==='919000000004','Only selected inactive customer');
denied(fn()=>$a->preview(['audience'=>'pending']+$draft,'admin'),409);
$period=['year'=>2026,'month'=>12,'cycle'=>'1'];
$s->put('prices',['lunch'=>100],true);
$s->put('dailyentries',['date'=>'2026-12-01T00:00:00.000Z','customer'=>'person4','lunchQty'=>2],true);
$old=$s->put('bills',['customer'=>'person3','month'=>10,'invoiceNo'=>'OLD','totalAmount'=>500,'paidAmount'=>0,'pendingAmount'=>500,'status'=>'Pending']+$period,true);
$notifications=new OMT\DocumentNotifications($s,new OMT\Documents($s));
$result=$notifications->all($period+['prepareOnly'=>true])[1];
check($result['completed']===2 && count($s->all('bills'))===2,'Inactive previous only and billable current');
$reminder=['audience'=>'pending','templateType'=>'reminder','selectedIds'=>['person3']];
$reminderView=$a->preview($reminder,'admin')[1]['data'];
$a->sendConfirmed($reminder+['confirmation'=>$reminderView['confirmation']],'admin');
check(end($s->events)['templateName']==='om_tiffin_payment_reminder' && end($s->events)['components'][0]['parameters'][1]['text']==='500.00','Use only approved reminder with own balance');
$before=$s->all('bills');$notifications->all($period+['prepareOnly'=>true]);
check($before===$s->all('bills'),'No regeneration');
$new=$s->put('bills',['customer'=>'person3','invoiceNo'=>'NEW','totalAmount'=>600,'paidAmount'=>100,'pendingAmount'=>500,
    'previousPendingBill'=>$old['_id'],'previousPendingAmount'=>500,'walletAppliedPaise'=>2000,'directPaymentsAppliedPaise'=>8000,'status'=>'Partial']+$period,true);
$s->put('bills',$old+['carriedForward'=>true,'carriedForwardTo'=>$new['_id']]);
$s->put('payments',['customer'=>'person3','bill'=>$new['_id'],'status'=>'Success','amount'=>80,'amountAppliedPaise'=>8000],true);
$dues=new OMT\BillDues($s);
check($dues->open()['person3']['paise']===50000,'Carry counted once');
check($a->audienceCounts('pending',['selectedIds'=>['person3']])[1]['data']['eligibleRecipients']===1,'Pending selection');
foreach ([0,-10] as $n) check(!$dues->amount(['pendingAmount'=>$n]+$new),'Zero or credit');
check(!$dues->amount(['status'=>'Paid','pendingAmount'=>0,'walletAppliedPaise'=>60000]+$new),'Fully adjusted');
denied(fn()=>$dues->amount(['paidAmount'=>99]+$new),409);
$inbox=new OMT\Inbox($s);
$key='c-person3-919000000003';
$chat=fn()=>$inbox->browse(['chat'=>$key])[1]['data']['chat'];
check(!$chat()['messages'] && $chat()['mode']==='service','New chat');
$body=['mode'=>'service','serviceConfirmed'=>true,'name'=>'Person 3','requestId'=>'example-0000000001','message'=>'Your requested delivery is scheduled for noon.'];
$inbox->reply($key,$body,'admin',$a);
$inbox->reply($key,$body,'admin',$a);
check(count($s->all('whatsappmessages'))===1 && end($s->events)['templateName']==='om_tiffin_service_update','Idempotent template');
$incoming=$s->put('whatsappmessages',['phoneNumber'=>'9000000003','direction'=>'incoming','whatsappTimestamp'=>gmdate(DATE_ATOM),'message'=>'Sample history','inboxStatus'=>'unread'],true);
$s->data['tiffins']['person3']['customerName']='Renamed';
check($chat()['name']==='Renamed' && count($chat()['messages'])===2 && $chat()['mode']==='reply','Linked rename');
foreach (['9000 000 003','Renamed','person3','history'] as $term)
    check($inbox->browse(['search'=>$term])[1]['data']['rows'][0]['key']===$key,'Search '.$term);
$s->data['whatsappmessages'][$incoming['_id']]['whatsappTimestamp']=gmdate(DATE_ATOM,time()-86401);
denied(fn()=>$inbox->reply($key,['mode'=>'reply','name'=>'Renamed']+$body),409);
$s->data['tiffins']['person3']['whatsappOptOut']=true;
check($chat()['mode']==='blocked','Opt-out');
$s->data['tiffins']['person3']['whatsappOptOut']=false;
$s->data['tiffins']['person0']['phone']='9000000003';
check($chat()['mode']==='blocked' && count($chat()['messages'])===1,'Shared numbers separated');
echo "PASS all audiences, selected delivery, inactive and previous-only bills, allocation checks, rename, history, search, template and window, ambiguous contact.\n";

for ($i=0;$i<45;$i++) $s->put('whatsappmessages',['direction'=>'incoming','phoneNumber'=>'9888888888','message'=>'Unknown '.$i,'whatsappTimestamp'=>gmdate('c',time()-$i)],true);
$page=$inbox->browse(['search'=>'Unknown 44'])[1]['data']['rows'];
check(count($page)===1 && $page[0]['latest']['message']==='Unknown 44','Unknown history match');
$first=$inbox->browse(['chat'=>$page[0]['key']])[1]['data']['chat'];
$second=$inbox->browse(['chat'=>$page[0]['key'],'historyOffset'=>40])[1]['data']['chat'];
check(count($first['messages'])===40 && count($second['messages'])===5 && !$second['older'],'Older page');
echo "PASS contact discovery and paginated history.\n";
