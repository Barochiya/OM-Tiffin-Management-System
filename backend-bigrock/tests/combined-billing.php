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
    $row=['_id'=>bin2hex(random_bytes(12)),'customer'=>$customer,'day'=>$day,'meal'=>'Lunch','version'=>1,'lines'=>$lines,'corrections'=>[],
        'tiffinQuantity'=>$tiffins,'tiffinPaise'=>$sum('tiffin'),'itemPaise'=>$sum('extra'),'totalPaise'=>$sum('tiffin')+$sum('extra')];
    return $s->put('approvedextras',(new OMT\Wallet($s))->extras($row,'admin'),true)['_id'];
};
$meal=fn($b,$id,$day,$lunch,array $amounts)=>$b->saveDaily(['customer'=>$id,'date'=>$day,'lunchQty'=>$lunch,'extraItems'=>array_map(fn($a)=>['description'=>'Item','amount'=>$a],$amounts)]);
// $extras: true is an approved request, 'meal' charges the same amount as an ordinary extra on the daily entry.
$setup=function(bool|string $extras,bool $wallet,int $advance,int $tiffins=2,int $items=3)use($ym,$extra,$meal):array {
    $s=new CombinedStore();
    $s->put('prices',['breakfast'=>40,'lunch'=>90,'dinner'=>80],true);
    $id=$s->put('tiffins',['_id'=>str_repeat('a',24),'customerName'=>'Sample','status'=>'Active','mealType'=>'Both','barcode'=>'T-1','phone'=>'9999999999','advanceBalance'=>$advance],true)['_id'];
    if($wallet){$w=new OMT\Wallet($s);$w->activate($id,$w->preview($id)['fingerprint'],'admin');}
    $b=new OMT\Billing($s);
    foreach(['05','20'] as $day)$b->saveDaily(['customer'=>$id,'date'=>$ym.'-'.$day,'lunchQty'=>2,'extraItems'=>[['description'=>'Curd','amount'=>10]]]);
    if($extras===true)$extra($s,$id,$ym.'-05',$tiffins,$items);
    if($extras==='meal')$meal($b,$id,$ym.'-05',2,[10,225.65]);
    return [$s,$b,$id];
};
$bills=fn($s)=>array_values($s->data['bills']??[]);
$paise=fn($v)=>OMT\Wallet::paise($v);
// The money of one customer: wallet balance, advance and every invoice figure.
$money=fn($s,$id)=>[(new OMT\Wallet($s))->account($id)['balancePaise']??null,$paise($s->get('tiffins',$id)['advanceBalance']??0),
    array_map(fn($b)=>[$b['month'],$b['cycle'],$paise($b['totalAmount']),$paise($b['paidAmount']),$paise($b['pendingAmount']),$paise($b['previousPendingAmount']??0),$b['walletAppliedPaise']??0,$b['directPaymentsAppliedPaise']??0,$b['status'],!empty($b['carriedForward'])],$bills($s))];
$valid=function($s)use($bills){foreach($bills($s) as $bill)if(($bill['status']??'')!=='Cancelled')(new OMT\BillDues($s))->amount($bill);};
$ledger=fn($s)=>new OMT\ApprovedExtras($s,[]);
$row=fn($s,$i=0)=>array_values($s->data['approvedextras'])[$i];$view=fn($s,$i=0)=>$ledger($s)->listing($c1)[1]['data']['rows'][$i];
$ok=fn($s,$i=0)=>['version'=>$row($s,$i)['version'],'expectedPaise'=>$view($s,$i)['adjustment']['toPaise'],'reason'=>'Approved by owner'];
$fix=fn($s,$i=0)=>['version'=>$row($s,$i)['version'],'expectedPaise'=>$row($s,$i)['totalPaise'],'reason'=>'Late approval'];
$credit=fn($s,$id,$amount,$n)=>(new OMT\Wallet($s))->adjust($id,['amount'=>$amount,'reason'=>'Synthetic change','requestId'=>'synthetic-change-000'.$n],'admin');
$c3=(function()use($first){$n=$first->modify('+1 month');return ['month'=>(int)$n->format('n'),'year'=>(int)$n->format('Y'),'cycle'=>'1'];})();

// The same amount as an approved extra or as an ordinary charge gives the same money after every step.
$same=function($a,$z,$id,string $step)use($money,$valid){if($money($a,$id)!==$money($z,$id))throw new RuntimeException($step.' '.json_encode([$money($a,$id),$money($z,$id)]));$valid($a);$valid($z);};
foreach([[false,0],[false,100],[false,300],[false,900],[true,-500],[true,0],[true,100],[true,300],[true,900]] as [$wallet,$advance])foreach(['pay','part','over','carry','recharge'] as $path){
    $name=($wallet?'wallet ':'advance ').$advance.' '.$path;
    [$a,$ab,$id]=$setup(true,$wallet,$wallet?0:$advance);[$z,$zb]=$setup('meal',$wallet,$wallet?0:$advance);
    $both=function(callable $f)use($a,$ab,$z,$zb){$f($a,$ab);$f($z,$zb);};
    if($wallet&&$advance)$both(fn($s,$b)=>$credit($s,$id,$advance,1));
    $same($a,$z,$id,$name.' start');
    if($wallet)check($money($a,$id)[0]===$advance*100-38000-22565);
    foreach([1,2] as $twice){$both(fn($s,$b)=>$b->generate(['customer'=>$id]+$c1));$same($a,$z,$id,$name.' generate');}
    $bill=$bills($a)[0];check(count($bills($a))===1&&$paise($bill['totalAmount'])===41565&&$bill['lunchQty']==2&&$bill['extraAmount']==10&&count($bill['dailyDetails'])===1&&$bill['dailyDetails'][0]['dailyTotal']==190);
    check([$bill['approvedExtras']['tiffinPaise'],$bill['approvedExtras']['itemPaise'],$bill['approvedExtras']['totalPaise']]===[20000,2565,22565]);
    $pay=fn($n,$of=null)=>$both(function($s,$b)use($bills,$id,$n,$of){$x=$bills($s);$x=$x[count($x)-1];$due=(float)$x['pendingAmount'];$sum=$of==='due'?$due+$n:min($due,$n);if($sum>0&&$x['status']!=='Paid')$b->addPayment(['customer'=>$id,'bill'=>$x['_id'],'amount'=>round($sum,2),'paymentMethod'=>'Cash']);});
    if($path==='pay')$pay(0,'due');
    if($path==='over')$pay(75.5,'due');
    if($path==='part'){$pay(100);$same($a,$z,$id,$name.' part');$pay(0,'due');}
    if($path==='recharge'&&$wallet)foreach([200,1000] as $n=>$amount){$both(fn($s,$b)=>$credit($s,$id,$amount,2+$n));$same($a,$z,$id,$name.' recharge');}
    $same($a,$z,$id,$name.' paid');
    foreach([$c1,$c2,$c2] as $c){$both(fn($s,$b)=>$b->generate(['customer'=>$id]+$c));$same($a,$z,$id,$name.' next');}
    $pay(50);$same($a,$z,$id,$name.' next part');$pay(0,'due');$same($a,$z,$id,$name.' next paid');
    // Charged on one invoice only, and one wallet debit in total.
    check(count(array_filter($bills($a),fn($b)=>isset($b['approvedExtras'])))===1);
    check(count(array_filter($a->data['wallettransactions']??[],fn($t)=>$t['type']==='extras'))===($wallet?1:0));
}

// A payment can be reversed, and a paid invoice stays paid when generated again.
foreach([false,true] as $wallet){
    [$a,$ab,$id]=$setup(true,$wallet,0);[$z,$zb]=$setup('meal',$wallet,0);
    foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){$b->generate(['customer'=>$id]+$c1);$b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>300,'paymentMethod'=>'Cash']);
        $b->reversePayment(array_values($s->data['payments'])[0]['_id'],['reason'=>'Entered twice'],'admin');}
    $same($a,$z,$id,'reversal');check($paise($bills($a)[0]['pendingAmount'])===41565);
    foreach([$ab,$zb] as $b)foreach([1,2] as $n){$b->generate(['customer'=>$id]+$c1);if($n===1)$b->addPayment(['customer'=>$id,'bill'=>array_key_first(($b===$ab?$a:$z)->data['bills']),'amount'=>415.65,'paymentMethod'=>'Cash']);}
    $same($a,$z,$id,'paid again');check($bills($a)[0]['status']==='Paid');
}

// Overpayment: only the amount above the full invoice becomes credit.
foreach([false,true] as $wallet){
    [$s,$b,$id]=$setup(true,$wallet,0);$b->generate(['customer'=>$id]+$c1);$bill=$bills($s)[0];
    $left=fn()=>$wallet?(new OMT\Wallet($s))->account($id)['balancePaise']:$paise($s->get('tiffins',$id)['advanceBalance']);
    $b->addPayment(['customer'=>$id,'bill'=>$bill['_id'],'amount'=>450,'paymentMethod'=>'Cash']);
    // The wallet already carries a debit for the uninvoiced 20th.
    check($left()===45000-41565-($wallet?19000:0)&&$bills($s)[0]['status']==='Paid'&&$bills($s)[0]['paidAmount']==415.65);
}

// Tiffins only, items only, and extras without any regular meal.
foreach([[1,0,10000],[0,2,1710]] as [$t,$i,$want]){
    [$s,$b,$id]=$setup(true,false,0,$t,$i);$b->generate(['customer'=>$id]+$c1);
    check($bills($s)[0]['approvedExtras']['totalPaise']===$want&&count($bills($s)[0]['approvedExtras']['lines'])===1&&$paise($bills($s)[0]['totalAmount'])===19000+$want);
}
[$s,$b,$id]=$setup(true,false,500);$s->data['dailyentries']=[];
$b->generate(['customer'=>$id]+$c1);check($paise($bills($s)[0]['totalAmount'])===22565&&$bills($s)[0]['walletAppliedPaise']===22565);
check($s->get('tiffins',$id)['advanceBalance']==274.35&&$bills($s)[0]['status']==='Paid');
denied(fn()=>$b->generate(['customer'=>$id]+$c2),400);

// Cycle boundaries, other customers and future service days.
[$s,$b,$id]=$setup(false,false,0);$end=$first->modify('last day of this month');
foreach([$ym.'-01',$ym.'-15',$ym.'-16',$end->format('Y-m-d'),$first->modify('-1 day')->format('Y-m-d'),$end->modify('+1 day')->format('Y-m-d')] as $day)$extra($s,$id,$day,1,0);
$extra($s,str_repeat('b',24),$ym.'-10',5,5);
foreach([$c1,$c2] as $c)$b->generate(['customer'=>$id]+$c);
check(array_column($bills($s)[0]['approvedExtras']['lines'],'day')===[$ym.'-01',$ym.'-15']&&array_column($bills($s)[1]['approvedExtras']['lines'],'day')===[$ym.'-16',$end->format('Y-m-d')]);
$tomorrow=(new DateTimeImmutable('tomorrow'))->format('Y-m-d');$extra($s,$id,$tomorrow,1,0);
check(OMT\BillExtras::lines($s,$id,$tomorrow,(new DateTimeImmutable('+2 days'))->format('Y-m-d'))===[]);

// A carried invoice keeps its extras, and a request it already charges cannot be corrected.
foreach([false,true] as $wallet){
    [$a,$ab,$id]=$setup(true,$wallet,0);foreach([$c1,$c2] as $c)$ab->generate(['customer'=>$id]+$c);[$one,$two]=$bills($a);
    check(!empty($one['carriedForward'])&&$paise($two['previousPendingAmount'])===41565&&!isset($two['approvedExtras']));
    $late=$extra($a,$id,$ym.'-06',1,0);$ab->generate(['customer'=>$id]+$c1);check($bills($a)[0]['approvedExtras']===$one['approvedExtras']);$frozen=$a->data;
    denied(fn()=>$ledger($a)->correct($row($a)['_id'],['version'=>1,'reason'=>'Too late now','quantities'=>['a'=>1]],'admin'),409);
    check($a->data===$frozen&&array_column($ledger($a)->listing($c1)[1]['data']['rows'],'billing','_id')[$late]==='closed');
}

// Activating a wallet later opens with the same balance as ordinary charges, billed or not, and settles the same.
foreach([0,100,900] as $advance)foreach([false,true] as $billed){
    [$a,$ab,$id]=$setup(true,false,$advance);[$z,$zb]=$setup('meal',false,$advance);
    foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){if($billed)$b->generate(['customer'=>$id]+$c1);$w=new OMT\Wallet($s);$p=$w->preview($id);check(!$p['issues']);$w->activate($id,$p['fingerprint'],'admin');}
    $same($a,$z,$id,'activation');check($row($a)['walletPaise']===22565);
    foreach([[$a,$ab],[$z,$zb]] as [$s,$b])foreach([$c1,$c2] as $c){$credit($s,$id,50,$c===$c1?1:2);$b->generate(['customer'=>$id]+$c);}
    $same($a,$z,$id,'after activation');
}
// Extras posted between the preview and the activation stop it.
[$s,$b,$id]=$setup(false,false,0);$w=new OMT\Wallet($s);$p=$w->preview($id);$extra($s,$id,$ym.'-06',1,0);denied(fn()=>$w->activate($id,$p['fingerprint'],'admin'),409);

// The wallet moves on approval and by each correction's difference, never on invoicing.
$balance=fn($s,$id)=>(new OMT\Wallet($s))->account($id)['balancePaise'];
foreach([[-12000,-500,-590],[43000,50,-40],[38000,0,-90],[88000,500,410]] as [$start,$from,$to]){
    [$s,$b,$id]=$setup(false,true,0);$credit($s,$id,$start/100,1);check($balance($s,$id)===$from*100);
    (new OMT\Wallet($s))->extras(['_id'=>str_repeat('e',24),'customer'=>$id,'day'=>$ym.'-06','version'=>1,'totalPaise'=>9000],'admin');check($balance($s,$id)===$to*100);
}
[$s,$b,$id]=$setup(true,true,0);$n=$balance($s,$id);$req=$row($s)['_id'];
(new OMT\Wallet($s))->extras(array_diff_key($row($s),['walletPaise'=>1]),'admin');check($balance($s,$id)===$n);
$fixed=$ledger($s)->correct($req,['version'=>1,'reason'=>'One delivered','quantities'=>['a'=>1]],'admin')[1]['data'];check($balance($s,$id)===$n+10000&&$fixed['walletPaise']===12565);
denied(fn()=>$ledger($s)->correct($req,['version'=>1,'reason'=>'One delivered','quantities'=>['a'=>1]],'admin'),409);check($balance($s,$id)===$n+10000);
$ledger($s)->correct($req,['version'=>2,'reason'=>'Three delivered','quantities'=>['a'=>3]],'admin');check($balance($s,$id)===$n-10000);
$history=fn($s,$id,$mode)=>array_values(array_filter((new OMT\Wallet($s))->statement($id,['mode'=>$mode]+$c1)[1]['data']['history'],fn($h)=>$h['type']==='extras'));
$shown=$history($s,$id,'unbilled');check(count($shown)===1&&$shown[0]['amountPaise']===-32565&&$shown[0]['serviceDate']===$ym.'-05'&&count($history($s,$id,'audit'))===3);
$b->generate(['customer'=>$id]+$c1);check($balance($s,$id)===$n-10000&&!$history($s,$id,'unbilled')&&$history($s,$id,'cycle')[0]['archived']===true);

// Generating again never changes a finalized invoice's extras. Late ones need approval, and then match an ordinary charge.
foreach([[false,0],[false,100],[true,0],[true,100],[true,300]] as [$wallet,$advance]){
    [$a,$ab,$id]=$setup(false,$wallet,$wallet?0:$advance);if($wallet&&$advance)$credit($a,$id,$advance,1);
    $ab->generate(['customer'=>$id]+$c1);if($bills($a)[0]['status']==='Paid')continue;
    $late=$extra($a,$id,$ym.'-06',2,3);$other=$extra($a,$id,$ym.'-07',1,0);$before=$bills($a)[0];
    $ab->generate(['customer'=>$id]+$c1);
    check(!isset($bills($a)[0]['approvedExtras'])&&$bills($a)[0]['totalAmount']===$before['totalAmount']&&$bills($a)[0]['paidAmount']===$before['paidAmount']&&$view($a)['billing']==='adjustment');
    $frozen=$a->data;$was=$money($a,$id)[0];
    foreach([['reason'=>'no'],['version'=>9],['expectedPaise'=>1]] as $bad)denied(fn()=>$ledger($a)->adjustInvoice($late,$bad+$ok($a),'admin'),isset($bad['reason'])?400:409);
    check($a->data===$frozen);$ledger($a)->adjustInvoice($late,$ok($a),'admin');$bill=$bills($a)[0];
    check(count($bills($a))===1&&$bill['_id']===$before['_id']&&$bill['invoiceNo']===$before['invoiceNo']&&array_unique(array_column($bill['approvedExtras']['lines'],'source'))===[$late]);
    check($paise($bill['pendingAmount'])===$paise($before['pendingAmount'])+22565&&$bill['paidAmount']==$before['paidAmount']&&$bill['extraAdjustments'][0]['by']==='admin'&&$bill['extraAdjustments'][0]['beforePaise']===19000);
    check($money($a,$id)[0]===$was);$valid($a);
    denied(fn()=>$ledger($a)->adjustInvoice($late,['version'=>1,'expectedPaise'=>41565,'reason'=>'Approve twice'],'admin'),409);
    check($view($a)['billing']==='current'&&$view($a,1)['billing']==='adjustment');
}
// A correction leaves the invoice as it was until approved. Money already paid above the new total comes back as credit.
foreach([false,true] as $wallet){
    [$s,$b,$id]=$setup(true,$wallet,0);$b->generate(['customer'=>$id]+$c1);$req=$row($s)['_id'];check($view($s)['billing']==='current');
    $frozen=$bills($s)[0];$n=$money($s,$id)[0];$ledger($s)->correct($req,['version'=>1,'reason'=>'One delivered','quantities'=>['a'=>1]],'admin');
    check($bills($s)[0]===$frozen&&$view($s)['adjustment']===['status'=>'Pending','fromPaise'=>41565,'toPaise'=>31565]);
    $b->generate(['customer'=>$id]+$c1);check($paise($bills($s)[0]['totalAmount'])===41565&&$bills($s)[0]['paidAmount']==0);
    if($wallet){check($balance($s,$id)===$n+10000);$credit($s,$id,0.01,8);check($paise($bills($s)[0]['paidAmount'])===1);$credit($s,$id,-0.01,9);}
    $ledger($s)->adjustInvoice($req,$ok($s),'admin');check($paise($bills($s)[0]['totalAmount'])===31565&&$view($s)['billing']==='current');
    $b->addPayment(['customer'=>$id,'bill'=>$frozen['_id'],'amount'=>300,'paymentMethod'=>'Cash']);$n=$money($s,$id);
    $ledger($s)->correct($req,['version'=>2,'reason'=>'None delivered','quantities'=>['a'=>0,'b'=>0]],'admin');
    $ledger($s)->adjustInvoice($req,$ok($s),'admin');$bill=$bills($s)[0];
    check(!isset($bill['approvedExtras'])&&$bill['totalAmount']==190&&$bill['paidAmount']==190&&$bill['status']==='Paid'&&$view($s)['billing']==='current');
    check($wallet?$balance($s,$id)===$n[0]+12565:$money($s,$id)[1]===11000+($wallet?1:0));
}
// Wallet money freed by a reduction settles the customer's other open invoice at once.
[$s,$b,$id]=$setup(true,true,0);$b->saveDaily(['customer'=>$id,'date'=>sprintf('%04d-%02d-01',$c3['year'],$c3['month']),'lunchQty'=>1]);foreach([$c1,$c3] as $c)$b->generate(['customer'=>$id]+$c);
$b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>300,'paymentMethod'=>'Cash']);$ledger($s)->correct($row($s)['_id'],['version'=>1,'reason'=>'None delivered','quantities'=>['a'=>0,'b'=>0]],'admin');
check($bills($s)[1]['pendingAmount']==90);$ledger($s)->adjustInvoice($row($s)['_id'],$ok($s),'admin');check($bills($s)[0]['paidAmount']==190&&$bills($s)[1]['status']==='Paid');
// Closed invoices cannot be adjusted, and no invoice means nothing to adjust yet.
[$s,$b,$id]=$setup(false,true,0);$late=$extra($s,$id,$ym.'-06',1,0);check($view($s)['billing']==='waiting');
$try=['version'=>1,'expectedPaise'=>29000,'reason'=>'Approved by owner'];denied(fn()=>$ledger($s)->adjustInvoice($late,$try,'admin'),409);

// Extras of a paid, cancelled or carried-forward invoice go to the next regular invoice once, after approval.
foreach([[false,0],[false,500],[true,0],[true,500]] as [$wallet,$advance])foreach(['paid','cancelled','carried'] as $how){
    if(($how==='cancelled'&&!$wallet)||($how==='carried'&&$advance))continue;
    [$a,$ab,$id]=$setup(false,$wallet,$advance);$ab->saveDaily(['customer'=>$id,'date'=>sprintf('%04d-%02d-01',$c3['year'],$c3['month']),'lunchQty'=>1]);
    $ab->generate(['customer'=>$id]+$c1);$one=$bills($a)[0];
    if($how==='paid'&&$one['pendingAmount']>0)$ab->addPayment(['customer'=>$id,'bill'=>$one['_id'],'amount'=>$one['pendingAmount'],'paymentMethod'=>'Cash']);
    if($how==='cancelled')$ab->cancel($one['_id'],['reason'=>'Synthetic cancel'],'admin');
    if($how==='carried')$ab->generate(['customer'=>$id]+$c2);
    // The twin takes the same amount as an ordinary charge on the next cycle's day.
    $target=$how==='carried'?$c3:$c2;$z=clone $a;$zb=new OMT\Billing($z);$meal($zb,$id,$how==='carried'?sprintf('%04d-%02d-01',$c3['year'],$c3['month']):$ym.'-20',$how==='carried'?1:2,$how==='carried'?[225.65]:[10,225.65]);
    $late=$extra($a,$id,$ym.'-06',2,3);$frozen=$a->data;
    check($view($a)['billing']==='closed');denied(fn()=>$ledger($a)->adjustInvoice($late,$fix($a),'admin'),409);
    foreach([['reason'=>'no'],['version'=>9],['expectedPaise'=>1]] as $bad)denied(fn()=>$ledger($a)->approveNext($late,$bad+$fix($a),'admin'),isset($bad['reason'])?400:409);
    check($a->data===$frozen);
    // Quantity can still be corrected, which cancels an earlier approval.
    $ledger($a)->approveNext($late,$fix($a),'admin');$ledger($a)->correct($late,['version'=>1,'reason'=>'Three delivered','quantities'=>['b'=>4]],'admin');check($view($a)['billing']==='closed');
    $ledger($a)->correct($late,['version'=>2,'reason'=>'Checked again','quantities'=>['b'=>3]],'admin');$ledger($a)->approveNext($late,$fix($a),'admin');
    denied(fn()=>$ledger($a)->approveNext($late,$fix($a),'admin'),409);check($view($a)['billing']==='scheduled'&&$a->data['bills']===$frozen['bills']);$before=$bills($a);
    foreach([$ab,$zb] as $b)foreach([1,2] as $twice)$b->generate(['customer'=>$id]+$target);
    $same($a,$z,$id,"late $how");$new=$bills($a)[count($before)];$line=$new['approvedExtras']['lines'];
    check(array_unique(array_column($line,'lateFrom'))===[$before[0]['invoiceNo']]&&array_unique(array_column($line,'day'))===[$ym.'-06']&&array_unique(array_column($line,'source'))===[$late]);
    check([$new['approvedExtras']['latePaise'],$new['approvedExtras']['totalPaise'],$new['approvedExtras']['tiffinPaise'],$line[0]['ratePaise']]===[22565,22565,0,10000]&&$view($a)['billing']==='current'&&$view($a)['invoice']===$new['invoiceNo']);
    $x=$bills($a)[0];foreach(['carriedForward','carriedForwardTo','updatedAt'] as $k)unset($x[$k],$before[0][$k]);check($x===$before[0]);
    // It never appears again on a later invoice, only inside the carried balance if it stays unpaid.
    if($how!=='carried'){foreach([$ab,$zb] as $b)$b->generate(['customer'=>$id]+$c3);check(!isset($bills($a)[count($bills($a))-1]['approvedExtras']));$same($a,$z,$id,'late carry');}
    foreach([[$a,$ab],[$z,$zb]] as [$s,$b]){$last=$bills($s)[count($bills($s))-1];if($last['pendingAmount']>0)$b->addPayment(['customer'=>$id,'bill'=>$last['_id'],'amount'=>$last['pendingAmount'],'paymentMethod'=>'Cash']);}
    $same($a,$z,$id,'late paid');check($bills($a)[count($bills($a))-1]['status']==='Paid');
}
// A late charge alone never opens an invoice, and an earlier cycle never takes it.
[$s,$b,$id]=$setup(false,false,500);$b->generate(['customer'=>$id]+$c1);$late=$extra($s,$id,$ym.'-06',1,0);$ledger($s)->approveNext($late,$fix($s),'admin');
$s->data['dailyentries']=[];denied(fn()=>$b->generate(['customer'=>$id]+$c2),400);check(count($bills($s))===1);
$start=$first->modify('-1 month');check(OMT\BillExtras::snapshot($s,$id,(new OMT\ReadModels($s))->period(['month'=>$start->format('n'),'year'=>$start->format('Y'),'cycle'=>'2']))===null);
// A quantity changed before its invoice closed is flagged, never invoiced again. The wallet holds the corrected amount.
foreach([false,true] as $wallet)foreach([1,3] as $quantity){
    [$s,$b,$id]=$setup(true,$wallet,0);$b->generate(['customer'=>$id]+$c1);$n=$money($s,$id)[0];$ledger($s)->correct($row($s)['_id'],['version'=>1,'reason'=>'Changed count','quantities'=>['a'=>$quantity]],'admin');
    $b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>$bills($s)[0]['pendingAmount'],'paymentMethod'=>'Cash']);
    check($view($s)['billing']==='review');denied(fn()=>$ledger($s)->approveNext($row($s)['_id'],$fix($s),'admin'),409);$b->generate(['customer'=>$id]+$c2);check(!isset($bills($s)[1]['approvedExtras']));
    if($wallet)check($balance($s,$id)===$n+41565-($quantity-2)*10000&&$paise($bills($s)[1]['paidAmount'])===($quantity===1?10000:0));
}

// With posting off, admin and customer can still open, pay and list an existing combined invoice.
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);$bill=$bills($s)[0];
$settings=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true]];$r=new OMT\Router($s,$settings);
$admin=OMT\signToken(['id'=>$s->put('admins',['name'=>'Fixture'],true)['_id']],$settings['JWT_SECRET'],3600);
$user=OMT\signToken(['id'=>$s->put('customeraccounts',['customer'=>$id,'loginEnabled'=>true,'isFirstLogin'=>false],true)['_id'],'type'=>'customer'],$settings['CUSTOMER_JWT_SECRET'],3600);
check($r->dispatch('GET','/api/bills/'.$bill['_id'],[],[],$admin)[1]['data']['approvedExtras']['totalPaise']===22565);
check($r->dispatch('GET','/api/approved-extras',$c1,[],$admin)[1]['data']['enabled']===false);
foreach(['invoice','next-invoice'] as $end)denied(fn()=>$r->dispatch('POST','/api/approved-extras/'.$row($s)['_id'].'/'.$end,[],$try,$user),401);
$b->addPayment(['customer'=>$id,'bill'=>$bill['_id'],'amount'=>415.65,'paymentMethod'=>'Cash']);check($bills($s)[0]['status']==='Paid');

// Mark paid. Cancelling gives back the regular part only: the extras stay owed once and wait for approval.
[$s,$b,$id]=$setup(true,false,0);$b->generate(['customer'=>$id]+$c1);(new OMT\Customers($s))->markPaid($bills($s)[0]['_id']);check($bills($s)[0]['status']==='Paid'&&$bills($s)[0]['paidAmount']==415.65);
foreach([0,300] as $paid){
    [$s,$b,$id]=$setup(true,true,0);$b->generate(['customer'=>$id]+$c1);if($paid)$b->addPayment(['customer'=>$id,'bill'=>$bills($s)[0]['_id'],'amount'=>$paid,'paymentMethod'=>'Cash']);
    $n=$balance($s,$id);$b->cancel($bills($s)[0]['_id'],['reason'=>'Synthetic cancel'],'admin');check($balance($s,$id)===$n+19000&&$view($s)['billing']==='closed');
    $ledger($s)->approveNext($row($s)['_id'],$fix($s),'admin');$b->generate(['customer'=>$id]+$c2);$new=$bills($s)[1];
    check($balance($s,$id)===$n+19000&&$paise($new['totalAmount'])===41565&&$paise($new['pendingAmount'])===41565-$paid*100&&-$balance($s,$id)===$paise($new['pendingAmount']));$valid($s);
}

// Saved invoices never change by themselves.
[$s,$b,$id]=$setup(false,false,0);$b->generate(['customer'=>$id]+$c1);$old=$bills($s)[0];$extra($s,$id,$ym.'-07',1,1);
$b->generate(['customer'=>$id]+$c2);$now=$bills($s)[0];foreach(['carriedForward','carriedForwardTo','updatedAt'] as $k)unset($now[$k],$old[$k]);check($now===$old);

// Finance counts each extra once, on its service day.
$run=function(bool $with)use($setup,$c1){[$s,$b,$id]=$setup($with,false,0);$b->generate(['customer'=>$id]+$c1);
    return (new OMT\Expenses($s))->report(['year'=>$c1['year'],'month'=>$c1['month']])[1]['data']['summary'];};
$w=$run(true);$n=$run(false);
check($w['approvedExtrasPaise']===22565&&$w['businessRevenuePaise']-$n['businessRevenuePaise']===22565&&$w['liveRevenuePaise']===$n['liveRevenuePaise']);
check($w['unbilledRevenuePaise']===$n['unbilledRevenuePaise']&&$w['outstandingPaise']-$n['outstandingPaise']===22565);
echo "PASS combined billing: approved extras move wallet, advance, payments, carry-forward and settlement exactly like the same ordinary charge; one debit, one invoice, corrections by difference, approved adjustments, late extras, activation, cancellation, posting off and finance.\n";
