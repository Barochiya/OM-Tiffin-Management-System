<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
final class CombinedStore extends AccountStore {
    public function prepareCollections(array $names):void{}
    public function put(string $c,array $d,bool $insert=false):array{$d['_id']??=bin2hex(random_bytes(12));if($insert)$d['createdAt']??=gmdate('c');return parent::put($c,$d,$insert);}
}
date_default_timezone_set('Asia/Kolkata');
// Two closed cycles in a past month, so no date in this test depends on today.
$first=new DateTimeImmutable('first day of last month');$ym=$first->format('Y-m');
$c1=['month'=>(int)$first->format('n'),'year'=>(int)$first->format('Y'),'cycle'=>'1'];$c2=['cycle'=>'2']+$c1;
$extra=function($s,string $customer,string $day,int $tiffins,int $items):string {
    $lines=[['_id'=>'a','kind'=>'tiffin','name'=>'Extra Lunch Tiffin','unit'=>'tiffin','quantity'=>$tiffins,'approvedQuantity'=>$tiffins,'ratePaise'=>10000],
        ['_id'=>'b','kind'=>'extra','name'=>'Roti','unit'=>'piece','quantity'=>$items,'approvedQuantity'=>$items,'ratePaise'=>855]];
    $lines=array_values(array_filter($lines,fn($l)=>$l['quantity']));
    $sum=fn($kind)=>array_sum(array_map(fn($l)=>$l['kind']===$kind?$l['quantity']*$l['ratePaise']:0,$lines));
    return $s->put('approvedextras',['customer'=>$customer,'day'=>$day,'meal'=>'Lunch','version'=>1,'lines'=>$lines,'corrections'=>[],
        'tiffinQuantity'=>$tiffins,'tiffinPaise'=>$sum('tiffin'),'itemPaise'=>$sum('extra'),'totalPaise'=>$sum('tiffin')+$sum('extra')],true)['_id'];
};
$setup=function(bool $extras,bool $wallet,int $advance,int $tiffins=2,int $items=3)use($ym,$extra):array {
    $s=new CombinedStore();
    $s->put('prices',['breakfast'=>40,'lunch'=>90,'dinner'=>80],true);
    $id=$s->put('tiffins',['_id'=>str_repeat('a',24),'customerName'=>'Sample','status'=>'Active','mealType'=>'Both','barcode'=>'T-1','phone'=>'9999999999','advanceBalance'=>$advance],true)['_id'];
    if($wallet){$w=new OMT\Wallet($s);$w->activate($id,$w->preview($id)['fingerprint'],'admin');}
    $b=new OMT\Billing($s);
    foreach(['05','20'] as $day)$b->saveDaily(['customer'=>$id,'date'=>$ym.'-'.$day,'lunchQty'=>2,'extraItems'=>[['description'=>'Curd','amount'=>10]]]);
    if($extras)$extra($s,$id,$ym.'-05',$tiffins,$items);
    return [$s,$b,$id];
};
$bills=fn($s)=>array_values($s->data['bills']??[]);
$paise=fn($v)=>OMT\Wallet::paise($v);
// Everything except IDs, times and the payment fields that name the extras part.
$strip=function($v)use(&$strip){if(!is_array($v))return $v;foreach(['_id','createdAt','updatedAt','generatedAt','approvedAt','reversedAt','source','payment','bill','receiptNo','paymentDate','previousPendingBill','carriedForwardTo','event','sequence'] as $k)unset($v[$k]);return array_map($strip,$v);};
// Payments for extras leave a zero-value wallet entry, so compare the entries that move money.
$money=fn($s)=>$strip(array_map(fn($c)=>array_values(array_filter($s->data[$c]??[],fn($d)=>$c!=='wallettransactions'||$d['amountPaise']!==0)),['dailyentries','walletaccounts','wallettransactions','tiffins']));
$regular=fn($s)=>$strip(array_map(function($b){$b=OMT\BillExtras::regular($b);unset($b['approvedExtras'],$b['carriedForward']);$b['directPaymentsAppliedPaise']??=0;ksort($b);return $b;},$bills($s)));
$same=function($a,$b,string $step)use($money,$regular,$strip){
    if(json_encode($money($a))!==json_encode($money($b)))throw new RuntimeException("$step: wallet, advance or entries differ");
    // Whole rupees may be int or float, so compare values.
    if($regular($a)!=$regular($b))throw new RuntimeException("$step: regular bill differs ".json_encode([$regular($a),$regular($b)]));
};
$valid=function($s)use($bills){foreach($bills($s) as $bill)if(($bill['status']??'')!=='Cancelled')(new OMT\BillDues($s))->amount($bill);};

// Twin stores: with and without extras. The regular side must match after every step.
foreach([[false,0],[false,100],[false,500],[true,0],[true,100],[true,500]] as [$wallet,$advance]){
    $name=($wallet?'wallet':'no wallet').' advance '.$advance;
    [$a,$ab,$id]=$setup(true,$wallet,$advance);[$z,$zb]=$setup(false,$wallet,$advance);
    foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c1);
    $same($a,$z,$name.' generate');$bill=$bills($a)[0];$plain=$bills($z)[0];
    check(!isset($plain['approvedExtras'])&&$plain['totalAmount']==190);
    check([$bill['approvedExtras']['tiffinPaise'],$bill['approvedExtras']['itemPaise'],$bill['approvedExtras']['totalPaise']]===[20000,2565,22565]);
    check($paise($bill['totalAmount'])===19000+22565&&$paise($bill['pendingAmount'])===$paise($plain['pendingAmount'])+22565&&$bill['lunchQty']==2&&$bill['extraAmount']==10);
    $valid($a);$valid($z);
    // Generating again never adds them twice.
    foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c1);
    check($bills($a)[0]['totalAmount']===$bill['totalAmount']&&count($bills($a))===1&&$bills($a)[0]['invoiceNo']===$bill['invoiceNo']);$same($a,$z,$name.' regenerate');
    // Pay exactly the regular balance, then part of the extras, then the rest.
    $due=$plain['pendingAmount'];
    if($due>0){foreach([$ab,$zb] as $b)$b->addPayment(['customer'=>$id,'bill'=>$b===$ab?$bill['_id']:$plain['_id'],'amount'=>$due,'paymentMethod'=>'Cash']);$same($a,$z,$name.' regular payment');
        check($bills($a)[0]['status']==='Partial'&&$paise($bills($a)[0]['pendingAmount'])===22565&&$bills($a)[0]['approvedExtras']['paidPaise']===0);}
    $part=$ab->addPayment(['customer'=>$id,'bill'=>$bill['_id'],'amount'=>100,'paymentMethod'=>'Cash']);$same($a,$z,$name.' part of extras');
    check($bills($a)[0]['approvedExtras']['paidPaise']===10000&&$paise($bills($a)[0]['pendingAmount'])===12565);$valid($a);
    $payment=array_values(array_filter($a->data['payments'],fn($p)=>($p['extrasAppliedPaise']??0)===10000))[0];
    $ab->reversePayment($payment['_id'],['reason'=>'Entered twice'],'admin');
    check($bills($a)[0]['approvedExtras']['paidPaise']===0&&$paise($bills($a)[0]['pendingAmount'])===22565);$valid($a);
    if(!$wallet)$same($a,$z,$name.' reversal');
    else check((new OMT\Wallet($a))->account($id)['balancePaise']===(new OMT\Wallet($z))->account($id)['balancePaise']);
    $ab->addPayment(['customer'=>$id,'bill'=>$bill['_id'],'amount'=>125.65+100,'paymentMethod'=>'Cash']);
    check($bills($a)[0]['status']==='Paid'&&$bills($a)[0]['pendingAmount']==0);$valid($a);
    // Regenerating a paid invoice keeps it paid.
    $ab->generate(['customer'=>$id]+$c1);check($bills($a)[0]['status']==='Paid'&&$paise($bills($a)[0]['totalAmount'])===41565);
}

// Overpayment: only the amount above the full invoice becomes credit.
foreach([false,true] as $wallet){
    [$s,$b,$id]=$setup(true,$wallet,0);$b->generate(['customer'=>$id]+$c1);$bill=$bills($s)[0];
    $credit=fn()=>$wallet?(new OMT\Wallet($s))->account($id)['balancePaise']:$paise($s->get('tiffins',$id)['advanceBalance']);
    $b->addPayment(['customer'=>$id,'bill'=>$bill['_id'],'amount'=>450,'paymentMethod'=>'Cash']);
    // The wallet already carries a debit for the uninvoiced 20th.
    check($credit()===45000-41565-($wallet?19000:0)&&$bills($s)[0]['status']==='Paid'&&$bills($s)[0]['approvedExtras']['paidPaise']===22565);
}

// Tiffins only, items only, and extras without any regular meal.
foreach([[1,0,10000],[0,2,1710]] as [$t,$i,$want]){
    [$s,$b,$id]=$setup(true,false,0,$t,$i);$b->generate(['customer'=>$id]+$c1);
    check($bills($s)[0]['approvedExtras']['totalPaise']===$want&&count($bills($s)[0]['approvedExtras']['lines'])===1&&$paise($bills($s)[0]['totalAmount'])===19000+$want);
}
[$s,$b,$id]=$setup(true,false,500);$s->data['dailyentries']=[];
$b->generate(['customer'=>$id]+$c1);check($paise($bills($s)[0]['totalAmount'])===22565&&($bills($s)[0]['walletAppliedPaise']??0)===0);
check($s->get('tiffins',$id)['advanceBalance']==500&&$bills($s)[0]['paidAmount']==0);
denied(fn()=>$b->generate(['customer'=>$id]+$c2),400);

// Cycle boundaries, other customers and future service days.
[$s,$b,$id]=$setup(false,false,0);$end=$first->modify('last day of this month');
foreach([$ym.'-01',$ym.'-15',$ym.'-16',$end->format('Y-m-d'),$first->modify('-1 day')->format('Y-m-d'),$end->modify('+1 day')->format('Y-m-d')] as $day)$extra($s,$id,$day,1,0);
$extra($s,str_repeat('b',24),$ym.'-10',5,5);
foreach([$c1,$c2] as $c)$b->generate(['customer'=>$id]+$c);
check(array_column($bills($s)[0]['approvedExtras']['lines'],'day')===[$ym.'-01',$ym.'-15']&&array_column($bills($s)[1]['approvedExtras']['lines'],'day')===[$ym.'-16',$end->format('Y-m-d')]);
$tomorrow=(new DateTimeImmutable('tomorrow'))->format('Y-m-d');$extra($s,$id,$tomorrow,1,0);
check(OMT\BillExtras::lines($s,$id,$tomorrow,(new DateTimeImmutable('+2 days'))->format('Y-m-d'))===[]);

// Unpaid balances carry forward once, with extras still apart from the regular carry.
foreach([false,true] as $wallet){
    [$a,$ab,$id]=$setup(true,$wallet,0);[$z,$zb]=$setup(false,$wallet,0);
    foreach([$ab,$zb] as $b)foreach([$c1,$c2] as $c)$b->generate(['customer'=>$id]+$c);
    $same($a,$z,'carry');[$one,$two]=$bills($a);
    check(!empty($one['carriedForward'])&&$paise($two['previousPendingAmount'])===19000+22565&&$paise($two['totalAmount'])===38000+22565&&$two['approvedExtras']['carriedPaise']===22565);$valid($a);
    foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c2);$same($a,$z,'carry regenerate');check($bills($a)[1]['totalAmount']===$two['totalAmount']);
    // The closed invoice keeps its extras, and a request it already charges cannot be corrected.
    $before=$one['approvedExtras'];$late=$extra($a,$id,$ym.'-06',1,0);$ab->generate(['customer'=>$id]+$c1);check($bills($a)[0]['approvedExtras']===$before);
    $ledger=new OMT\ApprovedExtras($a,[]);$row=array_values(array_filter($a->data['approvedextras'],fn($r)=>$r['day']===$ym.'-05'))[0];
    denied(fn()=>$ledger->correct($row['_id'],['version'=>1,'reason'=>'Too late now','quantities'=>['a'=>1]],'admin'),409);
    check(array_column($ledger->listing($c1)[1]['data']['rows'],'billing','_id')[$late]==='closed');
    $ab->addPayment(['customer'=>$id,'bill'=>$two['_id'],'amount'=>$two['pendingAmount'],'paymentMethod'=>'Cash']);check($bills($a)[1]['status']==='Paid'&&$bills($a)[1]['approvedExtras']['paidPaise']===22565);$valid($a);
}

// Wallet top-ups settle the regular part only, and extras stay payable.
[$a,$ab,$id]=$setup(true,true,0);[$z,$zb]=$setup(false,true,0);
foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){$b->generate(['customer'=>$id]+$c1);(new OMT\Wallet($s))->adjust($id,['amount'=>5000,'reason'=>'Synthetic credit','requestId'=>'synthetic-credit-0001'],'admin');}
$same($a,$z,'wallet credit');check($bills($z)[0]['status']==='Paid'&&$bills($a)[0]['status']==='Partial'&&$paise($bills($a)[0]['pendingAmount'])===22565);
// Activating a wallet later sees the regular balance only.
[$a,$ab,$id]=$setup(true,false,100);[$z,$zb]=$setup(false,false,100);foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c1);
$pa=(new OMT\Wallet($a))->preview($id);$pz=(new OMT\Wallet($z))->preview($id);unset($pa['fingerprint'],$pz['fingerprint']);foreach([&$pa,&$pz] as &$p)$p['basis']=array_values($p['basis']);unset($p);check($strip($pa)==$strip($pz)&&!$pa['issues']);

// Generating again never changes a finalized invoice's extras. Late or corrected extras need their own approval.
$row=fn($s,$i=0)=>array_values($s->data['approvedextras'])[$i];$view=fn($s,$i=0)=>(new OMT\ApprovedExtras($s,[]))->listing($c1)[1]['data']['rows'][$i];
$ok=fn($s,$i=0)=>['version'=>$row($s,$i)['version'],'expectedPaise'=>$view($s,$i)['adjustment']['toPaise'],'reason'=>'Approved by owner'];
foreach([[false,0],[false,100],[true,0],[true,100]] as [$wallet,$advance]){$paid=false;
    [$a,$ab,$id]=$setup(false,$wallet,$advance);[$z,$zb]=$setup(false,$wallet,$advance);
    foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){$b->generate(['customer'=>$id]+$c1);$due=$bills($s)[0]['pendingAmount'];if($paid&&$due>0)$b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>$due,'paymentMethod'=>'Cash']);}
    $late=$extra($a,$id,$ym.'-06',2,3);$other=$extra($a,$id,$ym.'-07',1,0);$before=$bills($a)[0];
    foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c1);
    check(!isset($bills($a)[0]['approvedExtras'])&&$bills($a)[0]['totalAmount']===$before['totalAmount']&&$bills($a)[0]['status']===$before['status']&&$view($a)['billing']==='adjustment');
    $ledger=new OMT\ApprovedExtras($a,[]);$frozen=$a->data;
    foreach([['reason'=>'no'],['version'=>9],['expectedPaise'=>1]] as $bad)denied(fn()=>$ledger->adjustInvoice($late,$bad+$ok($a),'admin'),isset($bad['reason'])?400:409);
    check($a->data===$frozen);$ledger->adjustInvoice($late,$ok($a),'admin');$bill=$bills($a)[0];
    // Same invoice, only the approved request, regular side and wallet untouched, and the balance reopened openly.
    check(count($bills($a))===1&&$bill['_id']===$before['_id']&&$bill['invoiceNo']===$before['invoiceNo']&&array_unique(array_column($bill['approvedExtras']['lines'],'source'))===[$late]);
    check($paise($bill['pendingAmount'])===$paise($before['pendingAmount'])+22565&&$bill['status']!=='Paid'&&$bill['extraAdjustments'][0]['by']==='admin'&&$bill['extraAdjustments'][0]['beforePaise']===19000);
    $x=$bills($a);unset($x[0]['extraAdjustments']);$a->data['bills']=array_combine(array_column($x,'_id'),$x);$same($a,$z,'adjustment');$valid($a);
    denied(fn()=>$ledger->adjustInvoice($late,['version'=>1,'expectedPaise'=>41565,'reason'=>'Approve twice'],'admin'),409);
    check($view($a)['billing']==='current'&&$view($a,1)['billing']==='adjustment');
}
// A correction leaves the invoice as it was until approved, and never goes below what was paid.
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);$ledger=new OMT\ApprovedExtras($s,[]);check($view($s)['billing']==='current');
$frozen=$bills($s)[0];$ledger->correct($row($s)['_id'],['version'=>1,'reason'=>'One delivered','quantities'=>['a'=>1]],'admin');
check($bills($s)[0]===$frozen&&$view($s)['adjustment']===['status'=>'Pending','fromPaise'=>41565,'toPaise'=>31565]);
$b->generate(['customer'=>$id]+$c1);check($paise($bills($s)[0]['totalAmount'])===41565);
$ledger->adjustInvoice($row($s)['_id'],$ok($s),'admin');check($paise($bills($s)[0]['totalAmount'])===31565&&$view($s)['billing']==='current');
$b->addPayment(['customer'=>$id,'bill'=>$frozen['_id'],'amount'=>300,'paymentMethod'=>'Cash']);
denied(fn()=>$ledger->correct($row($s)['_id'],['version'=>2,'reason'=>'None delivered','quantities'=>['a'=>0,'b'=>0]],'admin'),409);
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);$ledger=new OMT\ApprovedExtras($s,[]);
$ledger->correct($row($s)['_id'],['version'=>1,'reason'=>'None delivered','quantities'=>['a'=>0,'b'=>0]],'admin');
$ledger->adjustInvoice($row($s)['_id'],$ok($s),'admin');check(!isset($bills($s)[0]['approvedExtras'])&&$bills($s)[0]['totalAmount']==190);
// Closed invoices cannot be adjusted, and no invoice means nothing to adjust yet.
[$s,$b,$id]=$setup(false,true,0);$late=$extra($s,$id,$ym.'-06',1,0);$ledger=new OMT\ApprovedExtras($s,[]);check($view($s)['billing']==='waiting');
$try=['version'=>1,'expectedPaise'=>29000,'reason'=>'Approved by owner'];denied(fn()=>$ledger->adjustInvoice($late,$try,'admin'),409);
$s->data['approvedextras']=[];$b->generate(['customer'=>$id]+$c1);$b->cancel($bills($s)[0]['_id'],['reason'=>'Synthetic cancel'],'admin');$late=$extra($s,$id,$ym.'-06',1,0);
$frozen=$s->data;check($view($s)['billing']==='closed');denied(fn()=>$ledger->adjustInvoice($late,$try,'admin'),409);check($s->data===$frozen);

// Extras of a paid, cancelled or carried-forward invoice go to the next regular invoice once, after approval.
$fix=fn($s,$i=0)=>['version'=>$row($s,$i)['version'],'expectedPaise'=>$row($s,$i)['totalPaise'],'reason'=>'Late approval'];
$c3=(function()use($first){$n=$first->modify('+1 month');return ['month'=>(int)$n->format('n'),'year'=>(int)$n->format('Y'),'cycle'=>'1'];})();
foreach([[false,0],[false,500],[true,0],[true,500]] as [$wallet,$advance])foreach(['paid','cancelled','carried'] as $how){
    if($how==='cancelled'&&!$wallet)continue;
    [$a,$ab,$id]=$setup(false,$wallet,$advance);[$z,$zb]=$setup(false,$wallet,$advance);
    foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){
        $b->saveDaily(['customer'=>$id,'date'=>sprintf('%04d-%02d-01',$c3['year'],$c3['month']),'lunchQty'=>1]);
        $b->generate(['customer'=>$id]+$c1);$one=$bills($s)[0];
        if($how==='paid'&&$one['pendingAmount']>0)$b->addPayment(['customer'=>$id,'bill'=>$one['_id'],'amount'=>$one['pendingAmount'],'paymentMethod'=>'Cash']);
        if($how==='cancelled')$b->cancel($one['_id'],['reason'=>'Synthetic cancel'],'admin');
        if($how==='carried'&&$advance===0)$b->generate(['customer'=>$id]+$c2);
    }
    if($how==='carried'&&$advance)continue;
    $target=$how==='carried'?$c3:$c2;$late=$extra($a,$id,$ym.'-06',2,3);$ledger=new OMT\ApprovedExtras($a,[]);$frozen=$a->data;
    check($view($a)['billing']==='closed');denied(fn()=>$ledger->adjustInvoice($late,$fix($a),'admin'),409);
    foreach([['reason'=>'no'],['version'=>9],['expectedPaise'=>1]] as $bad)denied(fn()=>$ledger->approveNext($late,$bad+$fix($a),'admin'),isset($bad['reason'])?400:409);
    check($a->data===$frozen);
    // Quantity can still be corrected, which cancels an earlier approval.
    $ledger->approveNext($late,$fix($a),'admin');$ledger->correct($late,['version'=>1,'reason'=>'Three delivered','quantities'=>['b'=>4]],'admin');check($view($a)['billing']==='closed');
    $ledger->correct($late,['version'=>2,'reason'=>'Checked again','quantities'=>['b'=>3]],'admin');$ledger->approveNext($late,$fix($a),'admin');
    denied(fn()=>$ledger->approveNext($late,$fix($a),'admin'),409);check($view($a)['billing']==='scheduled'&&$a->data['bills']===$frozen['bills']);$before=$bills($a);
    foreach([$ab,$zb] as $b)foreach([1,2] as $twice)$b->generate(['customer'=>$id]+$target);
    $same($a,$z,"late $how");$valid($a);$new=$bills($a)[count($before)];$line=$new['approvedExtras']['lines'];
    check(count($bills($a))===count($bills($z))&&array_unique(array_column($line,'lateFrom'))===[$before[0]['invoiceNo']]&&array_unique(array_column($line,'day'))===[$ym.'-06']&&array_unique(array_column($line,'source'))===[$late]);
    check([$new['approvedExtras']['latePaise'],$new['approvedExtras']['totalPaise'],$new['approvedExtras']['tiffinPaise'],$line[0]['ratePaise']]===[22565,22565,0,10000]);
    check($paise($new['totalAmount'])===$paise($bills($z)[count($before)]['totalAmount'])+22565&&$view($a)['billing']==='current'&&$view($a)['invoice']===$new['invoiceNo']);
    $x=$bills($a)[0];foreach(['carriedForward','carriedForwardTo','updatedAt'] as $k)unset($x[$k],$before[0][$k]);check($x===$before[0]);
    // It never appears again on a later invoice, only inside the carried balance if it stays unpaid.
    if($how!=='carried'){foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c3);$last=$bills($a)[count($bills($a))-1];
        check(!isset($last['approvedExtras']['latePaise'])&&$last['approvedExtras']['totalPaise']===0&&$last['approvedExtras']['carriedPaise']===22565);$same($a,$z,'late carry');$valid($a);}
    $last=$bills($a)[count($bills($a))-1];$ab->addPayment(['customer'=>$id,'bill'=>$last['_id'],'amount'=>$last['pendingAmount'],'paymentMethod'=>'Cash']);check($bills($a)[count($bills($a))-1]['status']==='Paid');$valid($a);
}
// A late charge alone never opens an invoice, and an earlier cycle never takes it.
[$s,$b,$id]=$setup(false,false,500);$b->generate(['customer'=>$id]+$c1);$late=$extra($s,$id,$ym.'-06',1,0);$ledger=new OMT\ApprovedExtras($s,[]);$ledger->approveNext($late,$fix($s),'admin');
$s->data['dailyentries']=[];denied(fn()=>$b->generate(['customer'=>$id]+$c2),400);check(count($bills($s))===1);
$start=$first->modify('-1 month');check(OMT\BillExtras::snapshot($s,$id,(new OMT\ReadModels($s))->period(['month'=>$start->format('n'),'year'=>$start->format('Y'),'cycle'=>'2']),0)===null);
// A quantity changed after its invoice closed is flagged, never charged again.
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);$ledger=new OMT\ApprovedExtras($s,[]);$ledger->correct($row($s)['_id'],['version'=>1,'reason'=>'Extra one','quantities'=>['a'=>3]],'admin');
$b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>$bills($s)[0]['pendingAmount'],'paymentMethod'=>'Cash']);
check($view($s)['billing']==='review');denied(fn()=>$ledger->approveNext($row($s)['_id'],$fix($s),'admin'),409);$b->generate(['customer'=>$id]+$c2);check(!isset($bills($s)[1]['approvedExtras']));

// With posting off, admin and customer can still open, pay and list an existing combined invoice.
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);$bill=$bills($s)[0];
$settings=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true]];$r=new OMT\Router($s,$settings);
$admin=OMT\signToken(['id'=>$s->put('admins',['name'=>'Fixture'],true)['_id']],$settings['JWT_SECRET'],3600);
$user=OMT\signToken(['id'=>$s->put('customeraccounts',['customer'=>$id,'loginEnabled'=>true,'isFirstLogin'=>false],true)['_id'],'type'=>'customer'],$settings['CUSTOMER_JWT_SECRET'],3600);
check($r->dispatch('GET','/api/bills/'.$bill['_id'],[],[],$admin)[1]['data']['approvedExtras']['totalPaise']===22565);
check($r->dispatch('GET','/api/approved-extras',$c1,[],$admin)[1]['data']['enabled']===false);
foreach(['invoice','next-invoice'] as $end)denied(fn()=>$r->dispatch('POST','/api/approved-extras/'.$row($s)['_id'].'/'.$end,[],$try,$user),401);
$b->addPayment(['customer'=>$id,'bill'=>$bill['_id'],'amount'=>415.65,'paymentMethod'=>'Cash']);check($bills($s)[0]['status']==='Paid');

// Mark paid, cancellation, and a cancelled invoice.
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);(new OMT\Customers($s))->markPaid($bills($s)[0]['_id']);
check($bills($s)[0]['status']==='Paid'&&OMT\BillExtras::due($bills($s)[0])===0&&OMT\BillExtras::regular($bills($s)[0])['paidAmount']==190);
[$a,$ab,$id]=$setup(true,true,0);[$z,$zb]=$setup(false,true,0);
foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){$b->generate(['customer'=>$id]+$c1);$b->cancel($bills($s)[0]['_id'],['reason'=>'Synthetic cancel'],'admin');}
check(json_encode($money($a))===json_encode($money($z))&&$bills($a)[0]['pendingAmount']===0);
[$s,$b,$id]=$setup(true,true,0);$b->generate(['customer'=>$id]+$c1);$b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>300,'paymentMethod'=>'Cash']);
denied(fn()=>$b->cancel($bills($s)[0]['_id'],['reason'=>'Synthetic cancel'],'admin'),409);

// Saved invoices never change by themselves, and bills without extras pass through untouched.
[$s,$b,$id]=$setup(false,false,0);$b->generate(['customer'=>$id]+$c1);$old=$bills($s)[0];$extra($s,$id,$ym.'-07',1,1);
$b->generate(['customer'=>$id]+$c2);$now=$bills($s)[0];foreach(['carriedForward','carriedForwardTo','updatedAt'] as $k)unset($now[$k],$old[$k]);check($now===$old);
check(OMT\BillExtras::regular($old)===$old&&OMT\BillExtras::combine($old)===$old);

// Finance counts each extra once, on its service day.
$run=function(bool $with)use($setup,$c1){[$s,$b,$id]=$setup($with,false,0);$b->generate(['customer'=>$id]+$c1);
    return (new OMT\Expenses($s))->report(['year'=>$c1['year'],'month'=>$c1['month']])[1]['data']['summary'];};
$w=$run(true);$n=$run(false);
check($w['approvedExtrasPaise']===22565&&$w['businessRevenuePaise']-$n['businessRevenuePaise']===22565&&$w['liveRevenuePaise']===$n['liveRevenuePaise']);
check($w['unbilledRevenuePaise']===$n['unbilledRevenuePaise']&&$w['outstandingPaise']-$n['outstandingPaise']===22565);
echo "PASS combined billing: one invoice, regular amounts and wallets match an identical customer without extras, exact cycles, payments, reversals, carry-forward, approved adjustments, late extras on the next invoice, corrections, posting off, cancellation, saved invoices and finance.\n";
