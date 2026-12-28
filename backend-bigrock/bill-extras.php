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
        $rows=$store->find(self::LEDGER,fn($d)=>$d['customer']===$customer&&$d['day']>=$start&&$d['day']<$end&&$d['day']<=$today);
        foreach(sorted($rows,['day'=>1,'meal'=>-1,'_id'=>1]) as $row)foreach($row['lines'] as $line)if($line['quantity']>0)
            $lines[]=['source'=>$row['_id'],'version'=>$row['version'],'day'=>$row['day'],'meal'=>$row['meal'],'kind'=>$line['kind'],'name'=>$line['name'],'unit'=>$line['unit'],
                'quantity'=>$line['quantity'],'approvedQuantity'=>$line['approvedQuantity'],'ratePaise'=>$line['ratePaise'],'amountPaise'=>$line['ratePaise']*$line['quantity']];
        return $lines;
    }
    /** Called only when an admin generates this cycle's invoice. $bill is null for a new one. */
    public static function snapshot(Store $store,string $customer,array $period,?array $bill,int $carried):?array {
        $old=$bill['approvedExtras']??null;
        // The balance already moved to the next invoice, so its extras stay as they were.
        if(!empty($bill['carriedForward']))return $old;
        $lines=self::lines($store,$customer,substr($period['startDate'],0,10),substr($period['endDate'],0,10));
        $sum=fn(bool $tiffin)=>array_sum(array_map(fn($l)=>($l['kind']==='tiffin')===$tiffin?$l['amountPaise']:0,$lines));
        $next=['lines'=>$lines,'tiffinPaise'=>$sum(true),'itemPaise'=>$sum(false),'totalPaise'=>$sum(true)+$sum(false),
            'carriedPaise'=>$old['carriedPaise']??$carried,'paidPaise'=>$old['paidPaise']??0];
        if($next['totalPaise']+$next['carriedPaise']<$next['paidPaise'])throw new HttpError(409,'More was paid for extras than their corrected total. Review the refund first.');
        return $lines||$next['carriedPaise']||$next['paidPaise']?$next:null;
    }
}
