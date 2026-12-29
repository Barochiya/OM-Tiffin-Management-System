<?php
declare(strict_types=1);
require __DIR__.'/expenses.php';
use OMT\MetaCharges as M;
$s=new ExpenseMemoryStore();$zone=new DateTimeZone('Asia/Kolkata');
$config=['META_APP_SECRET'=>'synthetic','WHATSAPP_PHONE_NUMBER_ID'=>'123'];
$hook=new OMT\Webhook($s,$config);
$callback=function(string $id,string $status,int $time,?array $pricing=null)use($hook){
    $body=['object'=>'whatsapp_business_account','entry'=>[['changes'=>[['value'=>['metadata'=>['phone_number_id'=>'123'],'statuses'=>[['id'=>$id,'status'=>$status,'timestamp'=>(string)$time]+($pricing?['pricing'=>$pricing]:[])]]]]]]];
    $raw=json_encode($body);$hook->authenticate($raw,'sha256='.hash_hmac('sha256',$raw,'synthetic'));$hook->receive($body);};
$at=strtotime('2026-11-03T10:00:00Z');
foreach(['a','b','c','d'] as $k)$s->put('specialorderdeliveries',['sentAt'=>'2026-11-03T10:00:00Z','whatsappMessageId'=>'wamid.'.$k,'template'=>'om_tiffin_invoice','status'=>'sent'],true);
$report=fn($q=['year'=>2026,'month'=>11])=>(new OMT\Expenses($s))->report($q)[1]['data'];
$group=fn($r)=>array_reduce($r['messaging']['usage'],function($all,$u){$all[$u['category'].'/'.($u['billing']??'unknown').'/'.$u['status']]=$u['count'];return $all;},[]);
$first=$report();check($group($first)===['Unavailable/unknown/sent'=>4]&&$first['messaging']['usage'][0]['template']==='om_tiffin_invoice');
// Category and billing type come only from Meta's callback. Failed or delivered alone proves nothing.
$callback('wamid.a','sent',$at);
$callback('wamid.a','delivered',$at+5,['billable'=>true,'pricing_model'=>'PMP','type'=>'regular','category'=>'utility']);
$callback('wamid.a','read',$at+9);$callback('wamid.a','sent',$at);$callback('wamid.a','failed',$at+20);
$callback('wamid.b','delivered',$at+5,['billable'=>false,'type'=>'free_customer_service','category'=>'service']);
$callback('wamid.c','failed',$at+5);$callback('wamid.d','delivered',$at+5,['type'=>'surprise','category'=>['x']]);
$usage=$report();
check($group($usage)==['Utility/billable/read'=>1,'Other/free/delivered'=>1,'Unavailable/unknown/failed'=>1,'Unavailable/unknown/delivered'=>1]);
check($usage['summary']['expensePaise']===0&&!$usage['messaging']['lines']&&$usage['snapshot']===$first['snapshot']);
check(count($s->all(M::MESSAGES))===4&&!str_contains(json_encode($s->all(M::MESSAGES)),'wamid'));
$count=count($s->records[M::MESSAGES]);$callback('wamid.a','read',$at+9);check(count($s->records[M::MESSAGES])===$count);
// The usage never carries message IDs, phones or names.
check(array_keys($usage['messaging']['usage'][0])==['category','verified','billing','status','date','template','count']);

// Volume sync: IST days, repeat safe, one run at a time, all or nothing.
$now=new DateTimeImmutable('2026-11-10T12:00:00+05:30');$calls=[];
$point=fn(string $time,string $type,string $category,int $volume,array $more=[])=>['start'=>strtotime($time),'end'=>strtotime($time)+1800,'pricing_type'=>$type,'pricing_category'=>$category,'volume'=>$volume,...$more];
$answer=fn(array $points)=>['pricing_analytics'=>['data'=>[['data_points'=>$points]]]];
$old=[];$fetch=function(int $a,int $b,bool $cost)use(&$calls,&$points,&$old,$answer){$calls[]=[$a,$b,$cost];return $answer($b>strtotime('2026-11-01')?$points:$old);};
$points=[$point('2026-11-09T18:00:00Z','REGULAR','UTILITY',3),$point('2026-11-09T18:30:00Z','REGULAR','UTILITY',4,['cost'=>99.5]),$point('2026-11-10T01:00:00Z','FREE_CUSTOMER_SERVICE','SERVICE',2),$point('2026-11-10T02:00:00Z','REGULAR','AUTHENTICATION_INTERNATIONAL',1)];
$m=new M($s);check($m->sync($fetch,$now)==='synced'&&$m->sync($fetch,$now)==='waiting'&&count($calls)===2&&$calls[0][0]===strtotime('2026-10-12T00:00:00+05:30'));
$rows=array_column($s->all(M::VOLUMES),'rows','day');check(count($rows)===60&&$rows['2026-11-09'][0]['count']===3&&count($rows['2026-11-10'])===3);
check($rows['2026-11-09'][0]['costMicro']===null&&$rows['2026-11-10'][0]['costMicro']===99500000&&array_column($rows['2026-11-10'],'costMicro','billing')['free']===0);
// Older days are filled 30 at a time, back to the approved first day and no further.
check($calls[1][0]===strtotime('2026-09-12T00:00:00+05:30')&&$calls[1][1]===strtotime('2026-10-12T00:00:00+05:30'));
$meta=$report()['messaging']['meta'];check($meta['days']===10&&$meta['of']===30&&$meta['successAt']!==null&&array_diff_key($meta['volumes'][0],['costMicro'=>1])===['category'=>'Utility','billing'=>'billable','count'=>7]&&$meta['costDays']===8&&$report()['summary']['expensePaise']===0);
$later=$now->modify('+7 hours');$points[0]['volume']=5;check($m->sync($fetch,$later)==='synced'&&count($s->all(M::VOLUMES))===90);
check(array_column($s->all(M::VOLUMES),'rows','day')['2026-11-09'][0]['count']===5&&$calls[2][0]===strtotime('2026-11-08T00:00:00+05:30'));
$later=$later->modify('+16 minutes');check($m->sync($fetch,$later)==='synced'&&min(array_column($s->all(M::VOLUMES),'day'))==='2026-08-01');
$later=$later->modify('+7 hours');$n=count($calls);check($m->sync($fetch,$later)==='synced'&&count($calls)===$n+1);
// If Meta refuses costs, counts still arrive and the days are asked again later.
$later=$later->modify('+7 hours');check($m->sync(fn($a,$b,$cost)=>$cost?null:$answer($points),$later)==='synced'&&!array_key_exists('costMicro',array_column($s->all(M::VOLUMES),'rows','day')['2026-11-09'][0]));
$later=$later->modify('+7 hours');check($m->sync($fetch,$later)==='synced');
$kept=$s->all(M::VOLUMES);$t=$later;
foreach([null,[],$answer([$point('2026-11-10T01:00:00Z','REGULAR','UTILITY',-1)]),['pricing_analytics'=>['data'=>[],'paging'=>['next'=>'x']]]] as $bad){$t=$t->modify('+7 hours');check($m->sync(fn()=>$bad,$t)==='failed'&&$m->sync(fn()=>$bad,$t)==='waiting');}
check($m->sync(function(){throw new RuntimeException('token value');},$t->modify('+2 hours'))==='failed');
$meta=$report()['messaging']['meta'];check($s->all(M::VOLUMES)===$kept&&is_string($meta['error'])&&!str_contains($meta['error'],'token')&&$meta['successAt']!==null);

// Admin statement entry: closed until activated, needs the original PDF, posts once, and rolls back with its evidence.
$pdf=fn(string $n)=>base64_encode("%PDF-1.4\n$n\nstartxref\n0\n%%EOF");
$body=['kind'=>'invoice','reference'=>'META-2026-11','from'=>'2026-11-01','to'=>'2026-11-15','sourceDate'=>'2026-11-16','currency'=>'INR','totalPaise'=>700,'taxTreatment'=>'included','market'=>'IN',
    'lines'=>[['category'=>'Utility','paise'=>700,'billable'=>7,'free'=>0]],'verifiedFinal'=>true,'checkedForDuplicates'=>true,'content'=>$pdf('one'),'account'=>'attacker'];
denied(fn()=>$m->record($body,[],'admin'),503);
$on=['metaBilling'=>['enabled'=>true,'account'=>'fixture','activation'=>'2026-11-01']];
foreach([['kind'=>'credit'],['totalPaise'=>701],['verifiedFinal'=>false],['checkedForDuplicates'=>'true'],['from'=>'2026-10-31']] as $bad)denied(fn()=>$m->record($bad+$body,$on,'admin'),422);
denied(fn()=>$m->record(['content'=>base64_encode('text')]+$body,$on,'admin'),400);check(!$s->all(M::TABLE)&&!$s->all('metaevidence'));
check($m->record($body,$on,'admin')[1]['data']['posted']&&!$m->record($body,$on,'admin')[1]['data']['posted']&&count($s->all('metaevidence'))===1);
$r=$report();check($r['summary']['expensePaise']===700&&$r['summary']['cashOutflowPaise']===0&&$r['snapshot']!==$first['snapshot']);
// Paying Meta is cash only, never a second expense.
$pay=['kind'=>'payment','reference'=>'META-PAY-1','against'=>'META-2026-11','sourceDate'=>'2026-11-20','currency'=>'INR','totalPaise'=>700,'verifiedFinal'=>true,'checkedForDuplicates'=>true,'content'=>$pdf('two')];
$m->record($pay,$on,'admin');$r=$report();check($r['summary']['expensePaise']===700&&$r['summary']['cashOutflowPaise']===700&&$r['summary']['operatingResultPaise']===-700);
$token=OMT\signToken(['id'=>'x'],'synthetic-test-key',3600);$router=new OMT\Router($s,['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'y','migration'=>['writesEnabled'=>true]]);
denied(fn()=>$router->dispatch('POST','/api/expenses/meta-statements',[],$body),401);
echo "PASS WhatsApp usage: Meta callback category and billing, no inference, no message IDs, IST volume sync, single run, all-or-nothing, approximate costs kept apart from expenses, verified invoice entry once, payment is cash only.\n";
