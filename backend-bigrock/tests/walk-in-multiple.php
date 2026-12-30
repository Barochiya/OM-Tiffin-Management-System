<?php
declare(strict_types=1);
// Several open walk-in orders for one customer. Synthetic records only.
require __DIR__.'/billing.php';
require_once dirname(__DIR__).'/expenses.php';
$zone=new DateTimeZone('Asia/Kolkata');
$date=fn(string $offset)=>(new DateTimeImmutable('now',$zone))->modify($offset)->format('Y-m-d');
$s=new BillingMemoryStore();$walk=new OMT\WalkIns($s);$n=0;
$uuid=function()use(&$n){return sprintf('%08d-0000-4000-8000-000000000000',++$n);};
$person=fn($name)=>$s->put('walkincustomers',['customerName'=>$name,'phone'=>'0000000000'],true)['_id'];
$post=fn($id,$body)=>$walk->approve($id,$body+['method'=>'Cash','reference'=>'','requestId'=>$uuid()],'admin')[1]['data'];
$order=fn($id,$day,$lines,$paid,$extra=[])=>$post($id,$extra+['newOrder'=>true,'serviceDate'=>$day,'backdateReason'=>'Synthetic',
    'total'=>(string)array_sum(array_map(fn($l)=>$l[1]*$l[2],$lines)),'amount'=>(string)$paid,
    'type'=>$paid==0?'Pending':($paid==array_sum(array_map(fn($l)=>$l[1]*$l[2],$lines))?'Full':'Partial'),'paymentDate'=>$day,
    'items'=>array_map(fn($l)=>['mealType'=>$l[0],'quantity'=>$l[1],'rate'=>(string)$l[2]],$lines)]);
$pay=fn($id,$amount,$extra=[])=>$post($id,$extra+['type'=>$amount*100===$s->get('walkincustomers',$id)['totalPaise']-0?'Full':'Partial','amount'=>(string)$amount,'total'=>(string)($s->get('walkincustomers',$id)['totalPaise']/100)]);
$due=fn($id)=>OMT\WalkIns::ledger($s->get('walkincustomers',$id))['duePaise'];
$tally=function()use($s,$date){$r=(new OMT\Expenses($s))->report(['from'=>$date('first day of last month'),'to'=>$date('now')])[1]['data'];$d=(new OMT\Dashboard($s))->financialReport([])[1]['data'];
    return ['revenue'=>$r['summary']['walkInRevenuePaise'],'received'=>$r['summary']['walkInReceiptsPaise'],'qty'=>$r['summary']['walkInQty'],'orders'=>$r['summary']['walkInOrders'],
        'dashRevenue'=>(int)round(100*array_sum(array_column($d['revenue'],'grossAmount'))),'dashReceived'=>(int)round(100*array_sum(array_column($d['collections'],'amount'))),
        'due'=>(int)round(100*array_sum(array_column($d['outstanding'],'outstanding')))];};

$a=$person('Example');
$order($a,$date('-2 days'),[['Lunch',2,80]],100);check($due($a)===6000);
$order($a,$date('-1 day'),[['Lunch',1,100]],0);check($due($a)===16000);
$row=$order($a,$date('now'),[['Dinner',1,120]],50);
$l=OMT\WalkIns::ledger($row);
check([$l['totalOrders'],$l['totalTiffins'],$l['totalPaise'],$l['receivedPaise'],$l['duePaise'],$l['reconciled']]===[3,4,38000,15000,23000,true]);
check(array_column($l['orders'],'totalPaise')!==[]&&count(array_unique(array_column($l['orders'],'id')))===3);
check(count($row['payments'])===2&&array_sum(array_column($row['unpaidOrders'],'totalPaise'))===22000);
$t=$tally();check([$t['revenue'],$t['received'],$t['qty'],$t['orders'],$t['dashRevenue'],$t['dashReceived'],$t['due']]===[38000,15000,4,3,38000,15000,23000]);

// Automatic split settles the oldest service date first and never adds revenue.
$request=['type'=>'Partial','amount'=>'100','total'=>'380','method'=>'UPI','reference'=>'SYN-1','requestId'=>$uuid(),'expectedDuePaise'=>23000];
$before=$s->records;
denied(fn()=>$walk->approve($a,['expectedDuePaise'=>1]+$request,'admin'),409);
denied(fn()=>$walk->approve($a,['type'=>'Full']+$request,'admin'),400);
denied(fn()=>$walk->approve($a,['amount'=>'231']+$request,'admin'),409);
check($s->records===$before);
$row=$walk->approve($a,$request,'admin')[1]['data'];
$parts=array_slice($row['payments'],2);
check(array_column($parts,'amount')==[60,40]&&count(array_unique(array_column($parts,'settlementId')))===1);
$l=OMT\WalkIns::ledger($row);check(array_column($l['orders'],'duePaise','totalPaise')==[16000=>0,10000=>6000,12000=>7000]&&$l['duePaise']===13000);
$before=$s->records;
$walk->approve($a,$request,'admin');check($s->records===$before);                       // retry
denied(fn()=>$walk->approve($a,['amount'=>'90']+$request,'admin'),409);                 // same request, other amount
denied(fn()=>$walk->approve($a,['requestId'=>$uuid()]+$request,'admin'),409);           // stale screen
denied(fn()=>$walk->approve($a,['requestId'=>$uuid(),'expectedDuePaise'=>13000]+$request,'admin'),409); // reference reused
check($s->records===$before);
$receipt=OMT\WalkIns::receipt($row,$parts[1]['receiptNo']);
check($receipt['amount']==100&&$receipt['receiptNo']===$parts[0]['receiptNo']&&array_column($receipt['allocations'],'amountPaise')===[6000,4000]&&$receipt['remainingPaise']===6000);
$walk->sendPayment($a,['format'=>'receipt','receiptNo'=>$parts[0]['receiptNo']]);$walk->sendPayment($a,['format'=>'receipt','receiptNo'=>$parts[1]['receiptNo']]);
check(count($s->events)===1);

// Chosen split.
$ids=array_column($l['orders'],'id','totalPaise');
$choose=fn($parts,$amount)=>['type'=>'Partial','amount'=>$amount,'total'=>'380','allocations'=>$parts];
foreach([[['orderId'=>$ids[12000],'amountPaise'=>7100]],[['orderId'=>$ids[16000],'amountPaise'=>7100]]] as $bad)denied(fn()=>$post($a,$choose($bad,'71')),409);
foreach([[['orderId'=>'unknown','amountPaise'=>1000]],[['orderId'=>$ids[12000],'amountPaise'=>900]],[],[['orderId'=>$ids[12000],'amountPaise'=>500],['orderId'=>$ids[12000],'amountPaise'=>500]],[['orderId'=>$ids[12000],'amountPaise'=>-1000]]] as $bad)
    denied(fn()=>$post($a,$choose($bad,'10')),400);
$row=$post($a,$choose([['orderId'=>$ids[12000],'amountPaise'=>7000]],'70'));
check(OMT\WalkIns::ledger($row)['duePaise']===6000&&!isset($row['payments'][4]['settlementId']));
$row=$post($a,['type'=>'Full','amount'=>'60','total'=>'380']);
$l=OMT\WalkIns::ledger($row);
check([$l['totalPaise'],$l['receivedPaise'],$l['duePaise']]===[38000,38000,0]&&array_unique(array_column($l['orders'],'paymentStatus'))===['Paid']);
$t=$tally();check([$t['revenue'],$t['received'],$t['qty'],$t['due']]===[38000,38000,4,0]);

// After settlement a new order starts normally; the history stays.
$row=$order($a,$date('now'),[['Lunch',3,50]],150);
check(OMT\WalkIns::ledger($row)['totalOrders']===4&&$due($a)===0&&$row['totalPaise']===15000);

// Same day, months apart, paid at once while an earlier order is open, and duplicate submission.
$b=$person('Other');
$old=(new DateTimeImmutable('first day of last month',$zone))->format('Y-m-d');
$order($b,$old,[['Lunch',5,90]],0);
$order($b,$date('now'),[['Lunch',1,90]],0);
$again=['newOrder'=>true,'serviceDate'=>$date('now'),'total'=>'90','amount'=>'0','type'=>'Pending','requestId'=>$uuid(),'items'=>[['mealType'=>'Lunch','quantity'=>1,'rate'=>'90']]];
$post($b,$again);$before=$s->records;$post($b,$again);check($s->records===$before);
$row=$order($b,$date('now'),[['Breakfast',2,40]],80);
$l=OMT\WalkIns::ledger($row);check([$l['totalOrders'],$l['totalTiffins'],$l['duePaise'],$l['reconciled']]===[4,9,63000,true]);
check(OMT\WalkIns::ledger($s->get('walkincustomers',$a))['totalOrders']===4); // customers stay apart
$row=$post($b,['type'=>'Full','amount'=>'630','total'=>'710']);
check($due($b)===0&&array_sum(array_column(array_slice($row['payments'],1),'amount'))==630);
$t=$tally();check([$t['revenue'],$t['received'],$t['qty'],$t['due']]===[124000,124000,16,0]);
$month=fn($day)=>(new OMT\Expenses($s))->report(['from'=>$day,'to'=>$day])[1]['data']['summary'];
check($month($old)['walkInRevenuePaise']===45000&&$month($old)['walkInReceiptsPaise']===0);  // earned by service date, collected when paid

// A payment saved by an earlier release against the combined balance still settles the right total.
$c=$person('Earlier release');
$order($c,$date('-1 day'),[['Lunch',1,100]],0);$order($c,$date('now'),[['Lunch',1,200]],0);
$row=$s->get('walkincustomers',$c);
$row['payments'][]=['requestId'=>'x','amount'=>250,'approvedBy'=>'admin','receiptNo'=>'WI-X-1','recordedAt'=>gmdate(DATE_ATOM),'paymentDate'=>$date('now'),'orderTotalPaise'=>30000,'paidAfterPaise'=>25000,'remainingPaise'=>5000,'unpaidOrderId'=>$row['currentUnpaidOrderId']];
$s->put('walkincustomers',$row);
$l=OMT\WalkIns::ledger($row);check(array_column($l['orders'],'duePaise')===[0,5000]&&$l['reconciled']);
check($due($c)===5000&&OMT\WalkIns::ledger($post($c,['type'=>'Full','amount'=>'50','total'=>'300']))['duePaise']===0);
$row=$s->get('walkincustomers',$c);
$row['unpaidOrders'][]=['id'=>'later','generatedAt'=>gmdate(DATE_ATOM,time()+60),'serviceDate'=>$date('-9 days'),'totalPaise'=>7000];$row['totalPaise']+=7000;
check(array_column(OMT\WalkIns::ledger($row)['orders'],'duePaise','id')['later']===7000);  // never absorbed by an older payment
// An old record without the order total on its payment: the total balance stays, can be paid, and nothing is added to it.
$o=$person('Old record');$old=$s->get('walkincustomers',$o);
$old+=['totalPaise'=>40000,'payments'=>[['requestId'=>'old','amount'=>200,'approvedBy'=>'admin','receiptNo'=>'WI-O-1','paymentDate'=>$date('-3 days')]]];$s->put('walkincustomers',$old);
$oldDue=fn()=>$s->get('walkincustomers',$o)['totalPaise']-array_sum(array_map(fn($p)=>OMT\Wallet::paise($p['amount']),$s->get('walkincustomers',$o)['payments']));
check(!OMT\WalkIns::ledger($s->get('walkincustomers',$o))['reconciled']&&$oldDue()===20000);
try{$order($o,$date('now'),[['Lunch',1,100]],0);check(false);}catch(OMT\HttpError $e){check($e->status===409);}
$post($o,['type'=>'Full','amount'=>'200','total'=>'400','expectedDuePaise'=>20000]);check($oldDue()===0);
check(!$s->all('walletaccounts')&&!$s->all('bills'));
echo "PASS several open walk-in orders: separate records, totals, oldest-first and chosen settlement, duplicate and stale protection, one receipt per settlement, revenue once. Synthetic only.\n";
