<?php
declare(strict_types=1);
require __DIR__.'/accounts.php';
use OMT\Modifications as M;
$s=new AccountStore();$make=fn(array $flags)=>new M($s,['modificationWhatsApp'=>$flags]);
$make([])->updateSettings(['adminWhatsAppNumber1'=>'9888888888']);
$s->put('prices',['lunch'=>100,'dinner'=>90],true);
$menu=fn(string $name,float $price,string $kind,string $unit)=>$s->put('websitemenus',['name'=>$name,'price'=>$price,'itemKind'=>$kind,'unit'=>$unit,'mealType'=>'Lunch','isAvailable'=>true],true)['_id'];
$tiffin=$menu('Extra Lunch Tiffin',100,'tiffin','tiffin');$roti=$menu('Roti',8,'extra','piece');$curd=$menu('Curd',20.5,'extra','bowl');
$day=(new DateTimeImmutable('+3 days'))->format('Y-m-d');
$ask=function(array $flags,array $items,string $note='',string $plan='Both',string $name='Example')use($s,$make,$day){
    $c=$s->put('tiffins',['customerName'=>$name,'status'=>'Active','mealType'=>$plan,'barcode'=>'T-TEST','phone'=>'9999999999'],true)['_id'];$s->events=[];
    $make($flags)->create($c,['requestType'=>$items?'EXTRA_TIFFIN':'SKIP_TIFFIN','requestDate'=>$day,'meal'=>'LUNCH','description'=>$note,'items'=>array_map(fn($i)=>['menuItem'=>$i[0],'quantity'=>$i[1],...($s->get('websitemenus',$i[0])['itemKind']==='tiffin'?['expectedPaise'=>10000]:[])],$items)]);
    $event=array_values($s->events)[0];return [$event,array_column($event['components'][0]['parameters'],'text')];};
$approved=['reviewTemplateApproved'=>true];$v3=$approved+['reviewTemplateV3Approved'=>true];$items=[[$tiffin,2],[$roti,3],[$curd,1]];
// The working template stays in use, with its nine values, until v3 is switched on.
[$event,$values]=$ask($approved,$items);check($event['templateName']===M::REVIEW_TEMPLATE&&count($values)===9&&$event['actions']===['APPROVE','REJECT']);
[$event,$values]=$ask(['reviewTemplateV3Approved'=>'true']+$approved,$items);check($event['templateName']===M::REVIEW_TEMPLATE);
[$event,$values]=$ask($v3,$items,"Pack\n separately");
check($event['templateName']==='om_tiffin_modification_review_v3'&&$event['languageCode']==='en_GB'&&$event['actions']===['APPROVE','REJECT']);
check(array_column(array_slice($event['components'],1),'index')===['0','1']&&str_starts_with($event['components'][1]['parameters'][0]['payload'],'APPROVE:')&&str_starts_with($event['components'][2]['parameters'][0]['payload'],'REJECT:'));
check(array_slice($values,2,3)===['Example','T-TEST','Both']&&array_slice($values,6)===['Lunch','Extra Tiffin','Extra Lunch Tiffin: 2 tiffin x INR 100.00 = INR 200.00','1) Roti: 3 piece x INR 8.00 = INR 24.00 | 2) Curd: 1 bowl x INR 20.50 = INR 20.50','244.50','Pack separately']);
check($ask($v3,[[$roti,1]],'','Dinner')[1][4]==='Dinner');
$none=$ask($v3,[])[1];check(array_slice($none,7)===['Skip Tiffin','None','None','0.00','None']);
// Long content never breaks the limit or shows a partial amount.
$many=[];for($i=0;$i<9;$i++)$many[]=[$menu('Long product name number '.$i.' with details',99.99,$i%2?'tiffin':'extra','piece'),9];
$long=$ask($v3,$many,str_repeat('Long note ',90),'Both',str_repeat('Name ',30))[1];
$render=fn(array $v)=>preg_replace_callback('/\{\{(\d+)\}\}/',fn($m)=>$v[$m[1]-1],M::REVIEW_BODY_V3);
check(count($long)===12&&mb_strlen($render($long))<=1024&&str_contains($long[8],'4 lines, see')&&$long[10]==='8099.55');
$worst=$long;$worst[8]=$worst[9]=str_repeat('x',160);check(mb_strlen($render($worst))<=1024);
foreach($long as $v)check($v!==''&&!preg_match('/[\r\n\t]| {4}/',$v));
// The file submitted to Meta matches the code.
$def=json_decode(file_get_contents(dirname(__DIR__,2).'/deployment/meta-modification-review-v3.json'),true);
check($def['name']===M::REVIEW_TEMPLATE_V3&&$def['category']==='UTILITY'&&$def['components'][0]['text']===M::REVIEW_BODY_V3&&count($def['components'][0]['example']['body_text'][0])===12&&array_column($def['components'][1]['buttons'],'text')===['Approve','Reject']);
echo "PASS modification review template: working template kept until v3 is enabled, plan, items, rates, total, buttons and length limit. Mock queue only.\n";
