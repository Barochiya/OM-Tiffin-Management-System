<?php
declare(strict_types=1);
namespace OMT;

/**
 * Approved extras shown on the regular invoice, held apart from the regular charge.
 * Advance, wallet, refund and settlement rules run on regular($bill). combine() then restores
 * the full payable amounts. Both return a bill without extras exactly as it was.
 *
 * approvedExtras: totalPaise is this cycle, carriedPaise is unpaid extras from the previous
 * invoice, and paidPaise is the part of direct payments used for either of them.
 */
final class BillExtras {
    public const LEDGER='approvedextras';
    private static function charged(array $bill):int {return ($bill['approvedExtras']['totalPaise']??0)+($bill['approvedExtras']['carriedPaise']??0);}
    /** Unpaid extras inside the invoice balance. Payments cover the regular balance first. */
    public static function due(array $bill):int {
        return ($bill['status']??'')==='Cancelled'?0:self::charged($bill)-($bill['approvedExtras']['paidPaise']??0);
    }
    public static function regular(array $bill):array {return self::shift($bill,-1);}
    public static function combine(array $bill):array {return self::shift($bill,1);}
    private static function shift(array $bill,int $sign):array {
        if(empty($bill['approvedExtras'])||($bill['status']??'')==='Cancelled')return $bill;
        $paid=$bill['approvedExtras']['paidPaise'];
        $move=static fn(string $key,int $paise)=>(Wallet::paise($bill[$key]??0)+$sign*$paise)/100;
        $bill['totalAmount']=$move('totalAmount',self::charged($bill));
        $bill['previousPendingAmount']=$move('previousPendingAmount',$bill['approvedExtras']['carriedPaise']);
        $bill['paidAmount']=$move('paidAmount',$paid);
        if(isset($bill['directPaymentsAppliedPaise']))$bill['directPaymentsAppliedPaise']+=$sign*$paid;
        $bill['pendingAmount']=max(0,Wallet::paise($bill['totalAmount'])-Wallet::paise($bill['paidAmount']))/100;
        $bill['status']=$bill['pendingAmount']<=0?'Paid':($bill['paidAmount']>0?'Partial':'Pending');
        return $bill;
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
    public static function snapshot(Store $store,string $customer,array $period,int $carried):?array {
        $start=substr($period['startDate'],0,10);$lines=self::lines($store,$customer,$start,substr($period['endDate'],0,10));
        // Extras from an earlier, closed invoice join once, after an admin approved them for the next one.
        $rows=$store->find(self::LEDGER,fn($d)=>$d['customer']===$customer&&$d['day']<$start&&isset($d['lateApproval']));
        $bills=$rows?$store->find('bills',fn($b)=>$b['customer']===$customer):[];
        foreach($rows as $row)if(self::state($row,$bills)==='scheduled')array_push($lines,...self::rowLines($row,$row['lateApproval']['invoice']));
        return self::totals(self::ordered($lines),$carried,0);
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
    /** The same invoice with one approved request added, updated or removed. Regular charges are not recalculated. */
    public static function adjust(array $bill,array $row):array {
        if(!self::open($bill))throw new HttpError(409,'This invoice is paid, cancelled or carried forward, so its extras cannot change.');
        $old=$bill['approvedExtras']??[];$bill=self::regular($bill);
        $late=array_column($old['lines']??[],'lateFrom','source')[$row['_id']]??null;
        $kept=array_filter($old['lines']??[],fn($l)=>$l['source']!==$row['_id']);
        $next=self::totals(self::ordered([...$kept,...self::rowLines($row,$late)]),$old['carriedPaise']??0,$old['paidPaise']??0);
        if($next)$bill['approvedExtras']=$next;else unset($bill['approvedExtras']);
        return self::combine($bill);
    }
    private static function totals(array $lines,int $carried,int $paid):?array {
        $sum=fn(bool $tiffin)=>array_sum(array_map(fn($l)=>!isset($l['lateFrom'])&&($l['kind']==='tiffin')===$tiffin?$l['amountPaise']:0,$lines));
        $late=array_sum(array_map(fn($l)=>isset($l['lateFrom'])?$l['amountPaise']:0,$lines));
        $next=['lines'=>$lines,'tiffinPaise'=>$sum(true),'itemPaise'=>$sum(false),...($late?['latePaise'=>$late]:[]),'totalPaise'=>$sum(true)+$sum(false)+$late,
            'carriedPaise'=>$carried,'paidPaise'=>$paid];
        if($next['totalPaise']+$next['carriedPaise']<$next['paidPaise'])throw new HttpError(409,'More was paid for extras than their corrected total. Review the refund first.');
        return $lines||$next['carriedPaise']||$next['paidPaise']?$next:null;
    }
}
