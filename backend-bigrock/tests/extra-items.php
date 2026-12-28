<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
final class PlanStore extends AccountStore {
    public function prepareCollections(array $names):void{}
}
$s=new PlanStore();
$config=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true],'approvedExtras'=>['postingEnabled'=>true]];
$r=new OMT\Router($s,$config);$m=new OMT\Modifications($s,$config);
// The live catalogue shape: menu products never saved in Items & Pricing, so they carry no version.
$admin=$s->put('admins',['name'=>'Fixture'],true)['_id'];$s->put('prices',['lunch'=>90,'dinner'=>70],true);
$both=$s->put('tiffins',['customerName'=>'Example','status'=>'Active','mealType'=>'Both','phone'=>'9999999999'],true)['_id'];
$add=fn(string $name,string $kind,string $meal,float $price,array $more=[])=>$s->put('websitemenus',['name'=>$name,'itemKind'=>$kind,'mealType'=>$meal,'price'=>$price,'unit'=>$kind==='tiffin'?'tiffin':'','isAvailable'=>true,...$more],true)['_id'];
$tiffin=$add('Regular Lunch Tiffin','tiffin','Lunch',100);$add('Regular Dinner Tiffin','tiffin','Dinner',100);
$prices=['Roti'=>8,'Sabji'=>35,'Dal'=>30,'Rice'=>25,'Veg Pulao'=>60,'Khichdi'=>50,'Kadhi'=>25,'Salad'=>15,'Buttermilk (Chaas)'=>15,'Papad'=>10];$ids=[];
foreach($prices as $name=>$price)$ids[$name]=$add($name,'extra','Both',$price);
$add('Old item','extra','Both',5,['isAvailable'=>false]);$add('Archived item','extra','Both',5,['archivedAt'=>'2026-01-01']);$add('No type','','Both',5);$add('Breakfast item','extra','Breakfast',5);$add('Lunch sweet','extra','Lunch',20);
$menu=$s->data['websitemenus'];$day=(new DateTimeImmutable('+3 days',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$list=function(string $type,string $meal)use(&$m,$both,$day){$x=array_column($m->customerProducts($both,['type'=>$type,'meal'=>$meal,'date'=>$day])[1]['data'],'price','name');ksort($x);return $x;};
$want=function(array $x){ksort($x);return $x;};
// Extra Tiffin requests: own rate for the tiffin, and every available item for the meal.
check($list('EXTRA_TIFFIN','Lunch')==$want(['Extra Lunch Tiffin'=>90,'Lunch sweet'=>20]+$prices));
check($list('EXTRA_TIFFIN','Dinner')==$want(['Extra Dinner Tiffin'=>70]+$prices));
// Meal modification: items only.
check($list('MEAL_MODIFICATION','Lunch')==$want(['Lunch sweet'=>20]+$prices)&&$list('MEAL_MODIFICATION','Dinner')==$want($prices)&&$list('MEAL_MODIFICATION','Both')==$want(['Lunch sweet'=>20]+$prices));
if(isset($argv[1])){$out=[];foreach(['EXTRA_TIFFIN','MEAL_MODIFICATION'] as $t)foreach(['Lunch','Dinner','Both'] as $x)if($t!=='EXTRA_TIFFIN'||$x!=='Both')$out["$t $x"]=$m->customerProducts($both,['type'=>$t,'meal'=>$x,'date'=>$day])[1];file_put_contents($argv[1],json_encode($out));}
// Items only, tiffin only, and both together can be requested. Amounts come from the server.
$ask=function(string $type,string $meal,array $items)use($m,$s,$both,$day){$x=$m->create($both,['requestType'=>$type,'requestDate'=>$day,'meal'=>$meal,'items'=>$items])[1]['data'];$s->data['customermodificationrequests'][$x['_id']]['status']='REJECTED';return $x;};
$i=fn(string $id,int $q,int $paise,array $more=[])=>['menuItem'=>$id,'quantity'=>$q,'expectedPaise'=>$paise,'version'=>0,...$more];
foreach([[[$i($ids['Roti'],3,800),$i($ids['Dal'],1,3000)],0,5400],[[$i($tiffin,2,9000)],18000,0],[[$i($tiffin,1,9000),$i($ids['Veg Pulao'],2,6000)],9000,12000]] as [$items,$t,$e]){
    $x=$ask('EXTRA_TIFFIN','LUNCH',$items)['pricing'];check([$x['tiffinPaise'],$x['itemPaise'],$x['totalPaise']]===[$t,$e,$t+$e]);}
check($ask('MEAL_MODIFICATION','DINNER',[$i($ids['Rice'],1,2500)])['pricing']['totalPaise']===2500);
denied(fn()=>$ask('MEAL_MODIFICATION','LUNCH',[$i($tiffin,1,9000)]),400);denied(fn()=>$ask('EXTRA_TIFFIN','LUNCH',[$i($ids['Roti'],1,700)]),409);
// Items & Pricing decides price and availability for every request type.
$save=['name'=>'Roti','itemKind'=>'extra','mealType'=>'Both','unit'=>'piece','category'=>'Extra','sortOrder'=>1,'_id'=>$ids['Roti']];
$m->saveProduct($save+['price'=>'9','isAvailable'=>true,'version'=>0],$admin);foreach(['EXTRA_TIFFIN','MEAL_MODIFICATION'] as $t)check($list($t,'Lunch')['Roti']==9);
denied(fn()=>$ask('MEAL_MODIFICATION','LUNCH',[$i($ids['Roti'],1,900)]),409);check($ask('MEAL_MODIFICATION','LUNCH',[$i($ids['Roti'],1,900,['version'=>1])])['pricing']['totalPaise']===900);
$m->saveProduct($save+['price'=>'9','isAvailable'=>false,'version'=>1],$admin);foreach(['EXTRA_TIFFIN','MEAL_MODIFICATION'] as $t)check(!isset($list($t,'Lunch')['Roti']));
check($s->data['websitemenus']===$menu&&!$s->all('dailyentries')&&!$s->all('wallettransactions')&&!$s->all('approvedextras'));
echo "PASS extra items: all available Both items for lunch and dinner, own tiffin rate, items without a tiffin, items only for meal changes, admin price and availability respected, menu unchanged.\n";
