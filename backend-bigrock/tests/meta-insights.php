<?php
declare(strict_types=1);
require __DIR__.'/expenses.php';
use OMT\MetaInsights as I;use OMT\MetaCharges as M;
$now=new DateTimeImmutable('2026-12-29T12:00:00+05:30');
$account=['currency'=>'INR','timezone_id'=>'71','is_enabled_for_insights'=>true];
$list=[];for($i=1;$i<=12;$i++)$list[]=['id'=>(string)(100+$i),'name'=>'om_tiffin_t'.$i,'language'=>'en','category'=>'UTILITY','status'=>'APPROVED'];
$list[1]['name']='om_tiffin_t1';$list[1]['language']='hi';$list[11]['category']='AUTHENTICATION';
$at=fn($day)=>strtotime($day.'T00:00:00+05:30');
$point=fn($id,$day,$n,$cost=null)=>['template_id'=>$id,'start'=>$at($day),'end'=>$at($day)+86400,'sent'=>$n,'delivered'=>$n,'read'=>0,'cost'=>$cost===null?[['type'=>'amount_spent']]:[['type'=>'amount_spent','value'=>$cost],['type'=>'cost_per_delivered','value'=>$cost/$n]]];
$points=[$point('101','2026-12-28',6,0.69),$point('102','2026-12-28',2,0.23),$point('112','2026-12-21',4,0.46),$point('103','2026-12-20',3),$point('101','2026-11-30',1,0.115)];
$calls=[];
$read=function(string $path,array $q)use(&$calls,&$points,&$account,&$list){
    $calls[]=[$path,$q];
    if($path==='')return $account;
    if($path==='/message_templates')return isset($q['after'])?['data'=>array_slice($list,10),'paging'=>['cursors'=>['after'=>'y']]]:['data'=>array_slice($list,0,10),'paging'=>['cursors'=>['after'=>'x'],'next'=>'https://example.invalid']];
    $ids=json_decode($q['template_ids']);check(count($ids)<=5&&$q['use_waba_timezone']==='true');$ids=array_map('strval',$ids);
    $found=array_values(array_filter($points,fn($p)=>in_array($p['template_id'],$ids,true)&&gmdate('Y-m-d',$p['start']+19800)>=$q['start']&&gmdate('Y-m-d',$p['start']+19800)<=$q['end']));
    // Meta pages its points. One a page here, so the follow-up request is exercised too.
    $n=(int)($q['after']??0);return ['data'=>[['granularity'=>'DAILY','data_points'=>array_slice($found,$n,1)]],'paging'=>['cursors'=>['after'=>(string)($n+1)]]+(count($found)>$n+1?['next'=>'https://example.invalid']:[])];
};
$s=new ExpenseMemoryStore();$i=new I($s);
$report=fn($q)=>(new OMT\Expenses($s))->report($q)[1]['data'];$dec=['year'=>2026,'month'=>12];
$first=$report($dec);check($first['messaging']['meta']['templates']['rows']===[]&&$first['messaging']['meta']['templates']['enabled']===null);
check($i->sync($read,$now)==='synced'&&$i->sync($read,$now)==='waiting');
$days=array_column($s->all(I::DAYS),'rows','day');
check(!isset($days['2026-12-29'])&&isset($days['2026-12-27'])&&$days['2026-12-27']===[]&&count($days)===15);
check(max(array_map(fn($c)=>$c[0]==='/template_analytics'?(strtotime($c[1]['end'])-strtotime($c[1]['start']))/86400+1:0,$calls))<=5&&count($calls)<40);
for($t=$now;$t<$now->modify('+4 hours');$t=$t->modify('+16 minutes'))$i->sync($read,$t);
check(count($s->all(I::DAYS))===88&&count($s->all(I::TEMPLATES))===12);
$r=$report($dec);$t=$r['messaging']['meta']['templates'];$rows=array_column($t['rows'],null,'id');
check($rows['101']['costMicro']===690000&&$rows['101']['delivered']===6&&$rows['102']['name']===$rows['101']['name']&&$rows['102']['language']==='hi');
check($rows['103']['costMicro']===null&&$rows['103']['delivered']===3&&$rows['112']['category']==='Authentication'&&$t['currency']==='INR');
check($r['summary']==$first['summary']&&$r['snapshot']===$first['snapshot']);
// An unused template listed without a cost must not hide the day from the comparison.
$s->put(M::VOLUMES,['_id'=>'v28','day'=>'2026-12-28','rows'=>[['category'=>'Utility','billing'=>'billable','count'=>8,'costMicro'=>920000]]],true);
$d28=array_values(array_filter($s->all(I::DAYS),fn($d)=>$d['day']==='2026-12-28'))[0];$s->put(I::DAYS,['rows'=>[...$d28['rows'],['id'=>'109','sent'=>0,'delivered'=>0,'read'=>0,'costMicro'=>null,'category'=>'Utility']]]+$d28);
check($report($dec)['messaging']['meta']['compare']===['days'=>1,'categoryMicro'=>920000,'templateMicro'=>920000]);$s->put(I::DAYS,$d28);unset($s->records[M::VOLUMES]);
$cycle=$report($dec+['cycle'=>1])['messaging']['meta']['templates'];check($cycle['rows']===[]&&$cycle['days']===15);
check($report($dec+['cycle'=>2])['messaging']['meta']['templates']['days']===13);
// If older days fail, recent days are still stored and the gap stays open.
$x=new ExpenseMemoryStore();$part=fn($p,$q)=>$p==='/template_analytics'&&$q['start']<'2026-12-22'?null:$read($p,$q);
check((new I($x))->sync($part,$now)==='synced'&&count($x->all(I::DAYS))===7&&str_starts_with($x->all(M::SYNC)[0]['error'],'Older'));
// A repeat adds nothing. A later correction from Meta replaces the same day.
$n=count($s->all(I::DAYS));$points[0]=$point('101','2026-12-28',7,0.81);$later=$now->modify('+11 hours');
check($i->sync($read,$later)==='synced'&&count($s->all(I::DAYS))===$n&&array_column($report($dec)['messaging']['meta']['templates']['rows'],null,'id')['101']['costMicro']===810000);
// A category change or removal keeps the history.
$list[0]['category']='MARKETING';unset($list[2]);$list=array_values($list);$later=$later->modify('+7 hours');check($i->sync($read,$later)==='synced');
$rows=array_column($report($dec)['messaging']['meta']['templates']['rows'],null,'id');
check($rows['101']['category']==='Utility'&&$rows['101']['currentCategory']==='Marketing'&&$rows['103']['removed']===true&&$rows['103']['name']==='om_tiffin_t3');
// Bad answers change nothing stored.
$kept=$s->all(I::DAYS);
foreach([['template_id'=>'999'],['sent'=>-1],['start'=>'soon']] as $bad){$save=$points;$points=[$bad+$point('101','2026-12-28',1,0.1)];
    $broken=fn($p,$q)=>$p==='/template_analytics'?['data'=>[['data_points'=>$points]]]:$read($p,$q);$later=$later->modify('+7 hours');check($i->sync($broken,$later)==='failed'&&$s->all(I::DAYS)===$kept);$points=$save;}
$later=$later->modify('+7 hours');check($i->sync(function(){throw new RuntimeException('secret token');},$later)==='failed'&&!str_contains(json_encode($s->all(M::SYNC)),'secret'));
foreach([['is_enabled_for_insights'=>false],['timezone_id'=>'1']] as $off){$keep=$account;$account=$off+$account;$later=$later->modify('+7 hours');$calls=[];
    check($i->sync($read,$later)==='failed'&&!array_filter($calls,fn($c)=>$c[0]==='/template_analytics')&&$s->all(I::DAYS)===$kept);$account=$keep;}
check(I::micro('0.12')===120000&&I::micro(null)===null&&I::micro(-1)===null&&I::micro(NAN)===null&&I::micro(0)===0);

// Paid Meta documents: cash once, expense pending, manual overlaps held.
$s=new ExpenseMemoryStore();$m=new M($s);$report=fn($q)=>(new OMT\Expenses($s))->report($q)[1]["data"];$sha=fn($n)=>hash('sha256',(string)$n);
$b=fn($n,$ref,$day,$sub,$tax,$total)=>['transaction'=>"1000000000$n-2000000000$n",'reference'=>$ref,'sourceDate'=>$day,'currency'=>'INR','subtotalPaise'=>$sub,'taxPaise'=>$tax,'totalPaise'=>$total,'sha256'=>$sha($n),'verifiedFinal'=>true,'checkedForDuplicates'=>true];
$in=['account'=>'55','bills'=>[$b(1,null,'2026-08-10',null,0,300),$b(2,'TEST-0001','2026-11-14',10000,1800,11800),$b(3,'TEST-0002','2026-12-16',5000,900,5900)],'balance'=>['asOf'=>'2026-12-20','paise'=>4000]];
$dry=$m->importBills($in,'55',false);check($dry['new']===3&&$dry['cashPaise']===18000&&!$s->records);
denied(fn()=>$m->importBills($in,'56',true),422);
foreach([['totalPaise'=>5901],['currency'=>'USD'],['sourceDate'=>'2026-07-31'],['sourceDate'=>'2099-01-01'],['transaction'=>'x'],['sha256'=>'x'],['checkedForDuplicates'=>false],['reference'=>null]] as $bad)
    denied(fn()=>$m->importBills(['bills'=>[$bad+$in['bills'][2]]]+$in,'55',true),422);
$manual=$s->put('businessexpenses',['date'=>'2026-11-14','title'=>'WhatsApp bill','amountPaise'=>11800,'category'=>'utilities','status'=>'active'],true);
$s->put('businessexpenses',['date'=>'2026-12-16','title'=>'Metal utensils','amountPaise'=>100,'category'=>'other','status'=>'active'],true);
$before=$s->records;$got=$m->importBills($in,'55',true);
check($got['new']===2&&$got['held']===1&&$got['rows'][1]['result']==='HELD'&&$s->records['businessexpenses']===$before['businessexpenses']);
$again=$m->importBills($in,'55',true);check($again['new']===0&&$again['same']===2&&$again['held']===1&&count($s->all(M::BILLS))===3);
$s->put('businessexpenses',['status'=>'cancelled']+$manual);check($m->importBills($in,'55',true)['new']===1);
$changed=$in;$changed['bills'][2]=$b(3,'TEST-0002','2026-12-16',5001,899,5900);check($m->importBills($changed,'55',true)['held']===1);
$r=$report($dec);
check($r['messaging']['bills'][0]['status']==='period-pending'&&$r['summary']['cashOutflowPaise']===5900&&$r['messaging']['balance']===['asOf'=>'2026-12-20','paise'=>4000]);
check(!isset($report($dec+['cycle'=>1])['messaging']['bills'])&&$report(['year'=>2026,'month'=>8])['messaging']['bills'][0]['status']==='purpose-pending');
$spent=$r['summary']['expensePaise'];
// When the service period becomes known, the statement adds the expense once and its cash is not repeated.
$stmt=['account'=>'55','currency'=>'INR','verifiedFinal'=>true,'checkedForDuplicates'=>true,'kind'=>'invoice','reference'=>'TEST-0002','from'=>'2026-12-01','to'=>'2026-12-15','sourceDate'=>'2026-12-16','totalPaise'=>5900,'market'=>'IN','taxTreatment'=>'included','lines'=>[['category'=>'Unavailable','paise'=>5900,'taxPaise'=>900]]];
$post=fn($v)=>$m->reconcile($v,'55','2026-08-01',$sha(3),'2026-12-29');
denied(fn()=>$post(['totalPaise'=>5800,'lines'=>[['category'=>'Unavailable','paise'=>5800]]]+$stmt),409);check($post($stmt));
denied(fn()=>$m->reconcile(['account'=>'55','currency'=>'INR','verifiedFinal'=>true,'checkedForDuplicates'=>true,'kind'=>'payment','reference'=>'PAY-9','against'=>'TEST-0002','sourceDate'=>'2026-12-16','totalPaise'=>5900],'55','2026-08-01',$sha('p'),'2026-12-29'),409);
$r=$report($dec);check($r['summary']['expensePaise']===$spent+5900&&$r['summary']['cashOutflowPaise']===5900&&$r['messaging']['bills'][0]['status']==='allocated');
// A refund is a separate record. The payment stays as imported, failed or unapproved ones are refused.
$kept=$s->all(M::BILLS);$refunds=fn()=>array_filter($s->all(M::BILLS),fn($b)=>$b['kind']==='refund');$back=fn($more=[])=>['account'=>'55','refunds'=>[$more+['transaction'=>'REFUND-0001','against'=>$in['bills'][0]['transaction'],'sourceDate'=>'2026-09-02','currency'=>'INR','totalPaise'=>300,'reason'=>'Synthetic refund','sha256'=>$sha('r'),'completed'=>true,'ownerApprovedAdjustment'=>true]]];
foreach([['completed'=>false],['ownerApprovedAdjustment'=>false],['totalPaise'=>-300],['totalPaise'=>0],['reason'=>''],['currency'=>'USD'],['sourceDate'=>'2099-01-01']] as $bad)denied(fn()=>$m->importBills($back($bad),'55',true),422);
foreach([['totalPaise'=>301],['against'=>'10000000009-20000000009'],['sourceDate'=>'2026-08-09']] as $bad)check($m->importBills($back($bad),'55',true)['held']===1);
check(!$refunds()&&$m->importBills($back(),'55',false)['cashPaise']===-300&&!$refunds());
check($m->importBills($back(),'55',true)['new']===1&&$m->importBills($back(),'55',true)['same']===1&&$m->importBills($back(['transaction'=>'REFUND-0002']),'55',true)['held']===1&&array_values(array_filter($s->all(M::BILLS),fn($b)=>$b['kind']!=='refund'))===$kept&&count($refunds())===1);
$aug=$report(['year'=>2026,'month'=>8]);$sep=$report(['year'=>2026,'month'=>9]);
check($aug['summary']['cashOutflowPaise']===300&&$aug['messaging']['bills'][0]['status']==='refunded'&&$sep['summary']['cashOutflowPaise']===-300&&$sep['summary']['expensePaise']===0&&$sep['messaging']['bills'][0]['totalPaise']===-300);
// A payment and its refund can arrive together.
$pair=['account'=>'55','bills'=>[$b(7,null,'2026-10-13',null,0,300)]]+$back(['transaction'=>'REFUND-0003','against'=>$b(7,null,'2026-10-13',null,0,300)['transaction'],'sourceDate'=>'2026-10-13']);
check($m->importBills($pair,'55',true)['new']===2&&$report(['year'=>2026,'month'=>10])['summary']['cashOutflowPaise']===0&&count($report(['year'=>2026,'month'=>10])['messaging']['bills'])===2);
// The admin form uses the same rules and keeps the PDF.
$form=['kind'=>'bill','account'=>'attacker','content'=>base64_encode("%PDF-1.4\nform\nstartxref\n0\n%%EOF")]+$b(4,'TEST-0004','2026-12-18',1000,180,1180);
check($m->record($form,['WHATSAPP_BUSINESS_ACCOUNT_ID'=>'55'],'admin')[1]['data']['posted']&&!$m->record($form,['WHATSAPP_BUSINESS_ACCOUNT_ID'=>'55'],'admin')[1]['data']['posted']);
check(count($s->all('metaevidence'))===1&&end($s->records[M::BILLS])['evidenceHash']===hash('sha256',"%PDF-1.4\nform\nstartxref\n0\n%%EOF")&&!$s->events);
echo "PASS Meta template costs: account checks, batches, pages, history gaps, corrections, category history, unknown is not zero. Paid documents: dry run, cash once, expense pending, overlaps held, refunds separate and never above the payment. Synthetic only.\n";
