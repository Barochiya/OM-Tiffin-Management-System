<?php
declare(strict_types=1);
require __DIR__.'/expenses.php';
require_once dirname(__DIR__).'/expense-classification.php';

$store=new ExpenseMemoryStore();
$expenses=new OMT\Expenses($store);
$catalog=new OMT\ExpenseCategories($store);
$settings=$catalog->catalog();
check($settings['revision']===0&&$store->records===[]);
$items=array_column($settings['items'],null,'id');
check($items['gas/gas-bill']['id']!==$items['gas/gas-cylinder']['id']);
check($items['vegetables/general-vegetables-all-vegetables']['active']);

$edit=['id'=>'gas/gas-bill','parent'=>'gas','name'=>'Piped Gas Bill','order'=>1,'active'=>true,'revision'=>0];
$catalog->save($edit,'synthetic-admin');
denied(fn()=>$catalog->save($edit,'synthetic-admin'),409);
denied(fn()=>$catalog->save([...$edit,'id'=>null,'name'=>'piped-gas bill','revision'=>1],'synthetic-admin'),409);
denied(fn()=>$catalog->save([...$edit,'id'=>'payroll','parent'=>null,'revision'=>1],'synthetic-admin'),400);
denied(fn()=>$catalog->save([...$edit,'id'=>'gas/gas-bill','parent'=>'electricity','revision'=>1],'synthetic-admin'),400);

$record=static function(string $category,string $subcategory,string $amount,array $extra=[])use($expenses):array{
    return $expenses->save(['date'=>'2026-11-20','category'=>$category,'subcategory'=>$subcategory,'amount'=>$amount,'requestId'=>bin2hex(random_bytes(16))]+$extra,'synthetic-admin')[1]['data'];
};
$record('vegetables','vegetables/general-vegetables-all-vegetables','1500');
$record('vegetables','vegetables/potato','300',['quantity'=>'2.500','unit'=>'kg']);
$record('vegetables','vegetables/onion','200',['quantity'=>'500','unit'=>'g']);
denied(fn()=>$record('vegetables','gas/gas-bill','500'),400);
denied(fn()=>$record('payroll','payroll/payroll','500'),400);
$gas=$record('gas','gas/gas-bill','300');
$catalog->save([...$edit,'active'=>false,'revision'=>1],'synthetic-admin');
denied(fn()=>$record('gas','gas/gas-bill','500'),400);
$beforeCategoryRegression=$store->records;
$bakery=$catalog->save(['name'=>'Bakery','order'=>100,'active'=>true,'revision'=>2],'synthetic-admin')[1]['data'];
$bakeryId=array_values(array_filter($bakery['items'],fn($item)=>$item['name']==='Bakery'))[0]['id'];
$catalog->select($bakeryId,'',null);
denied(fn()=>$catalog->select('gas','',null),400);
$catalog->select('gas','gas/gas-bill',$gas);
$record($bakeryId,'','15',['paymentStatus'=>'unpaid']);
$corrected=$expenses->save(['date'=>$gas['date'],'category'=>$bakeryId,'amount'=>'300','requestId'=>'category-correction-test','revision'=>$gas['revision'],'reason'=>'Testing category only'],'synthetic-admin',$gas['_id'])[1]['data'];
check(!isset($corrected['subcategory'])&&$corrected['history'][1]['before']['subcategory']==='gas/gas-bill');
$catalog->save(['id'=>$bakeryId,'name'=>'Local Bakery','order'=>100,'active'=>false,'revision'=>3],'synthetic-admin');
denied(fn()=>$catalog->select($bakeryId,'',null),400);
check($expenses->report(['year'=>2026,'month'=>11,'category'=>$bakeryId])[1]['data']['entries'][0]['categoryName']==='Local Bakery');
$store->records=$beforeCategoryRegression;
$record('electricity','electricity/electricity-bill','3000',['expensePeriod'=>'2026-11','paymentStatus'=>'paid','paymentDate'=>'2026-12-05']);
$record('rent','rent/kitchen-rent','1000',['paymentStatus'=>'unpaid']);
$store->put('businessexpenses',['date'=>'2026-11-20','category'=>'utilities','title'=>'Legacy utility','amountPaise'=>9000,'status'=>'active'],true);
$worker=$store->put('employees',['name'=>'Synthetic worker','joiningDate'=>'2026-11-01','salaryCycleDay'=>1,'active'=>true,'terms'=>[['from'=>'2026-11-01','salaryPaise'=>1500000,'shifts'=>['Lunch'],'deductAbsence'=>false]]],true);
$store->put('salarypayments',['employee'=>$worker['_id'],'month'=>'2026-11','date'=>'2026-12-05','amountPaise'=>1500000,'slipNo'=>'SAL-SYNTHETIC','method'=>'Bank transfer','snapshot'=>['employee'=>['name'=>'Synthetic worker']]],true);
$pg=$store->put('pgcharges',['student'=>'synthetic-pg','month'=>'2026-11','periodStart'=>'2026-11-01','periodEnd'=>'2026-11-30','feePaise'=>200000,'paidPaise'=>200000],true);
$store->put('pgstudents',['_id'=>'synthetic-pg','name'=>'Synthetic PG customer'],true);
$store->put('pgpayments',['student'=>'synthetic-pg','charge'=>$pg['_id'],'month'=>'2026-11','date'=>'2026-12-05','amountPaise'=>200000,'method'=>'UPI','receiptNo'=>'PG-SYNTHETIC'],true);
$store->put('walkincustomers',['customerName'=>'Synthetic walk-in','unpaidOrders'=>[['id'=>'walk-in-1','generatedAt'=>'2026-11-12','totalPaise'=>360000,'items'=>[['mealType'=>'Lunch','quantity'=>10]]]]],true);
$before=$store->records;
$report=fn(array $q)=>$expenses->report($q)[1]['data'];
$nov=['year'=>2026,'month'=>11];
$november=$report($nov);
$december=$report(['year'=>2026,'month'=>12]);
check($november['summary']['salaryExpensePaise']===1500000);
check($november['summary']['monthlyAdjustmentPaise']===300000);
check($november['summary']['dailyExpensePaise']===1839000);
check(array_sum(array_column($november['daily'],'expensePaise'))===1839000);
check(array_sum(array_column($november['daily'],'operatingResultPaise'))+$november['summary']['monthlyRevenueAdjustmentPaise']-$november['summary']['monthlyAdjustmentPaise']===$november['summary']['operatingResultPaise']);
check(count($november['monthlyAdjustments'])===1&&array_column($november['monthlyAdjustments'],'recognizedOn')===[null]);
check(array_values(array_filter($november['entries'],fn($r)=>isset($r['payroll'])))[0]['payroll']['periodStart']==='2026-11-01');
check($november['summary']['walkInRevenuePaise']===360000&&$november['summary']['pgRevenuePaise']===200000);
check($november['daily'][0]['pgRevenuePaise']===0&&$november['summary']['monthlyRevenueAdjustmentPaise']===200000);
check($november['pgCharges'][0]['customerName']==='Synthetic PG customer');
check($november['summary']['dailyBusinessRevenuePaise']===360000);
check($report($nov+['cycle'=>1])['summary']['pgRevenuePaise']===0);
check($report($nov+['scope'=>'range','from'=>'2026-11-01','to'=>'2026-11-01'])['summary']['pgRevenuePaise']===0);
check($november['summary']['walkInQty']===10&&$november['summary']['lunchQty']===10&&$november['summary']['totalQty']===10);
check($december['summary']['cashOutflowPaise']===1800000&&$december['summary']['salaryCashPaise']===1500000);
check($december['actualReceipts'][0]['invoice']===$pg['_id']&&$december['actualReceipts'][0]['month']===11);
check($november['summary']['cashOutflowPaise']===230000&&$november['missingExpensePaymentEvidence']===1);
check(array_column($november['expensePaymentEvidenceGaps'],'title')===['Legacy utility']);
check($report($nov+['category'=>'vegetables'])['expensePaymentEvidenceGaps']===[]);
check($report($nov+['category'=>'vegetables'])['summary']['expensePaise']===200000);
check($report($nov+['category'=>'vegetables','subcategory'=>'vegetables/potato'])['categoryBreakdown'][0]['quantities']['kg']===2500);
check($report($nov+['category'=>'gas'])['entries'][0]['_id']===$gas['_id']);
check($report($nov+['cycle'=>2])['summary']['salaryExpensePaise']===750000);
check($report($nov+['cycle'=>2])['monthlyAdjustments']===[]);
check($report($nov+['scope'=>'range','from'=>'2026-11-02','to'=>'2026-11-30'])['monthlyAdjustments']===[]);
check(count($report($nov+['scope'=>'range','from'=>'2026-11-01','to'=>'2026-11-30'])['monthlyAdjustments'])===1);
check($report(['year'=>2026,'month'=>'all'])['summary']['walkInRevenuePaise']===360000);
check($report(['year'=>'all','month'=>'all'])['summary']['pgRevenuePaise']===200000);
check($report(['year'=>2026,'month'=>'all','scope'=>'range','from'=>'2026-11-20','to'=>'2026-12-05'])['summary']['cashOutflowPaise']===2030000);
check($store->records===$before);
$store->put('employeecash',['employee'=>$worker['_id'],'date'=>'2026-12-05','type'=>'advance','amountPaise'=>50000,'method'=>'UPI'],true);
$store->put('employeecash',['employee'=>$worker['_id'],'date'=>'2026-12-05','type'=>'repayment','amountPaise'=>20000,'method'=>'UPI'],true);
$settlement=$store->all('salarypayments')[0];
$store->put('salarypayments',[...$settlement,'advanceRecoveredPaise'=>10000]);
$payrollCash=$report(['year'=>2026,'month'=>12]);
check($payrollCash['summary']['cashOutflowPaise']===1850000&&$payrollCash['summary']['salaryAdvanceCashPaise']===50000);
check($payrollCash['summary']['paymentReceivedPaise']===220000&&$payrollCash['summary']['cashResultPaise']===-1630000);
check($payrollCash['summary']['expensePaise']===$december['summary']['expensePaise']);
$store->records=$before;
check(OMT\HistoricalExpenseClassification::classify(['category'=>'groceries','title'=>'તેલ'])===['category'=>'groceries','subcategory'=>'groceries/oil']);
check(OMT\HistoricalExpenseClassification::classify(['category'=>'other','title'=>'दूध'])===['category'=>'dairy','subcategory'=>'dairy/milk']);
check(OMT\HistoricalExpenseClassification::classify(['category'=>'utilities','title'=>'Gas Bill','note'=>'Gas Cylinder'])===null);
check(OMT\HistoricalExpenseClassification::classify(['category'=>'rent','title'=>'Rent'])===null);
$preview=OMT\HistoricalExpenseClassification::preview($store);
check($preview['uncertain']===1&&$preview['activeTotalPaise']===639000&&$store->records===$before);
if (getenv('OMT_INTEGRATED_EXPORT_FIXTURE')==='1') {
    echo 'EXPORT_FIXTURE '.json_encode(['report'=>$november,'pdf'=>$expenses->financialData($nov)],JSON_THROW_ON_ERROR).PHP_EOL;
}
echo "PASS integrated expenses, dynamic categories, historical classification preservation, custom/range/year filters, PG, salary obligation versus cash, and read-only finance snapshot. Synthetic only.\n";

$store=new ExpenseMemoryStore();
$expenses=new OMT\Expenses($store);
$report=fn(array $q)=>$expenses->report($q)[1]['data'];
$worker=$store->put('employees',['name'=>'Fixture','joiningDate'=>'2026-11-01','salaryCycleDay'=>1,'active'=>true,
    'terms'=>[['from'=>'2026-11-01','salaryPaise'=>1500000,'shifts'=>['Morning','Night'],'deductAbsence'=>true]]],true);
$day='2026-11-08';
$one=$nov+['scope'=>'range','from'=>$day,'to'=>$day];
$store->put('walkincustomers',['customerName'=>'Fixture','unpaidOrders'=>[['id'=>'fixture','generatedAt'=>$day,'totalPaise'=>400000,'items'=>[['mealType'=>'Lunch','quantity'=>10]]]]],true);
foreach (['groceries'=>100000,'vegetables'=>50000] as $category=>$paise) {
    $store->put('businessexpenses',['date'=>$day,'category'=>$category,'amountPaise'=>$paise,'status'=>'active','paymentStatus'=>'unpaid'],true);
}
foreach ([['Present','Present',50000],['Present','Absent',25000],['Absent','Present',25000],['Absent','Absent',0]] as [$a,$b,$expected]) {
    $store->put('employeeattendance',['_id'=>'attendance','employee'=>$worker['_id'],'date'=>$day,'states'=>['Morning'=>$a,'Night'=>$b],'revision'=>1]);
    $before=$store->records;
    $result=$report($one);
    check($result['summary']['operatingResultPaise']===250000-$expected);
    check($result['summary']['expensePaise']===150000+$expected&&$result['summary']['cashOutflowPaise']===0);
    $salary=$report($one+['source'=>'payroll']);
    check(count($salary['entries'])===1&&$salary['entries'][0]['amountPaise']===$expected);
    check($salary['entries'][0]['payroll']['absencePaise']===50000-$expected&&$store->records===$before);
}
$store->put('employeepayroll',['employee'=>$worker['_id'],'month'=>'2026-11','allowancePaise'=>5000,'deductionPaise'=>10000],true);
check($report($nov)['summary']['salaryExpensePaise']===1445000);
foreach (['2023-02','2024-02','2026-10','2026-11'] as $month) {
    $input=['date'=>$month.'-01','expensePeriod'=>$month,'allocation'=>'daily','paymentStatus'=>'paid','paymentDate'=>'2026-12-01',
        'category'=>'rent','subcategory'=>'rent/kitchen-rent','amount'=>'15000.01','requestId'=>bin2hex(random_bytes(16))];
    $expenses->save($input,'admin');
    $rent=$report(['year'=>(int)substr($month,0,4),'month'=>(int)substr($month,5),'category'=>'rent']);
    check($rent['summary']['cashOutflowPaise']===0&&$rent['summary']['monthlyAdjustmentPaise']===0);
    check(array_sum(array_column($rent['daily'],'expensePaise'))===1500001);
    check(array_sum(array_column($rent['cycles'],'expensePaise'))===1500001);
}
check($report(['year'=>2026,'month'=>12,'category'=>'rent'])['summary']['cashOutflowPaise']===6000004);
$input=array_replace($input,['category'=>'electricity','subcategory'=>'electricity/electricity-bill','amount'=>'3000','paymentStatus'=>'unpaid',
    'paymentDate'=>'','allocation'=>'estimate','allocationFrom'=>'2026-11-01','allocationTo'=>'2026-11-15','requestId'=>bin2hex(random_bytes(16))]);
$estimate=$expenses->save($input,'admin')[1]['data'];
check($report($one)['summary']['estimatedPaise']===20000);
$actual=array_replace($input,['allocation'=>'daily','amount'=>'3300','requestId'=>bin2hex(random_bytes(16)),'revision'=>1,'reason'=>'Actual bill received']);
denied(fn()=>$expenses->save($actual,'admin'),409);
$expenses->save($actual,'admin',$estimate['_id']);
check($report($nov+['category'=>'electricity'])['summary']['expensePaise']===330000&&$report($one)['summary']['estimatedPaise']===0);
echo "PASS daily payroll combinations, P&L, zero earned days, independent cash, fixed periods and replacement.\n";

$plan=['month'=>'2026-11','category'=>'rent','amount'=>'12000','revision'=>0];
$before=$report($nov)['summary'];
$expenses->budget($plan,'admin');
denied(fn()=>$expenses->budget($plan,'admin'),409);
$after=$report($nov);
check($after['summary']===$before);
check(array_column($after['budgets'],null,'category')['rent']['remainingPaise']===-300001);
$bill=$expenses->save(['date'=>$day,'supplier'=>'Fixture','category'=>'rent','subcategory'=>'rent/kitchen-rent','amount'=>'1000',
    'paymentStatus'=>'unpaid','requestId'=>bin2hex(random_bytes(16))],'admin')[1]['data'];
$pay=['amount'=>'350','date'=>$day,'method'=>'UPI','reference'=>'test','requestId'=>bin2hex(random_bytes(16)),'revision'=>1];
$before=$report($one)['summary'];
$expenses->supplierPayment($bill['_id'],$pay,'admin');
$expenses->supplierPayment($bill['_id'],$pay,'admin');
$after=$report($one);
check($after['summary']['cashOutflowPaise']===$before['cashOutflowPaise']+35000&&$after['summary']['expensePaise']===$before['expensePaise']);
check($after['suppliers'][0]['outstandingPaise']===65000);
denied(fn()=>$expenses->supplierPayment($bill['_id'],['amount'=>'651','revision'=>2,'reference'=>'second','requestId'=>bin2hex(random_bytes(16))]+$pay,'admin'),409);
$expenses->supplierPayment($bill['_id'],['reverse'=>$after['suppliers'][0]['payments'][0]['id'],'reason'=>'Mistaken entry','revision'=>2,'requestId'=>bin2hex(random_bytes(16))],'admin');
check($report($one)['summary']===$before);
$merchant='fixture';
$c=$store->put('tiffins',['customerName'=>'Fixture'],true);
$top=$store->put('wallettopups',['customer'=>$c['_id'],'amountPaise'=>100000,'gatewayAccountId'=>'fixture','gatewayEnvironment'=>'live','gatewayPaymentId'=>'pay_fixture','gatewayStatus'=>'captured','gateway'=>'razorpay','status'=>'approved'],true);
$payment=['_id'=>substr(hash('sha256','omt-online|fixture|live|pay_fixture'),0,24),'paymentId'=>'pay_fixture','account'=>$merchant,
    'environment'=>'live','captured'=>true,'currency'=>'INR','purpose'=>'wallet','reference'=>$top['_id'],'customer'=>$c['_id'],
    'allocation'=>'allocated','createdAtProvider'=>strtotime($day.'T10:00:00+05:30'),'amountPaise'=>100000,'feePaise'=>2360,'taxPaise'=>360];
$store->put('razorpayonlinepayments',$payment,true);
$store->put('razorpayonlinepayments',['_id'=>str_repeat('b',24),'environment'=>'test']+$payment,true);
$fees=(new OMT\Expenses($store,$merchant))->report($one+['source'=>'gateway'])[1]['data'];
check(count($fees['gatewayCosts'])===1&&$fees['gatewayCosts'][0]['basePaise']===2000);
check($fees['summary']['expensePaise']===2360&&$fees['summary']['cashOutflowPaise']===0);
echo "PASS budget isolation, supplier replay, overpayment, reversal and tax-inclusive gateway deductions.\n";
