<?php
declare(strict_types=1);
namespace OMT;

// Configuration revisions and immutable per-order allocations share Store's business write lock.
final class WebsiteOffers {
    private const ID='000000000000000000000001';
    private const POLICY=['wallet'=>false,'cashback'=>false,'coupons'=>false,'combine'=>false,'special'=>false,
        'rate'=>5,'specialRate'=>10,'days'=>10,'specialDays'=>5,'limit'=>20,'minimum'=>0,'cap'=>0,'customers'=>'','group'=>'All','categories'=>''];
    private const COUPON=['name'=>'','code'=>'','type'=>'fixed','value'=>0,'minimum'=>0,'cap'=>0,'start'=>'','end'=>'',
        'uses'=>0,'perCustomer'=>1,'customers'=>'','group'=>'All','categories'=>'','items'=>'','meal'=>'Any','first'=>false,'combine'=>false,'active'=>false];
    public function __construct(private Store $store,private ?\DateTimeImmutable $clock=null){}
    private function now():\DateTimeImmutable {
        return ($this->clock??new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Asia/Kolkata'));
    }
    private function config():array {
        return $this->store->get('weboffers',self::ID)??['_id'=>self::ID,'revision'=>0,'policy'=>self::POLICY,'coupons'=>[]];
    }
    public function enabled():bool {
        return $this->config()['policy']['wallet'];
    }
    private static function need(bool $ok,string $reason):void {
        if (!$ok) throw new HttpError(409,$reason);
    }
    public function admin():array {
        $adjustments=[];
        foreach($this->store->all('webrewardledger') as $e)if($e['type']==='Adjustment')
            $adjustments[]=only($e,['actor','member','amount','reason','date']);
        $changes=[];
        foreach($this->store->all('webofferaudit') as $event){
            if(!isset($event['walletChange']))continue;
            $changes[]=$event['walletChange']+['actor'=>$event['actor'],'revision'=>$event['snapshot']['revision']];
        }
        return success($this->config()+['walletHistory'=>sorted($changes,['revision'=>-1]),'draft'=>self::COUPON,'adjustments'=>sorted($adjustments,['date'=>-1])]);
    }
    private function fields(array $input,array $defaults):array {
        $out=[];
        foreach ($defaults as $k=>$default) {
            $v=$input[$k]??$default;
            self::need(gettype($v)===gettype($default),'Check '.$k);
            if ($k==='group') self::need(in_array($v,['All','Active subscribers','Returning buyers'],true),'Check customer group.');
            if (is_string($v)) {
                $v=trim($v);
                self::need(strlen($v)<=1000,'Shorten '.$k);
            }
            if (is_int($v)) self::need($v>=0&&$v<=100000000,'Check '.$k);
            $out[$k]=$v;
        }
        return $out;
    }
    public function manage(array $b,string $actor):array {
        return $this->store->transaction(function()use($b,$actor){
            $c=$this->config();
            self::need(($b['revision']??null)===$c['revision'],'Reload offers before editing.');
            $action=$b['action']??'';
            $was=$c['policy']['wallet'];
            if ($action==='wallet') {
                self::need(is_bool($b['enabled']??null)&&$b['enabled']!==$was,'Reload the current rewards setting.');
                $c['policy']['wallet']=$c['policy']['cashback']=$b['enabled'];
            } elseif ($action==='policy') {
                $v=$this->fields($b['policy']??[],self::POLICY);
                foreach (['rate','specialRate','limit'] as $key) self::need($v[$key]<=100,'Use 0 to 100 percent.');
                foreach (['days','specialDays'] as $key) self::need($v[$key]>=1&&$v[$key]<=3650,'Use 1 to 3650 days.');
                $c['policy']=$v;
            } else {
                $id=$b['id']??bin2hex(random_bytes(12));
                $rows=array_column($c['coupons'],null,'id');
                $old=$rows[$id]??null;
                self::need((!isset($b['id'])||$old)&&empty($old['archived']),'Unknown or archived offer.');
                if ($action==='save') {
                    $v=$this->fields($b['coupon']??[],self::COUPON);
                    $v['code']=strtoupper($v['code']?:bin2hex(random_bytes(6)));
                    self::need($v['name']!==''&&preg_match('/^[A-Z0-9_-]{3,32}$/D',$v['code'])===1,'Check name and code.');
                    foreach ($rows as $key=>$other) self::need($key===$id||$other['code']!==$v['code'],'Code already used.');
                    self::need(in_array($v['type'],['fixed','percent','delivery'],true)&&in_array($v['meal'],['Any','Lunch','Dinner'],true)
                        &&($v['type']==='delivery'||$v['value']>0)&&($v['type']!=='percent'||$v['value']<=100),'Check discount and meal.');
                    foreach (['start','end'] as $k) {
                        $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$v[$k],$this->now()->getTimezone());
                        self::need($d&&$d->format('Y-m-d\TH:i')===$v[$k],'Enter valid dates in IST.');
                    }
                    self::need($v['start']<$v['end'],'Expiry must follow start.');
                    $rows[$id]=$v+['id'=>$id,'published'=>!empty($old['published'])||$v['active']];
                } elseif ($action==='archive'&&$old) {
                    $rows[$id]['archived']=true;
                    $rows[$id]['active']=false;
                } elseif ($action==='delete'&&$old&&!$old['published']) {
                    foreach ($this->store->all('websiteorders') as $order)
                        self::need(($order['quote']['promotion']['coupon']??'')!==$id,'Archive used offers.');
                    unset($rows[$id]);
                } else throw new HttpError(409,'Only unused drafts may be deleted.');
                $c['coupons']=array_values($rows);
            }
            $this->store->prepareCollections(['weboffers','webofferaudit']);
            $c['revision']++;
            $audit=['actor'=>$actor,'action'=>$action,'snapshot'=>$c];
            if($was!==$c['policy']['wallet']){
                $audit['walletChange']=['enabled'=>$c['policy']['wallet'],'at'=>$this->now()->format(DATE_ATOM)];
            }
            $this->store->put('webofferaudit',$audit,true);
            $this->store->put('weboffers',$c,$c['revision']===1);
            return $this->admin();
        });
    }
    private static function permits(string $list,string $key):bool {
        return $list===''||in_array($key,array_map('trim',explode(',',$list)),true);
    }
    private function group(array $rule,string $member):bool {
        return match($rule['group']??'All'){
            'All'=>true,
            'Active subscribers'=>($this->store->get('tiffins',$member)['status']??'')==='Active',
            'Returning buyers'=>(bool)$this->store->first('websiteorders',fn($o)=>($o['member']??'')===$member&&empty($o['ownerTest'])
                &&($o['orderStatus']??'')==='Delivered'&&isset($o['capture'])&&($o['refundedPaise']??0)<$o['capture']['amount']),
            default=>false
        };
    }
    private function current(array $v,string $member):bool {
        $now=$this->now()->format('Y-m-d\TH:i');
        return $v['active']&&$v['start']<=$now&&$now<$v['end']&&self::permits($v['customers'],$member)&&$this->group($v,$member);
    }
    private function held(array $o):bool {
        return ($o['orderStatus']??'')==='Pending'&&($o['paymentStatus']??'')==='Pending'&&$o['expires']>$this->now()->getTimestamp();
    }
    private function eligible(array $q,array $rule):int {
        $sum=0;
        foreach ($q['items'] as $line) {
            $m=$this->store->get('websitemenus',$line['id']);
            if (self::permits($rule['items']??'',$line['id'])&&self::permits($rule['categories'],$m['category']??'')) $sum+=$line['linePaise'];
        }
        return $sum;
    }
    public function preview(string $member,array $b):array {
        $items=[];$meal=null;$subtotal=0;
        foreach ($b['items']??[] as $r) {
            $m=$this->store->get('websitemenus',$r['menuItemId']??'');
            $meal??=$r['mealType']??'';
            self::need($m&&empty($m['archivedAt'])&&($m['active']??true)&&!empty($m['isAvailable'])&&
                $meal===($r['mealType']??'')&&in_array($meal,['Lunch','Dinner'],true)&&is_int($r['quantity']??null)
                &&$r['quantity']>0&&$r['quantity']<=10000,'Check menu items.');
            $amount=Wallet::paise($m['price'])*$r['quantity'];
            $items[]=['id'=>$m['_id'],'linePaise'=>$amount];
            $subtotal+=$amount;
        }
        self::need($subtotal>0&&$subtotal<=100000000,'Check cart.');
        $fee=0;
        if (!empty($b['area'])) {
            $config=$this->store->get('websiteorderconfig',self::ID);
            $a=array_column($config['areas'],null,'id')[$b['area']]??null;
            self::need($a&&($a['active']??true)&&empty($a['archived']),'Check delivery area.');
            $fee=$a['freeAbovePaise']!==null&&$subtotal>=$a['freeAbovePaise']?0:$a['feePaise'];
        }
        $q=$this->price(['items'=>$items,'meal'=>$meal,'subtotalPaise'=>$subtotal,'totalPaise'=>$subtotal+$fee,'feePaise'=>$fee],
            ['_member'=>$member,'coupon'=>$b['coupon']??'','redeem'=>$b['redeem']??false],null);
        unset($q['promotion']['lots']);
        return success($q);
    }
    public function price(array $q,array $b,?array $pending):array {
        $member=$b['_member']??'';
        $code=strtoupper(trim((string)($b['coupon']??'')));
        $redeem=($b['redeem']??false)===true;
        self::need($member!==''||($code===''&&!$redeem),'Sign in to use offers.');
        if ($pending) {
            $prior=$pending['quote']['promotion']??[];
            self::need(($prior['code']??'')===$code&&($prior['requested']??false)===$redeem&&($pending['member']??'')===$member
                &&!(!empty($prior)&&!$this->held($pending)),'Check the existing payment or wait for expiry.');
            if ($prior) {
                self::need((empty($prior['redeemed'])&&empty($prior['earn']))||$this->enabled(),
                    'Rewards are off. Wait for this reservation to expire before starting a new checkout.');
                self::need($q['subtotalPaise']===$pending['quote']['subtotalPaise']&&$q['feePaise']===$pending['quote']['feePaise'],'Reservation changed.');
                $q['promotion']=$prior;
                $q['totalPaise']=$pending['quote']['totalPaise'];
            }
            return $q;
        }
        if (!$member)return $q;
        $c=$this->config();
        $p=$c['policy'];
        $discount=$redeemed=$earn=0;
        $v=null;$lots=[];
        if ($code!=='') {
            $v=array_column($c['coupons'],null,'code')[$code]??null;
            self::need($p['coupons']&&$v&&$this->current($v,$member),'Coupon invalid, expired or unavailable to this account.');
            self::need(in_array($v['meal'],['Any',$q['meal']],true),'Coupon requires '.$v['meal'].'.');
            self::need($q['subtotalPaise']>=$v['minimum'],'Minimum food subtotal INR '.number_format($v['minimum']/100,2));
            $total=$mine=0;
            $phone=substr((string)$this->store->get('tiffins',$member)['phone'],-10);
            foreach ($this->store->all('websiteorders') as $o) {
                if (!empty($o['ownerTest'])||($o['channel']??'')!=='web-prepaid'||($o['orderStatus']??'')==='Cancelled'||(!isset($o['capture'])&&!$this->held($o)))continue;
                $same=($o['member']??'')===$member||substr((string)($o['mobileNumber']??''),-10)===$phone;
                self::need(!$v['first']||!$same,'First website order only.');
                if (($o['quote']['promotion']['coupon']??'')===$v['id']) {$total++;if($same)$mine++;}
            }
            self::need((!$v['uses']||$total<$v['uses'])&&(!$v['perCustomer']||$mine<$v['perCustomer']),'Coupon usage limit reached.');
            $base=$this->eligible($q,$v);
            self::need($base>0,'No eligible items.');
            $discount=min($v['cap']?:PHP_INT_MAX,match($v['type']){
                'delivery'=>$q['feePaise'],'percent'=>intdiv($base*$v['value']+50,100),default=>min($base,$v['value'])});
            self::need($discount>0,$v['type']==='delivery'?'Select an area with a delivery charge.':'No further discount applies.');
        }
        $eligible=$p['wallet']&&$this->group($p,$member)&&self::permits($p['customers'],$member)&&$q['subtotalPaise']>=$p['minimum'];
        $food=$eligible?max(0,$this->eligible($q,$p)-(($v['type']??'')==='delivery'?0:$discount)):0;
        if ($redeem) {
            self::need($food>0&&(!$v||($p['combine']&&$v['combine'])),'Rewards not eligible for this order.');
            $balance=$this->wallet($member,true);
            $redeemed=min($balance['available'],intdiv($food*$p['limit'],100),$q['totalPaise']-$discount-100);
            self::need($redeemed>0,'No redeemable balance.');
            $left=$redeemed;
            foreach ($balance['lots'] as $key=>$lot) {
                $use=min($left,$lot['remaining']);
                if ($use>0) $lots[$key]=$use;
                $left-=$use;
            }
        }
        $days=$p['special']?$p['specialDays']:$p['days'];
        $rate=$p['special']?$p['specialRate']:$p['rate'];
        if ($p['cashback']) $earn=min($p['cap']?:PHP_INT_MAX,intdiv(($food-$redeemed)*$rate+50,100));
        if (!$v&&!$earn&&!$redeemed)return $q;
        $q['totalPaise']-=$discount+$redeemed;
        self::need($q['totalPaise']>=100,'Leave at least INR 1 payable.');
        $q['promotion']=compact('code','discount','redeemed','lots','earn','days','rate')+
            ['coupon'=>$v['id']??null,'revision'=>$c['revision'],'requested'=>$redeem];
        return $q;
    }

    public function adjust(array $b,string $actor):array {
        return $this->store->transaction(function()use($b,$actor){
            $id=$b['member']??'';
            $amount=$b['amount']??0;
            self::need(is_string($id)&&preg_match('/^[a-f0-9]{24}$/D',$id)&&$this->store->get('tiffins',$id)
                &&is_int($amount)&&abs($amount)<=10000000&&$amount!==0&&is_string($b['reason']??null)
                &&trim($b['reason'])!==''&&strlen($b['reason'])<=500,'Check customer, adjustment and reason.');
            $w=$this->wallet($id,true);
            self::need($w['enabled']&&$w['available']+$amount>=0,'Check wallet status and balance.');
            $ref=bin2hex(random_bytes(12));
            $lots=[];
            $left=max(0,-$amount);
            foreach ($w['lots'] as $key=>$lot) {
                $take=min($left,$lot['remaining']);
                if ($take) $lots[$key]=$take;
                $left-=$take;
            }
            $this->entry($id,$ref,'Adjustment',$amount,['actor'=>$actor,'reason'=>$b['reason'],'lots'=>$lots,
                'expiry'=>$this->now()->modify('+'.$this->config()['policy']['days'].' days')->format('Y-m-d')]);
            return success($this->wallet($id));
        });
    }
    private function entry(string $member,string $reference,string $type,int $amount,array $extra=[]):void {
        $id=substr(hash('sha256',json_encode([$reference,$type,$extra['revision']??0])),0,24);
        if ($this->store->get('webrewardledger',$id))return;
        $this->store->prepareCollections(['webrewardledger']);
        $this->store->put('webrewardledger',compact('member','reference','type','amount')+
            ['_id'=>$id,'date'=>$this->now()->format(DATE_ATOM)]+$extra,true);
    }
    // Called inside the same serialized transaction as the triggering order change.
    public function record(array $o):void {
        $p=$o['quote']['promotion']??null;
        if (!$p||empty($o['member'])||($o['orderStatus']??'')==='Payment Review')return;
        $ref=$o['_id'];$member=$o['member'];
        $meta=['lots'=>$p['lots'],'coupon'=>$p['coupon'],'discount'=>$p['discount']];
        if (isset($o['capture'])&&($o['paymentStatus']!=='Paid'||$o['capture']['amount']!==$o['quote']['totalPaise']))return;
        if (!isset($o['capture'])) {
            $this->entry($member,$ref,$this->held($o)?'Reserved':'Released',$p['redeemed'],$meta+['until'=>$o['expires']]);
            return;
        }
        $this->entry($member,$ref,'Redeemed',$p['redeemed'],$meta);
        $refund=$o['refundedPaise']??0;
        $paid=$o['capture']['amount'];
        $cancel=$o['orderStatus']==='Cancelled';
        if ($cancel||$refund) {
            $restore=$cancel?$p['redeemed']:intdiv($p['redeemed']*$refund,$paid);
            $this->entry($member,$ref,'Restored',$restore,['revision'=>$cancel?'cancel':$refund]);
        }
        if (!isset($o['deliveredAt'])||!$p['earn']||$o['paymentStatus']!=='Paid')return;
        $date=(new \DateTimeImmutable($o['deliveredAt']))->setTimezone($this->now()->getTimezone());
        $this->entry($member,$ref,'Earned',$p['earn'],['expiry'=>$date->modify('+'.$p['days'].' days')->format('Y-m-d')]);
        if ($refund||$cancel||!empty($o['ownerTest'])) {
            $reverse=$cancel||!empty($o['ownerTest'])?$p['earn']:$p['earn']-intdiv($p['earn']*($paid-$refund),$paid);
            $this->entry($member,$ref,'Reversed',$reverse,['revision'=>$cancel?'cancel':(!empty($o['ownerTest'])?'owner':$refund)]);
        }
    }
    public function wallet(string $member,bool $internal=false):array {
        $c=$this->config();$p=$c['policy'];
        $w=['enabled'=>$p['wallet'],'coupons'=>$p['coupons'],'offers'=>[],'next'=>null,'history'=>[]]+
            array_fill_keys(['available','earned','expired','redeemed','pending','reserved','reversed','outstanding'],0);
        if ($p['coupons']) foreach($c['coupons'] as $offer)
            if ($this->current($offer,$member)) $w['offers'][]=only($offer,['name','code','minimum','meal','end']);
        $lots=$debits=$reversals=$restored=$holds=[];
        $today=$this->now()->format('Y-m-d');
        foreach ($this->store->all('webrewardledger') as $e) {
            if ($e['member']!==$member)continue;
            $key=$e['reference'];$amount=$e['amount'];$type=$e['type'];
            $w['history'][]=array_intersect_key($e,array_flip(['reference','date','amount','type','expiry']));
            if ($type==='Earned'||($type==='Adjustment'&&$amount>0)) {
                $lots[$key]=['remaining'=>$amount,'expiry'=>$e['expiry']];
                $w['earned']+=$amount;
            } elseif ($type==='Redeemed'||$type==='Adjustment') $debits[$key]=$e;
            elseif ($type==='Reversed') $reversals[$key]=max($reversals[$key]??0,$amount);
            elseif ($type==='Restored') $restored[$key]=max($restored[$key]??0,$amount);
        }
        foreach ($this->store->all('websiteorders') as $o) {
            if (($o['member']??'')!==$member||empty($o['quote']['promotion']))continue;
            $promo=$o['quote']['promotion'];
            if ($this->held($o)) {
                $holds[]=$promo;
                $w['reserved']+=$promo['redeemed'];
            } elseif ($o['orderStatus']==='Pending'&&$o['paymentStatus']==='Pending') {
                $w['history'][]=['type'=>'Reservation expired','amount'=>$promo['redeemed'],'reference'=>$o['_id'],'date'=>date(DATE_ATOM,$o['expires'])];
            } elseif (in_array($o['orderStatus'],['Confirmed','Out for Delivery'],true)&&isset($o['capture'])) {
                $w['pending']+=intdiv($promo['earn']*($o['capture']['amount']-($o['refundedPaise']??0)),$o['capture']['amount']);
            }
        }
        foreach ($reversals as $key=>$n) {
            $lots[$key]['remaining']-=$n;
            $w['reversed']+=$n;
        }
        foreach ($debits as $key=>$e) {
            $left=abs($e['amount'])-($restored[$key]??0);
            if($e['type']==='Redeemed')$w['redeemed']+=$left;
            foreach ($e['lots'] as $source=>$n) {
                $take=min($n,$left);
                $lots[$source]['remaining']-=$take;
                $left-=$take;
            }
        }
        foreach ($holds as $hold) foreach ($hold['lots'] as $source=>$n)$lots[$source]['remaining']-=$n;
        uasort($lots,fn($a,$b)=>$a['expiry']<=>$b['expiry']);
        foreach ($lots as $key=>$lot) {
            if ($lot['remaining']<=0) {
                $w['outstanding']-=$lot['remaining'];
                unset($lots[$key]);
            } elseif ($lot['expiry']<=$today) {
                $w['expired']+=$lot['remaining'];
                $w['history'][]=['type'=>'Expired','reference'=>$key,'amount'=>$lot['remaining'],'date'=>$lot['expiry']];
                unset($lots[$key]);
            } else {
                $w['next']??=$lot['expiry'];
                $w['available']+=$lot['remaining'];
            }
        }
        $w['available']=max(0,$w['available']-$w['outstanding']);
        if ($internal)$w['lots']=$lots;
        $w['history']=sorted($w['history'],['date'=>-1]);
        return $w;
    }
}
