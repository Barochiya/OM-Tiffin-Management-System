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
$record('electricity','electricity/electricity-bill','3000',['expensePeriod'=>'2026-11','paymentStatus'=>'paid','paymentDate'=>'2026-12-05']);
$record('rent','rent/kitchen-rent','1000',['paymentStatus'=>'unpaid']);
$store->put('businessexpenses',['date'=>'2026-11-20','category'=>'utilities','title'=>'Legacy utility','amountPaise'=>9000,'status'=>'active'],true);
$worker=$store->put('employees',['name'=>'Synthetic worker','joiningDate'=>'2026-11-01','salaryCycleDay'=>1,'active'=>true,'terms'=>[['from'=>'2026-11-01','salaryPaise'=>1500000,'shifts'=>['Lunch'],'deductAbsence'=>false]]],true);
$store->put('salarypayments',['employee'=>$worker['_id'],'month'=>'2026-11','date'=>'2026-12-05','amountPaise'=>1500000,'slipNo'=>'SAL-SYNTHETIC','method'=>'Bank transfer','snapshot'=>['employee'=>['name'=>'Synthetic worker']]],true);
$pg=$store->put('pgcharges',['student'=>'synthetic-pg','month'=>'2026-11','periodStart'=>'2026-11-01','periodEnd'=>'2026-11-30','feePaise'=>200000,'paidPaise'=>200000],true);
$store->put('pgpayments',['student'=>'synthetic-pg','charge'=>$pg['_id'],'month'=>'2026-11','date'=>'2026-12-05','amountPaise'=>200000,'method'=>'UPI','receiptNo'=>'PG-SYNTHETIC'],true);
$store->put('walkincustomers',['customerName'=>'Synthetic walk-in','unpaidOrders'=>[['id'=>'walk-in-1','generatedAt'=>'2026-11-12','totalPaise'=>360000,'items'=>[['mealType'=>'Lunch','quantity'=>10]]]]],true);
$before=$store->records;
$report=fn(array $q)=>$expenses->report($q)[1]['data'];
$nov=['year'=>2026,'month'=>11];
$november=$report($nov);
$december=$report(['year'=>2026,'month'=>12]);
check($november['summary']['salaryExpensePaise']===1500000);
check($november['summary']['monthlyAdjustmentPaise']===1800000);
check($november['summary']['dailyExpensePaise']===339000);
check(array_sum(array_column($november['daily'],'expensePaise'))===339000);
check(array_sum(array_column($november['daily'],'operatingResultPaise'))-$november['summary']['monthlyAdjustmentPaise']===$november['summary']['operatingResultPaise']);
check(count($november['monthlyAdjustments'])===2&&array_column($november['monthlyAdjustments'],'recognizedOn')===[null,null]);
check($november['monthlyAdjustments'][1]['payroll']['periodStart']==='2026-11-01');
check($november['summary']['walkInRevenuePaise']===360000&&$november['summary']['pgRevenuePaise']===200000);
check($november['summary']['walkInQty']===10&&$november['summary']['lunchQty']===10&&$november['summary']['totalQty']===10);
check($december['summary']['cashOutflowPaise']===1800000&&$december['summary']['salaryCashPaise']===1500000);
check($december['actualReceipts'][0]['invoice']===$pg['_id']&&$december['actualReceipts'][0]['month']===11);
check($november['summary']['cashOutflowPaise']===230000&&$november['missingExpensePaymentEvidence']===1);
check($report($nov+['category'=>'vegetables'])['summary']['expensePaise']===200000);
check($report($nov+['category'=>'vegetables','subcategory'=>'vegetables/potato'])['categoryBreakdown'][0]['quantities']['kg']===2500);
check($report($nov+['category'=>'gas'])['entries'][0]['_id']===$gas['_id']);
check($report($nov+['cycle'=>2])['summary']['salaryExpensePaise']===0);
check($report($nov+['cycle'=>2])['monthlyAdjustments']===[]);
check($report($nov+['scope'=>'range','from'=>'2026-11-02','to'=>'2026-11-30'])['monthlyAdjustments']===[]);
check(count($report($nov+['scope'=>'range','from'=>'2026-11-01','to'=>'2026-11-30'])['monthlyAdjustments'])===2);
check($report(['year'=>2026,'month'=>'all'])['summary']['walkInRevenuePaise']===360000);
check($report(['year'=>'all','month'=>'all'])['summary']['pgRevenuePaise']===200000);
check($report(['year'=>2026,'month'=>'all','scope'=>'range','from'=>'2026-11-20','to'=>'2026-12-05'])['summary']['cashOutflowPaise']===2030000);
check($store->records===$before);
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
