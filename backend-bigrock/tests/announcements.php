<?php
declare(strict_types=1);
require dirname(__DIR__).'/router.php';

final class AnnouncementStore extends OMT\Store {
    public function prepareCollections(array $names):void{}
    public array $data = [], $events = [], $operations = [];
    public function __construct() {}
    public function all(string $c):array { return array_values($this->data[$c]??[]); }
    public function get(string $c,string $id):?array { return $this->data[$c][$id]??null; }
    public function put(string $c,array $d,bool $insert=false):array {
        $d['_id']??=bin2hex(random_bytes(12));
        $d['createdAt']??='2026-12-10';
        return $this->data[$c][$d['_id']]=$d;
    }
    public function operation(string $key,string $hash,callable $callback):array {
        if (isset($this->operations[$key])) {
            [$saved, $result] = $this->operations[$key];
            if ($saved !== $hash) throw new OMT\HttpError(409,'Different operation');
            return $result;
        }
        $result = $this->transaction($callback);
        $this->operations[$key] = [$hash, $result];
        return $result;
    }
    public function transaction(callable $f):mixed {
        $old=[$this->data,$this->events];
        try { return $f($this); } catch(Throwable $e) { [$this->data,$this->events]=$old; throw $e; }
    }
    public function queue(string $eventKey,array $payload):void { $this->events[$eventKey]=$payload; }
}
function check(bool $valid,string $message):void {
    if (!$valid) throw new RuntimeException($message);
}
function denied(callable $call,int $status):void {
    try { $call(); } catch (OMT\HttpError $e) { check($e->status===$status,'Unexpected rejection'); return; }
    throw new RuntimeException('Expected rejection');
}
$s=new AnnouncementStore();
$lookup=static function(string $name):array {
    $n=match($name){'om_tiffin_holiday_notice','om_tiffin_todays_menu'=>4,'om_tiffin_delivery_delay'=>3,default=>2};
    return ['name'=>$name,'id'=>'4577724432500720','category'=>'UTILITY','status'=>'APPROVED','language'=>'en_GB','components'=>[
        ['type'=>'BODY','text'=>implode(' ',array_map(fn($i)=>'{{'.$i.'}}',range(1,$n)))],['type'=>'FOOTER','text'=>'OM']]];
};
$a=new OMT\Announcements($s,str_repeat('s',64),$lookup);
$create=fn($name,$meal,$phone,$status='Active',$extra=[])=>$s->put('tiffins',[
    'customerName'=>$name,'mealType'=>$meal,'phone'=>$phone,'status'=>$status,...$extra],true);
$lunch=$create('Lunch','Lunch','9000000011');
$dinner=$create('Dinner','Dinner','9000000022','Inactive');
$both=$create('Both','Both','+91 9000000011');
$missing=$create('Missing','Lunch','');
$optOut=$create('Opted out','Dinner','9000000033','Active',['whatsappOptOut'=>true]);
$eligible = fn($audience) => $a->audienceCounts($audience)[1]['data']['eligibleRecipients'];
foreach (['all'=>2,'active'=>1,'lunch'=>1,'dinner'=>1,'both'=>1] as $audience=>$expected) {
    check($eligible($audience)===$expected,'Wrong recipient count for '.$audience);
}
$zero = new OMT\Announcements(new AnnouncementStore(),str_repeat('s',64));
denied(fn()=>$zero->preview(['audience'=>'all','templateType'=>'service','message'=>'Synthetic'],'admin'),409);
$counts=$a->audienceCounts('all')[1]['data'];
check($counts['duplicateNumbers']===1 && $counts['invalidNumbers']===1 && $counts['optedOut']===1,'Exclusions must reconcile');
$draft=['audience'=>'lunch','templateType'=>'holiday','holidayDate'=>'2026-12-20','reason'=>'Synthetic holiday','resumeDate'=>'2026-12-21'];
$preview=$a->preview($draft,'admin')[1]['data'];
check($preview['counts']['selectedCustomers']===3 && str_ends_with($preview['recipientPreview'][0]['number'],'0011'),'Preview must match the audience and mask numbers');
$request=$draft+['confirmation'=>$preview['confirmation']];
denied(fn()=>$a->sendConfirmed($request,'different-admin'),409);
denied(fn()=>$a->sendConfirmed([...$request,'audience'=>'both'],'admin'),409);
$s->put('tiffins',[...$both,'phone'=>'9000000044']);
denied(fn()=>$a->sendConfirmed($request,'admin'),409);
check(count($s->events)===0,'Stale preview must leave no outbox entries');
$s->put('tiffins',$both);
check($a->sendConfirmed($request,'admin')[1]['data']['queued']===1,'Exactly one shared-number message should queue');
check($a->sendConfirmed($request,'admin')[1]['data']['queued']===1 && count($s->events)===1,'Preview replay queued a duplicate');
$event=array_values($s->events)[0];
check($event['templateName']==='om_tiffin_holiday_notice','Existing holiday template must be used');
$delivery=$s->get('announcementdeliveries',$event['documentId']);
check(count($delivery['customerIds'])===2 && $delivery['audience']==='lunch' && $delivery['initiatedBy']==='admin','Audit must retain both customer IDs');
$s->put('announcementdeliveries',[...$delivery,'status'=>'delivered']);
$read=new OMT\ReadModels($s);
check(count($read->announcements($lunch['_id'])[1]['data'])===1 && count($read->announcements($both['_id'])[1]['data'])===1,
    'Shared-number customers in the audience should see the delivered announcement');
check(count($read->announcements($dinner['_id'])[1]['data'])===0,'Out-of-audience customer saw the announcement');
$templates=['service'=>'om_tiffin_service_update','festival'=>'om_tiffin_festival_wishes','delay'=>'om_tiffin_delivery_delay','menu'=>'om_tiffin_todays_menu'];
foreach ($templates as $type=>$template) {
    $body=['audience'=>'both','templateType'=>$type,'title'=>'Synthetic','message'=>"A\nB",'festivalName'=>'Synthetic','delayReason'=>'Synthetic',
        'expectedTime'=>'Soon','breakfast'=>'A','lunch'=>'B','dinner'=>'C'];
    $token=$a->preview($body,'admin')[1]['data']['confirmation'];
    $a->sendConfirmed($body+['confirmation'=>$token],'admin');
    $events=array_values($s->events);
    check($events[count($events)-1]['templateName']===$template,'Wrong template for '.$type);
}
$s->put('bills',['customer'=>$lunch['_id'],'pendingAmount'=>80,'createdAt'=>'2026-12-10'],true);
check($a->reminders()[1]['data']['queued']===1,'Existing payment reminder behavior must work');
echo "PASS announcement audiences, masked previews, stale confirmation, duplicate protection, portal visibility and existing templates. Synthetic only.\n";

foreach (['Short','0',str_repeat("ગુજરાતી नमस्ते 👨‍👩‍👧‍👦 Hello *menu* https://example.org/today.\n",100),str_repeat('हिन्दी ',110),str_repeat("large paragraph. ",290)] as $text) {
    $body=['templateType'=>'service','audience'=>'active','message'=>$text];
    $view=$a->preview($body,'admin')[1]['data'];
    $start=count($s->events);
    $req=$body+['confirmation'=>$view['confirmation']];
    $a->sendConfirmed($req,'admin');
    $a->sendConfirmed($req,'admin');
    $events=array_slice(array_values($s->events),$start);
    check(count($events)===count($view['parts']),'part count');
    $rows=[];
    foreach ($events as $index=>$event) {
        $row=$s->get('announcementdeliveries',$event['documentId']);
        check($row['previousPart']===($rows[$index-1]['_id']??null),'sequential dependency');
        $rows[]=$row;
        $sent=$event['components'][0]['parameters'][1]['text'];
        check($sent===$view['parts'][$index]&&OMT\AnnouncementParts::length($sent)<=1024&&preg_match('//u',$sent),'invalid parameter');
    }
    check($rows[0]['message']===$text,'lossless original');
    check(preg_replace('/\s/u','',implode('',$view['parts']))===preg_replace('/\s/u','',$text),'split lost text');
    if (strlen($text)>3000) check(count($rows)>1,'missing split');
    $rows[0]['status']='failed';
    $summary=OMT\AnnouncementParts::consolidate($rows);
    check(count($summary)===1&&$summary[0]['status']==='failed','bad aggregate');
}
denied(fn()=>(new OMT\Announcements($s,str_repeat('x',64)))->preview($body,'admin'),503);
echo "PASS long Unicode, English, Gujarati, Hindi, emoji, links, parts, failed aggregation and approval guard.\n";
