<?php
declare(strict_types=1);
require __DIR__.'/special-orders.php';

$store=new AnnouncementStore();
$service=new OMT\SpecialOrders($store);
$product=$store->put('websitemenus',['name'=>'Sample sweet','unit'=>'kg','price'=>800,'active'=>true,'revision'=>1],true);
$item=['productId'=>$product['_id'],'productRevision'=>1,'description'=>'Sample sweet','pricing'=>'item','meal'=>'Special / Bulk','baseUnit'=>'kg','unit'=>'g','rate'=>'800','mode'=>'amount'];
$base=['name'=>'Synthetic','address'=>'Fixture','mobile'=>'9000000001','pricingVersion'=>2,'menuConfirmed'=>true];
$bill=function(array $rows,int $total,array $extra=[],array $fields=[])use($base){
    return ['action'=>'bill','requestId'=>bin2hex(random_bytes(16)),'details'=>$base+['items'=>$rows,'total'=>$total]+$fields]+$extra;
};
$apply=fn($body)=>$service->save($body,'fixture')[1]['data'];
foreach([100=>125,200=>250,300=>375,400=>500,500=>625,800=>1000,80=>100] as $amount=>$qty){
    $line=$item+['quantity'=>(string)$qty,'requested'=>(string)$amount,'linePaise'=>$amount*100];
    $body=$bill([$line],$amount*100);
    $order=$apply($body);
    check($order['due']===$amount*100 && !$order['payments'] && !$store->events,'Unpaid without notification');
    check($apply($body)===$order,'Replay returns same invoice');
}
foreach([['piece','piece','0.5'],['kg','L','1'],['kg','g','0'],['kg','g','-1'],['kg','kg','0.0001']]as[$unit,$baseUnit,$quantity]){
    $bad=compact('unit','baseUnit','quantity')+['productId'=>'','mode'=>'quantity','linePaise'=>80000]+$item;
    denied(fn()=>$apply($bill([$bad],80000)),400);
}
denied(fn()=>$apply($bill([['mode'=>'quantity']+$line],8000)),409);
denied(fn()=>$apply($bill([['requested'=>'79.99']+$line],8000)),400);
denied(fn()=>$apply($bill([['rate'=>'0']+$line],8000)),400);
denied(fn()=>$apply($bill([$line],7999)),409);
$rows=[];
foreach([['kg','kg','0.5',800,40000],['L','ml','250',70,1750],['dozen','piece','3',120,3000]] as [$baseUnit,$unit,$quantity,$rate,$linePaise]){
    $rows[]=compact('baseUnit','unit','quantity','rate','linePaise')+['description'=>'Custom','meal'=>'Lunch','pricing'=>'item'];
}
$fields=['delivery'=>10,'other'=>5,'discount'=>10,'discountType'=>'percent'];
$payment=['amount'=>'417.75','verified'=>true,'date'=>'2026-01-01T10:00','method'=>'UPI','reference'=>'manual-reference'];
foreach([['verified'=>false],['amount'=>'420'],['amount'=>'200'],['reference'=>'']] as $override){
    $before=$store->data;
    denied(fn()=>$apply($bill($rows,41775,['payment'=>$override+$payment],$fields)),($override['amount']??0)==420?409:400);
    check($store->data===$before,'Failed paid invoice leaves no records');
}
$request=$bill($rows,41775,['payment'=>$payment],$fields);
$paid=$apply($request);
check($paid['paymentStatus']==='Fully Paid' && $paid['due']===0 && count($paid['payments'])===1,'Paid invoice with exact costs');
check($apply($request)===$paid,'Paid replay');
denied(fn()=>$apply($bill($rows,41775,['payment'=>$payment],$fields)),409);
$store->put('websitemenus',['revision'=>2,'price'=>900]+$product);
denied(fn()=>$apply($bill([$line],8000)),409);
check($store->get('specialorders',$order['_id'])['details']['total']===8000,'Existing invoice price preserved');
echo "PASS exact units, by amount, agreed rates, multi-line charges, atomic settlement, stale price, invalid inputs, idempotency and unpaid isolation.\n";
$catalog=new OMT\Catalog(new AnnouncementStore());
$sample=['name'=>'Test item','price'=>750,'mealType'=>'Both','active'=>true,'unit'=>'kg','isAvailable'=>false,'itemKind'=>'extra'];
$new=$catalog->saveMenu($sample,null,'fixture')[1]['data'];
check(!$new['isAvailable']&&$new['price']==750,'Private product created');
denied(fn()=>$catalog->saveMenu($sample,null,'fixture'),409);
denied(fn()=>$catalog->saveMenu($sample,$new['_id'],'fixture'),409);
$incoming=['action'=>'payment','requestId'=>bin2hex(random_bytes(16)),'id'=>$order['_id'],'revision'=>$order['revision'],
    'payment'=>['method'=>'Cash','amount'=>'20','date'=>'2026-01-01T12:00','verified'=>true,'notify'=>true]];
$partial=$service->save($incoming,'fixture');
$stored=$partial[1]['data'];
check($stored['due']===6000&&$stored['payments'][0]['outstandingPaise']===6000,'Partial payment recorded');
$failure=$service->afterPayment($partial,'fixture',fn($body)=>throw new RuntimeException());
check($failure[1]['receiptDelivery']==='unconfirmed'&&$service->save($incoming,'fixture')===$partial,'Notification failure cannot undo payment');
$queue=function($body)use($store,$stored){
    check($body['receipt']===$stored['payments'][0]['receipt'],'Correct receipt');
    $store->put('specialorderdeliveries',['identity'=>$body['id'].':receipt:'.$body['receipt'],'status'=>'queued'],true);
};
check($service->afterPayment($partial,'fixture',$queue)[1]['receiptDelivery']==='queued','Authorized enqueue after payment');
check($service->afterPayment($partial,'fixture',$queue)[1]['receiptDelivery']==='queued'&&count($store->all('specialorderdeliveries'))===1,'Suppress replay');
denied(fn()=>$service->save(['requestId'=>bin2hex(random_bytes(16))]+$incoming,'fixture'),409);
check($service->afterPayment([200,['data'=>$order]],'fixture',$queue)===[200,['data'=>$order]],'No unpaid send');
echo "PASS synthetic product creation, private default, stale revision, partial receipt balance, mock post-commit failure and duplicate handling.\n";

$rows[0]['description']='Synthetic paid item';
$atIssue=$apply($bill($rows,41775,['payment'=>['notify'=>true,'reference'=>'issued-demo']+$payment],$fields));
$settle=function($invoice,$amount)use($apply,$incoming){
    return $apply(['requestId'=>bin2hex(random_bytes(16)),'id'=>$invoice['_id'],'revision'=>$invoice['revision'],
        'payment'=>['amount'=>$amount,'date'=>'2026-01-02T00:01']+$incoming['payment']]+$incoming);
};
$final=$settle($stored,'60');
$rows[0]['description']='Synthetic unpaid item';
$later=$settle($apply($bill($rows,41775,[],$fields)),'417.75');
foreach ([
    [$atIssue,'om_manual_invoice_paid','417.75','417.75','0.00','01/01/2026','Paid in full',true],
    [$stored,'om_manual_partial_payment','80.00','20.00','60.00','01/01/2026','Partially paid',false],
    [$final,'om_manual_payment_completed','80.00','60.00','0.00','02/01/2026','Fully settled',false],
    [$later,'om_manual_payment_completed','417.75','417.75','0.00','02/01/2026','Fully settled',false],
] as [$invoice,$name,$total,$received,$due,$date,$status,$invoicePdf]) {
    $last=$invoice['payments'][array_key_last($invoice['payments'])];
    check(OMT\SpecialOrders::paymentMessage($invoice,$last)===[$name,['Synthetic',$invoice['invoice'],$total,$received,$due,$date,$status],$invoicePdf],'Exact payment document and seven variables');
    $header=['type'=>'HEADER','format'=>'DOCUMENT'];
    $body=['type'=>'BODY','text'=>OMT\SpecialOrders::MANUAL_BODIES[$name]];
    $definition=['name'=>$name,'language'=>'en_GB','status'=>'APPROVED','category'=>'UTILITY','components'=>[$header,$body]];
    OMT\SpecialOrders::verifyTemplate($definition,$name,7,true);
    foreach ([['status'=>'PENDING'],['status'=>'PAUSED'],['status'=>'REJECTED'],['category'=>'MARKETING'],['language'=>'en'],
        ['name'=>'om_tiffin_payment_receipt'],['components'=>[$body]],['components'=>[$header,$header,$body]],
        ['components'=>[$header,['text'=>'Changed '.$body['text']]+$body]]] as $bad)
        denied(fn()=>OMT\SpecialOrders::verifyTemplate($bad+$definition,$name,7,true),409);
}
denied(fn()=>OMT\SpecialOrders::paymentMessage($final,$stored['payments'][0]),409);
echo "PASS four payment scenarios, invoice vs receipt, seven positional values and blocked unapproved or altered definitions.\n";

$event=(object)['created'=>false];
$rows[0]['description']='Event scope fixture';
$newBill=$bill($rows,41775,['payment'=>['notify'=>true,'reference'=>'once-only']+$payment],$fields);
$first=$service->save($newBill,'fixture',$event);
check($event->created,'First notification can be considered only after commit');
$retry=(object)['created'=>false];
check($first===$service->save($newBill,'fixture',$retry)&&!$retry->created,'Idempotent replay cannot trigger a historical receipt');
echo "PASS payment replay cannot trigger delivery after later template approval.\n";
