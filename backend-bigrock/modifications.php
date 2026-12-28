<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/read-models.php';
require_once __DIR__.'/billing.php';
require_once __DIR__.'/approved-extras.php';
final class Modifications {
    private const DEFAULTS=['adminWhatsAppNumber1'=>'','adminWhatsAppNumber2'=>'','lunchCutoffTime'=>'10:30','dinnerCutoffTime'=>'17:00','skipTiffinEnabled'=>true,'extraTiffinEnabled'=>true,'mealModificationEnabled'=>true,'otherRequestEnabled'=>true];
    public const REVIEW_TEMPLATE = 'om_tiffin_modification_review_v2';
    public const REVIEW_TEMPLATE_V3 = 'om_tiffin_modification_review_v3';
    // The exact body submitted to Meta. Values stay on one line because WhatsApp rejects line breaks inside them.
    public const REVIEW_BODY_V3 = "*Tiffin modification request*\n\nRequest: {{1}}\nSubmitted: {{2}}\n\n*Customer*\nName: {{3}}\nCustomer ID: {{4}}\nRegular plan: {{5}} (information only)\n\n*Service*\nDate: {{6}}\nMeal: {{7}}\nRequest type: {{8}}\n\n*Requested items*\nExtra tiffins: {{9}}\nOther items: {{10}}\n*Total amount: INR {{11}}*\n\nCustomer note: {{12}}\n\nPlease approve or reject this request. The regular plan stays unchanged.";
    public const DECISION_TEMPLATE = 'om_tiffin_modification_decision_v2';
    public const DELIVERIES = 'customermodificationdeliveries';
    public const PRODUCT_AUDIT = 'modificationproductaudit';
    private readonly ApprovedExtras $extras;
    public function __construct(private readonly Store $store, private readonly array $runtime = []){$this->extras=new ApprovedExtras($store,$runtime);}
    public function settings():array{return success($this->store->all('tiffinmodificationsettings')[0]??self::DEFAULTS);}
    private static function truthy(mixed $v):bool{return !($v===null||$v===false||$v===0||$v===0.0||$v==='');}
    public function updateSettings(array $body):array {
        $updates=[];
        foreach(self::DEFAULTS as $key=>$default){
            $value=$body[$key]??$default;
            if(str_starts_with($key,'adminWhatsAppNumber')){
                if(!is_scalar($value))throw new HttpError(400,'Invalid admin WhatsApp number.');
                $value=preg_replace('/\s+/u','',trim((string)$value));
                if($value!==''&&!preg_match('/^(?:\+91)?[6-9]\d{9}$/D',$value))throw new HttpError(400,'Admin WhatsApp Number '.substr($key,-1).' must be a valid Indian mobile number.');
            }elseif(str_ends_with($key,'CutoffTime')){
                if(!is_string($value)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$value))throw new HttpError(400,'Invalid '.(str_starts_with($key,'lunch')?'lunch':'dinner').' cutoff time.');
            }else $value=self::truthy($value);
            $updates[$key]=$value;
        }
        return $this->store->transaction(function()use($updates){$existing=$this->store->all('tiffinmodificationsettings')[0]??null;$doc=$this->store->put('tiffinmodificationsettings',array_replace($existing??[],$updates),$existing===null);return success($doc,'Modification settings updated successfully.');});
    }
    // Only modification-specific overrides live in modification settings. Deleted products are left out unless asked for.
    private function products(array $settings,bool $archived=false):array {
        $items=[];
        foreach($this->store->all('websitemenus') as $menu){
            if(!empty($menu['archivedAt'])||!($menu['active']??true)||empty($menu['isAvailable']))continue;
            $items[$menu['_id']]=only($menu,['name','description','itemKind','mealType','unit','category','price','sortOrder','isAvailable']);
        }
        foreach($settings['requestProducts']??[] as $item){
            if(!empty($item['linked'])&&!isset($items[$item['_id']]))continue;
            if(!$archived&&!empty($item['archived'])){unset($items[$item['_id']]);continue;}
            $items[$item['_id']]=$item;
        }
        return $items;
    }
    public function productList():array {
        $settings=$this->settings()[1]['data'];$names=[];
        $who=function(?string $id)use(&$names):string{return $names[$id??'']??=($id===null?null:$this->store->get('admins',$id)['name']??null)??'Admin';};
        $result=success(sorted(array_values($this->products($settings)),['sortOrder'=>1,'name'=>1]));
        $gone=array_filter($settings['requestProducts']??[],fn($i)=>!empty($i['archived']));
        $result[1]['archived']=array_map(fn($i)=>[...only($i,['name','category','unit','itemKind','mealType','price','version']),
            'hidden'=>!$i['archived']['wasAvailable'],'deletedAt'=>$i['archived']['at'],'deletedBy'=>$who($i['archived']['by'])],sorted(array_values($gone),['name'=>1]));
        $result[1]['history']=array_map(fn($a)=>['_id'=>$a['_id'],'action'=>$a['action'],'name'=>($a['after']??$a['before'])['name'],'by'=>$who($a['actor']),'at'=>$a['at'],'changes'=>self::changes($a)],
            array_slice(sorted($this->store->all(self::PRODUCT_AUDIT),['at'=>-1]),0,20));
        return $result;
    }
    private static function changes(array $audit):array {
        $changes=[];
        if($audit['action']==='EDITED')foreach(['name','category','unit','itemKind','mealType','price','sortOrder','isAvailable'] as $key)
            if(($audit['before'][$key]??null)!=($audit['after'][$key]??null))$changes[]=['field'=>$key,'from'=>$audit['before'][$key]??null,'to'=>$audit['after'][$key]??null];
        return $changes;
    }
    private function auditProduct(string $action,string $id,?array $before,?array $after,string $actor):void {
        $this->store->prepareCollections([self::PRODUCT_AUDIT]);
        $this->store->put(self::PRODUCT_AUDIT,['action'=>$action,'target'=>$id,'before'=>$before,'after'=>$after,'actor'=>$actor,'at'=>(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z')],true);
    }
    private static function assertUnlisted(array $items,string $id,string $name,?string $meal):void {
        foreach($items as $other)if($other['_id']!==$id&&mb_strtolower(trim($other['name']))===mb_strtolower(trim($name))
            &&($other['mealType']===$meal||in_array('Both',[$other['mealType'],$meal],true)))
            throw new HttpError(409,'This product is already listed for the meal.');
    }
    /** Deleting only removes a product from this catalogue. The website menu, plans, requests and bills are not touched. */
    public function archiveProduct(string $id,array $body,string $actor):array {
        return $this->store->transaction(function()use($id,$body,$actor){
            $settings=$this->store->all('tiffinmodificationsettings')[0]??null;$doc=$settings??self::DEFAULTS;
            $item=$this->products($doc)[$id]??throw new HttpError(409,'Product unavailable. Refresh the list.');
            if(($body['version']??null)!==($item['version']??0))throw new HttpError(409,'Product changed. Refresh the list.');
            $saved=isset($doc['requestProducts'][$id]);
            // Also marked unavailable, so a release without this feature keeps it away from customers.
            $doc['requestProducts'][$id]=[...$item,'linked'=>$item['linked']??true,'version'=>($item['version']??0)+1,'isAvailable'=>false,
                'archived'=>['at'=>gmdate('c'),'by'=>$actor,'wasAvailable'=>!empty($item['isAvailable']),'wasSaved'=>$saved],'updatedAt'=>gmdate('c'),'updatedBy'=>$actor];
            $this->store->put('tiffinmodificationsettings',$doc,$settings===null);
            $this->auditProduct('DELETED',$id,$item,$doc['requestProducts'][$id],$actor);
            return success(['_id'=>$id],'Item deleted from Tiffin Modifications.');
        });
    }
    /** Returns a deleted product with the price and shown or hidden state it had before. */
    public function restoreProduct(string $id,array $body,string $actor):array {
        return $this->store->transaction(function()use($id,$body,$actor){
            $doc=$this->store->all('tiffinmodificationsettings')[0]??[];$item=$doc['requestProducts'][$id]??[];
            if(empty($item['archived']))throw new HttpError(409,'Product is not archived. Refresh the list.');
            if(($body['version']??null)!==$item['version'])throw new HttpError(409,'Product changed. Refresh the list.');
            if(!isset($this->products($doc,true)[$id]))throw new HttpError(409,'Its website menu item is unavailable, so it cannot be restored now.');
            self::assertUnlisted($this->products($doc),$id,$item['name'],$item['mealType']??null);
            $was=$item['archived'];$before=$item;unset($item['archived']);
            if($was['wasSaved'])$doc['requestProducts'][$id]=[...$item,'isAvailable'=>$was['wasAvailable'],'version'=>$item['version']+1,'updatedAt'=>gmdate('c'),'updatedBy'=>$actor];
            else unset($doc['requestProducts'][$id]); // It followed the website menu before, so it does again.
            $this->store->put('tiffinmodificationsettings',$doc);
            $this->auditProduct('RESTORED',$id,$before,$this->products($doc)[$id],$actor);
            return success(['_id'=>$id],'Item restored.');
        });
    }
    /**
     * The customer's own lunch and dinner rates for one service day, or null with a reason.
     * A saved daily entry keeps the rates it is billed at. Otherwise these are the rates billing would use now.
     * There is never a default amount.
     */
    public function planRates(array $customer,string $day):array {
        $plan=($customer['status']??null)==='Active'&&in_array($customer['mealType']??null,['Lunch','Dinner','Both','Breakfast'],true)?$customer['mealType']:null;
        $entry=sorted($this->store->find('dailyentries',fn($d)=>$d['customer']===$customer['_id']&&substr($d['date'],0,10)===$day),['createdAt'=>1])[0]??[];
        $rates=$entry['walletBasis']['rates']??$entry['entryRates']??null;$source=$rates===null?'plan':'dailyentry';
        try{$rates??=(new Wallet($this->store))->rates($customer);}catch(HttpError){$rates=[];}
        $result=['day'=>$day,'plan'=>$plan,'source'=>$source];
        foreach(['Lunch','Dinner'] as $meal){
            $rate=$rates[strtolower($meal)]??null;$covered=in_array($plan,[$meal,'Both'],true);
            $result[strtolower($meal).'Paise']=$covered&&is_int($rate)&&$rate>0?$rate:null;
            $result[strtolower($meal).'Message']=$plan===null?'Your tiffin plan is not active, so extra tiffins cannot be priced. Please contact OM Tiffin Service.'
                :(!$covered?'Your plan does not include '.strtolower($meal).', so an extra '.strtolower($meal).' tiffin has no plan rate.'
                :($result[strtolower($meal).'Paise']===null?'Your '.strtolower($meal).' plan rate is not set. Please contact OM Tiffin Service.':null));
        }
        return $result;
    }
    private static function mealOf(array $product,string $meal):?string {
        if(in_array($meal,['Lunch','Dinner'],true))return $meal;
        return in_array($product['mealType']??null,['Lunch','Dinner'],true)?$product['mealType']:null;
    }
    /** Tiffins cost the customer's own plan rate. Items keep their configured rate. */
    private static function priced(array $product,array $rates,string $meal):array {
        if(($product['itemKind']??null)!=='tiffin')return [...$product,'rateSource'=>'item'];
        $meal=self::mealOf($product,$meal);$paise=$meal===null?null:$rates[strtolower($meal).'Paise'];
        if($meal!==null&&preg_match('/^Regular (?:Lunch|Dinner) Tiffin$/iD',trim($product['name'])))$product['name']='Extra '.$meal.' Tiffin';
        return [...$product,'price'=>$paise===null?null:$paise/100,'rateSource'=>'plan','unavailable'=>$paise===null?($meal===null?'Request lunch and dinner separately.':$rates[strtolower($meal).'Message']):null];
    }
    private static function offered(array $item,string $type,string $meal):bool {
        // A line must be a known tiffin or item before it can be priced.
        if(empty($item['isAvailable'])||!in_array($item['itemKind']??null,['tiffin','extra'],true))return false;
        // Changing a meal offers items only. Another whole tiffin is an Extra Tiffin request.
        if($type==='MEAL_MODIFICATION'&&$item['itemKind']!=='extra')return false;
        if($meal==='Both')return $type==='MEAL_MODIFICATION'&&in_array($item['mealType']??null,['Lunch','Dinner','Both'],true);
        return in_array($item['mealType']??null,[$meal,'Both'],true);
    }
    /** The signed-in customer's list for one service day. */
    public function customerProducts(string $customerId,array $query):array {
        $meal=$query['meal']??null;$type=$query['type']??'EXTRA_TIFFIN';
        if(!in_array($type,['EXTRA_TIFFIN','MEAL_MODIFICATION'],true))throw new HttpError(400,'Invalid modification request type.');
        if(!in_array($meal,$type==='EXTRA_TIFFIN'?['Lunch','Dinner']:['Lunch','Dinner','Both'],true))throw new HttpError(400,'Select lunch or dinner.');
        $date=$query['date']??(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if(!is_string($date)||$date==='')throw new HttpError(400,'Select a service date.');
        $customer=$this->store->get('tiffins',$customerId)??throw new HttpError(404,'Customer profile not found.');
        $rates=$this->planRates($customer,dayKey($date));
        $items=array_filter($this->products($this->settings()[1]['data']),fn($i)=>self::offered($i,$type,$meal));
        $rows=array_map(fn($i)=>self::priced($i,$rates,$meal),sorted(array_values($items),['sortOrder'=>1,'name'=>1]));
        // Pages opened before this release read a missing price as zero, so an unpriced tiffin is explained in the plan instead.
        $rows=array_values(array_filter($rows,fn($i)=>is_numeric($i['price']??null)));
        $result=success(array_map(fn($i)=>only($i,['name','description','price','itemKind','mealType','unit','category','isAvailable','version','rateSource']),$rows));
        $result[1]['plan']=$rates;
        return $result;
    }
    /** Rates that moved between the request and its review. Requests without a pricing snapshot are not compared. */
    private function rateChanges(array $request):array {
        if(!isset($request['pricing'])||($request['status']??null)!=='PENDING')return [];
        $customer=$this->store->get('tiffins',$request['customer']);
        $rates=$this->planRates($customer??['_id'=>$request['customer']],$request['pricing']['day']);
        // A product deleted after the request keeps its agreed price, so the request can still be decided.
        $catalog=$this->products($this->settings()[1]['data'],true);$changes=[];
        foreach($request['items'] as $item){
            if($item['rateSource']==='plan')$now=$rates[strtolower($item['rateMeal']).'Paise'];
            else{$price=$catalog[$item['menuItem']]['price']??null;$now=is_numeric($price)?Wallet::paise($price):null;}
            $was=Wallet::paise($item['price']);
            if($now!==$was)$changes[]=['item'=>$item['_id'],'name'=>$item['name'],'requestedPaise'=>$was,'currentPaise'=>$now];
        }
        return $changes;
    }
    private function reviewed(array $request):array {
        $changes=$this->rateChanges($request);return $changes?[...$request,'rateReview'=>$changes]:$request;
    }
    public function saveProduct(array $body,string $actor):array {
        foreach(['name'=>70,'category'=>50,'unit'=>24] as $key=>$size){
            if(!is_string($body[$key]??null)||trim($body[$key])===''||mb_strlen($body[$key])>$size||preg_match('/[[:cntrl:]]/',$body[$key]))
                throw new HttpError(400,'Check product name, category and unit.');
        }
        if(!in_array($body['itemKind']??null,['tiffin','extra'],true)||!in_array($body['mealType']??null,['Lunch','Dinner','Both'],true)
            ||!is_bool($body['isAvailable']??null)||!is_int($body['sortOrder']??null)||$body['sortOrder']<0||$body['sortOrder']>9999
            ||!is_string($body['price']??null)||!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D',$body['price'])||(float)$body['price']<=0)
            throw new HttpError(400,'Check meal, type, price and display order.');
        return $this->store->transaction(function()use($body,$actor){
            $settings=$this->store->all('tiffinmodificationsettings')[0]??null;
            $doc=$settings??self::DEFAULTS;
            $items=$this->products($doc);
            $id=$body['_id']??bin2hex(random_bytes(12));
            if(!is_string($id)||isset($body['_id'])&&!isset($items[$id]))throw new HttpError(409,'Product unavailable. Refresh the list.');
            $prev=$items[$id]??[];
            if(($prev['version']??0)!==($body['version']??0))throw new HttpError(409,'Product changed. Refresh the list.');
            self::assertUnlisted($items,$id,$body['name'],$body['mealType']);
            $item=['_id'=>$id,'name'=>trim($body['name']),'unit'=>trim($body['unit']),'category'=>trim($body['category']),
                'price'=>(float)$body['price'],'itemKind'=>$body['itemKind'],'mealType'=>$body['mealType'],'isAvailable'=>$body['isAvailable'],
                'sortOrder'=>$body['sortOrder'],'linked'=>$prev['linked']??isset($body['_id']),'version'=>($prev['version']??0)+1];
            $doc['requestProducts'][$id]=$item;
            $doc['requestProducts'][$id]['updatedAt']=gmdate('c');
            $doc['requestProducts'][$id]['updatedBy']=$actor;
            $this->store->put('tiffinmodificationsettings',$doc,$settings===null);
            $this->auditProduct($prev?'EDITED':'ADDED',$id,$prev?:null,$item,$actor);
            return success($item);
        });
    }
    public function requests(?string $id=null):array {
        $r=new ReadModels($this->store);
        if($id!==null){$doc=$this->store->get('customermodificationrequests',$id);if(!$doc)throw new HttpError(404,'Modification request not found.');return success($r->populate($this->reviewed($doc),'customer','tiffins',['customerName','phone','barcode','mealType','status','address']));}
        $items=sorted($this->store->all('customermodificationrequests'),['requestDate'=>-1,'createdAt'=>-1]);
        return success(ApprovedExtras::attach($this->store,array_map(fn($doc)=>$r->populate($this->reviewed($doc),'customer','tiffins',['customerName','phone','barcode','mealType','status']),$items),true));
    }
    private static function phone(string $value):?string{$value=preg_replace('/\D/','',$value);if(strlen($value)===10)return '91'.$value;return strlen($value)>=11?$value:null;}
    private function adminNumbers(array $settings): array {
        return array_values(array_unique(array_filter([self::phone($settings['adminWhatsAppNumber1']??''),self::phone($settings['adminWhatsAppNumber2']??'')])));
    }

    private function notice(array $request,array $customer,array $settings,?string $decision):bool {
        $types=['SKIP_TIFFIN'=>'Skip Tiffin','EXTRA_TIFFIN'=>'Extra Tiffin','MEAL_MODIFICATION'=>'Meal Modification','OTHER'=>'Other'];$meals=['BREAKFAST'=>'Breakfast','LUNCH'=>'Lunch','DINNER'=>'Dinner','BOTH'=>'Lunch + Dinner','ALL'=>'All Meals'];
        $date=(new \DateTimeImmutable($request['requestDate']))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d/m/Y');$type=$types[$request['requestType']]??$request['requestType'];$meal=$meals[$request['meal']]??$request['meal'];
        $items=implode(', ',array_map(fn($item)=>($item['name']??'Item').' x '.($item['quantity']??1),$request['items']??[])) ?: 'None';
        $reference='TIF-'.strtoupper(substr($request['_id'],-8));
        $lines=[];
        $paise=0;
        foreach($request['items']??[] as $item){
            $rate=(int)round($item['price']*100);
            $line=$rate*$item['quantity'];
            $paise+=$line;
            $lines[]=sprintf('%s x %d %s @ INR %.2f = INR %.2f',$item['name'],$item['quantity'],$item['unit']??'',$rate/100,$line/100);
        }
        $amount=number_format($paise/100,2,'.','');
        $breakdown=implode('; ',$lines)?:$items;
        if(mb_strlen($breakdown)>160)$breakdown=count($lines).' lines. See request '.$reference.' for item details.';
        $flags=$this->runtime['modificationWhatsApp']??[];
        $buttons=[];
        if($decision===null){
            $recipients=$this->adminNumbers($settings);
            $template=($flags['reviewTemplateApproved']??false)===true ? self::REVIEW_TEMPLATE : 'om_tiffin_modification_approval';
            $submitted=isset($request['createdAt'])?(new \DateTimeImmutable($request['createdAt']))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d/m/Y H:i').' IST':null;
            $reviewRef=$reference.($submitted?' submitted '.$submitted:'');
            $identity=($customer['barcode']??'N/A').' | Plan '.($request['planAtRequest']??'unavailable');
            $values=$template===self::REVIEW_TEMPLATE
                ? [$reviewRef,$customer['customerName']??'Customer',$identity,$date,$meal,$type,$breakdown,$amount,$request['description']?:'None']
                : [$customer['customerName']??'Customer',$customer['phone']??'N/A',$customer['address']??'N/A',$date,$type,$meal,$reference.' | '.$items.' | INR '.$amount.' | '.($request['description']?:'No description')];
            $buttons=['APPROVE'];
            if($template===self::REVIEW_TEMPLATE)$buttons[]='REJECT';
            if(($flags['reviewTemplateV3Approved']??false)===true){
                $template=self::REVIEW_TEMPLATE_V3;$buttons=['APPROVE','REJECT'];
                $values=self::reviewValues([$reference,$submitted??'Not recorded',$customer['customerName']??'Customer',$customer['barcode']??'N/A',$request['planAtRequest']??'Not available',$date,$meal,$type],$request['items']??[],$amount,(string)($request['description']??''));
            }
        } else {
            $recipients=array_filter([self::phone($customer['phone']??'')]);
            $template=($flags['decisionTemplateApproved']??false)===true ? self::DECISION_TEMPLATE : 'om_tiffin_modification_approved';
            if($template!==self::DECISION_TEMPLATE&&$decision==='REJECTED')return false;
            $note=$request['adminRemark']?:'No additional note';
            $values=$template===self::DECISION_TEMPLATE
                ? [$reference,ucfirst(strtolower($decision)),$date,$meal,$type,$breakdown,$decision==='APPROVED'?$amount:'0.00',$note]
                : [$date,$type.' | '.$items.' | INR '.$amount.' | '.$reference,$meal];
        }
        $components=[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>self::templateValue((string)$v)],$values)]];
        foreach($buttons as $index=>$button)$components[]=['type'=>'button','sub_type'=>'quick_reply','index'=>(string)$index,'parameters'=>[['type'=>'payload','payload'=>$button.':'.$request['_id']]]];
        foreach($recipients as $recipient){
            $kind=$decision===null?'admin':strtolower($decision);
            $this->store->queue('modification:'.$request['_id'].':'.$kind.':'.$recipient,['kind'=>'modification-'.$kind,'requestId'=>$request['_id'],'to'=>$recipient,'templateName'=>$template,'languageCode'=>'en_GB','components'=>$components,'actions'=>$buttons]);
        }
        return count($recipients)>0;
    }

    /** Twelve values for the v3 body, kept inside WhatsApp's 1024 character limit. */
    private static function reviewValues(array $head,array $items,string $amount,string $note):array {
        $groups=['tiffin'=>[],'other'=>[]];
        foreach($items as $item){
            $rate=(int)round($item['price']*100);
            $groups[($item['itemKind']??null)==='tiffin'?'tiffin':'other'][]=sprintf('%s: %d%s x INR %.2f = INR %.2f',$item['name'],$item['quantity'],($item['unit']??'')===''?'':' '.$item['unit'],$rate/100,$rate*$item['quantity']/100);
        }
        $head[2]=mb_substr($head[2],0,50);
        $list=function(array $lines,int $limit):string{
            if(!$lines)return 'None';
            $text=implode(' | ',array_map(fn($line,$i)=>count($lines)>1?($i+1).') '.$line:$line,$lines,array_keys($lines)));
            // Never cut a rate or amount in half. The full list is always in the admin panel.
            return mb_strlen($text)<=$limit?$text:count($lines).' lines, see the admin panel for item details';
        };
        $note=trim(preg_replace('/\s+/u',' ',$note)??'')?:'None';
        $values=[...$head,$list($groups['tiffin'],160),$list($groups['other'],160),$amount,mb_strlen($note)>80?mb_substr($note,0,77).'...':$note];
        return $values;
    }

    private static function templateValue(string $value): string {
        $value=trim(preg_replace('/\s+/u',' ',$value)??'');
        return $value===''?'N/A':mb_substr($value,0,160);
    }

    public function eligibleNotification(array $payload): bool {
        $request=$this->store->get('customermodificationrequests',$payload['requestId']??'');
        if(!$request)return false;
        $kind=$payload['kind']??'';
        if($kind==='modification-admin')return $request['status']==='PENDING'&&in_array($payload['to'],$this->adminNumbers($this->settings()[1]['data']),true);
        $expected=$kind==='modification-approved'?'APPROVED':'REJECTED';
        $customer=$this->store->get('tiffins',$request['customer']);
        return ($request['status']===$expected||($expected==='APPROVED'&&$request['status']==='COMPLETED'))
            && self::phone($customer['phone']??'')===$payload['to'];
    }

    public function respondToButton(string $phone,string $context,string $button): bool {
        if(!preg_match('/^(APPROVE|REJECT)(?::([a-f0-9]{24}))?$/D',$button,$parts))return false;
        $phone=self::phone($phone);
        if(!in_array($phone,$this->adminNumbers($this->settings()[1]['data']),true))return false;
        $action=$this->store->first('customermodificationwhatsappactions',fn($row)=>($row['whatsappMessageId']??null)===$context&&($row['adminPhone']??null)===$phone);
        if(!$action||$action['status']!=='PENDING'||!in_array($parts[1],$action['actions']??[$action['action']??null],true))return false;
        $id=$action['request'];
        if(isset($parts[2])&&$parts[2]!==$id)return false;
        if(isset($action['actions'])&&!isset($parts[2]))return false;
        $expires=$action['expiresAt']??((int)strtotime($action['createdAt']??'')+86400);
        $request=$this->store->get('customermodificationrequests',$id);
        if($expires<=time()||($request['status']??null)!=='PENDING')return false;
        // A changed rate needs a decision in the admin panel, so the button leaves the request pending.
        if($parts[1]==='APPROVE'&&$this->rateChanges($request))return false;
        $this->status($id,['status'=>$parts[1]==='APPROVE'?'APPROVED':'REJECTED'],null);
        $this->store->put('customermodificationwhatsappactions',[...$action,'status'=>'USED','usedAt'=>gmdate(DATE_ATOM)]);
        return true;
    }
    public function create(string $customerId,array $body,?\DateTimeImmutable $now=null):array {
        $type=$body['requestType']??null;$meal=$body['meal']??'ALL';$description=(string)($body['description']??'');
        if(!in_array($type,['SKIP_TIFFIN','EXTRA_TIFFIN','MEAL_MODIFICATION','OTHER'],true))throw new HttpError(400,'Invalid modification request type.');
        if(!in_array($meal,['BREAKFAST','LUNCH','DINNER','BOTH','ALL'],true))throw new HttpError(400,'Invalid meal selection.');
        if(empty($body['requestDate']))throw new HttpError(400,'Request date is required.');
        $day=dayKey((string)$body['requestDate']);$now=($now??new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Asia/Kolkata'));
        if($day<$now->format('Y-m-d'))throw new HttpError(400,'Past date modification requests are not allowed.');
        preg_match_all('/./us',$description,$chars);$length=0;foreach($chars[0]as $char)$length+=strlen($char)===4?2:1;
        if($length>1000)throw new HttpError(400,'Description cannot exceed 1000 characters.');
        return $this->store->transaction(function()use($customerId,$body,$type,$meal,$description,$day,$now){
            $customer=$this->store->get('tiffins',$customerId);if(!$customer)throw new HttpError(404,'Customer profile not found.');
            $settings=$this->settings()[1]['data'];$flags=['SKIP_TIFFIN'=>'skipTiffinEnabled','EXTRA_TIFFIN'=>'extraTiffinEnabled','MEAL_MODIFICATION'=>'mealModificationEnabled','OTHER'=>'otherRequestEnabled'];
            if(empty($settings[$flags[$type]]))throw new HttpError(403,'This modification request type is currently disabled.');
            foreach(['LUNCH'=>['lunchCutoffTime','Lunch'],'DINNER'=>['dinnerCutoffTime','Dinner']]as $choice=>[$key,$label])if(in_array($meal,[$choice,'BOTH','ALL'],true)){
                $cutoff=$settings[$key]??self::DEFAULTS[$key];if($day===$now->format('Y-m-d')&&$now->format('H:i')>=$cutoff)throw new HttpError(400,$label." modification window is closed. Today's cutoff time was ".$cutoff.' IST.',['code'=>'MODIFICATION_CUTOFF_PASSED']);
            }
            $items=[];
            if(in_array($type,['EXTRA_TIFFIN','MEAL_MODIFICATION'],true)){
                if(!is_array($body['items']??null)||!$body['items'])throw new HttpError(400,'Please select at least one menu item.');
                $catalog=$this->products($settings);$rates=$this->planRates($customer,$day);
                $choice=['LUNCH'=>'Lunch','DINNER'=>'Dinner','BOTH'=>'Both'][$meal]??'';
                $seen=[];$sums=['tiffinPaise'=>0,'itemPaise'=>0];
                foreach($body['items'] as $item){
                    if(!is_array($item)||empty($item['menuItem'])||!is_numeric($item['quantity']??null)||(float)$item['quantity']!=(int)$item['quantity']||(int)$item['quantity']<1||(int)$item['quantity']>1000000)throw new HttpError(400,'Invalid item or quantity.');
                    $key=$item['menuItem'];
                    if(!is_string($key)||isset($seen[$key]))throw new HttpError(400,'Invalid or duplicate product.');
                    $seen[$key]=true;
                    $menu=$catalog[$key]??null;
                    if(!$menu||empty($menu['isAvailable']))throw new HttpError(400,'One or more selected menu items are unavailable.');
                    if(!empty($menu['version'])&&(($item['version']??null)!==$menu['version']||!isset($item['expectedPaise'])))throw new HttpError(409,'Product changed. Reload before confirming.');
                    if(!in_array($menu['itemKind']??null,['tiffin','extra'],true))throw new HttpError(409,'Product is not ready for extra orders. Refresh the list.');
                    if(!self::offered($menu,$type,$choice))throw new HttpError(400,'Menu item "'.$menu['name'].'" is not available for the selected meal.');
                    $menu=self::priced($menu,$rates,$choice);$tiffin=$menu['rateSource']==='plan';
                    if($tiffin&&$menu['price']===null)throw new HttpError(409,$menu['unavailable'],['code'=>'PLAN_RATE_UNAVAILABLE']);
                    if(!is_numeric($menu['price']??null)||$menu['price']<0||!is_finite((float)$menu['price']))throw new HttpError(409,'Invalid product price.');
                    $paise=Wallet::paise($menu['price']);
                    // The customer must have seen this exact plan rate.
                    if(($tiffin||array_key_exists('expectedPaise',$item))&&($item['expectedPaise']??null)!==$paise)throw new HttpError(409,'Price changed. Refresh and review the request.',['code'=>'PRICE_CHANGED']);
                    $sums[$tiffin?'tiffinPaise':'itemPaise']+=$paise*(int)$item['quantity'];
                    $items[]=['_id'=>bin2hex(random_bytes(12)),'menuItem'=>$menu['_id'],'unit'=>$menu['unit']??'','itemKind'=>$menu['itemKind']??null,'version'=>$menu['version']??0,'name'=>$menu['name'],'price'=>money($menu['price']),'quantity'=>(int)$item['quantity'],
                        'rateSource'=>$menu['rateSource'],...($tiffin?['rateMeal'=>self::mealOf($menu,$choice)]:[])];
                }
                if(!$items)throw new HttpError(400,'Please select valid menu items and quantities.');
            }
            $date=(new \DateTimeImmutable($day.'T00:00:00+05:30'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
            if($this->store->first('customermodificationrequests',fn($d)=>($d['customer']??null)===$customerId&&($d['requestDate']??null)===$date&&($d['status']??null)==='PENDING'))throw new HttpError(409,'A pending modification request already exists for this date.');
            $plan=($customer['status']??null)==='Active'&&in_array($customer['mealType']??null,['Lunch','Dinner','Both','Breakfast'],true)?$customer['mealType']:null;
            $request=$this->store->put('customermodificationrequests',['planAtRequest'=>$plan,'customer'=>$customerId,'requestType'=>$type,'requestDate'=>$date,'meal'=>$meal,'description'=>trim($description),'items'=>$items,'status'=>'PENDING','adminRemark'=>'','completedAt'=>null,'reviewedAt'=>null,'reviewedBy'=>null,
                ...($items?['pricing'=>[...array_intersect_key($rates,array_flip(['day','plan','source','lunchPaise','dinnerPaise'])),...$sums,'totalPaise'=>array_sum($sums),'resolvedAt'=>gmdate(DATE_ATOM)]]:[]),
                ...($type==='EXTRA_TIFFIN'&&$this->extras->enabled()?['extraPosting'=>true]:[])],true);
            $this->notice($request,$customer,$settings,null);
            return success($request,'Modification request submitted successfully.',201);
        });
    }
    public function status(string $id,array $body,?string $admin):array {
        $status=$body['status']??null;if(!in_array($status,['APPROVED','REJECTED','COMPLETED'],true))throw new HttpError(400,'Invalid status.');
        return $this->store->transaction(function()use($id,$body,$status,$admin){
            $request=$this->store->get('customermodificationrequests',$id);if(!$request)throw new HttpError(404,'Modification request not found.');
            if($request['status']==='COMPLETED')throw new HttpError(400,'Completed requests cannot be modified.');
            $already=$status==='APPROVED'&&$request['status']==='APPROVED';
            if(!$already){
                if($status==='COMPLETED'&&$request['status']!=='APPROVED')throw new HttpError(400,'Only approved requests can be marked as completed.');
                if($request['status']!=='PENDING'&&$status!=='COMPLETED')throw new HttpError(400,'Only pending requests can be approved or rejected.');
                if($status==='APPROVED'&&($changes=$this->rateChanges($request))){
                    // The requested amount is never changed silently. An admin accepts exactly that amount or rejects it.
                    if($admin===null||($body['acceptRequestedPaise']??null)!==$request['pricing']['totalPaise'])throw new HttpError(409,'A rate changed after this request was made. Review the rates before approving.',['code'=>'RATE_REVIEW_REQUIRED']);
                    $request['acceptedRates']=['changes'=>$changes,'totalPaise'=>$request['pricing']['totalPaise'],'by'=>$admin,'at'=>gmdate(DATE_ATOM)];
                }
                $request['status']=$status;$now=(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
                if($status==='COMPLETED')$request['completedAt']=$now;else{$request['reviewedAt']=$now;$request['reviewedBy']=$admin;}
            if($status!=='COMPLETED')$request['adminRemark']=trim((string)($body['adminRemark']??''));
                $request=$this->store->put('customermodificationrequests',$request);
                if($status==='APPROVED')$this->extras->post($request,$admin);
            }
            $queued=false;if(in_array($status,['APPROVED','REJECTED'],true)&&!$already){$customer=$this->store->get('tiffins',$request['customer']);if($customer)$queued=$this->notice($request,$customer,$this->settings()[1]['data'],$status);}
            $r=new ReadModels($this->store);$result=success($r->populate($request,'customer','tiffins',['customerName','phone','barcode','mealType','status']),$status==='APPROVED'?($already?'Modification request was already approved.':'Modification request approved successfully.'):'Modification request marked as '.strtolower($status).'.');
            if($status==='APPROVED')$result[1]['whatsapp']=['sent'=>false,'reason'=>$already?'ALREADY_APPROVED':($queued?'QUEUED':'CUSTOMER_PHONE_NOT_AVAILABLE')];return $result;
        });
    }
}
