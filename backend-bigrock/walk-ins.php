<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/payment-evidence.php';

final class WalkIns {
    public function __construct(private readonly Store $store){}
    public static function payments(array $row):array {
        return $row['payments']??(isset($row['payment'])?[$row['payment']]:[]);
    }
    public static function orders(array $row):array {
        $orders=$row['unpaidOrders']??[];
        foreach(self::payments($row)as $index=>$payment){
            if(!empty($payment['unpaidOrderId'])||empty($payment['approvedBy'])||empty($payment['paymentDate']))continue;
            $first=isset($payment['paidAfterPaise'])?$payment['paidAfterPaise']===Wallet::paise($payment['amount']):$index===0;
            if($first){
                $generatedAt=$payment['invoiceGeneratedAt']??null;
                if(!$generatedAt&&isset($payment['serviceDate']))$generatedAt=$payment['recordedAt']??null;
                $orders[]=['id'=>$payment['receiptNo']??'','generatedAt'=>$generatedAt??$payment['paymentDate'],'totalPaise'=>$payment['orderTotalPaise']??Wallet::paise($payment['amount'])]+array_intersect_key($payment,array_flip(['items','serviceDate','status']));
            }
        }
        return $orders;
    }
    public static function earnedOrders(array $row):array {
        $orders=[];
        foreach(self::orders($row) as $order){
            if(in_array(strtolower((string)($order['status']??'')),['cancelled','canceled','reversed','invalid','void'],true))continue;
            $id=$order['id']??'';
            if($id!==''&&isset($orders[$id]))continue;
            if($id==='')$orders[]=$order;
            else $orders[$id]=$order;
        }
        return array_values($orders);
    }
    public static function mealQuantities(array $order):array {
        $meals=[];
        foreach ($order['items']??[] as $item) {
            $meal=strtolower((string)($item['mealType']??''));
            $qty=filter_var($item['quantity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($qty===false||!in_array($meal,['breakfast','lunch','dinner'],true)||
                in_array(strtolower((string)($item['status']??'')),['cancelled','canceled','reversed','invalid','void'],true)) continue;
            $key=$meal.'Qty';
            $meals[$key]=($meals[$key]??0)+$qty;
        }
        return $meals;
    }
    public function listing(array $query=[]):array {
        $rows=$this->store->all('walkincustomers');
        $deliveries=sorted($this->store->all('reviewinvitationdeliveries'),['createdAt'=>-1]);
        foreach($rows as &$row){
            $row['reviewStatus']='Not sent';
            foreach($deliveries as $delivery){
                if(($delivery['customer']??null)!==$row['_id'])continue;
                $row['reviewStatus']=$delivery['whatsappStatus']??'pending';
                break;
            }
            $invite=$this->store->first('reviewinvitations',fn($item)=>($item['customer']??null)===$row['_id']);
            $row['reviewSubmitted']=!empty($invite['submittedAt']);
        }
        unset($row);
        $prices=sorted($this->store->all('prices'),['createdAt'=>-1])[0]??[];
        $defaults=[];
        foreach(['Breakfast'=>'breakfast','Lunch'=>'lunch','Dinner'=>'dinner'] as $label=>$key){
            if(isset($prices[$key])&&is_numeric($prices[$key]))$defaults[$label]=(float)$prices[$key];
        }
        return success(['rows'=>sorted($rows,['createdAt'=>-1]),'defaultRates'=>$defaults,'dateBasis'=>[
            'earnedRevenue'=>'serviceDate','collections'=>'paymentDate','entryAudit'=>'generatedAt'
        ]]);
    }
    public function add(array $body,string $actor):array {
        $name=trim(preg_replace('/\s+/u',' ',(string)($body['name']??''))??'');
        $phone=preg_replace('/\D/','',(string)($body['phone']??''));
        if(strlen($phone)===12&&str_starts_with($phone,'91'))$phone=substr($phone,2);
        if(strlen($name)>240||($phone!==''&&!preg_match('/^[6-9]\d{9}$/D',$phone)))throw new HttpError(400,'Enter a valid Indian mobile number or leave it blank');
        $anonymous=$name===''&&$phone==='';$name=$name?:'Walk-in Customer';
        return $this->store->transaction(function()use($name,$phone,$actor,$anonymous){
            $this->store->prepareWalkInCollection();
            $existing=$phone!==''?$this->store->first('walkincustomers',fn($row)=>($row['phone']??null)===$phone):($anonymous?$this->store->first('walkincustomers',fn($row)=>($row['anonymousWalkIn']??false)===true):null);
            if($existing)return success($existing);
            $document=['customerName'=>$name,'createdBy'=>$actor];if($phone!=='')$document['phone']=$phone;if($anonymous)$document['anonymousWalkIn']=true;
            return success($this->store->put('walkincustomers',$document,true),null,201);
        });
    }
    public function approve(string $id,array $body,string $actor):array {
        $amount=$body['amount']??'';
        $method=$body['method']??'';
        $reference=PaymentEvidence::reference($body['reference']??'');
        $pending=($body['type']??'')==='Pending';
        if(!is_scalar($amount)||!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D',(string)$amount)||($pending?(float)$amount!==0.0:(float)$amount<=0)
            ||!in_array($method,['Cash','UPI','Bank Transfer'],true)||strlen($reference)>160)throw new HttpError(400,'Enter a valid amount and payment method. Reference is optional and must be at most 160 characters.');
        $rawTotal=$body['total']??$amount;
        if(!is_scalar($rawTotal)||!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D',(string)$rawTotal)||Wallet::paise($rawTotal)<=0)throw new HttpError(400,'Enter a positive order total with at most two decimal places');
        $total=Wallet::paise($rawTotal);
        $received=Wallet::paise($amount);
        $type=$body['type']??'Full';
        $key=$body['requestId']??'';
        if(!in_array($type,['Advance','Partial','Full','Pending'],true)||!is_string($key)||!preg_match('/^[a-f0-9-]{36}$/iD',$key))throw new HttpError(400,'Invalid payment type or request ID');
        $newOrder=($body['newOrder']??false)===true;
        $items=self::mealItems($body['items']??[]);
        $serviceDate=self::businessDate($body['serviceDate']??null,'service date');
        $paymentDate=$pending?null:(self::businessDate($body['paymentDate']??null,'payment date')??(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d'));
        $notes=trim((string)($body['notes']??''));
        $backdateReason=trim((string)($body['backdateReason']??''));
        if(mb_strlen($notes)>500||mb_strlen($backdateReason)>300)throw new HttpError(400,'Notes or backdated-entry reason is too long');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if($serviceDate!==null&&$serviceDate<$today&&$backdateReason==='')throw new HttpError(400,'Enter a reason for a backdated service date');
        return $this->store->transaction(function()use($id,$received,$total,$type,$key,$method,$reference,$actor,$newOrder,$items,$serviceDate,$paymentDate,$notes,$backdateReason){
            $row=$this->store->get('walkincustomers',$id)??throw new HttpError(404,'Walk-in entry not found');
            $payments=self::payments($row);
            foreach($row['unpaidOrders']??[]as $order)if(($order['id']??'')===$key){
                if($received!==0||$type!=='Pending'||$order['totalPaise']!==$total||($order['items']??[])!==$items||($order['serviceDate']??null)!==$serviceDate)throw new HttpError(409,'This request was already used for a different order');
                return success($row);
            }
            foreach($payments as $payment)if(($payment['requestId']??null)===$key){
                if(Wallet::paise($payment['amount'])!==$received||($payment['paymentMethod']??'')!==$method||($payment['orderTotalPaise']??$total)!==$total||($payment['reference']??'')!==$reference||($payment['items']??[])!==$items||($payment['serviceDate']??null)!==$serviceDate||substr((string)($payment['paymentDate']??''),0,10)!==($paymentDate??''))throw new HttpError(409,'This request ID was already used with different payment, date or meal details');
                return success($row);
            }
            if($items&&array_sum(array_column($items,'lineAmountPaise'))!==$total)throw new HttpError(400,'Order total does not match the meal quantities and rates');
            PaymentEvidence::assertUnused($this->store,$reference);
            $startingAt=(int)($row['orderPaymentStart']??0);
            $paid=array_sum(array_map(fn($payment)=>Wallet::paise($payment['amount']),array_slice($payments,$startingAt)));
            if($newOrder){
                if($paid!==($row['totalPaise']??$paid))throw new HttpError(409,'Settle the current order before starting another.');
                $row['orderPaymentStart']=count($payments);
                unset($row['totalPaise']);
                unset($row['currentUnpaidOrderId'],$row['currentOrderGeneratedAt']);
                $paid=0;
            }
            if($items&&(isset($row['totalPaise'])||$paid>0))throw new HttpError(400,'Meal details can only be recorded when starting an order');
            $mealDetails=$items?['items'=>$items]:[];
            if($serviceDate!==null)$mealDetails['serviceDate']=$serviceDate;
            if($notes!=='')$mealDetails['notes']=$notes;
            if($backdateReason!=='')$mealDetails['backdateReason']=$backdateReason;
            if($type==='Pending'){
                if(isset($row['totalPaise'])||$paid>0||$reference!=='')throw new HttpError(400,'Use Pending only for a new unpaid order, without a payment reference');
                $at=gmdate(DATE_ATOM);$row['totalPaise']=$total;$row['currentUnpaidOrderId']=$key;$row['currentOrderGeneratedAt']=$at;
                $row['unpaidOrders'][]=['id'=>$key,'generatedAt'=>$at,'totalPaise'=>$total,'createdBy'=>$actor]+$mealDetails;
                return success($this->store->put('walkincustomers',$row),'Order saved as pending. No payment or receipt was created.');
            }
            $due=$total-$paid;
            if($received>$due)throw new HttpError(409,'Payment exceeds this walk-in order balance. No wallet is linked to this order. Record only the amount due and refund excess funds separately.');
            if((isset($row['totalPaise'])&&$row['totalPaise']!==$total)||(!isset($row['totalPaise'])&&$paid>0)||$received>$due||($type==='Full')!==($received===$due))throw new HttpError(400,'Check the total, outstanding amount and payment type');
            $row['totalPaise']=$total;
            $payments[]=['requestId'=>$key,'type'=>$type,'receiptNo'=>'WI-'.strtoupper($id).'-'.(count($payments)+1),'amount'=>$received/100,'paymentMethod'=>$method,
                'paymentDate'=>$paymentDate,'recordedAt'=>gmdate(DATE_ATOM),'reference'=>$reference,'approvedBy'=>$actor,'remainingPaise'=>$due-$received,'orderTotalPaise'=>$total,'paidAfterPaise'=>$paid+$received]+$mealDetails;
            if(!empty($row['currentUnpaidOrderId'])){$last=array_key_last($payments);$payments[$last]['unpaidOrderId']=$row['currentUnpaidOrderId'];$payments[$last]['invoiceGeneratedAt']=$row['currentOrderGeneratedAt'];}
            $row['payments']=$payments;
            $row=$this->store->put('walkincustomers',$row);
            return success($row);
        });
    }

    private static function mealItems(mixed $items):array {
        if (!is_array($items)||!array_is_list($items)||count($items)>3) throw new HttpError(400,'Enter up to three meal types');
        $quantities=[];
        foreach ($items as $item) {
            $type=$item['mealType']??null;
            $quantity=$item['quantity']??null;
            $rate=$item['rate']??null;
            if (!in_array($type,['Breakfast','Lunch','Dinner'],true)||isset($quantities[$type])||
                !is_int($quantity)||$quantity<1||$quantity>9999||!is_scalar($rate)||
                !preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D',(string)$rate)) {
                throw new HttpError(400,'Enter a whole quantity and a valid rate for each distinct meal type');
            }
            $ratePaise=Wallet::paise($rate);
            $quantities[$type]=['quantity'=>$quantity,'ratePaise'=>$ratePaise,'lineAmountPaise'=>$quantity*$ratePaise];
        }
        $canonical=[];
        foreach (['Breakfast','Lunch','Dinner'] as $type) {
            if (isset($quantities[$type])) $canonical[]=['mealType'=>$type]+$quantities[$type];
        }
        return $canonical;
    }

    private static function businessDate(mixed $value,string $label):?string {
        if($value===null||$value==='')return null;
        if(!is_string($value))throw new HttpError(400,'Choose a valid '.$label);
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,new \DateTimeZone('Asia/Kolkata'));
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if(!$date||$date->format('Y-m-d')!==$value||$value>$today)throw new HttpError(400,'Choose a valid '.$label.' that is not in the future');
        return $value;
    }

    public function sendPayment(string $id, array $body): array {
        $format=$body['format']??null;
        $receipt=$body['receiptNo']??null;
        if (!in_array($format,['message','receipt'],true) || !is_string($receipt) || $receipt==='') {
            throw new HttpError(400,'Choose a payment and delivery format.');
        }
        return $this->store->transaction(function() use ($id,$format,$receipt) {
            $row=$this->store->get('walkincustomers',$id)??throw new HttpError(404,'Walk-in entry not found');
            foreach (self::payments($row) as $payment) {
                if (($payment['receiptNo']??null)!==$receipt) continue;
                $this->store->queue('walk-in-payment:'.$id.':'.$receipt.':'.$format,[
                    'kind'=>'walk-in-receipt','customerId'=>$id,'receiptNo'=>$receipt,'to'=>$row['phone'],
                    'textOnly'=>$format==='message','remainingPaise'=>$payment['remainingPaise']??null
                ]);
                return success(['format'=>$format]);
            }
            throw new HttpError(404,'Payment not found.');
        });
    }
}
