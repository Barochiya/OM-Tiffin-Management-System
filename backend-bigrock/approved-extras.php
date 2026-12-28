<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/billing.php';

/**
 * Extras approved from customer requests. Kept apart from dailyentries, because the regular
 * daily save rewrites meal quantities. The amount is debited from an active wallet once, like a
 * saved meal, and copied to the regular invoice when an admin generates it (see BillExtras).
 * The request ID is the record ID, so the primary key allows one posting per request.
 */
final class ApprovedExtras {
    public const COLLECTION=BillExtras::LEDGER;
    public function __construct(private readonly Store $store,private readonly array $settings=[]){}
    /** Off unless the private configuration explicitly turns it on. */
    public function enabled():bool {return ($this->settings['approvedExtras']['postingEnabled']??false)===true;}

    /** Runs inside the approval transaction, so a failed post also undoes the approval. */
    public function post(array $request,?string $actor):?array {
        // Only requests submitted while posting was on carry the marker. Older requests never post.
        if(!$this->enabled()||($request['extraPosting']??false)!==true||$request['status']!=='APPROVED'||$request['requestType']!=='EXTRA_TIFFIN')return null;
        if($existing=$this->store->get(self::COLLECTION,$request['_id']))return $existing;
        if(!$this->store->get('tiffins',$request['customer']))return null;
        $lines=[];
        foreach($request['items'] as $item)$lines[]=['_id'=>$item['_id'],'menuItem'=>$item['menuItem'],'name'=>$item['name'],'unit'=>$item['unit'],
            'kind'=>$item['itemKind'],'ratePaise'=>Wallet::paise($item['price']),'approvedQuantity'=>$item['quantity'],'quantity'=>$item['quantity']];
        $day=(new \DateTimeImmutable($request['requestDate']))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
        $this->store->prepareCollections([self::COLLECTION]);
        $row=['_id'=>$request['_id'],'customer'=>$request['customer'],'day'=>$day,
            'meal'=>$request['meal']==='LUNCH'?'Lunch':'Dinner','lines'=>$lines,...self::totals($lines),
            'approvedBy'=>$actor,'approvedVia'=>$actor===null?'whatsapp':'admin','approvedAt'=>gmdate(DATE_ATOM),'version'=>1,'corrections'=>[]];
        return $this->store->put(self::COLLECTION,(new Wallet($this->store))->extras($row,$actor??''),true);
    }
    private static function totals(array $lines):array {
        $sum=['tiffinQuantity'=>0,'tiffinPaise'=>0,'itemPaise'=>0,'totalPaise'=>0];
        foreach($lines as $line){
            $amount=$line['ratePaise']*$line['quantity'];
            if($line['kind']==='tiffin'){$sum['tiffinQuantity']+=$line['quantity'];$sum['tiffinPaise']+=$amount;}
            else $sum['itemPaise']+=$amount;
            $sum['totalPaise']+=$amount;
        }
        return $sum;
    }
    /** Quantities only. The approved rate stays fixed and zero removes a line's charge. */
    public function correct(string $id,array $body,string $actor):array {
        $reason=is_string($body['reason']??null)?trim($body['reason']):'';
        if(mb_strlen($reason)<5||mb_strlen($reason)>300)throw new HttpError(400,'Enter a correction reason of 5 to 300 characters.');
        if(!is_array($body['quantities']??null)||!$body['quantities'])throw new HttpError(400,'Enter the corrected quantities.');
        return $this->store->transaction(function()use($id,$body,$reason,$actor){
            $doc=$this->store->get(self::COLLECTION,$id)??throw new HttpError(404,'Approved extras not found.');
            if($doc['version']!==($body['version']??null))throw new HttpError(409,'These extras changed. Refresh before correcting.');
            $quantities=$body['quantities'];$changes=[];
            foreach($doc['lines'] as &$line){
                if(!array_key_exists($line['_id'],$quantities))continue;
                $next=$quantities[$line['_id']];unset($quantities[$line['_id']]);
                if(!is_int($next)||$next<0||$next>1000000)throw new HttpError(400,'Use whole quantities of zero or more.');
                if($next!==$line['quantity'])$changes[]=['line'=>$line['_id'],'name'=>$line['name'],'from'=>$line['quantity'],'to'=>$next];
                $line['quantity']=$next;
            }
            unset($line);
            if($quantities)throw new HttpError(400,'Only approved items can be corrected.');
            if(!$changes)throw new HttpError(400,'No quantity was changed.');
            $before=$doc['totalPaise'];
            $doc=array_replace($doc,self::totals($doc['lines']));
            $doc['corrections'][]=['changes'=>$changes,'beforePaise'=>$before,'afterPaise'=>$doc['totalPaise'],'reason'=>$reason,'by'=>$actor,'at'=>gmdate(DATE_ATOM)];
            $doc['version']++;
            // The wallet moves only by the difference, in the same transaction.
            $doc=$this->store->put(self::COLLECTION,(new Wallet($this->store))->extras($doc,$actor));
            // Only checks that the invoice could take it. Changing the invoice needs its own approval.
            // Extras that no invoice charges yet can still be corrected before they are approved for the next one.
            $bills=$this->bills($doc['customer']);
            if(in_array(BillExtras::state($doc,$bills),['adjustment','review'],true))BillExtras::adjust(BillExtras::invoice($doc,$bills),$doc);
            return success($doc,'Extras corrected.');
        });
    }
    /** An admin approves putting one late or corrected request on its existing invoice. */
    public function adjustInvoice(string $id,array $body,string $actor):array {
        $reason=is_string($body['reason']??null)?trim($body['reason']):'';
        if(mb_strlen($reason)<5||mb_strlen($reason)>300)throw new HttpError(400,'Enter an approval reason of 5 to 300 characters.');
        return $this->store->transaction(function()use($id,$body,$reason,$actor){
            $doc=$this->store->get(self::COLLECTION,$id)??throw new HttpError(404,'Approved extras not found.');
            $bills=$this->bills($doc['customer']);$bill=BillExtras::invoice($doc,$bills);
            if(BillExtras::state($doc,$bills)!=='adjustment')throw new HttpError(409,'No invoice adjustment is waiting for these extras. Refresh first.');
            $before=Wallet::paise($bill['totalAmount']);$bill=BillExtras::adjust($bill,$doc);$after=Wallet::paise($bill['totalAmount']);
            if($doc['version']!==($body['version']??null)||$after!==($body['expectedPaise']??null))throw new HttpError(409,'The invoice or extras changed. Refresh before approving.');
            $bill['extraAdjustments'][]=['request'=>$id,'version'=>$doc['version'],'beforePaise'=>$before,'afterPaise'=>$after,'reason'=>$reason,'by'=>$actor,'at'=>gmdate(DATE_ATOM)];
            $this->store->put('bills',Billing::allocate($this->store,$bill));(new Wallet($this->store))->settleBills($doc['customer'],$actor);
            $bill=$this->store->get('bills',$bill['_id']);
            return success(['invoice'=>$bill['invoiceNo'],'totalPaise'=>$after,'status'=>$bill['status']],'Invoice adjusted.');
        });
    }
    /** An admin approves charging extras of a closed invoice on the next regular invoice. No invoice changes here. */
    public function approveNext(string $id,array $body,string $actor):array {
        $reason=is_string($body['reason']??null)?trim($body['reason']):'';
        if(mb_strlen($reason)<5||mb_strlen($reason)>300)throw new HttpError(400,'Enter an approval reason of 5 to 300 characters.');
        return $this->store->transaction(function()use($id,$body,$reason,$actor){
            $doc=$this->store->get(self::COLLECTION,$id)??throw new HttpError(404,'Approved extras not found.');$bills=$this->bills($doc['customer']);
            if(BillExtras::state($doc,$bills)!=='closed')throw new HttpError(409,'These extras are not waiting for the next invoice. Refresh first.');
            if($doc['version']!==($body['version']??null)||$doc['totalPaise']!==($body['expectedPaise']??null))throw new HttpError(409,'The extras changed. Refresh before approving.');
            $doc['lateApproval']=['version'=>$doc['version'],'invoice'=>BillExtras::invoice($doc,$bills)['invoiceNo'],'amountPaise'=>$doc['totalPaise'],'reason'=>$reason,'by'=>$actor,'at'=>gmdate(DATE_ATOM)];
            return success($this->store->put(self::COLLECTION,$doc),'Approved for the next invoice.');
        });
    }
    private function bills(string $customer):array {return $this->store->find('bills',fn($b)=>$b['customer']===$customer);}
    /** Service-day revenue, billed or not, as regular meals are reported. Payments are counted by the regular bill. */
    public static function addToDays(Store $store,array &$days):void {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        foreach($store->all(self::COLLECTION) as $doc)if(isset($days[$doc['day']])&&$doc['day']<=$today)$days[$doc['day']]['approvedExtrasPaise']+=$doc['totalPaise'];
    }
    /** One service day, or one billing cycle. Reads never change any record. */
    public function listing(array $query):array {
        if(isset($query['date'])){$start=dayKey($query['date']);$end=$start.'~';}
        else{$period=(new ReadModels($this->store))->period($query);$start=substr($period['startDate'],0,10);$end=substr($period['endDate'],0,10);}
        $rows=$this->store->find(self::COLLECTION,fn($d)=>$d['day']>=$start&&$d['day']<$end);
        $people=$rows?array_column($this->store->all('tiffins'),null,'_id'):[];
        $rows=array_map(fn($d)=>[...$d,'customer'=>only($people[$d['customer']]??['_id'=>$d['customer']],['customerName','barcode'])],sorted($rows,['day'=>1,'createdAt'=>1]));
        $bills=[];if($rows)foreach($this->store->all('bills') as $b)$bills[$b['customer']][]=$b;
        $rows=array_map(function($row)use($bills){
            $mine=$bills[$row['customer']['_id']]??[];$bill=BillExtras::invoice($row,$mine);
            $state=BillExtras::state($row,$mine);$row+=['invoice'=>$bill['invoiceNo']??null,'billing'=>$state];
            if($state==='adjustment')$row['adjustment']=['status'=>$bill['status'],'fromPaise'=>Wallet::paise($bill['totalAmount']),'toPaise'=>Wallet::paise(BillExtras::adjust($bill,$row)['totalAmount'])];
            return $row;
        },$rows);
        $totals=['tiffinQuantity'=>0,'tiffinPaise'=>0,'itemPaise'=>0,'totalPaise'=>0];
        foreach($rows as $row)foreach($totals as $key=>$value)$totals[$key]=$value+$row[$key];
        return success(['enabled'=>$this->enabled(),'rows'=>$rows,'totals'=>$totals]);
    }
    /** Adds the posted amounts to request lists. $internal also includes who approved and corrected. */
    public static function attach(Store $store,array $requests,bool $internal):array {
        if(!$requests)return $requests;
        $posted=array_column($store->all(self::COLLECTION),null,'_id');
        return array_map(function($request)use($posted,$internal){
            $doc=$posted[$request['_id']]??null;if(!$doc)return $request;
            if(!$internal){$doc=only($doc,['day','meal','lines','tiffinPaise','itemPaise','totalPaise','version']);
                $doc['lines']=array_map(fn($line)=>only($line,['name','unit','kind','ratePaise','approvedQuantity','quantity']),$doc['lines']);}
            return [...$request,'postedExtras'=>$doc];
        },$requests);
    }
}
