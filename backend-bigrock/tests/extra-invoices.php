<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
final class InvoiceStore extends AccountStore {
    public array $operations=[];
    public function prepareCollections(array $names):void{}
    public function put(string $c,array $d,bool $insert=false):array{
        $d['_id']??=bin2hex(random_bytes(12));if($insert)$d['createdAt']??=gmdate('c');
        if($insert&&isset($this->data[$c][$d['_id']]))throw new RuntimeException('Duplicate primary key');
        // Match the JSON round trip of the real store.
        return parent::put($c,json_decode(json_encode($d,JSON_PRESERVE_ZERO_FRACTION),true),$insert);
    }
    public function operation(string $key,string $hash,callable $callback):array{
        if(isset($this->operations[$key])){if($this->operations[$key][0]!==$hash)throw new OMT\HttpError(409,'Reused');return $this->operations[$key][1];}
        $result=$this->transaction($callback);$this->operations[$key]=[$hash,$result];return $result;
    }
}
$s=new InvoiceStore();
$cfg=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true],'approvedExtras'=>['postingEnabled'=>true]];
$r=new OMT\Router($s,$cfg);$m=new OMT\Modifications($s,$cfg);
$m->updateSettings(['adminWhatsAppNumber1'=>'9888888888']);
$admin=$s->put('admins',['name'=>'Fixture'],true)['_id'];$token=OMT\signToken(['id'=>$admin],$cfg['JWT_SECRET'],3600);
$login=function(array $person)use($s,$cfg){$c=$s->put('tiffins',$person+['status'=>'Active','mealType'=>'Both','address'=>'Fixture Street'],true)['_id'];
    $a=$s->put('customeraccounts',['customer'=>$c,'loginEnabled'=>true,'isFirstLogin'=>false],true);return [$c,OMT\signToken(['id'=>$a['_id'],'type'=>'customer'],$cfg['CUSTOMER_JWT_SECRET'],3600)];};
[$one,$oneToken]=$login(['customerName'=>'Example','phone'=>'9000000001','barcode'=>'T-ONE','advanceBalance'=>900]);
[$two,$twoToken]=$login(['customerName'=>'Second','phone'=>'9000000002','barcode'=>'T-TWO']);
$zone=new DateTimeZone('Asia/Kolkata');$now=(new DateTimeImmutable('now',$zone))->setTime(0,1);$today=$now->format('Y-m-d');
$cycle=['month'=>(int)$now->format('n'),'year'=>(int)$now->format('Y'),'cycle'=>(int)$now->format('j')<=15?'1':'2'];
$s->put('prices',['breakfast'=>40,'lunch'=>90,'dinner'=>80],true);
$s->put('walletaccounts',['_id'=>substr(hash('sha256','wallet-v1:'.$one),0,24),'customer'=>$one,'balancePaise'=>90000,'sequence'=>1,'opening'=>['basis'=>[]]],true);
$billing=new OMT\Billing($s);$billing->saveDaily(['customer'=>$one,'date'=>$today,'lunchQty'=>1]);$billing->generate(['customer'=>$one]+$cycle);
$s->put('payments',['customer'=>$two,'bill'=>'none','status'=>'Success','amount'=>1,'transactionId'=>'USEDELSEWHERE1','paymentDate'=>'2020-01-01T00:00:00.000Z'],true);
$guard=fn()=>array_map(fn($c)=>$s->data[$c]??[],['tiffins','dailyentries','bills','payments','walletaccounts','wallettransactions','wallettopups','specialorders','prices']);
$protected=$guard();
$finance=fn()=>(new OMT\Expenses($s))->financialData(['month'=>$cycle['month'],'year'=>$cycle['year']])['expenseSummary'];$before=$finance();
$base=['category'=>'Meals','isAvailable'=>true,'sortOrder'=>1,'mealType'=>'Both'];
$tiffin=$m->saveProduct(['name'=>'Extra Tiffin Meal','price'=>'100','unit'=>'tiffin','itemKind'=>'tiffin']+$base,$admin)[1]['data'];
$roti=$m->saveProduct(['name'=>'Roti','price'=>'8.55','unit'=>'piece','itemKind'=>'extra']+$base,$admin)[1]['data'];
$approve=function(string $customer,string $meal,string $day,int $a,int $b)use($m,$tiffin,$roti,$now,$admin){
    $id=$m->create($customer,['requestType'=>'EXTRA_TIFFIN','requestDate'=>$day,'meal'=>$meal,'items'=>[
        ['menuItem'=>$tiffin['_id'],'quantity'=>$a,'expectedPaise'=>10000,'version'=>1],['menuItem'=>$roti['_id'],'quantity'=>$b,'expectedPaise'=>855,'version'=>1]]],$now)[1]['data']['_id'];
    $m->status($id,['status'=>'APPROVED'],$admin);return $id;};
$row=fn(string $c)=>array_values(array_filter($r->dispatch('GET','/api/extra-invoices',$cycle,[],$token)[1]['data'],fn($x)=>$x['customer']['_id']===$c))[0]??null;
$send=fn(array $body,?string $as=null)=>$r->dispatch('POST','/api/extra-invoices',[],$body+['requestId'=>bin2hex(random_bytes(16))],$as??$token)[1]['data'];
$issue=fn(string $c,int $paise)=>['action'=>'issue','customer'=>$c,'expectedPaise'=>$paise]+$cycle;

check($row($one)===null);denied(fn()=>$send($issue($one,1)),409);
$lunch=$approve($one,'LUNCH',$today,2,3);
$approve($two,'LUNCH',$today,1,1);
// Approval alone creates no invoice. Extras for a future day wait until that day.
check($row($one)['approvedPaise']===22565&&$row($one)['invoice']===null&&!$s->all('extrainvoices'));
$future=$approve($two,'DINNER',$now->modify('+1 day')->format('Y-m-d'),5,5);check($row($two)['approvedPaise']===10855);
denied(fn()=>$send($issue($one,22565),$oneToken),401);denied(fn()=>$send($issue($one,22564)),409);
$body=$issue($one,22565)+['requestId'=>'synthetic-request-0001'];
$invoice=$send($body);check($send($body)===$invoice);denied(fn()=>$send($issue($one,22565)),409);
check(count($s->all('extrainvoices'))===1&&$invoice['paymentStatus']==='Unpaid'&&$invoice['due']===22565&&str_starts_with($invoice['invoice'],'XB-'));
$item=$invoice['details']['items'][0];check([$item['day'],$item['meal'],$item['kind'],$item['quantity'],$item['rate'],$item['linePaise']]==[$today,'Lunch','Extra Tiffin',2,100.0,20000]);
check(!$row($one)['needsUpdate']);

// A later price change leaves the invoice alone. New approvals join the same invoice.
$m->saveProduct(['price'=>'999']+$roti,$admin);check(!$row($one)['needsUpdate']);
$dinner=$m->create($one,['requestType'=>'EXTRA_TIFFIN','requestDate'=>$today,'meal'=>'DINNER','items'=>[['menuItem'=>$tiffin['_id'],'quantity'=>1,'expectedPaise'=>10000,'version'=>1]]],$now)[1]['data']['_id'];
$m->status($dinner,['status'=>'APPROVED'],$admin);
check($row($one)['needsUpdate']&&$row($one)['invoice']['due']===22565&&$row($one)['approvedPaise']===32565);
$change=fn(array $o,array $x)=>['id'=>$o['_id'],'revision'=>$o['revision']]+$x;
denied(fn()=>$send($change($invoice,['action'=>'update','expectedPaise'=>1])),409);
$updated=$send($change($invoice,['action'=>'update','expectedPaise'=>32565]));
check($updated['invoice']===$invoice['invoice']&&$updated['due']===32565&&$updated['details']['items'][1]['rate']==8.55&&count($s->all('extrainvoices'))===1);
denied(fn()=>$send($change($updated,['action'=>'update','expectedPaise'=>32565])),409);denied(fn()=>$send($change($invoice,['action'=>'cancel','reason'=>'stale'])),409);

// Unpaid, partial and paid. Excess, repeated, unverified, future and reused references are refused.
$pay=['amount'=>'100.65','method'=>'UPI','reference'=>'SYN-REF 1','date'=>'2026-01-01T10:00','verified'=>true];
$payment=fn(array $o,array $x)=>$change($o,['action'=>'payment','payment'=>$x+$pay]);
foreach([[['verified'=>false],400],[['reference'=>''],400],[['amount'=>'0'],400],[['amount'=>'1.234'],400],[['date'=>'2099-01-01T10:00'],400],[['amount'=>'325.66'],409],[['reference'=>'usedelsewhere1'],409]] as [$bad,$code])denied(fn()=>$send($payment($updated,$bad)),$code);
$again=$payment($updated,[])+['requestId'=>'synthetic-payment-001'];$partial=$send($again);check($send($again)===$partial);
check($partial['paymentStatus']==='Partially Paid'&&$partial['due']===22500&&$partial['payments'][0]['outstandingPaise']===22500);
denied(fn()=>$send($payment($partial,['date'=>'2026-01-01T11:00','reference'=>'syn-ref1'])),409);denied(fn()=>$send($change($partial,['action'=>'cancel','reason'=>'Not allowed'])),409);
$paid=$send($payment($partial,['amount'=>'225','method'=>'Cash','reference'=>'']));check($paid['paymentStatus']==='Fully Paid'&&$paid['due']===0&&count($paid['payments'])===2);

// An audited correction flags the invoice. A total below the money received needs a refund review.
$doc=$s->get(OMT\ApprovedExtras::COLLECTION,$lunch);$extras=new OMT\ApprovedExtras($s,$cfg);
$doc=$extras->correct($lunch,['version'=>1,'reason'=>'One not delivered','quantities'=>[$doc['lines'][0]['_id']=>1]],$admin)[1]['data'];
check($row($one)['needsUpdate']&&$row($one)['approvedPaise']===22565);denied(fn()=>$send($change($paid,['action'=>'update','expectedPaise'=>22565])),409);
$extras->correct($lunch,['version'=>2,'reason'=>'Four were delivered','quantities'=>[$doc['lines'][0]['_id']=>4]],$admin);
$more=$send($change($paid,['action'=>'update','expectedPaise'=>52565]));check($more['paymentStatus']==='Partially Paid'&&$more['due']===20000&&$more['details']['items'][0]['approvedQuantity']===2);

// A cancelled unpaid invoice leaves revenue and can be issued again under a new number.
$second=$send($issue($two,10855));$send($change($second,['action'=>'cancel','reason'=>'Wrong month']));$fresh=$send($issue($two,10855));
check($fresh['invoice']!==$second['invoice']&&count($row($two)['cancelled'])===1);

// Each amount appears once in finance. The one paid earlier in the year stays on its receipt date.
$after=$finance();check($after['specialRevenuePaise']-$before['specialRevenuePaise']===52565+10855&&$after['businessRevenuePaise']-$before['businessRevenuePaise']===52565+10855);
check($after['liveRevenuePaise']===$before['liveRevenuePaise']&&$after['outstandingPaise']===$before['outstandingPaise']&&$after['incomePaise']===$before['incomePaise']);
$days=['2026-01-01'=>['specialRevenuePaise'=>0,'specialReceiptsPaise'=>0,'paymentReceivedPaise'=>0]];(new OMT\ExtraInvoices($s))->addToDays($days);
check($days['2026-01-01']===['specialRevenuePaise'=>0,'specialReceiptsPaise'=>32565,'paymentReceivedPaise'=>32565]);

// Customers see only their own live invoices, without staff details.
$mine=$r->dispatch('GET','/api/customer-portal/extra-invoices',[],[],$oneToken)[1]['data'];check(count($mine)===1&&$mine[0]['due']===20000);
foreach(['actor','history','source','reference'] as $secret)check(!str_contains(json_encode($mine),'"'.$secret.'"'));
check(count($r->dispatch('GET','/api/customer-portal/extra-invoices',[],[],$twoToken)[1]['data'])===1);
foreach([$invoice['_id'],$second['_id']] as $id)denied(fn()=>$r->dispatch('GET','/api/customer-portal/extra-invoices/'.$id.'/pdf',[],[],$twoToken),404);
denied(fn()=>$r->dispatch('GET','/api/extra-invoices',$cycle,[],$oneToken),401);
check($guard()===$protected);
echo "PASS extras invoices: one per customer and cycle, approved rates, corrections, unpaid, partial and paid states, replay and duplicate safety, single revenue and receipt entries, ownership, regular bills, wallets and advances unchanged.\n";
