<?php
declare(strict_types=1);
namespace OMT;

/**
 * Approved extras shown as separate lines on the regular invoice. Their total is part of the
 * invoice total, so payments, advances, carry-forward and wallet settlement treat them like meals.
 * The wallet is debited once, on approval (Wallet::extras). The invoice shows that same debt.
 */
final class BillExtras {
    public const LEDGER='approvedextras';
    /** Paise of this request already charged on invoices that still stand. */
    public static function billed(array $row,array $bills):int {
        $sum=0;
        foreach($bills as $b)if(($b['status']??'')!=='Cancelled')foreach($b['approvedExtras']['lines']??[] as $line)if($line['source']===$row['_id'])$sum+=$line['amountPaise'];
        return $sum;
    }
    /** Whether the invoice charging this request, or the one its balance moved to, is fully paid. */
    public static function settled(array $row,array $bills):bool {
        $bill=self::invoice($row,$bills);$byId=array_column($bills,null,'_id');
        for($i=count($bills);$i>0&&!empty($bill['carriedForward']);$i--)$bill=$byId[$bill['carriedForwardTo']??'']??null;
        return ($bill['status']??'')==='Paid';
    }
    /** Extras for one cycle, up to today. Rates are the approved ones, quantities include corrections. */
    public static function lines(Store $store,string $customer,string $start,string $end):array {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');$lines=[];
        foreach($store->find(self::LEDGER,fn($d)=>$d['customer']===$customer&&$d['day']>=$start&&$d['day']<$end&&$d['day']<=$today) as $row)array_push($lines,...self::rowLines($row));
        return self::ordered($lines);
    }
    private static function ordered(array $lines):array {
        usort($lines,fn($a,$b)=>[$a['day'],$b['meal'],$a['source']]<=>[$b['day'],$a['meal'],$b['source']]);return $lines;
    }
    private static function rowLines(array $row,?string $late=null):array {
        $lines=[];
        foreach($row['lines'] as $line)if($line['quantity']>0)
            $lines[]=['source'=>$row['_id'],'version'=>$row['version'],'day'=>$row['day'],'meal'=>$row['meal'],'kind'=>$line['kind'],'name'=>$line['name'],'unit'=>$line['unit'],
                'quantity'=>$line['quantity'],'approvedQuantity'=>$line['approvedQuantity'],'ratePaise'=>$line['ratePaise'],'amountPaise'=>$line['ratePaise']*$line['quantity'],...($late===null?[]:['lateFrom'=>$late])];
        return $lines;
    }
    /** Extras for a new invoice. An existing invoice keeps its own until an admin approves an adjustment. */
    public static function snapshot(Store $store,string $customer,array $period):?array {
        $start=substr($period['startDate'],0,10);$lines=self::lines($store,$customer,$start,substr($period['endDate'],0,10));
        // Extras from an earlier, closed invoice join once, after an admin approved them for the next one.
        $rows=$store->find(self::LEDGER,fn($d)=>$d['customer']===$customer&&$d['day']<$start&&isset($d['lateApproval']));
        $bills=$rows?$store->find('bills',fn($b)=>$b['customer']===$customer):[];
        foreach($rows as $row)if(self::state($row,$bills)==='scheduled')array_push($lines,...self::rowLines($row,$row['lateApproval']['invoice']));
        return self::totals(self::ordered($lines));
    }
    /** The bill already charging this request, or the bill of its own cycle. */
    public static function invoice(array $row,array $bills):?array {
        foreach($bills as $b)if(($b['status']??'')!=='Cancelled'&&in_array($row['_id'],array_column($b['approvedExtras']['lines']??[],'source'),true))return $b;
        [$year,$month,$day]=array_map('intval',explode('-',$row['day']));
        foreach($bills as $b)if((int)($b['year']??0)===$year&&(int)($b['month']??0)===$month&&(string)($b['cycle']??'')===($day<=15?'1':'2'))return $b;
        return null;
    }
    /** Paid, cancelled and carried-forward invoices are never changed. */
    public static function open(array $bill):bool {return !in_array($bill['status']??'',['Cancelled','Paid'],true)&&empty($bill['carriedForward']);}
    /**
     * current: nothing to do. waiting: no invoice yet. adjustment: approval can change the open invoice.
     * closed: approval can add it to the next invoice. scheduled: approved for the next invoice.
     * review: a closed invoice already charges an earlier quantity, so billing it again would duplicate it.
     */
    public static function state(array $row,array $bills):string {
        $bill=self::invoice($row,$bills);
        $billed=($bill['status']??'')==='Cancelled'?null:(array_column($bill['approvedExtras']['lines']??[],'version','source')[$row['_id']]??null);
        if($billed===$row['version']||($billed===null&&!$row['totalPaise']))return 'current';
        if(!$bill||$row['day']>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d'))return 'waiting';
        if(self::open($bill))return 'adjustment';
        if($billed!==null)return 'review';
        return ($row['lateApproval']['version']??null)===$row['version']?'scheduled':'closed';
    }
    /** The same invoice with one approved request added, updated or removed. Regular charges are not recalculated. Only the total changes here, so run Billing::allocate() before saving. */
    public static function adjust(array $bill,array $row):array {
        if(!self::open($bill))throw new HttpError(409,'This invoice is paid, cancelled or carried forward, so its extras cannot change.');
        $old=$bill['approvedExtras']??[];
        $late=array_column($old['lines']??[],'lateFrom','source')[$row['_id']]??null;
        $kept=array_filter($old['lines']??[],fn($l)=>$l['source']!==$row['_id']);
        $next=self::totals(self::ordered([...$kept,...self::rowLines($row,$late)]));
        if($next)$bill['approvedExtras']=$next;else unset($bill['approvedExtras']);
        $bill['totalAmount']=(Wallet::paise($bill['totalAmount'])-($old['totalPaise']??0)+($next['totalPaise']??0))/100;
        return $bill;
    }
    private static function totals(array $lines):?array {
        $sum=fn(bool $tiffin)=>array_sum(array_map(fn($l)=>!isset($l['lateFrom'])&&($l['kind']==='tiffin')===$tiffin?$l['amountPaise']:0,$lines));
        $late=array_sum(array_map(fn($l)=>isset($l['lateFrom'])?$l['amountPaise']:0,$lines));
        return $lines?['lines'=>$lines,'tiffinPaise'=>$sum(true),'itemPaise'=>$sum(false),...($late?['latePaise'=>$late]:[]),'totalPaise'=>$sum(true)+$sum(false)+$late]:null;
    }
}
