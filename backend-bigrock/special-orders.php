<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/catering.php';

/** One aggregate per order. Conversion leaves the quotation and advances in place. */
final class SpecialOrders {
    const TABLE='specialorders';
    public function __construct(private Store $store) {}

    public static function text(mixed $v,int $max=200,bool $required=false):string {
        if (!is_string($v) || strlen($v)>$max || ($required && trim($v)===''))
            throw new HttpError(400,'Check required fields and text lengths.');
        return trim($v);
    }
    public static function money(mixed $v):int {
        if ((!is_string($v)&&!is_int($v)&&!is_float($v)) || !preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',(string)$v)) throw new HttpError(400,'Enter a non-negative amount with up to two decimals.');
        return Wallet::paise($v);
    }
    public static function local(string $stamp):string {
        return (new \DateTimeImmutable($stamp))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
    }
    public static function date(string $value,bool $time=false):string {
        $format=$time?'Y-m-d\TH:i':'Y-m-d';
        $parsed=\DateTimeImmutable::createFromFormat('!'.$format,$value,new \DateTimeZone('Asia/Kolkata'));
        if (!$parsed || $parsed->format($format)!==$value) throw new HttpError(400,'Check date and time.');
        return $value;
    }
    // Versioned manual rows only. Keep the original integral quotation path intact.
    private function manualLine(array $row):array {
        $unit=self::text($row['unit']??'',40,true);
        $base=self::text($row['baseUnit']??'',40,true);
        $units=['kg'=>['mass',1000],'g'=>['mass',1],'L'=>['volume',1000],'ml'=>['volume',1],
            'piece'=>['count',1],'dozen'=>['count',12]];
        [$family,$factor]=$units[$unit]??['custom',1];
        [$group,$divisor]=$units[$base]??['custom',1];
        if ($unit!==$base && ($family==='custom'||$family!==$group)) throw new HttpError(400,'Incompatible billing units.');
        $raw=$row['quantity']??null;
        if (!is_string($raw) || !preg_match('/^(\d{1,9})(?:\.(\d{1,3}))?$/D',$raw,$m)) throw new HttpError(400,'Use up to three quantity decimals.');
        $q=(int)$m[1]*1000+(int)str_pad($m[2]??'',3,'0');
        $rate=self::money($row['rate']??'');
        $scale=1000*$divisor;
        if (!$q || !$rate || $q*$factor>100000*$scale ||
            (($row['pricing']??'')==='package' && ($q%1000 || $unit!==$base)) ||
            (!in_array($family,['mass','volume'],true)&&$q%1000))
            throw new HttpError(400,'Check unit, positive rate and permitted quantity.');
        // Bound the product before multiplication. Round once to the nearest paise, half up.
        $price=$rate*$factor;
        if ($q>intdiv(1000000000*$scale,$price)) throw new HttpError(400,'Item amount exceeds the invoice limit.');
        $value=$q*$price;
        $linePaise=intdiv($value+intdiv($scale,2),$scale);
        $mode=$row['mode']??'quantity';
        if (!$linePaise || !in_array($mode,['quantity','amount'],true) ||
            ($mode==='amount' && ($value%$scale || self::money($row['requested']??'')!==$linePaise)) ||
            ($row['linePaise']??null)!==$linePaise) throw new HttpError(400,'Quantity, price and amount do not agree.');
        $productId=self::text($row['productId']??'',64);
        if ($productId!=='') {
            $product=$this->store->get('websitemenus',$productId);
            $today=self::local('now');
            if (!$product || !empty($product['archivedAt']) || !($product['active']??true)
                || (!empty($product['validFrom']) && substr($product['validFrom'],0,10)>$today)
                || (!empty($product['validUntil']) && substr($product['validUntil'],0,10)<$today)
                || ($product['revision']??0)!==($row['productRevision']??null)
                || ($product['name']??'')!==($row['description']??null)
                || (($product['unit']??'')!=='' && self::unitKey($product['unit'])!==$base)
                || (($row['meal']??'')!=='Special / Bulk' && !in_array($product['mealType']??'Both',[$row['meal'],'Both'],true)))
                throw new HttpError(409,'Product changed or unavailable. Select it again.');
        }
        return ['quantity'=>$raw,'unit'=>$unit,'rate'=>$rate/100,'baseUnit'=>$base,'linePaise'=>$linePaise,
            'productId'=>$productId,'mode'=>$mode];
    }
    private static function unitKey(string $unit):string {
        return match(strtolower(trim($unit))){
            'kg','kilogram','kilograms'=>'kg','g','gram','grams'=>'g','l','litre','liter'=>'L',
            'ml','millilitre','milliliter'=>'ml','piece','pieces','pc','pcs'=>'piece','dozen'=>'dozen',
            'box','plate','packet','tiffin'=>strtolower(trim($unit)),default=>trim($unit)
        };
    }

    private function verifyCustomer(array $data):void {
        if ($data['customerId']!=='') {
            $person=$this->store->get('tiffins',$data['customerId']);
            if (!$person || $person['customerName']!==$data['name'] || WalletTopUps::phone($person['phone']??'')!==WalletTopUps::phone($data['mobile']))
                throw new HttpError(409,'Refresh the selected customer.');
        }
        if (!preg_match('/^91[6-9]\d{9}$/D',WalletTopUps::phone($data['mobile'])) || ($data['email'] && !filter_var($data['email'],FILTER_VALIDATE_EMAIL)))
            throw new HttpError(400,'Check mobile and email.');
    }
    private function details(array $input,bool $quote):array {
        $type=$input['orderType']??'general';
        if ($type==='catering') {
            $data=(new Catering($this->store))->details($input,$quote);
            $this->verifyCustomer($data);
            return $data;
        }
        if ($type!=='general') throw new HttpError(400,'Choose an order type.');
        $data=[];
        foreach (['customerId','name','mobile','address','email','company','businessDetails','terms','notes','event'] as $key)
            $data[$key]=self::text($input[$key]??'',in_array($key,['terms','notes','address'])?1500:200,in_array($key,['name','mobile','address']));
        $this->verifyCustomer($data);
        $manual=!$quote && ($input['pricingVersion']??null)===2;
        if (!$manual && array_key_exists('pricingVersion',$input)) throw new HttpError(400,'Invalid pricing version.');
        $data['eventAt']=$manual && ($input['eventAt']??'')===''?'':self::date($input['eventAt']??'',true);
        if ($quote) {
            $data['validUntil']=self::date($input['validUntil']??'');
            if ($data['validUntil']<self::local('now')) throw new HttpError(400,'Quotation already expired.');
        }
        if (!is_array($input['items']??null) || !$input['items'] || count($input['items'])>100) throw new HttpError(400,'Enter 1 to 100 items.');
        $subtotal=0;
        foreach ($input['items'] as $row) {
            if (!is_array($row)) throw new HttpError(400,'Invalid item.');
            if ($manual) {
                if (!isset($row['pricing'])) throw new HttpError(400,'Choose pricing.');
                $line=$this->manualLine($row)+['description'=>self::text($row['description']??'',500,true)];
                $subtotal+=$line['linePaise'];
            } else {
                if (array_intersect(['linePaise','baseUnit','productId','mode'],array_keys($row))) throw new HttpError(400,'Check pricing version.');
                $qty=filter_var($row['quantity']??null,FILTER_VALIDATE_INT);
                if (!$qty || $qty<1 || $qty>100000) throw new HttpError(400,'Enter a positive whole quantity.');
                $rate=self::money($row['rate']??'');
                $subtotal+=$qty*$rate;
                $line=['description'=>self::text($row['description']??'',500,true),'quantity'=>$qty,
                    'unit'=>self::text($row['unit']??'',40,true),'rate'=>$rate/100];
            }
            if (isset($row['pricing'])) {
                $pricing=$row['pricing'];
                $meal=$row['meal']??'';
                if (!in_array($pricing,['package','item','extra'],true) || !in_array($meal,['Lunch','Dinner','Special / Bulk'],true)
                    || ($input['menuConfirmed']??false)!==true) throw new HttpError(400,'Confirm the agreed menu and pricing.');
                $parts=$row['included']??[];
                if (!is_array($parts) || count($parts)>40 || ($pricing==='package')!==(!empty($parts)))
                    throw new HttpError(400,'Packages require 1 to 40 included items.');
                $line+=compact('pricing','meal');
                $line['included']=[];
                foreach ($parts as $part) {
                    $count=filter_var($part['quantity']??null,FILTER_VALIDATE_INT);
                    if (!$count || $count<1 || $count>100000 || isset($part['rate']))
                        throw new HttpError(400,'Included items need a positive quantity and no separate rate.');
                    $line['included'][]=['description'=>self::text($part['description']??'',150,true),
                        'quantity'=>$count,'unit'=>self::text($part['unit']??'',40,true)];
                }
            } elseif (!empty($row['included'])) throw new HttpError(400,'Choose package pricing for included items.');
            $data['items'][]=$line;
        }
        $data['subtotal']=$subtotal;
        foreach (['delivery','other','discount'] as $key) $data[$key]=self::money($input[$key]??0)/100;
        $data['discountType']=($input['discountType']??'')==='percent'?'percent':'fixed';
        $discount=Wallet::paise($data['discount']);
        if ($subtotal>999999999 || ($data['discountType']==='percent' && $discount>10000)) throw new HttpError(400,'Check discount and item amounts.');
        $data['deduction']=$data['discountType']==='percent'?intdiv($subtotal*$discount+5000,10000):$discount;
        $data['total']=$subtotal+Wallet::paise($data['delivery'])+Wallet::paise($data['other'])-$data['deduction'];
        if ($data['deduction']>$subtotal || $data['total']<=0 || $data['total']>999999999 || !empty($input['tax'])) throw new HttpError(400,'Check total and discount. No verified tax rule configured.');
        if ($manual && ($input['total']??null)!==$data['total']) throw new HttpError(409,'Review the agreed invoice total.');
        return $data;
    }
    // Earlier releases edit any stored 'Draft' and would drop the catering fields. They refuse this state.
    const CATERING_DRAFT='Catering draft';
    public static function view(array $order):array {
        if (($order['quoteStatus']??'')===self::CATERING_DRAFT) $order['quoteStatus']='Draft';
        $paid=array_sum(array_column($order['payments'],'paise'));
        $due=$order['details']['total']-$paid;
        $status=!isset($order['invoice'])?null:(!empty($order['cancelled'])?'Cancelled':($due===0?'Fully Paid':($paid?'Partially Paid':'Unpaid')));
        if (in_array($order['quoteStatus']??'',['Draft','Sent'],true) && $order['details']['validUntil']<self::local('now')) $order['quoteStatus']='Expired';
        return $order+['paymentStatus'=>$status,'received'=>$paid,'due'=>$status==='Cancelled'?0:$due];
    }
    public function pdf(string $id,string $kind,string $receipt=''):array {
        $order=self::view($this->store->get(self::TABLE,$id)??throw new HttpError(404,'Order not found.'));
        $number=match($kind){
            'quotation'=>$order['quotation']??null,'invoice'=>$order['invoice']??null,
            'receipt'=>in_array($receipt,array_column($order['payments'],'receipt'),true)?$receipt:null,default=>null
        };
        if (!$number) throw new HttpError(404,'Document not found.');
        $bill=(new Documents($this->store))->settings()[1]['data']['bill'];
        $contact=$bill['contact']??'';
        $assets=$this->store->all('recoveryassets')[0]??[];
        $images=[];
        foreach (['signature','stamp'] as $key) {
            $images[$key]=match($assets['sources'][$key]??'invoice') {
                'invoice'=>$bill[$key.'Image']??'',
                'upload'=>$assets['uploads'][$key]??'',
                default=>''
            };
            if (!$images[$key]) throw new HttpError(409,'Check the authorized signature and stamp before issuing documents.');
        }
        $bytes=(new PdfRenderer())->run(['type'=>'special-order','data'=>compact('order','kind','receipt','contact','images')]);
        return [200,new PdfResponse($bytes,$number.'.pdf')];
    }
    public function list():array {
        $rows=array_values(array_map([self::class,'view'],array_filter($this->store->all(self::TABLE),fn($o)=>empty($o['archivedAt']))));
        $names=array_column($this->store->all('admins'),'name','_id');
        $named=static fn($event)=>$event+['actorName'=>$names[$event['actor']??'']??null];
        $deliveries=[];
        foreach ($this->store->all(self::DELIVERY) as $d) $deliveries[$d['order']][]=$named(only($d,['actor','kind','status','createdAt','updatedAt','sentAt','readAt','deliveredAt','failedAt','whatsappMessageId']));
        foreach ($rows as &$row) {
            $row['history']=array_map($named,$row['history']);
            $row['deliveries']=$deliveries[$row['_id']]??[];
        }
        unset($row);
        return success(['orders'=>sorted($rows,['updatedAt'=>-1]),'customers'=>array_map(fn($c)=>only($c,['_id','customerName','phone','address','email','barcode']),$this->store->all('tiffins'))]);
    }
    private function payment(array $order,array $input,string $actor,string $now):array {
        $paise=self::money($input['amount']??'');
        $method=$input['method']??'';
        if ($paise<=0 || !in_array($method,['Cash','UPI','Bank Transfer','Card'],true) || ($input['verified']??false)!==true)
            throw new HttpError(400,'Confirm an actual positive payment and method.');
        if ($paise>self::view($order)['due']) throw new HttpError(409,'Excess payment. Review separately. No allocation, credit or refund made.');
        $ref=self::text($input['reference']??'',100,$method!=='Cash');
        $date=self::date($input['date']??'',true);
        if ($date>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d\TH:i')) throw new HttpError(400,'Future payment time.');
        foreach ($this->store->all(self::TABLE) as $old) foreach ($old['payments'] as $payment) {
            if (($ref!=='' && strcasecmp($ref,$payment['reference'])===0) ||
                ($old['_id']===$order['_id'] && $payment['date']===$date && $payment['method']===$method && $payment['paise']===$paise))
                throw new HttpError(409,'Possible duplicate receipt. Check payment history.');
        }
        return ['receipt'=>'SR-'.strtoupper(bin2hex(random_bytes(8))),'paise'=>$paise,'method'=>$method,'reference'=>$ref,
            'date'=>$date,'notes'=>self::text($input['notes']??'',500),'actor'=>$actor,'recordedAt'=>$now,
            'receiptRequested'=>($input['notify']??false)===true && isset($order['invoice']),
            'outstandingPaise'=>self::view($order)['due']-$paise,
            'against'=>$order['invoice']??$order['quotation'],'advance'=>!isset($order['invoice']) || ($input['advance']??false)===true];
    }
    private static function comparable(array $details):array {
        unset($details['validUntil']);
        foreach ($details['items'] as &$item) {
            $item['baseUnit']??=$item['unit'];
            unset($item['mode'],$item['linePaise'],$item['productId']);
        }
        return $details;
    }
    public function save(array $body,string $actor,?\stdClass $paymentEvent=null):array {
        $token=self::text($body['requestId']??'',70,true);
        if (!preg_match('/^[a-zA-Z0-9-]{16,70}$/D',$token)) throw new HttpError(400,'Missing request identity.');
        return $this->store->operation(hash('sha256','special:'.$actor.':'.$token),hash('sha256',serialize($body)),function()use($body,$actor,$paymentEvent){
            $action=$body['action']??'';
            $now=gmdate(DATE_ATOM);
            $new=in_array($action,['quote','bill'],true);
            if (($new || $action==='edit') && !is_array($body['details']??null)) throw new HttpError(400,'Order details required.');
            if ($new) {
                $this->store->prepareCollections([self::TABLE]);
                $id=bin2hex(random_bytes(12));
                $order=['_id'=>$id,'revision'=>0,'payments'=>[],'createdAt'=>$now,'history'=>[],'details'=>$this->details($body['details'],$action==='quote')];
                foreach ($this->store->all(self::TABLE) as $other)
                    if (empty($other['archivedAt']) && empty($other['cancelled']) && (
                        ($action==='quote' && isset($other['quotation']) && $other['details']==$order['details']) ||
                        ($action==='bill' && (isset($other['invoice']) || ($other['quoteStatus']??null)==='Accepted')
                            && self::comparable($other['details'])==self::comparable($order['details']))))
                        throw new HttpError(409,'Matching order already exists. Review it first.');
                if ($action==='quote') {
                    $order['quotation']='SQ-'.strtoupper(substr($id,0,16));
                    $order['quoteStatus']=($order['details']['orderType']??'')==='catering'?self::CATERING_DRAFT:'Draft';
                }
            } else {
                $order=$this->store->get(self::TABLE,self::text($body['id']??''))??throw new HttpError(404,'Order not found.');
                if (!empty($order['archivedAt'])) throw new HttpError(409,'Archived order.');
                if (($body['revision']??null)!==$order['revision']) throw new HttpError(409,'Order changed. Reload before continuing.');
                $state=self::view($order)['quoteStatus']??'';
                if ($action==='edit' && $state==='Draft' && !$order['payments']) {
                    $order['history'][]=['snapshot'=>$order['details'],'at'=>$now,'actor'=>$actor];
                    $order['details']=$this->details($body['details'],true);
                } elseif ($action==='sent' && $state==='Draft') $order['quoteStatus']='Sent';
                elseif ($action==='accept' && in_array($state,['Sent','Draft'],true)) $order['quoteStatus']='Accepted';
                elseif ($action==='reject' && in_array($state,['Sent','Draft'],true)) $order['quoteStatus']='Rejected';
                elseif ($action==='cancel-quote' && ($order['details']['orderType']??'')==='catering' && in_array($state,['Draft','Sent','Accepted'],true)
                    && !isset($order['invoice']) && !$order['payments']) {
                    $order['quoteCancelReason']=self::text($body['reason']??'',500,true);
                    $order['quoteStatus']='Cancelled';
                } elseif ($action==='convert' && $state==='Accepted' && !isset($order['invoice'])) $order['quoteStatus']='Converted to Bill';
                elseif ($action==='payment' && empty($order['cancelled']) && (isset($order['invoice']) || $state==='Accepted'))
                    $order['payments'][]=$this->payment($order,$body['payment']??[],$actor,$now);
                elseif ($action==='cancel' && isset($order['invoice']) && empty($order['cancelled']) && !$order['payments'])
                    $order['cancelled']=self::text($body['reason']??'',500,true);
                else throw new HttpError(409,'Action unavailable for this order.');
            }
            if ($action==='bill'||$action==='convert') {
                $order['invoice']='SB-'.strtoupper(substr($order['_id'],0,16));
                $order['issuedAt']=$now;
            }
            if ($action==='bill' && array_key_exists('payment',$body)) {
                if (!is_array($body['payment']) || !empty($body['payment']['advance'])) throw new HttpError(400,'Invalid invoice payment.');
                $payment=$this->payment($order,$body['payment'],$actor,$now);
                if ($payment['paise']!==$order['details']['total']) throw new HttpError(400,'Paid requires verified full settlement. Use Record payment for partial receipts.');
                if ($payment['receiptRequested']) $payment['paidAtIssue']=true;
                $order['payments'][]=$payment;
                $order['history'][]=['action'=>'payment','at'=>$now,'actor'=>$actor];
            }
            if ($paymentEvent && ($action==='payment'||($action==='bill'&&isset($payment)))) $paymentEvent->created=true;
            $order['revision']++;
            $order['history'][]=['action'=>$action,'at'=>$now,'actor'=>$actor];
            return success(self::view($this->store->put(self::TABLE,$order,$new)));
        });
    }
    public const DELIVERY='specialorderdeliveries';
    private function recipient(array $order):string {
        $details=$order['details'];
        $to=WalletTopUps::phone($details['mobile']);
        $matches=$this->store->find('tiffins',fn($p)=>WalletTopUps::phone($p['phone']??'')===$to);
        if (count($matches)>1 || ($details['customerId']??'')!==($matches[0]['_id']??'') ||
            !empty($matches[0]['whatsappOptOut']) || ($matches[0]['whatsappConsent']??true)===false)
            throw new HttpError(409,'Check customer identity, number and consent.');
        return $to;
    }
    public function stillEligible(array $payload):bool {
        $row=$this->store->get(self::DELIVERY,$payload['specialDelivery']);
        if (!$row || $row['status']!=='queued') return false;
        $order=$this->store->get(self::TABLE,$row['order']);
        if (!$order || !empty($order['archivedAt']) || $order['revision']!==$row['revision'] || !empty($order['cancelled'])) return false;
        if ($row['kind']==='quotation' && !in_array(self::view($order)['quoteStatus'],['Draft','Sent'],true)) return false;
        try { return $this->recipient($order)===$payload['to']; } catch(HttpError) { return false; }
    }
    // Exact submitted text, with line breaks collapsed for comparison.
    public const MANUAL_BODIES=[
        'om_manual_invoice_paid'=>'Hello {{1}}, your OM Tiffin Service invoice {{2}} was paid at issue. Invoice total: ₹{{3}} Payment received: ₹{{4}} Outstanding balance: ₹{{5}} Payment date: {{6}} Payment status: {{7}} Your paid invoice is attached for your records.',
        'om_manual_partial_payment'=>'Hello {{1}}, we recorded a partial payment for OM Tiffin Service invoice {{2}}. Invoice total: ₹{{3}} Payment received: ₹{{4}} Remaining balance: ₹{{5}} Payment date: {{6}} Payment status: {{7}} The attached receipt shows this payment and the balance still due.',
        'om_manual_payment_completed'=>'Hello {{1}}, your final payment for OM Tiffin Service invoice {{2}} has been recorded. Invoice total: ₹{{3}} Final payment received: ₹{{4}} Outstanding balance: ₹{{5}} Payment date: {{6}} Payment status: {{7}} Your balance is now settled. The final receipt is attached.'
    ];
    public static function paymentMessage(array $order,array $payment):array {
        $balance=$payment['outstandingPaise'];
        $issued=!empty($payment['paidAtIssue']);
        if (!$order['invoice'] || $payment['against']!==$order['invoice'] || $payment['paise']<=0 ||
            $balance<0 || $balance!==$order['due'] || ($issued && ($balance || $payment['paise']!==$order['details']['total'])))
            throw new HttpError(409,'Payment and invoice no longer match.');
        [$template,$status]=$issued?['om_manual_invoice_paid','Paid in full']:
            ($balance>0?['om_manual_partial_payment','Partially paid']:['om_manual_payment_completed','Fully settled']);
        $money=fn(int $n)=>number_format($n/100,2,'.','');
        $date=(new \DateTimeImmutable($payment['date'].'+05:30'))->format('d/m/Y');
        return [$template,[$order['details']['name'],$order['invoice'],$money($order['details']['total']),
            $money($payment['paise']),$money($balance),$date,$status],$issued];
    }
    public static function verifyTemplate(array $def,string $name,int $count,bool $document):void {
        $body='';$header=false;
        foreach ($def['components']??[] as $part) {
            if ($part['type']==='BODY') $body=$part['text']??'';
            elseif ($part['type']==='HEADER' && ($part['format']??'')==='DOCUMENT') $header=true;
            elseif ($part['type']!=='FOOTER') throw new HttpError(409,'Unsupported template component.');
        }
        if (str_starts_with($name,'om_manual_') && (!isset(self::MANUAL_BODIES[$name]) ||
            !$document || $count!==7 || count($def['components']??[])!==2 ||
            preg_replace('/\s+/u',' ',trim($body))!==self::MANUAL_BODIES[$name]))
            throw new HttpError(409,'Manual payment template does not match.');
        preg_match_all('/\{\{(\d+)\}\}/',$body,$matches);
        if (($def['name']??null)!==$name || ($def['language']??null)!=='en_GB' || ($def['status']??null)!=='APPROVED'
            || ($def['category']??null)!=='UTILITY' || $header!==$document || array_map('intval',$matches[1])!==range(1,$count))
            throw new HttpError(409,'Matching approved Utility template unavailable. No message queued.');
    }
    // Only invoked after the outermost idempotency transaction returns.
    public function afterPayment(array $result,string $actor,callable $enqueue):array {
        $order=$result[1]['data'];
        $payment=$order['payments'][array_key_last($order['payments'])]??null;
        if (empty($order['invoice']) || empty($payment['receiptRequested']) || $payment['actor']!==$actor) return $result;
        $result[1]['receiptDelivery']='unconfirmed';
        try {
            $identity=$order['_id'].':receipt:'.$payment['receipt'];
            $previous=$this->store->first(self::DELIVERY,fn($d)=>$d['identity']===$identity);
            if ($previous) {
                $result[1]['receiptDelivery']=$previous['status'];
            } else {
                $enqueue(['id'=>$order['_id'],'revision'=>$order['revision'],'receipt'=>$payment['receipt'],
                    'kind'=>'receipt','consentConfirmed'=>true]);
                $result[1]['receiptDelivery']='queued';
            }
        } catch (\Throwable) {
            // The payment is committed. Never retry an uncertain delivery automatically.
        }
        return $result;
    }
    public function notify(array $body,string $actor,WhatsAppTransport $transport,bool $automatic=false):array {
        $order=self::view($this->store->get(self::TABLE,self::text($body['id']??''))??throw new HttpError(404,'Order not found.'));
        if (!empty($order['archivedAt']) || ($body['consentConfirmed']??false)!==true || ($body['revision']??null)!==$order['revision'] || !empty($order['cancelled']))
            throw new HttpError(409,'Verify consent and refresh the order.');
        $kind=$body['kind']??'';
        $to=$this->recipient($order);
        $name=$order['details']['name'];
        $receipt=self::text($body['receipt']??'');
        $payment=array_column($order['payments'],null,'receipt')[$receipt]??null;
        $date=fn($stamp)=>(new \DateTimeImmutable($stamp))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d/m/Y');
        $money=fn($n)=>number_format($n/100,2,'.','');
        $invoice=$order['invoice']??null;
        if ($kind==='quotation' && in_array($order['quoteStatus']??'',['Draft','Sent'],true) && ($body['requested']??false)===true) {
            $template='om_tiffin_quotation';$values=[$order['quotation']];
        } elseif ($kind==='invoice' && $invoice && $order['due']>0) {
            $template='om_tiffin_bill';$values=[$name,$invoice,$money($order['details']['total']),$date($order['issuedAt'])];
        } elseif ($kind==='receipt' && $payment) {
            $template='om_tiffin_payment_receipt';$values=[$name,$receipt,$money($payment['paise']),$payment['method'],$date($payment['date'].'+05:30')];
        } elseif ($kind==='reminder' && $invoice && $order['due']>0 && ($body['tiffinOrder']??false)===true) {
            $template='om_tiffin_payment_reminder';$values=[$name,$money($order['due'])];
        } else throw new HttpError(409,'No permitted message for this order.');
        $document=$kind!=='reminder';
        if ($automatic && ($kind!=='receipt'||empty($payment['receiptRequested'])||$payment['actor']!==$actor))
            throw new HttpError(409,'No authorized payment notification.');
        $paidBill=false;
        if ($automatic) [$template,$values,$paidBill]=self::paymentMessage($order,$payment);
        self::verifyTemplate($transport->announcementDefinition($template),$template,count($values),$document);
        $pdf=$document?$this->pdf($order['_id'],$paidBill?'invoice':$kind,$paidBill?'':$receipt)[1]:null;
        return $this->store->transaction(function()use($order,$kind,$to,$actor,$template,$values,$pdf,$receipt,$automatic){
            $this->store->prepareCollections([self::DELIVERY]);
            $identity=$order['_id'].':'.$kind.':'.($kind==='receipt'?$receipt:$order['revision']);
            if ($kind==='reminder') $identity.=':'.self::local('now');
            $last=$this->store->first(self::DELIVERY,fn($d)=>$d['identity']===$identity && ($automatic || $d['status']!=='failed'));
            if ($last) throw new HttpError(409,'This notification is already recorded. Check its status.');
            $row=$this->store->put(self::DELIVERY,['identity'=>$identity,'order'=>$order['_id'],'revision'=>$order['revision'],
                'kind'=>$kind,'template'=>$template,'actor'=>$actor,'consentConfirmed'=>true,'status'=>'queued'],true);
            $payload=['kind'=>$pdf?'document-template':'special-reminder','specialDelivery'=>$row['_id'],'to'=>$to,'templateName'=>$template,
                'languageCode'=>'en_GB','components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>AnnouncementParts::parameter($v)],$values)]]];
            if (!$this->stillEligible($payload)) throw new HttpError(409,'Order changed. Refresh and review.');
            if ($pdf) $payload+=['filename'=>$pdf->filename,'attachment'=>(new DocumentNotifications($this->store,new Documents($this->store)))->storePdf($pdf->bytes)];
            $this->store->queue('special:'.$row['_id'],$payload);
            return success(['queued'=>true],'WhatsApp notification queued.');
        });
    }
    public function addToDays(array &$days):void {
        foreach ($this->store->all(self::TABLE) as $order) {
            if (!empty($order['cancelled'])) continue;
            if (isset($order['invoice'])) {
                $day=self::local($order['issuedAt']);
                if (isset($days[$day])) $days[$day]['specialRevenuePaise']+=$order['details']['total'];
            }
            foreach ($order['payments'] as $payment) {
                $day=substr($payment['date'],0,10);
                if (isset($days[$day])) {
                    $days[$day]['specialReceiptsPaise']+=$payment['paise'];
                    $days[$day]['paymentReceivedPaise']+=$payment['paise'];
                }
            }
        }
    }
}
