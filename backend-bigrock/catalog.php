<?php
declare(strict_types=1);
namespace OMT;
function sorted(array $items,array $fields):array {
    usort($items,function($a,$b)use($fields){foreach($fields as $key=>$direction){$order=($a[$key]??null)<=>($b[$key]??null);if($order)return $direction*$order;}return 0;});return $items;
}
function success(mixed $data,?string $message=null,int $status=200):array{$body=['success'=>true,'data'=>$data];if($message!==null)$body['message']=$message;return [$status,$body];}
function only(array $record,array $fields):array{return array_intersect_key($record,array_flip(['_id',...$fields]));}
function money(mixed $value,string $field='amount'):float {
    if(!is_numeric($value)||!is_finite((float)$value)||(float)$value<0)throw new HttpError(400,'Invalid '.$field);
    return (float)$value;
}
function isoDate(mixed $date):string {
    try{$d=new \DateTimeImmutable((string)$date,new \DateTimeZone('UTC'));return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');}
    catch(\Throwable){throw new HttpError(400,'Invalid date');}
}
final class Catalog {
    public function __construct(private readonly Store $store){}
    public function settings():array {
        $default=array_fill_keys(['websiteEnabled','plansEnabled','menuEnabled','inquiriesEnabled','customerLoginEnabled','testimonialsEnabled','faqEnabled','contactEnabled','lunchEnabled','dinnerEnabled','notificationEnabled'],true);
        return success($this->store->all('websitesettings')[0]??[...$default,'onlineOrdersEnabled'=>false,'adminMobile1'=>'','adminMobile2'=>'']);
    }
    public function updateSettings(array $body):array {
        return $this->store->transaction(function()use($body){
            $existing=$this->store->all('websitesettings')[0]??null;$doc=$existing??$this->settings()[1]['data'];
            $fields=['websiteEnabled','plansEnabled','menuEnabled','onlineOrdersEnabled','inquiriesEnabled','customerLoginEnabled','testimonialsEnabled','faqEnabled','contactEnabled','lunchEnabled','dinnerEnabled','notificationEnabled'];
            foreach($fields as $field)if(array_key_exists($field,$body))$doc[$field]=(bool)$body[$field];
            foreach(['adminMobile1','adminMobile2']as $field)if(array_key_exists($field,$body))$doc[$field]=trim((string)$body[$field]);
            return success($this->store->put('websitesettings',$doc,$existing===null),'Website settings updated successfully');
        });
    }
    public function prices():array{return success($this->store->all('prices')[0]??['breakfast'=>40,'lunch'=>70,'dinner'=>90]);}
    public function updatePrices(array $body):array {
        return $this->store->transaction(function()use($body){$doc=$this->store->all('prices')[0]??null;$insert=$doc===null;$doc??=[];
            foreach(['breakfast','lunch','dinner']as $key){if(!array_key_exists($key,$body))throw new HttpError(400,'Meal prices are required');$doc[$key]=money($body[$key],$key);}
            return success($this->store->put('prices',$doc,$insert),'Prices updated successfully');
        });
    }
    public function menu(bool $public,array $query):array {
        $items=array_filter($this->store->all('websitemenus'),fn($i)=>empty($i['archivedAt']));$meal=$query['mealType']??'';
        if($public)$items=array_filter($items,fn($i)=>($i['active']??true)&&!empty($i['isAvailable'])&&(!in_array($meal,['Lunch','Dinner'],true)||in_array($i['mealType'],[$meal,'Both'],true)));
        return success(sorted(array_values($items),['sortOrder'=>1,'createdAt'=>1]));
    }
    public function deleteMenu(string $id,array $body,string $actor):array {
        return $this->store->transaction(function()use($id,$body,$actor){
            $old=$this->store->get('websitemenus',$id);
            if (!$old || !empty($old['archivedAt'])) throw new HttpError(404,'Menu item not found.');
            if (($body['revision']??null)!==($old['revision']??0)) throw new HttpError(409,'Reload before deleting this item.');
            $used=$this->store->first('websiteorders',static function($order)use($id){
                foreach ([$order['items']??[],$order['quote']['items']??[]] as $lines) {
                    foreach ($lines as $line) {
                        if (in_array($id,[$line['menuItemId']??null,$line['id']??null,$line['_id']??null],true)) return true;
                    }
                }
                return false;
            });
            $after=null;
            if ($used) {
                $after=$this->store->put('websitemenus',['archivedAt'=>gmdate(DATE_ATOM),'active'=>false,
                    'isAvailable'=>false,'revision'=>($old['revision']??0)+1]+$old);
            } elseif (!$this->store->delete('websitemenus',$id)) throw new HttpError(409,'Reload the menu.');
            $this->store->prepareCollections(['websiteorderconfigaudit']);
            $this->store->put('websiteorderconfigaudit',['kind'=>$used?'menu-archive':'menu-delete','actor'=>$actor,'before'=>$old,'after'=>$after],true);
            return success(['archived'=>(bool)$used],$used?'Item archived. Past orders are unchanged.':'Item deleted.');
        });
    }
    public function saveMenuBatch(array $rows,string $actor):array {
        if (!array_is_list($rows)||!$rows||count($rows)>30) throw new HttpError(400,'Choose 1 to 30 menu items.');
        return $this->store->transaction(function()use($rows,$actor){
            $ids=[];
            foreach ($rows as $row) {
                if (!is_array($row)||isset($row['_id'])&&(!is_string($row['_id'])||!preg_match('/^[a-f0-9]{24}$/D',$row['_id'])))
                    throw new HttpError(400,'Invalid menu item.');
                $saved=$this->saveMenu($row,$row['_id']??null,$actor)[1]['data'];
                if (isset($ids[$saved['_id']])) throw new HttpError(400,'Repeated item in menu import.');
                $ids[$saved['_id']]=$saved['revision'];
            }
            return success($ids);
        });
    }
    public function saveMenu(array $body,?string $id,string $actor):array {
        if(empty(trim((string)($body['name']??'')))||!isset($body['price']))throw new HttpError(400,'Name and price are required.');
        if (!in_array($body['itemKind']??'tiffin',['tiffin','extra'],true)) throw new HttpError(400,'Invalid menu item type.');
        $meal=$body['mealType']??'Lunch';if(!in_array($meal,['Lunch','Dinner','Both'],true))throw new HttpError(400,'Invalid meal type');
        $doc=['name'=>trim((string)$body['name']),'description'=>trim((string)($body['description']??'')),...array_intersect_key($body,['itemKind'=>true]),'price'=>money($body['price'],'price'),'mealType'=>$meal,'isAvailable'=>array_key_exists('isAvailable',$body)?(bool)$body['isAvailable']:true,'sortOrder'=>(float)($body['sortOrder']??0)];
        if ($doc['price']<=0||$doc['price']>1000000||round($doc['price'],2)!==$doc['price']) throw new HttpError(400,'Enter a positive price in rupees with up to two decimals.');
        foreach (['minQty','maxQty'] as $key) {
            $value=$body[$key]??null;
            if ($value!==null&&(!is_int($value)||$value<1||$value>100000000)) throw new HttpError(400,'Invalid quantity limit.');
            $doc[$key]=$value;
        }
        foreach (['validFrom','validUntil'] as $key) $doc[$key]=empty($body[$key])?null:dayKey($body[$key]);
        if (($doc['minQty']??1)>($doc['maxQty']??100000000)||($doc['validFrom']&&$doc['validUntil']&&$doc['validFrom']>$doc['validUntil']))
            throw new HttpError(400,'Check the date and quantity ranges.');
        if (array_key_exists('recommended',$body)) {
            if (!is_bool($body['recommended'])) throw new HttpError(400,'Invalid recommendation.');
            $doc['recommended']=($body['itemKind']??'tiffin')==='extra' && $body['recommended'];
        }
        $doc['unit']=trim((string)($body['unit']??''));
        if (isset($body['category'])) {
            if (!is_string($body['category'])||mb_strlen($body['category'])>50) throw new HttpError(400,'Use a short category name.');
            $doc['category']=trim($body['category']);
        }
        if (isset($body['servingQty'])) {
            if (!is_int($body['servingQty'])||$body['servingQty']<1||$body['servingQty']>9999) throw new HttpError(400,'Invalid serving quantity.');
            $doc['servingQty']=$body['servingQty'];
        }
        if (!is_bool($body['active']??true)) throw new HttpError(400,'Invalid active status.');
        $doc['active']=$body['active']??true;
        $doc['photo']=trim((string)($body['photo']??''));
        if (str_starts_with($doc['photo'],'data:image/jpeg;base64,')) {
            $jpeg=base64_decode(substr($doc['photo'],23),true);
            $size=$jpeg?@getimagesizefromstring($jpeg):false;
            if (!$size||strlen($jpeg)>160000||$size[2]!==IMAGETYPE_JPEG||max($size[0],$size[1])>1000||strlen($doc['unit'])>100)
                throw new HttpError(400,'Choose a smaller valid product photo.');
            $doc['photo']='data:image/jpeg;base64,'.base64_encode($jpeg);
        } elseif (strlen($doc['unit'])>100||($doc['photo']!==''&&!preg_match('~^/(?!/)[a-zA-Z0-9_/-]+[.](jpg|jpeg|png|webp)$~iD',$doc['photo'])))
            throw new HttpError(400,'Use a short unit and an existing local photo path.');
        return $this->store->transaction(function()use($doc,$id,$actor,$body){
            $old=null;
            if($id){$old=$this->store->get('websitemenus',$id);if(!$old)throw new HttpError(404,'Menu item not found.');if (!array_key_exists('photo',$body)) $doc['photo']=$old['photo']??'';$doc=[...$old,...$doc];}
            if (($body['revision']??0)!==($old['revision']??0)) throw new HttpError(409,'Reload before editing this menu item.');
            if (!empty($old['archivedAt'])) throw new HttpError(409,'This menu item was archived.');
            $normalize=static fn($name)=>mb_strtolower(preg_replace('/\s+/u',' ',trim($name)));
            foreach ($this->store->all('websitemenus') as $other) {
                if ($other['_id']===$id || !empty($other['archivedAt'])) continue;
                if ($normalize($other['name'])===$normalize($doc['name']) &&
                    ($other['mealType']===$doc['mealType']||in_array('Both',[$other['mealType'],$doc['mealType']],true)))
                    throw new HttpError(409,'An item with this name already exists for this meal. Edit it instead.');
            }
            $doc['revision']=($old['revision']??0)+1;
            $this->store->prepareCollections(['websiteorderconfigaudit']);
            $saved=$this->store->put('websitemenus',$doc,$id===null);
            $this->store->put('websiteorderconfigaudit',['actor'=>$actor,'kind'=>'menu','before'=>$old,'after'=>$saved],true);
            return success($saved,$id?'Menu item updated successfully.':'Menu item created successfully.',$id?200:201);
        });
    }
    public function reviews(bool $public):array{$rows=sorted($this->store->find('websitereviews',fn($r)=>!$public||$r['status']==='Approved'),['createdAt'=>-1]);return success($public?array_map(fn($r)=>array_intersect_key($r,array_flip(['_id','customerName','rating','reviewText','createdAt'])),$rows):$rows);}
    public function saveReview(array $body,?string $id=null):array {
        return $this->store->transaction(function()use($body,$id){
            $doc=$id?$this->store->get('websitereviews',$id):['status'=>'Pending'];if(!$doc)throw new HttpError(404,'Review not found.');
            foreach(['customerName'=>100,'reviewText'=>1000]as $key=>$limit){if(!$id||array_key_exists($key,$body)){$value=trim((string)($body[$key]??''));if($value===''||mb_strlen($value)>$limit)throw new HttpError(400,$key==='customerName'?'Customer name must be between 1 and 100 characters.':'Review must be between 1 and 1000 characters.');$doc[$key]=$value;}}
            if(!$id||array_key_exists('rating',$body)){$rating=filter_var($body['rating']??null,FILTER_VALIDATE_INT);if($rating===false||$rating<1||$rating>5)throw new HttpError(400,'Rating must be a whole number between 1 and 5.');$doc['rating']=$rating;}
            if($id&&isset($body['status'])){if(!in_array($body['status'],['Pending','Approved','Rejected'],true))throw new HttpError(400,'Invalid review status.');$doc['status']=$body['status'];}
            $doc=$this->store->put('websitereviews',$doc,$id===null);
            if($id&&($body['status']??'')==='Approved'){require_once __DIR__.'/review-invitations.php';(new ReviewInvitations($this->store,[]))->thankYou($doc);}
            return success($doc,$id?'Review updated successfully.':'Thank you for your review. It has been submitted for approval.',$id?200:201);
        });
    }
    // The search term may be a phone number. Keep it out of URLs and operation logs.
    public function orderPage(array $filters):array {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $matches=[];$areas=[];$payments=[];$kitchen=[];$counts=array_fill_keys(
            ['Today','Confirmed','Lunch','Dinner','Out for Delivery','Delivered','Payment pending','Cancelled / refunded'],0);
        $revenue=0;
        $search=mb_strtolower(trim(substr((string)($filters['search']??''),0,200)));
        foreach ($this->store->all('websiteorders') as $o) {
            if (!empty($o['ownerTest'])!==($filters['archived']??false))continue;
            $q=$o['quote']??[];
            $date=substr($o['serviceDate']??$o['orderDate']??'',0,10);
            $area=$q['areaName']??'';
            $meal=$q['meal']??($o['items'][0]['mealType']??'');
            $state=$o['orderStatus']??'';
            $payment=$o['paymentStatus']??'';
            if ($area!=='')$areas[$area]=true;
            if ($payment!=='')$payments[$payment]=true;
            if ((!empty($filters['date'])&&$date!==$filters['date'])||(!empty($filters['month'])&&!str_starts_with($date,substr($today,0,7)))
                ||(!empty($filters['meal'])&&$filters['meal']!==$meal&&!in_array($filters['meal'],array_column($o['items']??[],'mealType'),true))
                ||(!empty($filters['area'])&&$filters['area']!==$area)||(!empty($filters['payment'])&&$filters['payment']!==$payment)
                ||(($filters['filter']??'All')!=='All'&&$filters['filter']!==$state)
                ||($search!==''&&!str_contains(mb_strtolower(implode(' ',[$o['_id'],$o['customerName']??'',$o['mobileNumber']??'',$o['deliveryAddress']??''])),$search))) continue;
            if ($date===$today)$counts['Today']++;
            if (in_array($state,['Confirmed','Out for Delivery','Delivered'],true))$counts[$state]++;
            if (in_array($meal,['Lunch','Dinner'],true))$counts[$meal]++;
            if ($payment==='Pending'&&$state==='Pending')$counts['Payment pending']++;
            if ($state==='Cancelled'||!empty($o['refundedPaise']))$counts['Cancelled / refunded']++;
            if ($payment==='Paid'&&isset($o['capture'])) {
                if ($state==='Delivered')$revenue+=$o['capture']['amount']-($o['refundedPaise']??0);
                if ($state==='Confirmed'&&($o['channel']??'')==='web-prepaid')foreach($o['items'] as $line){
                    $key=implode(' / ',[$date,$meal,!empty($line['extra'])?'Extra':'Tiffin',$line['name']]);
                    $kitchen[$key]=($kitchen[$key]??0)+$line['quantity'];
                }
            }
            $matches[]=$o;
        }
        $total=count($matches);$size=12;
        $page=max(1,min((int)($filters['page']??1),(int)ceil($total/$size)));
        $orders=array_slice(sorted($matches,['createdAt'=>-1,'_id'=>-1]),($page-1)*$size,$size);
        $photos=[];
        foreach ($orders as &$o) {
            unset($o['actions'],$o['trackingHash'],$o['previousTracking'],$o['policyHash'],$o['trackingExpires']);
            foreach ($o['notices']??[] as $kind=>$notice)
                $o['notices'][$kind]=array_intersect_key($notice,array_flip(['status','at','sentAt','acceptedAt','deliveredAt','readAt','failedAt']));
            foreach ($o['items']??[] as $item) {
                $key=$item['id']??$item['menuItemId']??'';
                if($key!=='')$photos[$key]??=$this->store->get('websitemenus',$key)['photo']??'';
            }
        }
        unset($o);
        return success(compact('orders','page','size','total','counts','revenue','kitchen','photos')+
            ['areas'=>array_keys($areas),'payments'=>array_keys($payments),'today'=>$today]);
    }
    public function orders(?string $phone=null):array {
        $orders=sorted($this->store->find('websiteorders',fn($o)=>$phone===null||$o['mobileNumber']===trim($phone)),['createdAt'=>-1]);
        return success($phone===null?$orders:array_slice($orders,0,20));
    }
    public function order(string $id):array {$doc=$this->store->get('websiteorders',$id);if(!$doc)throw new HttpError(404,'Order not found.');return success($doc);}
    public function createOrder(array $body):array {
        return $this->store->transaction(function()use($body){
            if(($this->settings()[1]['data']['onlineOrdersEnabled']??true)===false)throw new HttpError(403,'Online orders are currently disabled.');
            foreach(['customerName','mobileNumber','deliveryAddress']as $key)if(empty(trim((string)($body[$key]??''))))throw new HttpError(400,'Customer name, mobile number and delivery address are required.');
            if(empty($body['items'])||!is_array($body['items']))throw new HttpError(400,'At least one menu item is required.');
            $items=[];$total=0;
            foreach($body['items']as $item){
                $menu=$this->store->get('websitemenus',(string)($item['menuItemId']??''));
                if(!$menu||empty($menu['isAvailable']))throw new HttpError(400,'One or more selected menu items are unavailable.');
                $quantity=filter_var($item['quantity']??null,FILTER_VALIDATE_INT);if($quantity===false||$quantity<1)throw new HttpError(400,'Invalid item quantity.');
                $meal=$menu['mealType']==='Both'?($item['mealType']??''):$menu['mealType'];
                if(!in_array($meal,['Lunch','Dinner'],true))throw new HttpError(400,'Please select Lunch or Dinner for '.$menu['name'].'.');
                $items[]=['menuItemId'=>$menu['_id'],'name'=>$menu['name'],'price'=>(float)$menu['price'],'quantity'=>$quantity,'mealType'=>$meal];$total+=(float)$menu['price']*$quantity;
            }
            $doc=['customerName'=>trim($body['customerName']),'mobileNumber'=>trim($body['mobileNumber']),'email'=>trim((string)($body['email']??'')),'deliveryAddress'=>trim($body['deliveryAddress']),'items'=>$items,'orderDate'=>isoDate($body['orderDate']??'now'),'specialInstructions'=>trim((string)($body['specialInstructions']??'')),'totalAmount'=>$total,'paymentStatus'=>'Pending','orderStatus'=>'Pending'];
            return success($this->store->put('websiteorders',$doc,true),'Online order placed successfully.',201);
        });
    }
    public function updateOrder(string $id,array $body):array {
        return $this->store->transaction(function()use($id,$body){$doc=$this->store->get('websiteorders',$id);if(!$doc)throw new HttpError(404,'Order not found.');
            if (($doc['channel']??'')==='web-prepaid') throw new HttpError(409,'Use the verified delivery action.');
            foreach(['orderStatus'=>['Pending','Confirmed','Preparing','Out for Delivery','Delivered','Cancelled'],'paymentStatus'=>['Pending','Paid','Failed','Not Required']]as $field=>$values)if(isset($body[$field])){if(!in_array($body[$field],$values,true))throw new HttpError(400,'Invalid '.$field);$doc[$field]=$body[$field];}
            foreach(['specialInstructions','deliveryAddress']as $field)if(array_key_exists($field,$body))$doc[$field]=trim((string)$body[$field]);
            return success($this->store->put('websiteorders',$doc),'Order updated successfully.');
        });
    }
    public function remove(string $collection,string $id,string $label):array {
        return $this->store->transaction(function()use($collection,$id,$label){if ($collection==='websiteorders' && ($this->store->get($collection,$id)['channel']??'')==='web-prepaid') throw new HttpError(409,'Payment evidence is retained.');if(!$this->store->delete($collection,$id))throw new HttpError(404,$label.' not found.');return [200,['success'=>true,'message'=>$label.' deleted successfully.']];});
    }
}
