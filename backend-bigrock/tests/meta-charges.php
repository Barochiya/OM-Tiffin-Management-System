<?php
declare(strict_types=1);
require __DIR__.'/expenses.php';
$s=new ExpenseMemoryStore();
$m=new OMT\MetaCharges($s);
$svc=new OMT\Expenses($s);
$nov=['year'=>2026,'month'=>11];
$report=fn($q)=>$svc->report($q)[1]['data'];
$base=['account'=>'fixture','currency'=>'INR','verifiedFinal'=>true,'checkedForDuplicates'=>true];
$input=$base+['kind'=>'invoice','reference'=>'TEST-001','totalPaise'=>1250,'market'=>'IN','taxTreatment'=>'included',
    'from'=>'2026-11-02','to'=>'2026-11-16','sourceDate'=>'2026-11-17',
    'lines'=>[['category'=>'Utility','paise'=>500,'taxPaise'=>50,'feePaise'=>30,'billable'=>4,'free'=>1],
    ['category'=>'Marketing','paise'=>550],['category'=>'Authentication','paise'=>200],['category'=>'Other','paise'=>0,'free'=>1,'billable'=>0,'messageIds'=>['wamid.fixture-1']]]];
$sync=fn($v)=>$m->reconcile($v,'fixture','2026-11-01',hash('sha256',$v['reference']),'2026-12-25');
foreach([['currency'=>'USD'],['totalPaise'=>1251],['verifiedFinal'=>false],['from'=>'2026-10-31'],['account'=>'other'],['lines'=>[]]] as $bad)
    denied(fn()=>$sync(array_replace($input,$bad)),422);
check(!$s->records);
foreach ([1,2] as $i) $s->put('specialorderdeliveries',['sentAt'=>'2026-11-03T10:00:00Z','whatsappMessageId'=>'wamid.fixture-1','template'=>'fixture'],true);
$pending=$report($nov);
check($pending['messaging']['usage'][0]['count']===1 && !$pending['messaging']['lines'] && !$pending['summary']['expensePaise']);
check($sync($input)&&!$sync($input));
denied(fn()=>$sync(array_replace($input,['reference'=>'TEST-002'])),409);
denied(fn()=>$sync(array_replace($input,['market'=>'US'])),409);
$r=$report($nov);
check($r['summary']['expensePaise']===1250 && $r['summary']['operatingResultPaise']===-1250 && !$r['summary']['cashOutflowPaise']);
check($r['messaging']['usage'][0]['verified'] && $r['messaging']['usage'][0]['category']==='Other');
check(count($r['monthlyAdjustments'])===3 && count($r['messaging']['lines'])===4 && !$r['summary']['dailyExpensePaise']);
$day=fn($v)=>$report($nov+['scope'=>'range','from'=>$v,'to'=>$v]);
check($day('2026-11-05')['messaging']['partial'] && !$day('2026-11-05')['summary']['expensePaise']);
$cash=$base+['kind'=>'payment','reference'=>'PAID-001','sourceDate'=>'2026-11-21','totalPaise'=>1250,'against'=>'TEST-001'];
check($sync($cash)&&!$sync($cash));
check($day('2026-11-21')['summary']['cashOutflowPaise']===1250);
$credit=array_replace($input,['kind'=>'credit','ownerApprovedAdjustment'=>true,'against'=>'TEST-001','reference'=>'TEST-CR','sourceDate'=>'2026-11-23',
    'from'=>'2026-11-23','to'=>'2026-11-23','totalPaise'=>50,'lines'=>[['category'=>'Marketing','paise'=>50]]]);
check($sync($credit)&&!$sync($credit));
check($sync(array_replace($cash,['kind'=>'refund','ownerApprovedAdjustment'=>true,'reference'=>'REFUND-01','sourceDate'=>'2026-11-24','totalPaise'=>50])));
check($day('2026-11-23')['summary']['expensePaise']===-50);
$annual=$report(['year'=>2026,'month'=>'all']);
check($annual['summary']['operatingResultPaise']===-1200&&$annual['summary']['cashOutflowPaise']===1200);
echo "PASS synthetic statement, free and unknown, duplicate, date, tax, fee, credit and cash isolation.\n";
