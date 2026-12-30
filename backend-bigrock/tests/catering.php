<?php
declare(strict_types=1);
// Catering quotations, invoices, payments and packages. Synthetic records only.
require __DIR__.'/announcements.php';
$s=new AnnouncementStore();
$orders=new OMT\SpecialOrders($s);$catering=new OMT\Catering($s);
$token=fn()=>bin2hex(random_bytes(12));
$save=fn($action,$order=[],$extra=[])=>$orders->save(['action'=>$action,'id'=>$order['_id']??null,'revision'=>$order['revision']??null,'requestId'=>$token(),...$extra],'admin')[1]['data'];
$pack=fn($body)=>$catering->savePackage($body+['requestId'=>$token()],'admin')[1]['data'];
$part=fn($name,$quantity=1,$unit='portion')=>['description'=>$name,'quantity'=>$quantity,'unit'=>$unit];
$today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$days=function()use($orders,$today){$d=['2026-01-05'=>0,'2026-02-10'=>0,$today=>0];$d=array_map(fn()=>['specialRevenuePaise'=>0,'specialReceiptsPaise'=>0,'paymentReceivedPaise'=>0],$d);$orders->addToDays($d);
    return ['revenue'=>array_sum(array_column($d,'specialRevenuePaise')),'cash'=>array_sum(array_column($d,'specialReceiptsPaise')),'days'=>$d];};

// Packages
$p=$pack(['name'=>'Gujarati Lunch','meal'=>'Lunch','price'=>'180','description'=>'Full plate','included'=>[$part('Roti',4,'piece'),$part('Sabji',2),$part('Dal')]]);
check($p['revision']===1&&$p['active']&&count($p['included'])===3,'Package saved');
denied(fn()=>$pack(['name'=>'gujarati lunch','meal'=>'Lunch','price'=>'1']),409);
denied(fn()=>$pack(['name'=>'Priced content','meal'=>'Lunch','price'=>'1','included'=>[$part('Roti')+['rate'=>5]]]),400);
foreach ([['price'=>'0'],['price'=>'-5'],['meal'=>'Snack'],['name'=>' ']] as $bad) denied(fn()=>$pack($bad+['name'=>'Bad','meal'=>'Lunch','price'=>'10']),400);

$line=['description'=>$p['name'],'quantity'=>100,'rate'=>'180','pricing'=>'item','meal'=>'Lunch','included'=>$p['included'],'packageId'=>$p['_id'],'instructions'=>'Less spicy'];
$details=['orderType'=>'catering','name'=>'Sample customer','mobile'=>'9000000001','validUntil'=>'2099-01-01','menuConfirmed'=>true,'items'=>[$line],'total'=>1800000];
$make=fn($change=[])=>$save('quote',[],['details'=>$change+$details]);
foreach ([['total'=>1700000,409],['items'=>[],400],['items'=>[['quantity'=>'2.5']+$line],400],['items'=>[['rate'=>'0']+$line],400],['items'=>[['included'=>[$part('x')+['rate'=>1]]]+$line],400],
    ['menuConfirmed'=>false,400],['discount'=>'18001',400],['tax'=>5,400],['advanceRequired'=>'18001',400],['guests'=>'-1',400],['eventMeals'=>['Supper'],400],['mobile'=>'123',400],['orderType'=>'other',400]] as $bad) {
    $status=array_pop($bad);denied(fn()=>$make($bad),$status);
}
$q=$make();
check($q['details']['total']===1800000&&$q['details']['items'][0]['pricing']==='package'&&$q['quoteStatus']==='Draft'&&$q['paymentStatus']===null,'100 plates at 180');
check($s->get('specialorders',$q['_id'])['quoteStatus']==='Catering draft','Earlier releases refuse to edit a catering draft');
denied(fn()=>$make(),409);
check($days()['revenue']===0&&$days()['cash']===0,'A quotation is not revenue or a payment');
denied(fn()=>$save('convert',$q),409);

// Draft revision: more dishes, chargeable items, charges and discount.
$full=['eventName'=>'Family function','eventAt'=>'2099-02-01T12:30','location'=>'Community hall','guests'=>'150','eventMeals'=>['Dinner','Lunch'],'delivery'=>'500','serviceCharge'=>'300','otherCharges'=>'200','discount'=>'10','discountType'=>'percent','advanceRequired'=>'5000',
    'items'=>[$line,['description'=>'Breakfast plate','quantity'=>50,'rate'=>'60.50','pricing'=>'item','meal'=>'Breakfast','included'=>[]],['description'=>'Water bottle','quantity'=>100,'unit'=>'piece','rate'=>'10','pricing'=>'extra','meal'=>'Lunch']]];
$expected=(int)round((1800000+302500+100000)*0.9)+100000;
$q=$save('edit',$q,['details'=>['total'=>$expected]+$full+$details]);
check($q['details']['total']===$expected&&$q['details']['other']==500&&$q['details']['serviceCharge']==300&&$q['details']['eventMeals']===['Lunch','Dinner'],'Charges and discount');
check($q['details']['subtotal']+50000+50000-$q['details']['deduction']===$q['details']['total'],'Delivery and other fields reconcile for every reader');
check($q['history'][1]['snapshot']['total']===1800000,'Earlier draft kept');

// Package edits never reach an issued document.
$before=$s->get('specialorders',$q['_id']);
$p=$pack(['id'=>$p['_id'],'revision'=>1,'name'=>'Gujarati Lunch','meal'=>'Lunch','price'=>'220','included'=>[$part('Puri',5)]]);
check($p['price']==220&&$p['history'][1]['before']['price']==180&&$s->get('specialorders',$q['_id'])===$before,'Price snapshot');
denied(fn()=>$pack(['id'=>$p['_id'],'revision'=>1,'name'=>'Stale','meal'=>'Lunch','price'=>'1']),409);
$p=$pack(['id'=>$p['_id'],'revision'=>2,'action'=>'archive']);check(!empty($p['archivedAt']),'Archived');
denied(fn()=>$pack(['id'=>$p['_id'],'revision'=>3,'action'=>'archive']),409);
$p=$pack(['id'=>$p['_id'],'revision'=>3,'action'=>'restore']);check(empty($p['archivedAt'])&&count($p['history'])===4,'Restored');

// Advance before the invoice, one conversion only, then partial and final payments.
$q=$save('accept',$save('sent',$q));
$pay=fn($o,$amount,$ref,$date='2026-01-05T10:00',$token='')=>$orders->save(['action'=>'payment','id'=>$o['_id'],'revision'=>$o['revision'],'requestId'=>$token?:bin2hex(random_bytes(12)),
    'payment'=>['method'=>'UPI','verified'=>true,'date'=>$date,'amount'=>$amount,'reference'=>$ref]],'admin')[1]['data'];
denied(fn()=>$save('cancel-quote',$save('accept',$make(['notes'=>'Paid'])),[]),400);
$paid=$pay($q,'5000','ADV-1');
denied(fn()=>$save('cancel-quote',$paid,['reason'=>'x']),409);
check($days()['revenue']===0&&$days()['cash']===500000,'An advance is a collection, not revenue');
$body=['action'=>'convert','id'=>$paid['_id'],'revision'=>$paid['revision'],'requestId'=>$token()];
$first=$orders->save($body,'admin');check($orders->save($body,'admin')===$first,'A repeated click returns the same invoice');
$i=$first[1]['data'];
denied(fn()=>$save('convert',$paid),409);denied(fn()=>$save('convert',$i),409);
check($i['details']===$q['details']&&$i['quotation']===$q['quotation']&&$i['received']===500000&&$i['due']===$expected-500000&&$i['payments'][0]['advance'],'Conversion carries everything once');
check($days()['revenue']===$expected&&$days()['cash']===500000,'Revenue once on issue');
$retry=$token();$i=$pay($i,'8000','PAY-2','2026-02-10T10:00',$retry);
check($pay(['revision'=>$i['revision']-1]+$i,'8000','PAY-2','2026-02-10T10:00',$retry)['received']===1300000,'Retry adds nothing');
check($i['paymentStatus']==='Partially Paid'&&$days()['days']['2026-02-10']['specialReceiptsPaise']===800000,'Collected on its own date');
denied(fn()=>$pay($i,'99999','PAY-3'),409);denied(fn()=>$save('cancel',$i,['reason'=>'x']),409);
$i=$pay($i,(string)($i['due']/100),'PAY-4');
check($i['paymentStatus']==='Fully Paid'&&$i['due']===0&&$days()['cash']===$expected&&$days()['revenue']===$expected,'Paid in full');
denied(fn()=>$save('edit',$i,['details'=>$details]),409);

// Direct invoice, duplicate protection and cancellation.
$direct=['details'=>['notes'=>'Direct']+$details];
$b=$save('bill',[],$direct);denied(fn()=>$save('bill',[],$direct),409);
check($b['invoice']&&empty($b['quotation'])&&$b['due']===1800000&&$days()['revenue']===$expected+1800000,'Direct invoice');
$b=$save('cancel',$b,['reason'=>'Event cancelled']);check($days()['revenue']===$expected,'Cancelled invoice is not revenue');
$c=$save('cancel-quote',$make(['notes'=>'Cancel']),['reason'=>'Customer request']);
check($c['quoteStatus']==='Cancelled','Quotation cancelled');denied(fn()=>$save('accept',$c),409);
$general=$save('quote',[],['details'=>['name'=>'General','mobile'=>'9000000001','address'=>'A','validUntil'=>'2099-01-01','eventAt'=>'2099-01-01T10:00','items'=>[['quantity'=>1,'unit'=>'box','rate'=>100,'description'=>'Box']]]]);
check($s->get('specialorders',$general['_id'])['quoteStatus']==='Draft','General drafts are stored as before');
check(!isset($general['details']['orderType'])&&!array_key_exists('eventName',$general['details']),'General orders are stored as before');denied(fn()=>$save('cancel-quote',$general,['reason'=>'x']),409);

// The same approved templates and values are used; only the attached PDF differs.
$source=file_get_contents(dirname(__DIR__).'/special-orders.php');
foreach (["\$template='om_tiffin_quotation';\$values=[\$order['quotation']]","\$template='om_tiffin_bill';\$values=[\$name,\$invoice,","\$template='om_tiffin_payment_receipt'"] as $contract) check(str_contains($source,$contract),'Template contract');
[$template,$values]=OMT\SpecialOrders::paymentMessage($i,end($i['payments']));
check($template==='om_manual_payment_completed'&&count($values)===7,'Payment template unchanged');
check(!$s->events&&!array_intersect(array_keys($s->data),['tiffins','bills','payments','dailyentries','wallettransactions','websitemenus']),'No message and no other record');
echo "PASS catering quotation, revision, advance, single conversion, payments, cancellation, packages with price snapshots and unchanged templates. Synthetic only.\n";
