<?php
declare(strict_types=1);
namespace OMT;

require_once __DIR__.'/website-offers.php';
final class WebsiteCheckout {
    private const ID='000000000000000000000001';
    public function __construct(private Store $store,private ?\DateTimeImmutable $clock=null) {}
    private function now():\DateTimeImmutable {
        return ($this->clock??new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Asia/Kolkata'));
    }
    private function config():array {
        return $this->store->get('websiteorderconfig',self::ID)??['version'=>0,'areas'=>[],'windows'=>[],'holidays'=>[]];
    }
    private static function ensure(bool $ok,string $message):void {
        if (!$ok) throw new HttpError(400,$message);
    }
    private static function integer(mixed $amount,int $min=0):int {
        self::ensure(is_int($amount)&&$amount>=$min&&$amount<=100000000,'Invalid amount or quantity.');
        return $amount;
    }
    private static function coordinate(mixed $number,int $max):float {
        self::ensure((is_float($number)||is_int($number))&&is_finite($number)&&abs($number)<=$max,'Invalid coordinates.');
        return (float)$number;
    }
    public function policy():string {
        $c=$this->config();
        if (empty($c['ownerConfirmed']) || empty($c['cancellation']) || empty($c['refund']) || empty($c['pricing'])) return '';
        return "Cancellation - ".$c['cancellation'].PHP_EOL."Refunds - ".$c['refund'].PHP_EOL."Pricing - ".$c['pricing'];
    }
    public function catalogReady():bool {
        $c=$this->config();
        $meals=array_unique(array_column($c['windows'],'meal'));
        $menu=$this->store->all('websitemenus');
        foreach ($meals as $meal) {
            $available=false;
            foreach ($menu as $item) {
                if (($item['active']??true)&&!empty($item['isAvailable']) && ($item['itemKind']??'tiffin')==='tiffin'
                    && in_array($item['mealType']??'',[$meal,'Both'],true) && ($item['price']??0)>0
                    && (empty($item['validUntil'])||$item['validUntil']>=$this->now()->format('Y-m-d'))) $available=true;
            }
            if (!$available) return false;
        }
        return !empty($meals);
    }
    public function settings(bool $admin):array {
        $config=$this->config();
        $now=$this->now();
        $enabled=((new Catalog($this->store))->settings()[1]['data']['onlineOrdersEnabled']??false)===true;
        $active=array_values(array_filter($config['areas'],fn($a)=>$a['active']??true));
        $priced=$active&&!array_filter($active,fn($a)=>!isset($a['feePaise'],$a['minimumPaise']));
        $status=['enabled'=>$enabled,'accepting'=>false,'configured'=>$priced&&!empty($config['windows']),
            'today'=>$now->format('Y-m-d'),'tomorrow'=>$now->modify('+1 day')->format('Y-m-d')];
        if ($admin) {
            $config['areas']=array_values(array_filter($config['areas'],fn($a)=>empty($a['archived'])));
            return success($status+['config'=>only($config,['version','areas','windows','holidays','exceptions','cancellation','refund','pricing','ownerConfirmed'])]);
        }
        return success($status+['version'=>$config['version'],'areas'=>$enabled?array_map(
            fn($a)=>only($a,['id','name','feePaise','minimumPaise','freeAbovePaise']),$active):[]]);
    }
    public function save(array $body,string $actor):array {
        return $this->store->transaction(function()use($body,$actor){
            $old=$this->config();
            if (($body['version']??null)!==$old['version']) throw new HttpError(409,'Reload the current delivery settings.');
            $areas=$windows=$holidays=[];
            foreach (['areas','windows','holidays'] as $field) {
                self::ensure(is_array($body[$field]??null)&&array_is_list($body[$field])&&count($body[$field])<=366,'Invalid configuration list.');
            }
            foreach ($body['areas'] as $a) {
                self::ensure(is_array($a)&&is_string($a['name']??null)&&is_string($a['id']??null),'Area name and ID required.');
                $name=trim($a['name']);
                self::ensure($name!==''&&strlen($name)<=100&&!preg_match('/^other\s*area$/iD',$name)
                    &&preg_match('/^[a-z0-9-]{1,48}$/D',$a['id'])&&$a['id']!=='other'&&!isset($areas[$a['id']]),'Choose a unique supported area.');
                self::ensure(is_bool($a['active']??true),'Invalid area availability.');
                $areas[$a['id']]=['active'=>$a['active']??true,'id'=>$a['id'],'name'=>$name,
                    'feePaise'=>isset($a['feePaise'])?self::integer($a['feePaise']):null,
                    'minimumPaise'=>isset($a['minimumPaise'])?self::integer($a['minimumPaise']):null,
                    'freeAbovePaise'=>isset($a['freeAbovePaise'])?self::integer($a['freeAbovePaise'],1):null];
                foreach ($areas as $other) if ($other['id']!==$a['id']&&strcasecmp($other['name'],$name)===0)
                    throw new HttpError(400,'Area names must be unique.');
            }
            foreach ($old['areas'] as $previous) if (!isset($areas[$previous['id']])) {
                $areas[$previous['id']]=['active'=>false,'archived'=>true]+$previous;
            }
            foreach ($body['windows'] as $w) {
                self::ensure(is_array($w)&&in_array($w['meal']??null,['Lunch','Dinner'],true)&&in_array($w['lead']??null,[0,1],true),'Select meal and booking day.');
                $key=$w['meal'].$w['lead'];
                foreach (['open','cutoff','from','by'] as $field) {
                    self::ensure(is_string($w[$field]??null)&&preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$w[$field])===1,'Use 24-hour times.');
                }
                self::ensure(!isset($windows[$key])&&$w['open']<$w['cutoff']&&$w['from']<$w['by']&&($w['lead']||$w['cutoff']<=$w['from']),'Invalid or duplicate window.');
                $windows[$key]=array_intersect_key($w,array_flip(['open','cutoff','from','by','meal','lead']))+
                    ['capacity'=>self::integer($w['capacity']??null,1)];
            }
            foreach ($body['holidays'] as $day) $holidays[]=dayKey($day);
            $exceptions=[];
            $rows=$body['exceptions']??[];
            self::ensure(is_array($rows)&&array_is_list($rows)&&count($rows)<=732,'Invalid meal exceptions.');
            foreach ($rows as $row) {
                $date=dayKey($row['date']??'');
                $meal=$row['meal']??'';
                self::ensure(in_array($meal,['Lunch','Dinner'],true)&&!isset($exceptions[$date.$meal]),'Choose one override per date and meal.');
                $exceptions[$date.$meal]=['date'=>$date,'meal'=>$meal,'capacity'=>self::integer($row['capacity']??null)];
            }
            $terms=[];
            foreach (['cancellation','refund','pricing'] as $key) {
                $value=$body[$key]??'';
                self::ensure(is_string($value)&&strlen($value)<=16000,'Invalid policy text.');
                $terms[$key]=trim($value);
            }
            $terms['ownerConfirmed']=($body['ownerConfirmed']??false)===true;
            self::ensure(!$terms['ownerConfirmed']||($terms['cancellation']&&$terms['refund']&&$terms['pricing']),'Complete all policies before confirming.');
            // Never turn an empty editor or a truncated request into a settings reset.
            self::ensure($body['areas'] || $windows || $holidays || $exceptions ||
                $terms['pricing']!=='' || $terms['refund']!=='' || $terms['cancellation']!=='',
                'Empty settings cannot be saved. Add your settings first.');
            foreach (['pricing','refund','cancellation','exceptions','ownerConfirmed'] as $field) {
                self::ensure(empty($old[$field]) || array_key_exists($field,$body),'Incomplete settings. Reload before saving.');
            }
            $doc=$terms+['exceptions'=>array_values($exceptions),'_id'=>self::ID,'areas'=>array_values($areas),'windows'=>array_values($windows),'holidays'=>$holidays,
                'version'=>$old['version']+1,'actor'=>$actor];
            $this->store->prepareCollections(['websiteorderconfig','websiteorderconfigaudit']);
            $this->store->put('websiteorderconfigaudit',['actor'=>$actor,'before'=>$old,'after'=>$doc],true);
            $this->store->put('websiteorderconfig',$doc,!$old['version']);
            return $this->settings(true);
        });
    }
    // A retry may have a fresh GPS fix, OTP or item ordering. Only the verified
    // phone can claim the reservation. Public quotes never return its identity.
    private static function cart(array $lines):array {
        $items=[];
        foreach ($lines as $line) $items[$line['id']]=$line['quantity'];
        ksort($items);
        return $items;
    }
    private function window(array $config,string $day,int $lead,string $meal):?array {
        foreach ($config['windows'] as $w) {
            if ($w['lead']!==$lead||$w['meal']!==$meal) continue;
            foreach ($config['exceptions']??[] as $row) {
                if ($row['date']===$day&&$row['meal']===$meal) $w['capacity']=$row['capacity'];
            }
            return $w;
        }
        return null;
    }
    private function counts(array $order,string $day):bool {
        if (!empty($order['ownerTest']))return false;
        if (($order['serviceDate']??substr($order['orderDate']??'',0,10))!==$day||($order['orderStatus']??'')==='Cancelled') return false;
        if (($order['channel']??'')!=='web-prepaid') return true;
        return $order['orderStatus']!=='Payment Review' && (($order['paymentStatus']??'')==='Paid'
            || ($order['orderStatus']==='Pending' && ($order['expires']??0)>$this->now()->getTimestamp()));
    }
    private static function units(array $order,string $meal):int {
        $used=0;
        foreach ($order['items']??[] as $line) if (empty($line['extra']) && ($line['mealType']??'')===$meal) $used+=(int)$line['quantity'];
        return $used;
    }
    private function state(?array $w,bool $holiday,int $remaining):string {
        if ($holiday || ($w && !$w['capacity'])) return 'closed';
        if (!$w) return 'unscheduled';
        $time=$this->now()->format('H:i');
        if ($time>=$w['cutoff']) return 'cutoff';
        if (!$remaining) return 'sold';
        return $time<$w['open']?'early':'open';
    }
    public function availability(array $status):array {
        $config=$this->config();
        $orders=$this->store->all('websiteorders');
        $menu=$this->store->all('websitemenus');
        $result=[];
        foreach ([$status['today'],$status['tomorrow']] as $lead=>$day) {
            foreach (['Lunch','Dinner'] as $meal) {
                $w=$this->window($config,$day,$lead,$meal);
                $remaining=$w['capacity']??0;
                foreach ($orders as $order) if ($this->counts($order,$day)) $remaining-=self::units($order,$meal);
                $remaining=max(0,$remaining);
                $state=$this->state($w,in_array($day,$config['holidays'],true),$remaining);
                if (in_array($state,['early','open'],true)) {
                    $minimum=null;
                    foreach ($menu as $m) {
                        if (($m['itemKind']??'tiffin')==='extra'||empty($m['isAvailable'])||!empty($m['archivedAt'])||!($m['active']??true)
                            ||!in_array($m['mealType'],[$meal,'Both'],true)||(!empty($m['validFrom'])&&$day<$m['validFrom'])
                            ||(!empty($m['validUntil'])&&$day>$m['validUntil'])) continue;
                        $minimum=min($minimum??PHP_INT_MAX,$m['minQty']??1);
                    }
                    if ($minimum===null) $state='noMenu';
                    elseif ($minimum>$remaining) $state='sold';
                }
                $result[$day][$meal]=['state'=>$state,'remaining'=>$remaining]+array_intersect_key($w??[],array_flip(['open','cutoff','from','by']));
            }
        }
        return ['availability'=>$result,'serverTime'=>$this->now()->format(DATE_ATOM)];
    }
    public function verifyReservation(array $order):void {
        $q=$order['quote'];
        $body=['_member'=>$order['member']??'','coupon'=>$q['promotion']['code']??'','redeem'=>$q['promotion']['requested']??false,'version'=>$q['version'],'area'=>$q['area'],'orderDate'=>$q['date'],'deliveryAddress'=>$order['deliveryAddress'],
            'specialInstructions'=>$order['specialInstructions']??'','gps'=>$order['gps'],
            'items'=>array_map(fn($line)=>['menuItemId'=>$line['id'],'mealType'=>$line['mealType'],'quantity'=>$line['quantity']],$q['items'])];
        $checked=$this->calculate($body,$order['mobileNumber'],$pending,$order['_id'])[1]['data'];
        if ($checked['digest']!==$q['digest']||($pending['_id']??null)!==$order['_id']||$order['expires']<=$this->now()->getTimestamp())
            throw new HttpError(409,'Reservation changed or expired. Review the cart again.');
    }
    public function quote(array $body,?string $verifiedPhone=null,?array &$pending=null):array {
        return $this->calculate($body,$verifiedPhone,$pending,null);
    }
    private function calculate(array $body,?string $verifiedPhone,?array &$pending,?string $reservation):array {
        $pending=null;
        $config=$this->config();
        $status=$this->settings(false)[1]['data'];
        if (!$status['enabled']) throw new HttpError(403,'Online orders are disabled.');
        if (!$status['configured']||($body['version']??null)!==$config['version']) throw new HttpError(409,'Delivery settings unavailable or changed.');
        $day=$body['orderDate']??'';
        $lead=array_search($day,[$status['today'],$status['tomorrow']],true);
        self::ensure($lead!==false,'Select today or tomorrow.');
        self::ensure(!in_array($day,$config['holidays'],true),'Closed for this holiday.');
        self::ensure(is_string($body['area']??null),'Select an area.');
        $area=array_column($config['areas'],null,'id')[$body['area']??'']??null;
        self::ensure($area!==null&&($area['active']??true)&&is_string($body['deliveryAddress']??null)&&strlen(trim($body['deliveryAddress']))>=8
            &&strlen($body['deliveryAddress'])<=500,'Select a supported area and enter a full address.');
        $gps=$body['gps']??[];
        $lat=self::coordinate($gps['lat']??null,90);
        $lng=self::coordinate($gps['lng']??null,180);
        self::ensure(is_int($gps['timestamp']??null),'Retry location.');
        $age=$this->now()->getTimestamp()-($gps['timestamp']??0);
        $accuracy=$gps['accuracy']??null;
        self::ensure((is_float($accuracy)||is_int($accuracy))&&is_finite($accuracy)&&$accuracy>0&&$age>=0&&($reservation!==null||$age<=300),'Capture a fresh GPS location and retry.');
        $seen=[];$lines=[];$quantity=$subtotal=0;$meal=null;
        self::ensure(is_array($body['items']??null)&&count($body['items'])<=50,'Check cart items.');
        foreach($body['items'] as $item){
            $id=$item['menuItemId']??null;
            self::ensure(is_string($id)&&preg_match('/^[a-f0-9]{24}$/D',$id)===1,'Invalid item.');
            $menu=$this->store->get('websitemenus',$id);
            $meal??=$item['mealType']??null;
            self::ensure(empty($menu['archivedAt'])&&($menu['active']??true)&&!empty($menu['isAvailable'])&&in_array($meal,['Lunch','Dinner'],true)&&($item['mealType']??null)===$meal
                &&in_array($menu['mealType'],[$meal,'Both'],true),'Choose available items for one meal.');
            $qty=self::integer($item['quantity']??null,1);
            self::ensure(!isset($seen[$id]) && $qty>=($menu['minQty']??1) && $qty<=($menu['maxQty']??100000000),'Check item quantity limits.');
            $seen[$id]=true;
            self::ensure((empty($menu['validFrom'])||$day>=$menu['validFrom'])&&(empty($menu['validUntil'])||$day<=$menu['validUntil']),'Item unavailable on this date.');
            $price=self::integer(Wallet::paise($menu['price']),1);
            $extra=($menu['itemKind']??'tiffin')==='extra';
            if (!$extra) $quantity+=$qty;
            $subtotal+=$price*$qty;
            $lines[]=['revision'=>$menu['revision']??0,'unit'=>$menu['unit']??'','extra'=>$extra,'mealType'=>$meal,'id'=>$id,'name'=>$menu['name'],'quantity'=>$qty,'unitPaise'=>$price,'linePaise'=>$price*$qty];
        }
        self::ensure($quantity>0,'Choose a tiffin before adding extras.');
        self::ensure($subtotal>=$area['minimumPaise'],'Minimum item subtotal is INR '.number_format($area['minimumPaise']/100,2).'.');
        $w=$this->window($config,$day,$lead,$meal);
        if ($w) {
            $state=$this->state($w,false,$w['capacity']);
            if ($state==='early') throw new HttpError(409,'Booking opens at '.$w['open'].' IST.');
            if ($state==='cutoff') throw new HttpError(409,'Booking closed at '.$w['cutoff'].' IST for '.$meal.' on '.$day.'.');
            self::ensure($state==='open','Meal closed for this date.');
            $phone=$verifiedPhone??(is_string($body['mobileNumber']??null)?'91'.$body['mobileNumber']:'');
            $normalize=static fn($s)=>is_string($s)?strtolower(trim(preg_replace('/\s+/',' ',$s))):null;
            $used=0;
            foreach($this->store->all('websiteorders') as $order) {
                if (!$this->counts($order,$day)) continue;
                $prior=$order['quote']??[];
                if (!$pending && (!$reservation||$order['_id']===$reservation) && ($order['channel']??'')==='web-prepaid' && $order['orderStatus']==='Pending'
                    && !isset($order['capture']) && ($order['paymentStatus']??'')!=='Paid'
                    && $order['expires']>$this->now()->getTimestamp() && $order['mobileNumber']===$phone
                    && ($prior['meal']??null)===$meal && $prior['area']===$area['id']
                    && $normalize($order['deliveryAddress'])===$normalize($body['deliveryAddress'])
                    && self::cart($prior['items'])===self::cart($lines)) {
                    if ($prior['version']!==$config['version'] || $prior['subtotalPaise']!==$subtotal
                        || $normalize($order['specialInstructions']??'')!==$normalize($body['specialInstructions']??''))
                        throw new HttpError(409,'Check your pending payment or wait for the reservation to expire.');
                    $pending=$order;
                    continue;
                }
                $used+=self::units($order,$meal);
            }
            self::ensure($used+$quantity<=$w['capacity'],$used>=$w['capacity']?'Sold out for this meal.':'Insufficient meal capacity.');
            $fee=$area['freeAbovePaise']!==null&&$subtotal>=$area['freeAbovePaise']?0:$area['feePaise'];
            self::ensure($subtotal+$fee<=100000000,'Order amount exceeds the supported range.');
            $quote=['destination'=>hash('sha256',json_encode([$body['deliveryAddress'],$lat,$lng],JSON_THROW_ON_ERROR)),'cutoff'=>$w['cutoff'],'areaName'=>$area['name'],'version'=>$config['version'],'items'=>$lines,'quantity'=>$quantity,'subtotalPaise'=>$subtotal,'feePaise'=>$fee,
                'totalPaise'=>$subtotal+$fee,'meal'=>$meal,'date'=>$day,'area'=>$area['id'],'from'=>$w['from'],'by'=>$w['by']];
            $quote=(new WebsiteOffers($this->store,$this->now()))->price($quote,$body,$pending);
            return success($quote+['digest'=>hash('sha256',json_encode($quote,JSON_THROW_ON_ERROR))]);
        }
        throw new HttpError(409,'Ordering window closed for this meal.');
    }
}
