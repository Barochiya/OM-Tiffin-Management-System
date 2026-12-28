<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/approved-extras.php';
require_once __DIR__.'/special-orders.php';

/**
 * One invoice per customer and billing cycle, built only from approved extras.
 * Never reads or writes bills, daily entries, wallets or advance balances.
 */
final class ExtraInvoices {
    public const COLLECTION='extrainvoices';
    public function __construct(private readonly Store $store){}
    private static function today():string {return (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');}
    private function period(array $query):array {
        $period=(new ReadModels($this->store))->period($query);
        return ['month'=>$period['month'],'year'=>$period['year'],'cycle'=>$period['cycle'],'start'=>substr($period['startDate'],0,10),'end'=>substr($period['endDate'],0,10)];
    }
    /** Served days only. Rates come from the approval and quantities include audited corrections. */
    private function lines(array $period):array {
        $rows=$this->store->find(ApprovedExtras::COLLECTION,fn($d)=>$d['day']>=$period['start']&&$d['day']<$period['end']&&$d['day']<=self::today());
        $result=[];
        foreach(sorted($rows,['day'=>1,'meal'=>-1,'_id'=>1]) as $row)foreach($row['lines'] as $line){
            $result[$row['customer']]??=[];
            if($line['quantity']<1)continue;
            $kind=$line['kind']==='tiffin'?'Extra Tiffin':'Extra Item';
            $result[$row['customer']][]=['source'=>$row['_id'].':'.$line['_id'],'day'=>$row['day'],'meal'=>$row['meal'],'kind'=>$kind,'name'=>$line['name'],
                'description'=>implode('/',array_reverse(explode('-',$row['day']))).' / '.$row['meal'].' / '.$kind."\n".$line['name'],
                'quantity'=>$line['quantity'],'approvedQuantity'=>$line['approvedQuantity'],'unit'=>$line['unit']?:'item',
                'rate'=>$line['ratePaise']/100,'linePaise'=>$line['ratePaise']*$line['quantity']];
        }
        return $result;
    }
    private static function active(array $invoices,string $customer,array $period):?array {
        foreach($invoices as $row)if($row['customer']===$customer&&$row['month']===$period['month']&&$row['year']===$period['year']&&$row['cycle']===$period['cycle']&&empty($row['cancelled']))return $row;
        return null;
    }
    private static function sum(array $items):int {return array_sum(array_column($items,'linePaise'));}

    public function listing(array $query):array {
        $period=$this->period($query);$lines=$this->lines($period);
        $invoices=$this->store->find(self::COLLECTION,fn($d)=>$d['month']===$period['month']&&$d['year']===$period['year']&&$d['cycle']===$period['cycle']);
        $people=$lines||$invoices?array_column($this->store->all('tiffins'),null,'_id'):[];$rows=[];
        foreach(array_unique([...array_keys($lines),...array_column($invoices,'customer')]) as $customer){
            $items=$lines[$customer]??[];$invoice=self::active($invoices,$customer,$period);
            $rows[]=['customer'=>only($people[$customer]??['_id'=>$customer],['customerName','barcode']),'items'=>$items,'approvedPaise'=>self::sum($items),
                'invoice'=>$invoice?SpecialOrders::view($invoice):null,'needsUpdate'=>$invoice!==null&&$invoice['details']['items']!=$items,
                'cancelled'=>array_values(array_map(fn($d)=>only($d,['invoice','cancelled']),array_filter($invoices,fn($d)=>$d['customer']===$customer&&!empty($d['cancelled']))))];
        }
        usort($rows,fn($a,$b)=>strnatcasecmp($a['customer']['customerName']??'',$b['customer']['customerName']??''));
        return success($rows);
    }
    private static function text(mixed $value,int $max,bool $required=true):string {
        $value=is_string($value)?trim($value):'';
        if(($required&&$value==='')||mb_strlen($value)>$max)throw new HttpError(400,'Check required fields and text lengths.');
        return $value;
    }
    private function details(array $person,array $items,array $period,mixed $expected):array {
        $total=self::sum($items);
        if($total<=0)throw new HttpError(409,'There are no chargeable extras. Cancel an unpaid invoice if it is no longer needed.');
        if($total>999999999)throw new HttpError(409,'The extras exceed the invoice limit. Review the quantities.');
        if($expected!==$total)throw new HttpError(409,'The extras changed. Refresh and review the amount.');
        $last=(new \DateTimeImmutable($period['end']))->modify('-1 day')->format('d/m/Y');
        return ['name'=>$person['customerName']??'Customer','mobile'=>$person['phone']??'','address'=>$person['address']??'','items'=>$items,
            'event'=>'','eventAt'=>'','subtotal'=>$total,'delivery'=>0,'other'=>0,'discount'=>0,'deduction'=>0,'total'=>$total,
            'notes'=>'Approved extras for '.(new \DateTimeImmutable($period['start']))->format('d/m/Y').' to '.$last.'. Regular tiffins are billed separately.'];
    }
    private function payment(array $order,mixed $input,string $actor,string $now):array {
        if(!is_array($input)||($input['verified']??false)!==true||!in_array($input['method']??null,['Cash','UPI','Bank Transfer','Card'],true)
            ||!is_string($input['amount']??null)||!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$input['amount']))throw new HttpError(400,'Confirm an actual payment, amount and method.');
        $paise=Wallet::paise($input['amount']);$due=SpecialOrders::view($order)['due'];
        if($paise<=0)throw new HttpError(400,'Enter a positive amount.');
        if($paise>$due)throw new HttpError(409,'The amount is more than the balance due. Nothing was recorded.');
        $reference=PaymentEvidence::reference($input['reference']??'');
        if($input['method']!=='Cash'&&$reference==='')throw new HttpError(400,'Enter the payment reference.');
        $date=is_string($input['date']??null)?$input['date']:'';$zone=new \DateTimeZone('Asia/Kolkata');
        $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$date,$zone);
        if(!$parsed||$parsed->format('Y-m-d\TH:i')!==$date||$parsed>new \DateTimeImmutable('now',$zone))throw new HttpError(400,'Check the payment date and time.');
        // The same money must not be recorded against a regular bill, top-up, walk-in or manual invoice as well.
        PaymentEvidence::assertUnused($this->store,$reference);
        foreach([SpecialOrders::TABLE,self::COLLECTION] as $collection)foreach($this->store->all($collection) as $other)foreach($other['payments'] as $old){
            $used=preg_replace('/\s+/','',strtoupper($old['reference']));
            if(($reference!==''&&$reference===$used)||($other['_id']===$order['_id']&&$old['date']===$date&&$old['method']===$input['method']&&$old['paise']===$paise))
                throw new HttpError(409,'Possible duplicate payment. Check the payment history.');
        }
        return ['receipt'=>'XR-'.strtoupper(bin2hex(random_bytes(8))),'paise'=>$paise,'method'=>$input['method'],'reference'=>$reference,'date'=>$date,
            'notes'=>self::text($input['notes']??'',500,false),'actor'=>$actor,'recordedAt'=>$now,'outstandingPaise'=>$due-$paise,'against'=>$order['invoice'],'advance'=>false];
    }
    public function save(array $body,string $actor):array {
        $token=self::text($body['requestId']??'',70);
        if(!preg_match('/^[a-zA-Z0-9-]{16,70}$/D',$token))throw new HttpError(400,'Missing request identity.');
        // A repeated request returns the first result instead of acting twice.
        return $this->store->operation(hash('sha256','extra-invoice:'.$actor.':'.$token),hash('sha256',serialize($body)),function()use($body,$actor){
            $action=$body['action']??'';$now=gmdate(DATE_ATOM);
            if($action==='issue'){
                $period=$this->period($body);$customer=self::text($body['customer']??'',24);
                $person=$this->store->get('tiffins',$customer)??throw new HttpError(404,'Customer not found.');
                $past=$this->store->find(self::COLLECTION,fn($d)=>$d['customer']===$customer&&$d['month']===$period['month']&&$d['year']===$period['year']&&$d['cycle']===$period['cycle']);
                if(self::active($past,$customer,$period))throw new HttpError(409,'An extras invoice already exists for this cycle. Refresh the list.');
                $id=substr(hash('sha256',implode(':',['extra-invoice',$customer,$period['year'],$period['month'],$period['cycle'],count($past)])),0,24);
                $order=['_id'=>$id,'customer'=>$customer,'month'=>$period['month'],'year'=>$period['year'],'cycle'=>$period['cycle'],'revision'=>0,'payments'=>[],'history'=>[],
                    'invoice'=>'XB-'.strtoupper(substr($id,0,16)),'issuedAt'=>$now,'createdAt'=>$now,'documentTitle'=>'Extras invoice',
                    'details'=>$this->details($person,$this->lines($period)[$customer]??[],$period,$body['expectedPaise']??null)];
                $this->store->prepareCollections([self::COLLECTION]);
            }else{
                $order=$this->store->get(self::COLLECTION,self::text($body['id']??'',24))??throw new HttpError(404,'Extras invoice not found.');
                if(($body['revision']??null)!==$order['revision'])throw new HttpError(409,'The invoice changed. Refresh before continuing.');
                if(!empty($order['cancelled']))throw new HttpError(409,'This invoice was cancelled.');
                if($action==='update'){
                    $period=$this->period($order);$items=$this->lines($period)[$order['customer']]??[];
                    if($items==$order['details']['items'])throw new HttpError(409,'The invoice already matches the approved extras.');
                    $next=$this->details($this->store->get('tiffins',$order['customer'])??throw new HttpError(404,'Customer not found.'),$items,$period,$body['expectedPaise']??null);
                    if($next['total']<SpecialOrders::view($order)['received'])throw new HttpError(409,'More was received than the corrected total. Review the refund first. Nothing was changed.');
                    $order['history'][]=['snapshot'=>$order['details'],'at'=>$now,'actor'=>$actor];$order['details']=$next;
                }elseif($action==='payment')$order['payments'][]=$this->payment($order,$body['payment']??null,$actor,$now);
                elseif($action==='cancel'){
                    if($order['payments'])throw new HttpError(409,'An invoice with payments cannot be cancelled.');
                    $order['cancelled']=self::text($body['reason']??'',300);
                }else throw new HttpError(400,'Invalid action.');
            }
            $order['revision']++;$order['history'][]=['action'=>$action,'at'=>$now,'actor'=>$actor];
            return success(SpecialOrders::view($this->store->put(self::COLLECTION,$order,$action==='issue')));
        });
    }
    public function pdf(string $id,string $receipt='',?string $customer=null):array {
        $order=$this->store->get(self::COLLECTION,$id);
        if(!$order||($customer!==null&&($order['customer']!==$customer||!empty($order['cancelled'])))||($receipt!==''&&!in_array($receipt,array_column($order['payments'],'receipt'),true)))throw new HttpError(404,'Document not found.');
        return (new SpecialOrders($this->store))->document(SpecialOrders::view($order),$receipt===''?'invoice':'receipt',$receipt,$receipt?:$order['invoice']);
    }
    public function forCustomer(string $customer):array {
        $rows=$this->store->find(self::COLLECTION,fn($d)=>$d['customer']===$customer&&empty($d['cancelled']));
        return success(array_map(function($row){
            $row=SpecialOrders::view($row);
            return only($row,['invoice','month','year','cycle','issuedAt','paymentStatus','received','due'])+['total'=>$row['details']['total'],
                'items'=>array_map(fn($i)=>only($i,['day','meal','kind','name','quantity','unit','rate','linePaise']),$row['details']['items']),
                'payments'=>array_map(fn($p)=>only($p,['receipt','paise','method','date']),$row['payments'])];
        },sorted($rows,['year'=>-1,'month'=>-1,'cycle'=>-1])));
    }
    /** Revenue once, on the issue day. Receipts once, on the day money was received. */
    public function addToDays(array &$days):void {
        foreach($this->store->all(self::COLLECTION) as $order){
            if(!empty($order['cancelled']))continue;
            $day=(new \DateTimeImmutable($order['issuedAt']))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
            if(isset($days[$day]))$days[$day]['specialRevenuePaise']+=$order['details']['total'];
            foreach($order['payments'] as $payment){
                $day=substr($payment['date'],0,10);
                if(isset($days[$day])){$days[$day]['specialReceiptsPaise']+=$payment['paise'];$days[$day]['paymentReceivedPaise']+=$payment['paise'];}
            }
        }
    }
}
