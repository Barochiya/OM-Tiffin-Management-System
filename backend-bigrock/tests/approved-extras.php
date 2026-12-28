<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
final class ExtrasStore extends AccountStore {
    public bool $fail=false;
    public function prepareCollections(array $names):void{}
    public function put(string $c,array $d,bool $insert=false):array{
        if($this->fail&&$c===OMT\ApprovedExtras::COLLECTION)throw new RuntimeException('forced');
        $d['_id']??=bin2hex(random_bytes(12));if($insert)$d['createdAt']??=gmdate('c');
        if($insert&&isset($this->data[$c][$d['_id']]))throw new RuntimeException('Duplicate primary key');
        return parent::put($c,$d,$insert);
    }
}
$s=new ExtrasStore();
$base=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true]];
$on=$base+['approvedExtras'=>['postingEnabled'=>true]];
$off=new OMT\Router($s,$base);$r=new OMT\Router($s,$on);
$m=new OMT\Modifications($s,$on);$mOff=new OMT\Modifications($s,$base);
$m->updateSettings(['adminWhatsAppNumber1'=>'9888888888']);
$admin=$s->put('admins',['name'=>'Fixture'],true)['_id'];
$customer=$s->put('tiffins',['customerName'=>'Example','status'=>'Active','mealType'=>'Both','barcode'=>'T-TEST','phone'=>'9999999999','advanceBalance'=>500],true)['_id'];
$other=$s->put('tiffins',['customerName'=>'Other','status'=>'Active','mealType'=>'Lunch','barcode'=>'T-TWO','phone'=>'9999999998'],true)['_id'];
$account=$s->put('customeraccounts',['customer'=>$customer,'loginEnabled'=>true,'isFirstLogin'=>false],true);
$token=OMT\signToken(['id'=>$admin],$base['JWT_SECRET'],3600);
$user=OMT\signToken(['id'=>$account['_id'],'type'=>'customer'],$base['CUSTOMER_JWT_SECRET'],3600);
$s->put('prices',['breakfast'=>40,'lunch'=>90,'dinner'=>80],true);
$product=['name'=>'Extra Lunch Tiffin','price'=>'100','category'=>'Meals','unit'=>'tiffin','itemKind'=>'tiffin','mealType'=>'Both','isAvailable'=>true,'sortOrder'=>1];
$tiffin=$m->saveProduct($product,$admin)[1]['data'];
$roti=$m->saveProduct(['name'=>'Roti','itemKind'=>'extra','price'=>'8.55','unit'=>'piece']+$product,$admin)[1]['data'];
$plain=$s->put('websitemenus',['name'=>'Unclassified dish','price'=>50,'mealType'=>'Lunch','isAvailable'=>true],true);
$date=(new DateTimeImmutable('+3 days',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$next=(new DateTimeImmutable('+4 days',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
// An existing regular entry and a generated bill must stay byte identical. Only the wallet takes the extras.
$s->put('walletaccounts',['_id'=>substr(hash('sha256','wallet-v1:'.$customer),0,24),'customer'=>$customer,'balancePaise'=>50000,'sequence'=>1,'createdAt'=>gmdate('c'),'opening'=>['basis'=>[]]],true);
(new OMT\Billing($s))->saveDaily(['customer'=>$customer,'date'=>$date,'lunchQty'=>2,'dinnerQty'=>1,'extraItems'=>[['description'=>'Curd','amount'=>20]]]);
[$y,$mo,$d]=array_map('intval',explode('-',$date));$cycle=['customer'=>$customer,'month'=>$mo,'year'=>$y,'cycle'=>$d<=15?'1':'2'];
(new OMT\Billing($s))->generate($cycle);
$regular=fn()=>array_map(fn($c)=>$s->data[$c]??[],['tiffins','dailyentries','bills','payments','prices','websitemenus']);
$protected=$regular();$wallet=fn()=>array_values($s->data['walletaccounts'])[0]['balancePaise'];$start=$wallet();$moves=fn()=>count(array_filter($s->data['wallettransactions'],fn($t)=>$t['type']==='extras'));
$input=fn(string $meal,string $day,int $a=2,int $b=3)=>['requestType'=>'EXTRA_TIFFIN','requestDate'=>$day,'meal'=>$meal,'items'=>[
    ['menuItem'=>$tiffin['_id'],'quantity'=>$a,'expectedPaise'=>$meal==='LUNCH'?9000:8000,'version'=>1],['menuItem'=>$roti['_id'],'quantity'=>$b,'expectedPaise'=>855,'version'=>1]]];
$extras=fn()=>$s->all(OMT\ApprovedExtras::COLLECTION);

// Requests made while posting is off never post, even if posting is switched on before approval.
$old=$mOff->create($customer,$input('LUNCH',$next))[1]['data'];check(!isset($old['extraPosting']));
$m->status($old['_id'],['status'=>'APPROVED'],$admin);check(!$extras());
$list=$off->dispatch('GET','/api/approved-extras',['date'=>$date],[],$token)[1]['data'];check($list['enabled']===false&&$list['rows']===[]);

// Unclassified website products cannot create an ambiguous line.
foreach([$m,$mOff] as $any)check(count($any->customerProducts($customer,['meal'=>'Lunch','date'=>$date])[1]['data'])===2);
denied(fn()=>$m->create($customer,['items'=>[['menuItem'=>$plain['_id'],'quantity'=>1]]]+$input('LUNCH',$date)),409);

$request=$m->create($customer,$input('LUNCH',$date))[1]['data'];$id=$request['_id'];check(!$extras()&&$wallet()===$start);
$m->saveProduct(['price'=>'150']+$tiffin,$admin);
// If posting fails, the approval and its customer message are undone too.
$events=count($s->events);$s->fail=true;
try{$m->status($id,['status'=>'APPROVED'],$admin);check(false);}catch(RuntimeException $e){check($e->getMessage()==='forced');}
$s->fail=false;check($s->get('customermodificationrequests',$id)['status']==='PENDING'&&count($s->events)===$events&&!$extras()&&$wallet()===$start&&!$moves());
$m->status($id,['status'=>'APPROVED'],$admin);$m->status($id,['status'=>'APPROVED'],$admin);
denied(fn()=>$m->status($id,['status'=>'REJECTED'],$admin),400);
$m->status($id,['status'=>'COMPLETED'],$admin);
check(count($extras())===1);$doc=$extras()[0];
check($doc['_id']===$id&&$doc['customer']===$customer&&$doc['day']===$date&&$doc['meal']==='Lunch'&&$doc['approvedVia']==='admin');
check([$doc['tiffinQuantity'],$doc['tiffinPaise'],$doc['itemPaise'],$doc['totalPaise']]===[2,18000,2565,20565]);
check(array_column($doc['lines'],'kind')===['tiffin','extra']&&$regular()===$protected);
check($wallet()===$start-20565&&$moves()===1&&$doc['walletPaise']===20565);

// WhatsApp approval posts once. Rejected and pending requests post nothing.
$tiffin['version']=2;$button=$m->create($customer,['items'=>[['menuItem'=>$tiffin['_id'],'quantity'=>1,'expectedPaise'=>8000,'version'=>2]]]+$input('DINNER',$date))[1]['data'];
$s->put('customermodificationwhatsappactions',['request'=>$button['_id'],'whatsappMessageId'=>'demo','adminPhone'=>'919888888888','actions'=>['APPROVE','REJECT'],'status'=>'PENDING','expiresAt'=>time()+600],true);
check($m->respondToButton('919888888888','demo','APPROVE:'.$button['_id'])&&!$m->respondToButton('919888888888','demo','APPROVE:'.$button['_id']));
$second=$s->get(OMT\ApprovedExtras::COLLECTION,$button['_id']);check($second['meal']==='Dinner'&&$second['totalPaise']===8000&&$second['approvedVia']==='whatsapp'&&count($extras())===2);
$no=$m->create($customer,['items'=>[['menuItem'=>$roti['_id'],'quantity'=>1,'expectedPaise'=>855,'version'=>1]]]+$input('LUNCH',$date))[1]['data'];
$m->status($no['_id'],['status'=>'REJECTED'],$admin);
$skip=$m->create($other,['requestType'=>'SKIP_TIFFIN','requestDate'=>$date,'meal'=>'LUNCH'])[1]['data'];
$m->status($skip['_id'],['status'=>'APPROVED'],$admin);check(count($extras())===2&&$wallet()===$start-28565&&$moves()===2);

// Corrections: admin only, quantity only, audited, and safe against stale or repeated saves.
$path='/api/approved-extras/'.$id;$line=$doc['lines'];
$fix=['version'=>1,'reason'=>'Delivered one only','quantities'=>[$line[0]['_id']=>1]];
denied(fn()=>$r->dispatch('PUT',$path,[],$fix,$user),401);denied(fn()=>$r->dispatch('GET','/api/approved-extras',['date'=>$date],[],$user),401);
foreach([['quantities'=>[$line[0]['_id']=>-1]],['quantities'=>[$line[0]['_id']=>1.5]],['quantities'=>['x'=>1]],['quantities'=>[$line[0]['_id']=>2]],['reason'=>'no']] as $bad)denied(fn()=>$r->dispatch('PUT',$path,[],$bad+$fix,$token),400);
$fixed=$r->dispatch('PUT',$path,[],['ratePaise'=>1,'totalPaise'=>1]+$fix,$token)[1]['data'];
check([$fixed['tiffinQuantity'],$fixed['totalPaise'],$fixed['version']]===[1,11565,2]&&$fixed['lines'][0]['approvedQuantity']===2&&$fixed['lines'][0]['ratePaise']===9000);
check($wallet()===$start-19565&&$moves()===3);
check($fixed['corrections'][0]['by']===$admin&&$fixed['corrections'][0]['beforePaise']===20565);
denied(fn()=>$r->dispatch('PUT',$path,[],$fix,$token),409);
$zero=$r->dispatch('PUT',$path,[],['version'=>2,'reason'=>'Not delivered','quantities'=>array_fill_keys(array_column($line,'_id'),0)],$token)[1]['data'];check($zero['totalPaise']===0&&count($zero['corrections'])===2);
$m->status($old['_id'],['status'=>'COMPLETED'],$admin);check(count($extras())===2&&$s->get(OMT\ApprovedExtras::COLLECTION,$id)['totalPaise']===0);

// Day and billing cycle totals agree, and customers see amounts without internal details.
$day=$r->dispatch('GET','/api/approved-extras',['date'=>$date],[],$token)[1]['data'];
$period=$r->dispatch('GET','/api/approved-extras',['month'=>$mo,'year'=>$y,'cycle'=>$cycle['cycle']],[],$token)[1]['data'];
check($day['totals']===$period['totals']&&$day['totals']['totalPaise']===8000&&$day['rows'][0]['customer']['customerName']==='Example');
denied(fn()=>$r->dispatch('GET','/api/approved-extras',[],[],$token),400);
$mine=$r->dispatch('GET','/api/customer-portal/modification-requests',[],[],$user)[1]['data'];
check(count(array_filter($mine,fn($q)=>isset($q['postedExtras'])))===2);
foreach(['corrections','approvedBy','approvedVia','walletPaise'] as $secret)check(!str_contains(json_encode($mine),$secret));

// Regular billing and daily saves behave exactly as they would without any extras.
check($regular()===$protected&&$wallet()===$start-8000&&$moves()===4);
$without=clone $s;unset($without->data[OMT\ApprovedExtras::COLLECTION]);foreach($without->data['walletaccounts'] as &$w)$w['balancePaise']+=8000;unset($w);
$strip=function($v)use(&$strip){if(!is_array($v))return $v;foreach(['_id','createdAt','updatedAt','generatedAt','approvedAt','source'] as $k)unset($v[$k]);return array_map($strip,$v);};
$run=function($store)use($customer,$date,$cycle,$strip){$b=new OMT\Billing($store);$b->saveDaily(['customer'=>$customer,'date'=>$date,'lunchQty'=>1]);$b->generate($cycle);
    return array_map(fn($c)=>$strip(array_values($store->data[$c]??[])),['dailyentries','bills','tiffins']);};
$kept=$s->data[OMT\ApprovedExtras::COLLECTION];
check($run($s)===$run($without)&&$s->data[OMT\ApprovedExtras::COLLECTION]===$kept);
echo "PASS approved extras: off by default, no backfill, one posting per request, atomic approval, separate tiffin and item totals, fixed rates, audited corrections, regular entries and bills unchanged, one wallet debit per approval and one difference per correction.\n";
