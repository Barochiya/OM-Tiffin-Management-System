<?php
declare(strict_types=1);
require __DIR__.'/expenses.php';
// Every calendar date of the chosen cycle is listed, whatever the server's own timezone.
$expenses=new OMT\Expenses(new ExpenseMemoryStore());$days=new ReflectionMethod(OMT\Expenses::class,'days');$zone=date_default_timezone_get();
foreach(['UTC','America/New_York','Asia/Kolkata'] as $tz){date_default_timezone_set($tz);
    foreach([[2026,12,31],[2027,1,31],[2027,2,28],[2028,2,29],[2027,4,30]] as [$y,$m,$last])foreach([[null,1,$last],[1,1,15],[2,16,$last]] as [$cycle,$from,$to]){
        $list=array_keys($days->invoke($expenses,OMT\Dashboard::periods(['year'=>$y,'month'=>$m,'cycle'=>$cycle],new DateTimeImmutable("$y-01-10")),[]));
        check($list===array_map(fn($d)=>sprintf('%04d-%02d-%02d',$y,$m,$d),range($from,$to)));
    }}
date_default_timezone_set($zone);
// Activity on the 31st, up to midnight in India, counts in that day, its cycle and its month.
$store=new ExpenseMemoryStore();$expenses=new OMT\Expenses($store);
$store->put('prices',['breakfast'=>40,'lunch'=>90,'dinner'=>80,'createdAt'=>'2026-01-01T00:00:00Z'],true);
$c=$store->put('tiffins',['customerName'=>'Synthetic','status'=>'Active','mealType'=>'Both','barcode'=>'T-1','phone'=>'9999999999'],true)['_id'];
foreach(['2026-10-31','2026-11-01'] as $d)$store->put('dailyentries',['customer'=>$c,'date'=>$d.'T00:00:00.000Z','breakfastQty'=>1,'lunchQty'=>2,'dinnerQty'=>3,'extraItems'=>[],'entryRates'=>['breakfast'=>4000,'lunch'=>9000,'dinner'=>8000]],true);
foreach([['2026-10-31T18:20:00.000Z',100],['2026-10-31T18:40:00.000Z',700]] as [$at,$amount])$store->put('payments',['customer'=>$c,'amount'=>$amount,'status'=>'Success','paymentMethod'=>'Cash','paymentDate'=>$at],true);
$expenses->save(['date'=>'2026-10-31','category'=>'gas','subcategory'=>'gas/gas-bill','amount'=>'50','paymentStatus'=>'paid','paymentDate'=>'2026-10-31','requestId'=>bin2hex(random_bytes(16))],'synthetic-admin');
$worker=$store->put('employees',['name'=>'Synthetic worker','joiningDate'=>'2026-10-01','salaryCycleDay'=>1,'active'=>true,'terms'=>[['from'=>'2026-10-01','salaryPaise'=>3100000,'shifts'=>['Lunch'],'deductAbsence'=>false]]],true);
$store->put('salarypayments',['employee'=>$worker['_id'],'month'=>'2026-10','date'=>'2026-10-31','amountPaise'=>20000,'slipNo'=>'SAL-S','method'=>'Cash','snapshot'=>['employee'=>['name'=>'Synthetic worker']]],true);
$before=$store->records;$report=fn($cycle)=>$expenses->report(['year'=>2026,'month'=>10,'cycle'=>$cycle])[1]['data'];
$second=$report(2);$both=$report(null);$first=$report(1);$row=end($second['daily']);
check(count($second['daily'])===16&&count($both['daily'])===31&&count($first['daily'])===15&&$row['date']==='2026-10-31'&&end($both['daily'])===$row);
$want=['breakfastQty'=>1,'lunchQty'=>2,'dinnerQty'=>3,'totalQty'=>6,'businessRevenuePaise'=>46000,'unbilledRevenuePaise'=>46000,'paymentReceivedPaise'=>10000,'salaryExpensePaise'=>100000,'expensePaise'=>105000,'cashOutflowPaise'=>25000,'operatingResultPaise'=>-59000,'cashResultPaise'=>-15000];
foreach($want as $key=>$value)check($row[$key]==$value);
foreach([$second,$both] as $r)foreach(['breakfastQty','lunchQty','dinnerQty','totalQty','unbilledRevenuePaise','paymentReceivedPaise','cashOutflowPaise','salaryExpensePaise','cashResultPaise'] as $key)check($r["summary"][$key]==array_sum(array_column($r["daily"],$key))&&$r["summary"][$key]!=0);
check($first['summary']["totalQty"]==0&&$first["summary"]["paymentReceivedPaise"]==0&&$store->records===$before);
echo "PASS month end: every date in both cycles for 31, 30, 29 and 28 day months, last day activity until midnight IST in all totals, nothing written.\n";
