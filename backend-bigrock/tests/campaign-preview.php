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

$dir=sys_get_temp_dir().'/campaign-'.bin2hex(random_bytes(12));
mkdir($dir,0700);putenv('OMTIFFIN_UPLOADS='.$dir);
try {
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $header=['type'=>'HEADER','format'=>'IMAGE'];
    $poster=['name'=>'om_tiffin_seasonal_poster','components'=>[$header,$approved['components'][0]]]+$approved;
    $image=['template'=>$poster['name'],'media'=>base64_encode($png)]+$draft;
    $definition=$poster;
    $mediaService=new OMT\Announcements($store,str_repeat('s',40),function()use(&$definition){return $definition;});
    $ticket=$mediaService->campaign($image,'fixture',false)[1]['data']['confirmation'];
    $confirm=$image+['confirmation'=>$ticket,'confirmed'=>true];
    foreach (['PENDING','REJECTED','PAUSED','DISABLED'] as $value) {
        $definition['status']=$value;
        denied(fn()=>$mediaService->campaign($confirm,'fixture',true),409);
    }
    $definition=$poster;
    denied(fn()=>$mediaService->campaign(['media'=>base64_encode('fake')]+$confirm,'fixture',true),400);
    denied(fn()=>$mediaService->campaign(['media'=>base64_encode(str_repeat('a',5242881))]+$confirm,'fixture',true),400);
    denied(fn()=>$mediaService->campaign(['media'=>base64_encode(substr_replace($png,'x',45,1))]+$confirm,'fixture',true),409);
    denied(fn()=>$mediaService->campaign(['confirmed'=>false]+$confirm,'fixture',true),400);
    check(count(scandir($dir))===2&&count($store->events)===2,'No publishing before verified confirmation');
    $sent=$mediaService->campaign($confirm,'fixture',true);
    check($sent===$mediaService->campaign($confirm,'fixture',true)&&count($store->events)===4,'One event per eligible customer');
    $item=end($store->events);
    check($item['campaignMedia']==='IMAGE'&&$item['mediaMime']==='image/png'&&file_get_contents($item['attachment']['path'])===$png&&count(scandir($dir))===3,'Private content-addressed media');
    denied(fn()=>OMT\Announcements::mediaInfo($png,'VIDEO'),400);
    denied(fn()=>OMT\Announcements::mediaInfo("%PDF-1.7\n/JavaScript\nstartxref\n%%EOF",'DOCUMENT'),400);
    echo "PASS private campaign storage, header validation, approval, confirmation, changed file and idempotency.\n";
} finally {
    foreach(glob($dir.'/*') as $file)unlink($file);
    rmdir($dir);putenv('OMTIFFIN_UPLOADS');
}
