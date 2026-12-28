<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
final class PlanStore extends AccountStore {
    public function prepareCollections(array $names):void{}
}
$s=new PlanStore();
$config=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true],'approvedExtras'=>['postingEnabled'=>true]];
$r=new OMT\Router($s,$config);$m=new OMT\Modifications($s,$config);
$m->updateSettings(['adminWhatsAppNumber1'=>'9888888888']);
$admin=$s->put('admins',['name'=>'Fixture'],true)['_id'];
$person=fn(array $d)=>$s->put('tiffins',[...['customerName'=>'Example','status'=>'Active','mealType'=>'Both','phone'=>'9999999999'],...$d],true)['_id'];
$custom=fn($lunch,$dinner)=>['pricing'=>['pricingType'=>'custom','lunchPrice'=>$lunch,'dinnerPrice'=>$dinner]];
$login=function(string $id)use($s,$config){$a=$s->put('customeraccounts',['customer'=>$id,'loginEnabled'=>true,'isFirstLogin'=>false],true);return OMT\signToken(['id'=>$a['_id'],'type'=>'customer'],$config['CUSTOMER_JWT_SECRET'],3600);};
$s->put('prices',['_id'=>'old','lunch'=>70,'dinner'=>75,'createdAt'=>'2026-01-01T00:00:00Z'],true);
$a=$person($custom(80,90));$b=$person($custom(85,95));$std=$person([]);$lunchOnly=$person(['mealType'=>'Lunch']);$stopped=$person(['status'=>'Inactive']+$custom(80,90));
$zero=$person($custom(0,95));$missing=$person(['pricing'=>['pricingType'=>'custom','lunchPrice'=>80]]);$negative=$person($custom(-5,90));$breakfast=$person(['mealType'=>'Breakfast']);
$menu=fn(string $name,string $kind,string $meal,float $price)=>$s->put('websitemenus',['name'=>$name,'itemKind'=>$kind,'mealType'=>$meal,'price'=>$price,'unit'=>'tiffin','isAvailable'=>true],true)['_id'];
$lunch=$menu('Regular Lunch Tiffin','tiffin','Lunch',100);$dinner=$menu('Regular Dinner Tiffin','tiffin','Dinner',100);
$roti=$m->saveProduct(['name'=>'Extra Roti','itemKind'=>'extra','mealType'=>'Both','price'=>'8','unit'=>'piece','category'=>'Extra','isAvailable'=>true,'sortOrder'=>5],$admin)[1]['data'];
$day=(new DateTimeImmutable('+3 days',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');$later=(new DateTimeImmutable('+5 days',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$list=fn(string $id,string $meal,string $date='',array $more=[])=>$m->customerProducts($id,['meal'=>$meal,'date'=>$date?:$day,...$more])[1];
$price=fn(array $list)=>array_column($list['data'],'price','name');
$ask=fn(string $id,string $meal,array $items,string $date='',array $more=[])=>$m->create($id,['requestType'=>'EXTRA_TIFFIN','requestDate'=>$date?:$day,'meal'=>$meal,'items'=>$items,...$more])[1]['data'];
$tiffin=fn(string $id,int $paise,int $quantity=1)=>['menuItem'=>$id,'quantity'=>$quantity,'expectedPaise'=>$paise];

// Every customer sees their own lunch and dinner rate. Items keep the configured rate. The website price never appears.
foreach([[$a,80,90],[$b,85,95],[$std,70,75]] as [$id,$l,$d]){
    check($price($list($id,'Lunch'))==['Extra Lunch Tiffin'=>$l,'Extra Roti'=>8]&&$price($list($id,'Dinner'))==['Extra Dinner Tiffin'=>$d,'Extra Roti'=>8]);
    check([$list($id,'Lunch')['plan']['lunchPaise'],$list($id,'Lunch')['plan']['dinnerPaise'],$list($id,'Lunch')['plan']['plan']]===[$l*100,$d*100,'Both']);
}
check(array_column($list($a,'Lunch')['data'],'rateSource')===['plan','item']||array_column($list($a,'Lunch')['data'],'rateSource')===['item','plan']);
check($price($list($a,'Both','',['type'=>'MEAL_MODIFICATION']))==['Extra Lunch Tiffin'=>80,'Extra Dinner Tiffin'=>90]);
// The signed-in customer decides whose rate is returned.
$user=$login($a);$path='/api/customer-portal/modification-products';
check($r->dispatch('GET',$path,['meal'=>'Lunch','date'=>$day,'customer'=>$b],[],$user)[1]['plan']['lunchPaise']===8000);
denied(fn()=>$r->dispatch('GET',$path,['meal'=>'Lunch','date'=>$day]),401);
foreach([['meal'=>'Both'],['meal'=>'Lunch','date'=>'2026-02-30'],['meal'=>'Lunch','date'=>['x']],['meal'=>'Lunch','type'=>'OTHER']] as $bad)denied(fn()=>$r->dispatch('GET',$path,$bad,[],$user),400);

// No valid rate: the tiffin is blocked with a reason and never priced from somewhere else. Items stay available.
foreach([[$lunchOnly,'Dinner',$dinner],[$stopped,'Lunch',$lunch],[$zero,'Lunch',$lunch],[$missing,'Dinner',$dinner],[$negative,'Dinner',$dinner],[$breakfast,'Lunch',$lunch]] as [$id,$meal,$product]){
    $result=$list($id,$meal);check(array_keys($price($result))===['Extra Roti']&&$result['plan'][strtolower($meal).'Paise']===null&&strlen($result['plan'][strtolower($meal).'Message'])>20);
    foreach([10000,0,9000] as $guess)denied(fn()=>$ask($id,strtoupper($meal),[$tiffin($product,$guess)]),409);
}
check($price($list($lunchOnly,'Lunch'))['Extra Lunch Tiffin']==70&&$price($list($missing,'Lunch'))['Extra Lunch Tiffin']==80);
$before=$s->data;
// Tampered, missing or another customer's price is refused.
foreach([['expectedPaise'=>100],['expectedPaise'=>8500],['expectedPaise'=>10000],['expectedPaise'=>'8000']] as $bad)denied(fn()=>$ask($a,'LUNCH',[[...$tiffin($lunch,8000),...$bad]]),409);
denied(fn()=>$ask($a,'LUNCH',[['menuItem'=>$lunch,'quantity'=>1,'price'=>1]]),409);
denied(fn()=>$ask($a,'LUNCH',[$tiffin($dinner,9000)]),400);
check($s->data===$before);

// The request keeps a full snapshot of what the customer saw.
$request=$ask($a,'LUNCH',[$tiffin($lunch,8000,2),['menuItem'=>$roti['_id'],'quantity'=>3,'expectedPaise'=>800,'version'=>1]]);
check(OMT\only($request['pricing'],['plan','lunchPaise','dinnerPaise','day','tiffinPaise','itemPaise','totalPaise'])==['plan'=>'Both','lunchPaise'=>8000,'dinnerPaise'=>9000,'day'=>$day,'tiffinPaise'=>16000,'itemPaise'=>2400,'totalPaise'=>18400]);
// A new plan rate before approval: nothing changes silently and neither WhatsApp nor admin can approve unseen.
$rate=function(string $id,int $l,int $d)use($s,$custom){$s->put('tiffins',[...$s->get('tiffins',$id),...$custom($l,$d)]);};
$rate($a,88,90);
$row=current(array_filter($m->requests()[1]['data'],fn($q)=>$q['_id']===$request['_id']));
check(count($row['rateReview'])===1&&[$row['rateReview'][0]['requestedPaise'],$row['rateReview'][0]['currentPaise']]===[8000,8800]&&isset($m->requests($request['_id'])[1]['data']['rateReview']));
$action=fn(string $id,string $key)=>$s->put('customermodificationwhatsappactions',['request'=>$id,'whatsappMessageId'=>$key,'adminPhone'=>'919888888888','actions'=>['APPROVE','REJECT'],'status'=>'PENDING','expiresAt'=>time()+600],true);
$action($request['_id'],'first');$state=$s->data;
check(!$m->respondToButton('919888888888','first','APPROVE:'.$request['_id'])&&$s->data===$state);
denied(fn()=>$m->status($request['_id'],['status'=>'APPROVED'],$admin),409);denied(fn()=>$m->status($request['_id'],['status'=>'APPROVED','acceptRequestedPaise'=>20000],$admin),409);
$m->status($request['_id'],['status'=>'APPROVED','acceptRequestedPaise'=>18400],$admin);$m->status($request['_id'],['status'=>'APPROVED'],$admin);
$doc=$s->get(OMT\ApprovedExtras::COLLECTION,$request['_id']);$saved=$s->get('customermodificationrequests',$request['_id']);
check([$doc['tiffinPaise'],$doc['itemPaise']]===[16000,2400]&&$saved['acceptedRates']['by']===$admin&&!isset($saved['rateReview']));
// Later plan changes never touch an approved request, and a new request uses the new rate.
$rate($a,120,130);check($s->get(OMT\ApprovedExtras::COLLECTION,$request['_id'])===$doc&&!isset($m->requests($request['_id'])[1]['data']['rateReview']));
check($price($list($a,'Lunch'))['Extra Lunch Tiffin']==120);
// Rejecting needs no rate review and creates nothing.
$no=$ask($a,'DINNER',[$tiffin($dinner,13000)]);$rate($a,120,140);$action($no['_id'],'reject');
check($m->respondToButton('919888888888','reject','REJECT:'.$no['_id'])&&count($s->all(OMT\ApprovedExtras::COLLECTION))===1);
// WhatsApp approval posts once at the plan rate when nothing changed.
$ok=$ask($a,'DINNER',[$tiffin($dinner,14000)]);$action($ok['_id'],'yes');
check($m->respondToButton('919888888888','yes','APPROVE:'.$ok['_id'])&&!$m->respondToButton('919888888888','yes','APPROVE:'.$ok['_id'])&&$s->get(OMT\ApprovedExtras::COLLECTION,$ok['_id'])['totalPaise']===14000);

// A day that already has a saved entry keeps the rates that day is billed at. Other days use the current plan.
(new OMT\Billing($s))->saveDaily(['customer'=>$b,'date'=>$day,'lunchQty'=>1]);$rate($b,99,109);$entry=$s->all('dailyentries');
check($price($list($b,'Lunch'))['Extra Lunch Tiffin']==85&&$price($list($b,'Lunch',$later))['Extra Lunch Tiffin']==99&&$list($b,'Lunch')['plan']['source']==='dailyentry');
$fixed=$ask($b,'LUNCH',[$tiffin($lunch,8500)]);$m->status($fixed['_id'],['status'=>'APPROVED'],$admin);
check($s->all('dailyentries')===$entry&&$entry[0]['lunchQty']==1&&!$s->all('wallettransactions')&&!$s->all('payments'));
// A new standard price applies to standard customers only.
$s->put('prices',['_id'=>'new','lunch'=>72,'dinner'=>78,'createdAt'=>'2026-06-01T00:00:00Z'],true);
check($price($list($std,'Dinner'))['Extra Dinner Tiffin']==78&&$price($list($b,'Dinner',$later))['Extra Dinner Tiffin']==109);
// The invoice shows the regular meal and the extra separately, both at the customer's own rate.
$now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
(new OMT\Billing($s))->saveDaily(['customer'=>$b,'date'=>$now,'lunchQty'=>1]);
$today=$m->create($b,['requestType'=>'EXTRA_TIFFIN','requestDate'=>$now,'meal'=>'LUNCH','items'=>[$tiffin($lunch,9900)]],new DateTimeImmutable($now.'T00:01:00+05:30'))[1]['data'];
$m->status($today['_id'],['status'=>'APPROVED'],$admin);
[$y,$mo,$d]=array_map('intval',explode('-',$now));(new OMT\Billing($s))->generate(['customer'=>$b,'month'=>$mo,'year'=>$y,'cycle'=>$d<=15?'1':'2']);
$bill=$s->all('bills')[0];$regular=0;foreach($bill['dailyDetails'] as $line)$regular+=(int)round($line['dailyTotal']*100);
check($bill['approvedExtras']['tiffinPaise']===9900&&(int)round($bill['totalAmount']*100)===$regular+9900&&$bill['lunchQty']==count($bill['dailyDetails']));
echo "PASS customer plan rates: own lunch and dinner rate, no fallback price, saved-day rates, tamper refusal, snapshot, explicit rate review, WhatsApp hold, unchanged regular entries and wallets.\n";
