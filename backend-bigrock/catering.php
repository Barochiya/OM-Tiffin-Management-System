<?php
declare(strict_types=1);
namespace OMT;

/**
 * Catering details for a special order, and the reusable package list.
 * Orders stay in the special order collection. Transportation uses the existing delivery field and
 * service plus other charges use the existing other field, so every reader totals them the same way.
 */
final class Catering {
    const PACKAGES='cateringpackages';
    const MEALS=['Breakfast','Lunch','Dinner','Special / Bulk'];
    public function __construct(private Store $store) {}

    private static function meal(mixed $value):string {
        return in_array($value,self::MEALS,true)?$value:throw new HttpError(400,'Choose a meal type.');
    }
    private static function whole(mixed $value,string $label,int $max=100000):int {
        $number=filter_var($value,FILTER_VALIDATE_INT);
        return $number!==false&&$number>=1&&$number<=$max?$number:throw new HttpError(400,'Enter a positive whole '.$label.'.');
    }
    // Contents describe the package. They never carry a price.
    private static function included(mixed $parts):array {
        if (!is_array($parts)||!array_is_list($parts)||count($parts)>40) throw new HttpError(400,'Use up to 40 included items.');
        return array_map(function($part) {
            if (!is_array($part)||isset($part['rate'])) throw new HttpError(400,'Included items have no separate price. Add a chargeable item instead.');
            return ['description'=>SpecialOrders::text($part['description']??'',300,true),
                'quantity'=>self::whole($part['quantity']??1,'included quantity'),'unit'=>SpecialOrders::text($part['unit']??'',40)?:'portion'];
        },$parts);
    }

    public function details(array $input,bool $quote):array {
        $data=['orderType'=>'catering'];
        foreach (['customerId','name','mobile','address','email','company','businessDetails','terms','notes','eventName','location'] as $key)
            $data[$key]=SpecialOrders::text($input[$key]??'',in_array($key,['terms','notes'],true)?4500:600,in_array($key,['name','mobile'],true));
        $data['eventAt']=($input['eventAt']??'')===''?'':SpecialOrders::date($input['eventAt'],true);
        $data['guests']=in_array($input['guests']??'',['',null,0],true)?null:self::whole($input['guests'],'number of guests',1000000);
        $meals=$input['eventMeals']??[];
        if (!is_array($meals)||array_diff($meals,['Breakfast','Lunch','Dinner'])) throw new HttpError(400,'Choose breakfast, lunch or dinner.');
        $data['eventMeals']=array_values(array_intersect(['Breakfast','Lunch','Dinner'],$meals));
        // One readable line for screens and documents that know only the general event field.
        $data['event']=implode(', ',array_filter([$data['eventName'],$data['location'],$data['guests']?$data['guests'].' guests':'',implode('/',$data['eventMeals'])]));
        if ($quote) {
            $data['validUntil']=SpecialOrders::date((string)($input['validUntil']??''));
            if ($data['validUntil']<SpecialOrders::local('now')) throw new HttpError(400,'Quotation already expired.');
        }
        $items=$input['items']??null;
        if (!is_array($items)||!array_is_list($items)||!$items||count($items)>100) throw new HttpError(400,'Enter 1 to 100 dishes, packages or items.');
        if (($input['menuConfirmed']??false)!==true) throw new HttpError(400,'Confirm the agreed menu and pricing.');
        $subtotal=0;
        foreach ($items as $row) {
            if (!is_array($row)) throw new HttpError(400,'Invalid item.');
            $extra=($row['pricing']??'')==='extra';
            $rate=SpecialOrders::money($row['rate']??'');
            if ($rate<1) throw new HttpError(400,'Enter a price greater than zero.');
            $quantity=self::whole($row['quantity']??null,$extra?'quantity':'number of plates');
            $included=self::included($row['included']??[]);
            if ($extra&&$included) throw new HttpError(400,'A chargeable item has no included items.');
            $line=['description'=>SpecialOrders::text($row['description']??'',600,true),'quantity'=>$quantity,
                'unit'=>$extra?SpecialOrders::text($row['unit']??'',40,true):'plate','rate'=>$rate/100,
                'pricing'=>$extra?'extra':($included?'package':'item'),'meal'=>self::meal($row['meal']??''),'included'=>$included];
            foreach (['about','instructions'] as $key) $line[$key]=SpecialOrders::text($row[$key]??'',1500);
            $package=SpecialOrders::text($row['packageId']??'',64);
            if ($package!=='') {
                // Where the line came from. Name, contents and price are copied, never read back.
                if (!$this->store->get(self::PACKAGES,$package)) throw new HttpError(409,'Package not found. Select it again.');
                $line['packageId']=$package;
            }
            $subtotal+=$quantity*$rate;
            $data['items'][]=$line;
        }
        $charge=fn(string $key):int=>SpecialOrders::money(($input[$key]??'')===''?0:$input[$key]);
        $transport=$charge('delivery');$service=$charge('serviceCharge');$other=$charge('otherCharges');$discount=$charge('discount');
        $data['subtotal']=$subtotal;
        $data+=['delivery'=>$transport/100,'serviceCharge'=>$service/100,'otherCharges'=>$other/100,'other'=>($service+$other)/100,'discount'=>$discount/100];
        $data['discountType']=($input['discountType']??'')==='percent'?'percent':'fixed';
        if ($subtotal>999999999||($data['discountType']==='percent'&&$discount>10000)) throw new HttpError(400,'Check discount and item amounts.');
        $data['deduction']=$data['discountType']==='percent'?intdiv($subtotal*$discount+5000,10000):$discount;
        $data['total']=$subtotal+$transport+$service+$other-$data['deduction'];
        if ($data['deduction']>$subtotal||$data['total']<=0||$data['total']>999999999||!empty($input['tax'])) throw new HttpError(400,'Check total and discount. No verified tax rule configured.');
        if (($input['total']??null)!==$data['total']) throw new HttpError(409,'Review the agreed total before saving.');
        $data['advanceRequired']=$charge('advanceRequired')/100;
        if (Wallet::paise($data['advanceRequired'])>$data['total']) throw new HttpError(400,'The advance cannot exceed the total.');
        return $data;
    }

    public function packages():array {
        return success(sorted($this->store->all(self::PACKAGES),['name'=>1]));
    }
    public function savePackage(array $body,string $actor):array {
        $action=$body['action']??'save';
        if (!in_array($action,['save','archive','restore'],true)) throw new HttpError(400,'Unknown package action.');
        $token=SpecialOrders::text($body['requestId']??'',70,true);
        if (!preg_match('/^[a-zA-Z0-9-]{16,70}$/D',$token)) throw new HttpError(400,'Missing request identity.');
        return $this->store->operation(hash('sha256','catering-package:'.$actor.':'.$token),hash('sha256',serialize($body)),function()use($body,$actor,$action) {
            $this->store->prepareCollections([self::PACKAGES]);
            $id=SpecialOrders::text($body['id']??'',64);
            $new=$id===''&&$action==='save';
            $old=$new?null:($this->store->get(self::PACKAGES,$id)??throw new HttpError(404,'Package not found.'));
            if ($old&&($body['revision']??null)!==$old['revision']) throw new HttpError(409,'Package changed. Reload before continuing.');
            if ($old&&($action==='restore')!==!empty($old['archivedAt'])) throw new HttpError(409,'Reload the packages first.');
            $now=gmdate(DATE_ATOM);
            $row=$old??['_id'=>bin2hex(random_bytes(12)),'revision'=>0,'history'=>[],'createdBy'=>$actor];
            if ($action==='save') {
                $price=SpecialOrders::money($body['price']??'');
                if ($price<1) throw new HttpError(400,'Enter a price greater than zero.');
                $row=['name'=>SpecialOrders::text($body['name']??'',360,true),'meal'=>self::meal($body['meal']??''),'price'=>$price/100,
                    'description'=>SpecialOrders::text($body['description']??'',1500),'included'=>self::included($body['included']??[]),
                    'active'=>($body['active']??true)===true]+$row;
            } elseif ($action==='archive') $row['archivedAt']=$now;
            else unset($row['archivedAt']);
            if ($action!=='archive'&&$this->store->first(self::PACKAGES,fn($p)=>$p['_id']!==$row['_id']&&empty($p['archivedAt'])&&mb_strtolower($p['name'])===mb_strtolower($row['name'])))
                throw new HttpError(409,'A package with this name already exists.');
            $row['revision']++;
            $row['history'][]=['action'=>$new?'create':$action,'at'=>$now,'actor'=>$actor]+($old&&$action==='save'?['before'=>array_intersect_key($old,array_flip(['name','meal','price','description','included','active']))]:[]);
            return success($this->store->put(self::PACKAGES,$row,$new));
        });
    }
}
