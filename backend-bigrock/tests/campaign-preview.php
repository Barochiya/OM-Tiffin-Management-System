<?php
declare(strict_types=1);
require __DIR__.'/announcements.php';

$store=new AnnouncementStore();
$service=new OMT\Announcements($store);
foreach(['Lunch','Dinner','Both','Lunch','Dinner','Both','Lunch','Dinner','Lunch'] as $i=>$meal){
    $store->put('tiffins',['_id'=>'c'.$i,'customerName'=>'Fixture '.$i,'phone'=>'900000000'.min(7,$i),
        'status'=>$i===6?'Inactive':'Active','mealType'=>$meal,'marketingConsent'=>$i!==3,
        'whatsappConsent'=>$i!==4,'whatsappOptOut'=>$i===5]);
}
$before=$store->data;
foreach(['lunch'=>['c0','c2'],'dinner'=>['c1','c2'],'active'=>['c0','c1','c2'],'custom'=>['c2']] as $group=>$expected){
    $result=$service->campaignAudience(['audience'=>$group,'selectedIds'=>['c2','c2','c4','unknown']])[1]['data'];
    check(array_column($result['preview'],'id')===$expected && $result['count']===count($expected),'Consent, meals and duplicates');
    check(!str_contains(json_encode($result),'900000000'),'No complete phone numbers');
}
denied(fn()=>$service->campaignAudience(['audience'=>'pending']),400);
$body=['type'=>'BODY','text'=>'New menu {{1}}'];
$template=['name'=>'sample','language'=>'en_GB','status'=>'APPROVED','category'=>'MARKETING','components'=>[$body]];
foreach(['IMAGE','DOCUMENT','VIDEO'] as $format){
    $valid=['components'=>[['type'=>'HEADER','format'=>$format],$body]]+$template;
    $result=OMT\Announcements::campaignOptions([$valid,['status'=>'PENDING']+$valid,['category'=>'UTILITY']+$valid,
        ['components'=>[['type'=>'BODY','text'=>'{{2}}']]]+$valid,['parameter_format'=>'NAMED']+$valid]);
    check(count($result)===1&&$result[0]['header']===$format&&$result[0]['variables']===1,'Approved templates only');
}
check($store->data===$before&&!$store->events,'No writes or sends');
echo "PASS campaign preview, meal audience, consent, duplicate exclusion, masking and template shapes. No provider calls.\n";

$approved=['name'=>'om_tiffin_general_announcement','components'=>[['type'=>'BODY','text'=>'Hello {{1}}, offer {{2}}']]]+$template;
$sender=new OMT\Announcements($store,str_repeat('x',40),fn($key)=>$approved);
$draft=['audience'=>'lunch','name'=>'Sample','values'=>['sweet'],'template'=>$approved['name'],'when'=>'2099-10-10T00:00'];
$proof=$sender->campaign($draft,'fixture',false)[1]['data'];
check(count($proof['recipients'])===2&&$proof['message']==='Hello Fixture 0, offer sweet','Exact personalized preview');
$request=$draft+['confirmation'=>$proof['confirmation'],'confirmed'=>true];
denied(fn()=>$sender->campaign(['confirmed'=>false]+$request,'fixture',true),400);
denied(fn()=>$sender->campaign(['when'=>'2020-10-10T00:00']+$request,'fixture',true),400);
denied(fn()=>$sender->campaign(['values'=>['changed']]+$request,'fixture',true),409);
denied(fn()=>$sender->campaign($request,'another',true),409);
$store->data['tiffins']['c0']['whatsappOptOut']=true;
denied(fn()=>$sender->campaign($request,'fixture',true),409);
$store->data['tiffins']['c0']['whatsappOptOut']=false;
check(!$store->events,'No queue on changed previews');
$queued=$sender->campaign($request,'fixture',true);
check($queued[1]['data']['queued']===2 && $sender->campaign($request,'fixture',true)===$queued && count($store->events)===2,'No duplicate campaign');
foreach ($store->events as $event) check(gmdate('Y-m-d H:i',$event['campaignDue'])==='2099-10-09 18:30','IST to UTC');
echo "PASS signed campaign confirmation, changed audience, consent, replay, scheduled UTC payload. Mock queue only.\n";
