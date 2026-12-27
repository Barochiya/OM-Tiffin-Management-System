<?php
declare(strict_types=1);
require dirname(__DIR__).'/router.php';
use OMT\{ReviewSnapshot as Snapshot, Catalog, HttpError};

class SnapshotStore extends OMT\Store {
    public array $rows=[], $reads=[];
    public function __construct(){}
    public function all(string $collection):array {
        $this->reads[]=$collection;
        return array_values($this->rows[$collection]??[]);
    }
    public function get(string $c,string $id):?array{return $this->rows[$c][$id]??null;}
    public function transaction(callable $fn):mixed{return $fn();}
    public function put(string $c,array $d,bool $insert=false):array {
        $d['_id']??=bin2hex(random_bytes(12));
        $d['createdAt']??=gmdate('c');
        return $this->rows[$c][$d['_id']]=$d;
    }
}
function expect(bool $ok):void{if(!$ok)throw new RuntimeException('Failed line '.debug_backtrace()[0]['line']);}
function blocked(callable $fn,int $code):void {
    try {$fn();} catch(HttpError $e){expect($e->status===$code);return;}
    throw new RuntimeException('Expected refusal');
}
$a=str_repeat('a',24);$b=str_repeat('b',24);
$source=[
    ['date'=>'2023-03-16','customer'=>$a,'lunchQty'=>97,'extraItems'=>[['description'=>'sweet','amount'=>5]]],
    ['date'=>'2025-07-01','customer'=>$a,'dinnerQty'=>3],
];
function counts(array $rows):array{return Snapshot::aggregate($rows,'2026-12-27');}
expect(array_sum(counts($source)[$a])===100);
$source[]=['date'=>'2026-01-02','customer'=>$a,'lunchQty'=>1];
expect(array_sum(counts($source)[$a])===101);
$source[]=['date'=>'2026-01-03','customer'=>$a,'dinnerQty'=>1];
expect(array_sum(counts($source)[$a])===102);
expect(counts([...$source,$source[3]])===counts($source));
array_pop($source);
expect(array_sum(counts($source)[$a])===101);
$source[1]['dinnerQty']=2;
expect(array_sum(counts($source)[$a])===100);
foreach(['cancelled','reversed','skipped','invalid'] as $status){
    $source[1]['status']=$status;
    expect(array_sum(counts($source)[$a])===98);
}
unset($source[1]['status']);
$source[1]['customer']=$b;
expect(counts($source)===[$a=>['lunch'=>98],$b=>['dinner'=>2]]);
expect(Snapshot::day(strtotime('2026-12-26 18:29:59 UTC'))==='2026-12-26');
expect(Snapshot::day(strtotime('2026-12-26 18:30:00 UTC'))==='2026-12-27');
$file=sys_get_temp_dir().DIRECTORY_SEPARATOR.'review-'.bin2hex(random_bytes(8));
$now=time();
try {
    $old=$now-172800;
    expect(Snapshot::publish($file,fn()=>[$old,counts($source)],$old)==='published');
    $before=file_get_contents($file);
    $lock=fopen($file.'.lock','c');flock($lock,LOCK_EX);
    try { Snapshot::publish($file,fn()=>[$now,counts($source)],$now);expect(false); }
    catch(RuntimeException $e){expect($e->getMessage()==='Busy');}
    fclose($lock);
    foreach([fn()=>[$now,[]],fn()=>[$now,[$a=>['lunch'=>-1]]],fn()=>throw new RuntimeException()] as $failed){
        $caught=false;
        try{Snapshot::publish($file,$failed,$now);}catch(RuntimeException){$caught=true;}
        expect($caught && file_get_contents($file)===$before);
    }
    expect(Snapshot::publish($file,fn()=>[$now,counts($source)],$now)==='published');
    expect(Snapshot::publish($file,fn()=>throw new RuntimeException(),$now)==='already published');
    $snapshot=Snapshot::read($file);
    expect($snapshot['counts']===counts($source));
} finally {foreach([$file,$file.'.lock'] as $path)if(is_file($path))unlink($path);}
echo "PASS multi-year quantities, extras, 100/101/102/101, correction, reassign, duplicates, reversal, IST, lock, failed publication and recovery\n";
$s=new SnapshotStore();
$s->put('tiffins',['_id'=>$a,'customerName'=>'Renamed']);
$s->put('tiffins',['_id'=>$b,'customerName'=>'Renamed']);
$s->put('websiteorders',['customer'=>$a,'quantity'=>900,'status'=>'Delivered']);
$s->put('websitereviews',['customerName'=>'Renamed','rating'=>2,'reviewText'=>'Legacy','status'=>'Approved']);
$c=(new Catalog($s))->withSnapshot($snapshot);
$body=['meal'=>'lunch','rating'=>4,'customerName'=>'Example','reviewText'=>'Lunch','shareTotal'=>false,'customer'=>$b];
blocked(fn()=>$c->customerReview($a,[...$body,'meal'=>'dinner']),403);
blocked(fn()=>$c->customerReview($a,[...$body,'rating'=>6]),400);
blocked(fn()=>$c->customerReview($a,[...$body,'reviewText'=>[]]),400);
$c->customerReview($a,$body);
blocked(fn()=>$c->customerReview($a,$body),409);
$id=$c->ownReviews($a)[1]['data']['reviews'][0]['_id'];
expect(!$c->ownReviews($b)[1]['data']['reviews']);
blocked(fn()=>$c->customerReview($b,['reviewId'=>$id,'shareTotal'=>true]),404);
blocked(fn()=>$c->moderate($id,['rating'=>1],'admin'),400);
blocked(fn()=>$c->moderate($id,['status'=>'Approved','updatedAt'=>'outdated'],'admin'),409);
expect($c->reviews(true)[1]['summary']['total']===1);
$c->moderate($id,['status'=>'Approved','reply'=>'Thanks'],'admin');
$view=fn()=>$c->reviews(true,['sort'=>'highest'])[1];
expect(!isset($view()['data'][0]['total']));
$c->customerReview($a,['reviewId'=>$id,'shareTotal'=>true]);
$s->reads=[];
$v=$view();
expect($s->reads===['websitereviews'] && !str_contains(json_encode($v),$a));
expect($v['summary']['total']===2 && $v['summary']['average']==3 && $v['summary']['verified']===1
    && $v['summary']['products']===['lunch'=>1] && $v['summary']['distribution'][4]===1);
expect($v['data'][0]['total']===98 && !$v['data'][1]['verified'] && $v['data'][0]['reply']==='Thanks');
expect($c->reviews(true,['rating'=>'4','meal'=>'lunch'])[1]['summary']['total']===1);
$c->customerReview($a,['reviewId'=>$id,'shareTotal'=>false]);
expect(!isset($view()['data'][0]['total']));
$c->moderate($id,['status'=>'Hidden'],'admin');
expect($view()['summary']['total']===1);
$c->customerReview($a,[...$body,'reviewId'=>$id,'reviewText'=>'Edited']);
$doc=$s->get('websitereviews',$id);
expect($doc['status']==='Pending' && $doc['history'][2]['previous']['reviewText']==='Lunch');
$settings=['JWT_SECRET'=>'synthetic-admin-secret','CUSTOMER_JWT_SECRET'=>'synthetic-customer-secret','migration'=>['writesEnabled'=>true]];
$router=new OMT\Router($s,$settings);
$s->put('customeraccounts',['_id'=>$b,'customer'=>$a,'loginEnabled'=>true]);
$token=OMT\signToken(['type'=>'customer','id'=>$b],$settings['CUSTOMER_JWT_SECRET'],300);
blocked(fn()=>$router->dispatch('GET','/customer-portal/reviews'),401);
blocked(fn()=>$router->dispatch('GET','/website-reviews',[],[],$token),401);
expect($router->dispatch('GET','/customer-portal/reviews',['customer'=>$b],[],$token)[1]['data']['reviews'][0]['_id']===$id);
echo "PASS linked identity, legacy preservation, order exclusion, ownership, rating, moderation, audit, projection, consent, single review read\n";

for($i=0;$i<15;$i++)$s->put('websitereviews',['customerName'=>'Demo','status'=>'Approved','rating'=>5,'reviewText'=>'Test']);
$first=$c->reviews(true,['sort'=>'highest'])[1];
$second=$c->reviews(true,['sort'=>'highest','page'=>'2'])[1];
expect(count($first['data'])===12 && count($second['data'])===4 && $first['summary']===$second['summary']);
expect(!array_intersect(array_column($first['data'],'_id'),array_column($second['data'],'_id')));
expect($second['data'][3]['rating']===2);
echo "PASS stable pagination, scope, highest sorting and legacy visibility\n";
