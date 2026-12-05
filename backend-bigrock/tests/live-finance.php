<?php
declare(strict_types=1);
require __DIR__.'/expenses.php';

$store=new ExpenseMemoryStore();
$billing=new OMT\Billing($store);
$expenses=new OMT\Expenses($store);
$query=['year'=>2026,'month'=>11,'cycle'=>1];
$report=fn(array $q)=>$expenses->report($q)[1]['data'];
$expect=function(array $actual,array $expected):void {
    foreach($expected as $key=>$value){
        if(!isset($actual[$key])||$actual[$key]!=$value){
            throw new RuntimeException("$key expected $value, got ".json_encode($actual[$key]??null));
        }
    }
};
$store->put('prices',['lunch'=>90,'dinner'=>90],true);
$person=$store->put('tiffins',['customerName'=>'Synthetic finance customer'],true);
$id=$person['_id'];
$entry=['customer'=>$id,'date'=>'2026-11-01','lunchQty'=>6,'dinnerQty'=>4];
$billing->saveDaily($entry);
$billing->saveDaily($entry);
$expenses->save(['date'=>'2026-11-01','amount'=>'500','category'=>'groceries','subcategory'=>'groceries/general-grocery','title'=>'Synthetic food','requestId'=>'live-finance-test-0001'],'synthetic');
$before=$store->records;
$a=$report($query);
$expect($a['summary'],['lunchQty'=>6,'dinnerQty'=>4,'totalQty'=>10,'liveRevenuePaise'=>90000,'generatedBillPaise'=>0,'unbilledRevenuePaise'=>90000,'paymentReceivedPaise'=>0,'expensePaise'=>50000,'operatingResultPaise'=>40000,'cashResultPaise'=>-50000]);
check($before===$store->records);
$invoice=$billing->generate([...$query,'cycle'=>'1','customer'=>$id])[1]['data'];
$b=$report($query);
$expect($b['summary'],['totalQty'=>10,'liveRevenuePaise'=>90000,'generatedBillPaise'=>90000,'incomePaise'=>90000,'unbilledRevenuePaise'=>0,'outstandingPaise'=>90000]);
$receipt=$billing->addPayment(['customer'=>$id,'bill'=>$invoice['_id'],'amount'=>600,'paymentMethod'=>'Cash','requestId'=>'live-finance-payment-01'],'synthetic')[1];
// The write path stamps server time. Pin the receipt date in memory for this historical fixture.
$store->put('payments',[...$receipt,'paymentDate'=>'2026-11-02T08:00:00Z']);
$c=$report($query);
$expect($c['summary'],['liveRevenuePaise'=>90000,'generatedBillPaise'=>90000,'paymentReceivedPaise'=>60000,'collectionPaise'=>60000,'outstandingPaise'=>30000,'expensePaise'=>50000,'operatingResultPaise'=>40000,'cashResultPaise'=>10000,'netEarningsPaise'=>40000]);
$expect($c['daily'][0],['liveRevenuePaise'=>90000,'expensePaise'=>50000,'paymentReceivedPaise'=>0]);
$expect($c['daily'][1],['paymentReceivedPaise'=>60000]);
$pdfData=$expenses->financialData($query);
check($pdfData['snapshot']===$c['snapshot']&&$pdfData['expenseSummary']===$c['summary']&&$pdfData['daily']===$c['daily']);
denied(fn()=>(new OMT\Documents($store))->financialReport([...$query,'basis'=>'bill-period','snapshot'=>$a['snapshot']]),409);
if(getenv('OMT_FINANCE_PDF_FIXTURE')==='1')echo 'FINANCE_PDF_FIXTURE '.json_encode($pdfData,JSON_THROW_ON_ERROR).PHP_EOL;

foreach([[100,5,0],[110,5,0]]as [$rate,$lunch,$dinner]){
    $extraCustomer=$store->put('tiffins',['pricing'=>['pricingType'=>'custom','lunchPrice'=>$rate]],true);
    $billing->saveDaily(['customer'=>$extraCustomer['_id'],'date'=>'2026-11-15','lunchQty'=>$lunch,'dinnerQty'=>$dinner]);
}
$expect($report($query)['summary'],['totalQty'=>20,'liveRevenuePaise'=>195000]);
$store->put('tiffins',[...$person,'pricing'=>['pricingType'=>'custom','lunchPrice'=>100,'dinnerPrice'=>100]]);
$billing->saveDaily(['customer'=>$id,'date'=>'2026-11-16','lunchQty'=>15,'dinnerQty'=>16,'extraItems'=>[['description'=>'Approved extra portion','amount'=>10]]]);
$expect($report(['year'=>2026,'month'=>11])['summary'],['lunchQty'=>31,'dinnerQty'=>20,'totalQty'=>51,'liveRevenuePaise'=>506000]);
$expect($report([...$query,'from'=>'2026-11-16','to'=>'2026-11-16'])['summary'],['totalQty'=>31,'liveRevenuePaise'=>311000,'unbilledRevenuePaise'=>311000,'chargedExtraItems'=>1]);
$billing->saveDaily([...$entry,'lunchQty'=>7]);
$expect($report($query)['summary'],['totalQty'=>21,'liveRevenuePaise'=>204000,'unbilledRevenuePaise'=>114000]);
$billing->saveDaily($entry);

foreach(['Pending','Rejected','Failed']as $status)$store->put('payments',['customer'=>$id,'amount'=>99,'paymentDate'=>'2026-11-03','status'=>$status],true);
$store->put('wallettopups',['customer'=>$id,'amountPaise'=>40000,'reviewedAt'=>'2026-11-03','status'=>'approved'],true);
$store->put('payments',['customer'=>$id,'bill'=>$invoice['_id'],'amount'=>350,'amountAppliedPaise'=>30000,'excessWalletCreditPaise'=>5000,'paymentDate'=>'2026-11-30T19:00:00Z','status'=>'Success'],true);
$expect($report($query)['summary'],['paymentReceivedPaise'=>60000,'collectionPaise'=>90000]);
$expect($report(['year'=>2026,'month'=>12])['summary'],['paymentReceivedPaise'=>30000,'incomePaise'=>0]);
$store->put('dailyentries',['customer'=>$id,'date'=>'2026-11-02','lunchQty'=>9,'status'=>'Skipped'],true);
$store->put('dailyentries',['customer'=>$id,'date'=>'2026-11-06','lunchQty'=>9,'status'=>'Cancelled'],true);
$store->put('dailyentries',['customer'=>$id,'date'=>'2026-11-03','lunchQty'=>-1],true);
$store->put('dailyentries',['customer'=>$id,'date'=>'2026-11-04','lunchQty'=>1],true);
$store->put('dailyentries',['customer'=>$id,'date'=>'2026-11-01','lunchQty'=>90,'createdAt'=>'2028-01-01'],true);
$expect($report($query)['summary'],['totalQty'=>21,'liveRevenuePaise'=>195000,'unpricedEntries'=>1]);
$store->put('bills',['customer'=>$id,'month'=>12,'year'=>2026,'cycle'=>'1','totalAmount'=>12000,'previousPendingAmount'=>2000,'pendingAmount'=>12000,'status'=>'Pending'],true);
$expect($report(['year'=>2026,'month'=>12])['summary'],['generatedBillPaise'=>1200000,'incomePaise'=>1000000]);
$leap=$report(['year'=>2024,'month'=>2,'cycle'=>2]);
check($leap['dateRange']===['from'=>'2024-02-16','to'=>'2024-02-29']&&count($leap['daily'])===14);
$empty=$report(['year'=>2025,'month'=>12,'from'=>'2025-12-31','to'=>'2026-01-01']);
check(count($empty['daily'])===2&&$empty['daily'][1]['date']==='2026-01-01');
$expect($empty['summary'],['liveRevenuePaise'=>0,'totalQty'=>0,'cashResultPaise'=>0]);
$billing->saveDaily(['customer'=>$id,'date'=>'2026-11-30','lunchQty'=>25,'dinnerQty'=>20]);
$expect($report([...$query,'from'=>'2026-11-30','to'=>'2026-11-30'])['summary'],['lunchQty'=>25,'dinnerQty'=>20,'totalQty'=>45]);
echo "PASS live finance A–M and O–Q scenarios, partial-price reporting, read-only calculation and shared PDF snapshot. Synthetic only.\n";
