<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
final class ArchiveStore extends AccountStore { public array $prepared=[]; public function prepareCollections(array $names):void{$this->prepared=[...$this->prepared,...$names];} }
$s=new ArchiveStore();$config=['JWT_SECRET'=>'synthetic-test-key','CUSTOMER_JWT_SECRET'=>'synthetic-test-customer','migration'=>['writesEnabled'=>true],'approvedExtras'=>['postingEnabled'=>true]];
$m=new OMT\Modifications($s,$config);$admin=$s->put('admins',['name'=>'Fixture Admin'],true)['_id'];$s->put('prices',['lunch'=>90,'dinner'=>70],true);
$c=$s->put('tiffins',['customerName'=>'Example','status'=>'Active','mealType'=>'Both','phone'=>'9999999999'],true)['_id'];
$add=fn($name,$kind,$meal,$price)=>$s->put('websitemenus',['name'=>$name,'itemKind'=>$kind,'mealType'=>$meal,'price'=>$price,'unit'=>'piece','category'=>'Menu','sortOrder'=>1,'isAvailable'=>true],true)['_id'];
$tiffin=$add('Regular Lunch Tiffin','tiffin','Lunch',100);$roti=$add('Roti','extra','Both',8);$dal=$add('Dal','extra','Both',30);$menu=$s->data['websitemenus'];
$save=fn(array $x)=>$m->saveProduct($x+['itemKind'=>'extra','mealType'=>'Both','unit'=>'piece','category'=>'Extra','sortOrder'=>1,'isAvailable'=>true,'version'=>0],$admin)[1]['data'];
$roti1=$save(['_id'=>$roti,'name'=>'Roti','price'=>'6']);$papad=$save(['name'=>'Papad','price'=>'10','isAvailable'=>false])['_id'];
$day=(new DateTimeImmutable('+3 days',new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$names=function()use(&$m){$x=array_column($m->productList()[1]['data'],'name');sort($x);return $x;};$gone=fn()=>array_column($m->productList()[1]['archived'],null,'name');
$seen=function(string $type='EXTRA_TIFFIN')use(&$m,$c,$day){$x=array_column($m->customerProducts($c,['type'=>$type,'meal'=>'Lunch','date'=>$day])[1]['data'],'price','name');ksort($x);return $x;};
$ask=fn(array $items)=>$m->create($c,['requestType'=>'EXTRA_TIFFIN','requestDate'=>$day,'meal'=>'LUNCH','items'=>$items])[1]['data'];
$line=fn($id,$q,$paise,$v)=>['menuItem'=>$id,'quantity'=>$q,'expectedPaise'=>$paise,'version'=>$v];
$request=$ask([$line($roti,2,600,1),$line($tiffin,1,9000,0)]);$before=$s->data;
// Stale, unknown and missing versions change nothing.
foreach([[$roti,['version'=>0]],[$roti,[]],[$roti,['version'=>'1']],[str_repeat('f',24),['version'=>0]]] as [$id,$b])denied(fn()=>$m->archiveProduct($id,$b,$admin),409);
check($s->data===$before);
$m->archiveProduct($roti,['version'=>1],$admin);
check($names()===['Dal','Papad','Regular Lunch Tiffin']&&$gone()['Roti']['hidden']===false&&$gone()['Roti']['price']==6&&$gone()['Roti']['deletedBy']==='Fixture Admin');
foreach(['EXTRA_TIFFIN','MEAL_MODIFICATION'] as $t)check(!isset($seen($t)['Roti']));
foreach(['websitemenus','customermodificationrequests','prices','tiffins'] as $x)check($s->data[$x]===$before[$x]);
denied(fn()=>$m->archiveProduct($roti,['version'=>2],$admin),409);
denied(fn()=>$m->saveProduct(['_id'=>$roti,'name'=>'Roti','price'=>'6','itemKind'=>'extra','mealType'=>'Both','unit'=>'p','category'=>'E','sortOrder'=>1,'isAvailable'=>true,'version'=>2],$admin),409);
// General settings can be saved without losing the archive.
$m->updateSettings(['lunchCutoffTime'=>'23:59','dinnerCutoffTime'=>'23:59','skipTiffinEnabled'=>true,'extraTiffinEnabled'=>true,'mealModificationEnabled'=>true]);check(isset($gone()['Roti']));
// The earlier request can still be approved at exactly its agreed amount.
check(!isset($m->requests($request['_id'])[1]['data']['rateReview']));
$m->status($request['_id'],['status'=>'APPROVED'],$admin);$done=$s->get('customermodificationrequests',$request['_id']);
check($done['items']===$request['items']&&$done['pricing']===$request['pricing']&&$done['pricing']['totalPaise']===10200&&count($s->all('approvedextras'))===1);
$ledger=$s->data['approvedextras'];$request=null;
denied(fn()=>$ask([$line($roti,1,600,2)]),400);
// Restore returns the same price and state, once.
denied(fn()=>$m->restoreProduct($roti,['version'=>1],$admin),409);$m->restoreProduct($roti,['version'=>2],$admin);denied(fn()=>$m->restoreProduct($roti,['version'=>3],$admin),409);
check($seen()['Roti']==6&&!$gone());$now=$s->all('tiffinmodificationsettings')[0]['requestProducts'][$roti];
check(array_diff_key($now,['version'=>1,'updatedAt'=>1,'updatedBy'=>1])==array_diff_key($roti1,['version'=>1])&&$now['version']===3);
// A hidden item stays hidden after delete and restore.
$m->archiveProduct($papad,['version'=>1],$admin);check($gone()['Papad']['hidden']===true);$m->restoreProduct($papad,['version'=>2],$admin);
check(array_column($m->productList()[1]['data'],'isAvailable','name')['Papad']===false&&!isset($seen()['Papad']));
// An item that follows the website menu, including the built-in tiffin, follows it again after restore.
$plan=[$s->data['prices'],$s->data['tiffins'],$m->planRates($s->get('tiffins',$c),$day)];
foreach([$dal,$tiffin] as $id){$m->archiveProduct($id,['version'=>0],$admin);}check(count($gone())===2);
check($seen()==['Roti'=>6]&&$plan===[$s->data['prices'],$s->data['tiffins'],$m->planRates($s->get('tiffins',$c),$day)]);
// The same name cannot be listed twice through a restore, and an unavailable website item is not restored.
$other=$save(['name'=>'dal','price'=>'31','mealType'=>'Lunch']);denied(fn()=>$m->restoreProduct($dal,['version'=>1],$admin),409);$m->archiveProduct($other['_id'],['version'=>1],$admin);
$s->data['websitemenus'][$dal]['isAvailable']=false;denied(fn()=>$m->restoreProduct($dal,['version'=>1],$admin),409);$s->data['websitemenus'][$dal]['isAvailable']=true;
foreach([$dal,$tiffin] as $id){$m->restoreProduct($id,['version'=>1],$admin);check(!isset($s->all('tiffinmodificationsettings')[0]['requestProducts'][$id]));}
check($seen()==['Dal'=>30,'Extra Lunch Tiffin'=>90,'Roti'=>6]&&$s->data['websitemenus']===$menu&&$s->data['approvedextras']===$ledger);
// Every change is recorded with who, what and when.
$save(['_id'=>$roti,'name'=>'Roti','price'=>'7','version'=>3]);$h=$m->productList()[1]['history'];
check($h[0]['action']==='EDITED'&&$h[0]['by']==='Fixture Admin'&&array_column($h[0]['changes'],'to','field')==['price'=>7]);
check(array_count_values(array_column($s->all('modificationproductaudit'),'action'))==['EDITED'=>2,'ADDED'=>2,'DELETED'=>5,'RESTORED'=>4]&&in_array('modificationproductaudit',$s->prepared,true));
// Only a signed-in admin can delete or restore.
$account=$s->put('customeraccounts',['customer'=>$c,'loginEnabled'=>true,'isFirstLogin'=>false],true);$user=OMT\signToken(['id'=>$account['_id'],'type'=>'customer'],$config['CUSTOMER_JWT_SECRET'],3600);$token=OMT\signToken(['id'=>$admin],$config['JWT_SECRET'],3600);
$r=new OMT\Router($s,$config);$path='/api/customer-modification-admin/products/'.$roti.'/';$left=$s->data;foreach(['archive','restore'] as $x)foreach([null,$user] as $t)denied(fn()=>$r->dispatch('POST',$path.$x,[],['version'=>4],$t),401);check($s->data===$left);
check($r->dispatch('POST',$path.'archive',[],['version'=>4],$token)[0]===200&&isset($gone()['Roti'])&&$r->dispatch('POST',$path.'restore',[],['version'=>5],$token)[0]===200&&$seen()['Roti']==7);
echo "PASS item archive: delete, restore, hidden state, built-in tiffin, pending request approval, duplicate and stale protection, admin only, history, menu, plans and ledger unchanged.\n";
