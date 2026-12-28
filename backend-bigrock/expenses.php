<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/special-orders.php';
require_once __DIR__.'/approved-extras.php';
require_once __DIR__.'/meta-charges.php';
require_once __DIR__.'/billing.php';
require_once __DIR__.'/walk-ins.php';
require_once __DIR__.'/dashboard.php';
require_once __DIR__.'/expense-categories.php';
require_once __DIR__.'/employees.php';
require_once __DIR__.'/expense-evidence.php';
final class Expenses {
    use ExpenseEvidence;
    public const CATEGORIES=['groceries'=>'Food & groceries','staff'=>'Staff & wages','rent'=>'Rent','delivery'=>'Delivery & transport','utilities'=>'Utilities','supplies'=>'Supplies & packaging','maintenance'=>'Maintenance','other'=>'Other'];
    public function __construct(private readonly Store $store,private readonly string $merchant=''){}
    private function period(array $query):array {
        $today=new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata'));
        $period=Dashboard::periods(['year'=>$query['year']??$today->format('Y'),'month'=>$query['month']??$today->format('n'),'cycle'=>$query['cycle']??null]);
        return $period;
    }
    public function financialData(array $query):array {
        return $this->store->readSnapshot(fn()=>$this->buildFinancialData($query));
    }
    private function buildFinancialData(array $query):array {
        $period=$this->period($query);$year=$period['year'];$month=$period['month'];$cycle=$period['cycle'];
        $data=(new Dashboard($this->store))->financialReport(compact('year','month','cycle'))[1]['data'];
        $data['revenue']=[];$data['collections']=[];$data['basis']='bill-period';$data['period']=$period['label'];$data['basisWarnings']=[];
        $days=$this->days($period,$query);
        $today=$period['todayStart']->format('Y-m-d');
        $todayWalkInQty=0;
        $data['actualReceipts']=[];
        $data['walkInMealEvidenceGaps']=[];
        $bills=[];$allBills=[];$coverage=[];$generated=0;
        $matches=function($y,$m,$c) use ($year,$month,$cycle,$query,$days){
            if(($query['scope']??null)==='range'&&isset($query['from'],$query['to'])){
                if(!checkdate((int)$m,1,(int)$y)||!in_array((int)$c,[1,2],true))return false;
                $anchor=new \DateTimeImmutable(sprintf('%04d-%02d-01',$y,$m));
                $start=$anchor->format('Y-m-').((int)$c===1?'01':'16');
                $end=$anchor->format('Y-m-').((int)$c===1?'15':$anchor->format('t'));
                return $start<=array_key_last($days)&&$end>=array_key_first($days)&&($cycle===null||(int)$c===$cycle);
            }
            return ($year===null||(int)$y===$year)&&($month===null||(int)$m===$month)&&($cycle===null||(int)$c===$cycle);
        };
        foreach($this->store->all('bills')as $bill){
            $id=$bill['_id'];
            $allBills[$id]=$bill;
            if(($bill['status']??'')==='Cancelled')continue;
            $this->addInvoiceCoverage($coverage,$bill);
            $date=$bill['generatedAt']??$bill['createdAt']??null;
            $instant=$date?new \DateTimeImmutable($date):null;
            if($instant)$instant=$instant->setTimezone(new \DateTimeZone('Asia/Kolkata'));
            $y=$bill['year']??($instant?(int)$instant->format('Y'):null);$m=$bill['month']??($instant?(int)$instant->format('n'):null);$c=$bill['cycle']??($instant?((int)$instant->format('j')<=15?1:2):null);
            if(!$matches($y,$m,$c))continue;
            $bills[$id]=$bill+['_reportCycle'=>(int)$c];
            $generated+=Wallet::paise($bill['totalAmount']);
            if(!isset($bill['year'],$bill['month'],$bill['cycle']))$data['basisWarnings'][]='Invoice '.($bill['invoiceNo']??$id).' has no stored billing period; generation date used.';
            $data['revenue'][]=['invoice'=>$bill['invoiceNo']??$id,'billId'=>$id,'customer'=>$bill['customer'],'generatedAt'=>$date,'grossAmount'=>max(0,Wallet::paise($bill['totalAmount'])-Wallet::paise($bill['previousPendingAmount']??0))/100,'year'=>(int)$y,'month'=>(int)$m,'cycle'=>(int)$c,'receivedPaise'=>0,'carryPaise'=>Wallet::paise($bill['previousPendingAmount']??0)];
        }
        foreach($this->store->all('payments')as $payment){
            if(($payment['status']??'')!=='Success')continue;
            $billId=$payment['bill']??'';
            if(($allBills[$billId]['status']??null)==='Cancelled')continue;
            $applied=$this->appliedPayment($payment);
            $day=$this->receiptDay($payment['paymentDate']??null);
            if(isset($days[$day])&&$applied>0){
                $days[$day]['paymentReceivedPaise']+=$applied;
                $original=$allBills[$billId]??[];
                $data['actualReceipts'][]=['id'=>$payment['_id'],'kind'=>'invoice-payment','customer'=>$payment['customer']??null,'billId'=>$billId,'invoice'=>$original['invoiceNo']??($billId?:null),'year'=>$original['year']??null,'month'=>$original['month']??null,'cycle'=>$original['cycle']??null,'amountPaise'=>$applied,'receivedAt'=>$payment['paymentDate']??$payment['createdAt'],'method'=>$payment['paymentMethod']??null,'reference'=>$payment['transactionId']??null];
            }
            $bill=$bills[$billId]??null;
            if(!$bill)continue;
            $data['collections'][]=['id'=>$payment['_id'],'customer'=>$payment['customer'],'invoice'=>$bill['invoiceNo']??$bill['_id'],'billId'=>$bill['_id'],'receivedAt'=>$payment['paymentDate']??$payment['createdAt']??null,'amount'=>$applied/100,'kind'=>'invoice-payment','reference'=>$payment['transactionId']??'','cycle'=>$bill['_reportCycle']];
        }
        foreach($this->store->all('walkincustomers')as $person){
            $data['customers'][$person['_id']]=['name'=>$person['customerName']??'Walk-in'];
            $orders=[];$allOrders=[];
            foreach(WalkIns::earnedOrders($person)as $order){
                $day=$this->receiptDay($order['serviceDate']??$order['generatedAt']);
                $c=(int)substr($day,8,2)<=15?1:2;
                $allOrders[$order['id']]=$order;
                $meals=WalkIns::mealQuantities($order);
                if ($day===$today) $todayWalkInQty+=array_sum($meals);
                if(isset($days[$day])){
                    $days[$day]['walkInRevenuePaise']+=(int)$order['totalPaise'];
                    $days[$day]['walkInOrders']++;
                    if (!$meals) {
                        $days[$day]['walkInMissingMeals']++;
                        $data['walkInMealEvidenceGaps'][]=['id'=>$order['id'],'date'=>$day];
                    }
                    foreach ($meals as $key=>$quantity) $days[$day][$key]+=$quantity;
                    $days[$day]['walkInQty']+=array_sum($meals);
                    $days[$day]['totalQty']+=array_sum($meals);
                }
                if(!$matches(substr($day,0,4),substr($day,5,2),$c))continue;$orders[$order['id']]=$order;
                $data['revenue'][]=['invoice'=>$order['id'],'billId'=>$order['id'],'customer'=>$person['_id'],'generatedAt'=>$order['generatedAt'],'serviceDate'=>$order['serviceDate']??null,'grossAmount'=>$order['totalPaise']/100,'year'=>(int)substr($day,0,4),'month'=>(int)substr($day,5,2),'cycle'=>$c,'receivedPaise'=>0,'carryPaise'=>0];}
            $currentOrder=null;foreach(WalkIns::payments($person)as $index=>$payment){if(empty($payment['approvedBy']))continue;
                $day=$this->receiptDay($payment['paymentDate']??null);
                $amount=Wallet::paise($payment['amount']);
                $first=isset($payment['paidAfterPaise'])?$payment['paidAfterPaise']===$amount:$index===0;if($first)$currentOrder=$payment['unpaidOrderId']??$payment['receiptNo']??null;$orderId=$payment['unpaidOrderId']??$currentOrder;
                if(isset($days[$day])&&$amount>0){
                    $days[$day]['paymentReceivedPaise']+=$amount;
                    $days[$day]['walkInReceiptsPaise']+=$amount;
                    $originalDay=$this->receiptDay($allOrders[$orderId]['serviceDate']??$allOrders[$orderId]['generatedAt']??null);
                    $data['actualReceipts'][]=['id'=>$payment['receiptNo']??$person['_id'].'-'.$index,'kind'=>'walk-in-payment','customer'=>$person['_id'],'billId'=>$orderId,'invoice'=>$orderId,'year'=>$originalDay?(int)substr($originalDay,0,4):null,'month'=>$originalDay?(int)substr($originalDay,5,2):null,'cycle'=>$originalDay?((int)substr($originalDay,8,2)<=15?1:2):null,'amountPaise'=>$amount,'receivedAt'=>$payment['paymentDate'],'method'=>$payment['paymentMethod']??null,'reference'=>$payment['reference']??null];
                }
                if(!isset($orders[$orderId]))continue;$date=new \DateTimeImmutable($orders[$orderId]['serviceDate']??$orders[$orderId]['generatedAt']);$c=(int)$date->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('j')<=15?1:2;
                $data['collections'][]=['id'=>$payment['receiptNo']??'','customer'=>$person['_id'],'invoice'=>$orderId,'billId'=>$orderId,'receivedAt'=>$payment['paymentDate'],'amount'=>$payment['amount'],'kind'=>'walk-in-payment','reference'=>$payment['reference']??'','cycle'=>$c];}
        }
        $received=[];foreach($data['collections']as $row)$received[$row['billId']]=($received[$row['billId']]??0)+Wallet::paise($row['amount']);
        foreach($data['revenue']as &$row)$row['receivedPaise']=$received[$row['billId']]??0;unset($row);
        $data['dateRange']=['from'=>array_key_first($days),'to'=>array_key_last($days)];
        $dayKeys=$days;
        $dayKeys[$today]??=$this->emptyDay($today);
        $this->addTiffinActivity($dayKeys,$coverage,$data['basisWarnings']);
        $data['todayTiffins']=$dayKeys[$today]['regularQty']+$todayWalkInQty;
        $days=array_intersect_key($dayKeys,$days);
        $this->addBusinessCostsAndPg($days,$data,array_replace($query,['cycle'=>$cycle]));
        $this->gatewayCosts($data,$days,$query);
        $this->websiteActivity($days,$data,$query);
        $data['todayTiffins']+=$days[$today]['websiteQty']??0;
        $this->evidence($data,$days,$query);
        (new SpecialOrders($this->store))->addToDays($days);
        ApprovedExtras::addToDays($this->store,$days);
        (new MetaCharges($this->store))->includeIn($data,$days,fn($row)=>$this->expenseMatches($row,$query));
        foreach($days as &$row){
            $row['businessRevenuePaise']=$row['approvedExtrasPaise']+$row['specialRevenuePaise']+$row['liveRevenuePaise']+$row['walkInRevenuePaise']+$row['websiteRevenuePaise']+$row['pgRevenuePaise'];
            $row['operatingResultPaise']=$row['businessRevenuePaise']-$row['expensePaise'];
            $row['cashResultPaise']=$row['paymentReceivedPaise']-$row['cashOutflowPaise'];
        }
        unset($row);
        $data['daily']=array_values($period['year']===null?array_filter($days,fn($row)=>count(array_filter($row))>1):$days);
        $income=array_sum(array_map(fn($row)=>Wallet::paise($row['grossAmount']),$data['revenue']));$collection=array_sum(array_values($received));$expense=array_sum(array_column($data['expenses'],'amountPaise'));
        $data['expenseSummary']=['incomePaise'=>$income,'collectionPaise'=>$collection,'expensePaise'=>$expense,'netEarningsPaise'=>$income-$expense,'cashAfterExpensesPaise'=>$collection-$expense];
        foreach(array_keys($this->emptyDay('')) as $metric){
            if(!in_array($metric,['date','expensePaise'],true))$data['expenseSummary'][$metric]=array_sum(array_column($days,$metric));
        }
        $data['expenseSummary']['dailyExpensePaise']=array_sum(array_column($days,'expensePaise'));
        $data['expenseSummary']['dailyOperatingResultPaise']=$data['expenseSummary']['operatingResultPaise'];
        $data['expenseSummary']['dailyBusinessRevenuePaise']=$data['expenseSummary']['businessRevenuePaise'];
        $data['expenseSummary']['monthlyRevenueAdjustmentPaise']=array_sum(array_column($data['pgCharges'],'feePaise'));
        $data['expenseSummary']['pgRevenuePaise']+=$data['expenseSummary']['monthlyRevenueAdjustmentPaise'];
        $data['expenseSummary']['businessRevenuePaise']+=$data['expenseSummary']['monthlyRevenueAdjustmentPaise'];
        $data['expenseSummary']['monthlyAdjustmentPaise']=array_sum(array_column($data['monthlyAdjustments'],'amountPaise'));
        $data['expenseSummary']['salaryExpensePaise']=array_sum(array_column(array_filter($data['expenses'],fn($row)=>$row['source']==='payroll'),'amountPaise'));
        $data['expenseSummary']['operatingResultPaise']+=$data['expenseSummary']['monthlyRevenueAdjustmentPaise']-$data['expenseSummary']['monthlyAdjustmentPaise'];
        $data['expenseSummary']['generatedBillPaise']=$generated;
        $data['expenseSummary']['outstandingPaise']=array_sum(array_map(fn($row)=>Wallet::paise($row['outstanding']),$data['outstanding']));
        $summary=&$data['expenseSummary'];
        $summary['marginPercent']=$summary['businessRevenuePaise']>0?round(100*$summary['operatingResultPaise']/$summary['businessRevenuePaise'],2):null;
        $revenue=$summary['liveRevenuePaise']+$summary['walkInRevenuePaise']+$summary['websiteRevenuePaise'];
        $cost=$unallocated=$unassignedRows=0;
        foreach ($data['expenses'] as $item) {
            $use=$item['businessUse']??'unallocated';
            if ($use==='tiffin') $cost+=$item['amountPaise'];
            elseif ($use!=='pg') { $unallocated+=$item['amountPaise']; $unassignedRows+=(int)($item['amountPaise']!==0); }
        }
        $qty=($summary['walkInMissingMeals']||$summary['unpricedEntries']||$summary['uncertainCoverageEntries'])?0:$summary['totalQty'];
        $summary['tiffinRevenuePaise']=$revenue;
        $summary['tiffinCostPaise']=$cost;
        $summary['unallocatedPaise']=$unallocated;
        $summary['tiffinProfitPaise']=$unassignedRows?null:$revenue-$cost;
        $summary['tiffinMarginPercent']=$unassignedRows||!$revenue?null:round(100*($revenue-$cost)/$revenue,2);
        $summary['averageRevenuePaise']=$qty?(int)round($revenue/$qty):null;
        $summary['averageCostPaise']=$qty&&!$unassignedRows?(int)round($cost/$qty):null;
        $summary['averageProfitPaise']=$qty&&!$unassignedRows?(int)round(($revenue-$cost)/$qty):null;
        unset($summary);
        $snapshot=$data;
        // Delivery receipts and volume syncs change no amount, so they must not block a download.
        unset($snapshot['generatedAt'],$snapshot['messaging']['usage'],$snapshot['messaging']['meta']);
        $data['snapshot']=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));
        return $data;
    }
    private function receiptDay(?string $timestamp):string {
        if(!$timestamp)return '';
        $timezone=new \DateTimeZone('Asia/Kolkata');
        try{return (new \DateTimeImmutable($timestamp,$timezone))->setTimezone($timezone)->format('Y-m-d');}
        catch(\Exception){return '';}
    }
    private function appliedPayment(array $payment):int {
        return max(0,(int)($payment['amountAppliedPaise']??(Wallet::paise($payment['amount'])-(int)($payment['excessWalletCreditPaise']??0))));
    }
    private function expenseMatches(array $row,array $query):bool {
        foreach (['category','subcategory','source','paymentMethod','status'] as $key) {
            $filter=$query[$key]??'';
            if ($filter!==''&&$filter!=='all'&&$filter!==($row[$key]??null)) return false;
        }
        return true;
    }
    private static function allocations(array $row,array $days,string $today):array {
        $start=new \DateTimeImmutable($row['allocationFrom']);
        $length=1+$start->diff(new \DateTimeImmutable($row['allocationTo']))->days;
        $parts=[];
        for ($i=0;$i<$length;$i++) {
            $day=$start->modify("+$i days")->format('Y-m-d');
            if ($day>$today) break;
            if (isset($days[$day])) {
                $parts[$day]=intdiv($row['amountPaise']*($i+1),$length)-intdiv($row['amountPaise']*$i,$length);
            }
        }
        return $parts;
    }
    private function addBusinessCostsAndPg(array &$days,array &$data,array $query):void {
        $data['expenses']=[];$data['expenseEntries']=[];$data['salaryPayments']=[];$data['pgCharges']=[];$data['monthlyAdjustments']=[];
        $data['suppliers']=[];
        $data['missingExpensePaymentEvidence']=0;
        $data['expensePaymentEvidenceGaps']=[];
        $data['expenseCatalog']=(new ExpenseCategories($this->store))->catalog();
        $names=array_column($data['expenseCatalog']['items'],'name','id');
        $months=[];
        if ($query['cycle']===null) {
            foreach (array_keys($days) as $day) $months[substr($day,0,7)]=true;
            if (isset($query['from'],$query['to'])) {
                foreach (array_keys($months) as $month) {
                    $last=(new \DateTimeImmutable($month.'-01'))->format('Y-m-t');
                    if (!isset($days[$month.'-01'],$days[$last])) unset($months[$month]);
                }
            }
        }
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        foreach ($this->store->all('businessexpenses') as $row) {
            $row['source']='manual';
            $row['status']??='active';
            $month=$row['expensePeriod']??'';
            $recognized=$month===''?($row['date']??null):null;
            $operatingIncluded=$recognized!==null?isset($days[$recognized]):isset($months[$month]);
            if (!empty($row['allocationFrom'])) {
                $row['allocations']=self::allocations($row,$days,$today);
                $operatingIncluded=(bool)$row['allocations'];
                $row['sourceAmountPaise']=$row['amountPaise'];
                $row['amountPaise']=array_sum($row['allocations']);
            }
            $row['recognizedOn']=$recognized;
            $row['categoryName']=$names[$row['category']]??self::CATEGORIES[$row['category']]??$row['category'];
            $row['subcategoryName']=$names[$row['subcategory']??'']??null;
            $linked=false;
            if ($row['status']==='active') {
                foreach ($row['supplierPayments']??[] as $payment) {
                    if (isset($payment['reversedAt'])||!isset($days[$payment['date']])||
                        !$this->expenseMatches(array_replace($row,['paymentMethod'=>$payment['method']]),$query)) continue;
                    $days[$payment['date']]['cashOutflowPaise']+=$payment['amountPaise'];
                    $linked=true;
                }
            }
            if (!$this->expenseMatches($row,$query)&&!$linked) continue;
            if (!$this->expenseMatches($row,$query)) $operatingIncluded=false;
            $paymentDate=$this->receiptDay($row['paymentDate']??null);
            if ($operatingIncluded||isset($days[$paymentDate])||$linked) {
                $data['expenseEntries'][]=$row;
                if (!empty($row['supplier'])&&empty($row['provisional'])&&$row['status']==='active') {
                    $amount=$row['sourceAmountPaise']??$row['amountPaise'];
                    $paid=match($row['paymentStatus']??'unknown') {
                        'paid'=>$paymentDate!==''?$amount:null,'unpaid'=>self::supplierPaid($row['supplierPayments']??[]),default=>null
                    };
                    $data['suppliers'][]=['id'=>$row['_id'],'name'=>$row['supplier'],'amountPaise'=>$amount,'paidPaise'=>$paid,
                        'outstandingPaise'=>$paid===null?null:$amount-$paid,'date'=>$row['date'],'reference'=>$row['reference']??null,
                        'revision'=>$row['revision']??null,'payments'=>$row['supplierPayments']??[]];
                }
            }
            if ($row['status']!=='active') continue;
            if ($operatingIncluded) {
                if (isset($row['allocations'])) {
                    foreach ($row['allocations'] as $date=>$part) {
                        $days[$date]['expensePaise']+=$part;
                        if ($row['provisional']) $days[$date]['estimatedPaise']+=$part;
                    }
                } elseif ($recognized!==null) $days[$recognized]['expensePaise']+=(int)$row['amountPaise'];
                else $data['monthlyAdjustments'][]=$row;
                $data['expenses'][]=$row;
                $status=$row['paymentStatus']??null;
                if ($status!=='unpaid'&&($status!=='paid'||$paymentDate==='')) {
                    $data['missingExpensePaymentEvidence']++;
                    $data['expensePaymentEvidenceGaps'][]=only($row,['_id','date','title','categoryName','expensePeriod']);
                }
            }
            if (($row['paymentStatus']??null)==='paid'&&isset($days[$paymentDate])) {
                $days[$paymentDate]['cashOutflowPaise']+=(int)($row['sourceAmountPaise']??$row['amountPaise']);
            }
        }
        $cycles=[];
        foreach (array_keys($days) as $day) {
            $month=substr($day,0,7);
            if (isset($cycles[$month])) continue;
            $cycles[$month]=true;
            if ($month>'2000-01') $cycles[(new \DateTimeImmutable($month.'-01'))->modify('-1 month')->format('Y-m')]=true;
        }
        foreach ((new Employees($this->store))->financePayroll(array_keys($cycles)) as $p) {
            $base=['category'=>'payroll','subcategory'=>'payroll/payroll','categoryName'=>'Worker Salary',
                'source'=>'payroll','status'=>'active','title'=>$p['name'],'expensePeriod'=>$p['month']];
            if (!$this->expenseMatches($base,$query)) continue;
            $ref=only($p,['employee','periodStart','periodEnd','calendarDays']);
            $prefix='payroll-'.$p['employee'].'-';
            foreach ($p['attendance'] as $attendance) {
                $day=$attendance['date'];
                if (!isset($days[$day])) continue;
                $detail=$p['daily'][$day];
                $amount=$detail['earnedPaise'];
                $row=$base+['_id'=>$prefix.$day,'date'=>$day,'recognizedOn'=>$day,'amountPaise'=>$amount,
                    'subcategoryName'=>'Daily earnings','payroll'=>$ref+$detail+only($attendance,['states','automatic','deductAbsence','revision'])];
                $days[$day]['salaryExpensePaise']+=$amount;
                $days[$day]['salaryRows']++;
                $days[$day]['expensePaise']+=$amount;
                $data['expenses'][]=$row;
                $data['expenseEntries'][]=$row;
            }
            // Keep cycle adjustments on the original full payroll month basis.
            $adjustment=$p['netPaise']-array_sum(array_column($p['daily'],'earnedPaise'));
            if ($adjustment && isset($months[$p['month']])) {
                $row=$base+['_id'=>$prefix.$p['month'],'date'=>null,'recognizedOn'=>null,'amountPaise'=>$adjustment,
                    'subcategoryName'=>'Cycle adjustment','payroll'=>$ref+only($p['settings'],['allowancePaise','deductionPaise'])];
                $data['monthlyAdjustments'][]=$row;
                $data['expenses'][]=$row;
                $data['expenseEntries'][]=$row;
            }
        }
        foreach ($this->store->all('salarypayments') as $p) {
            $day=$p['date']??'';
            if (!isset($days[$day])||in_array(strtolower($p['status']??''),['cancelled','canceled','reversed','void'],true)||
                !$this->expenseMatches(['category'=>'payroll','subcategory'=>'payroll/payroll','source'=>'payroll','status'=>'active','paymentMethod'=>$p['method']??null],$query)) continue;
            $amount=(int)$p['amountPaise'];
            $days[$day]['salaryCashPaise']+=$amount;
            $days[$day]['cashOutflowPaise']+=$amount;
            $data['salaryPayments'][]=['id'=>$p['_id'],'name'=>$p['snapshot']['employee']['name']??null,'month'=>$p['month'],'date'=>$day,'method'=>$p['method']??null,'reference'=>$p['slipNo']??null,'amountPaise'=>$amount,'advanceRecoveredPaise'=>$p['advanceRecoveredPaise']??0];
        }
        $employees=array_column($this->store->all('employees'),'name','_id');
        foreach ($this->store->all('employeecash') as $movement) {
            $day=$this->receiptDay($movement['date']??null);
            $amount=(int)($movement['amountPaise']??0);
            if (!isset($days[$day])||$amount<=0||in_array(strtolower($movement['status']??''),['cancelled','canceled','reversed','void'],true)) continue;
            $name=$employees[$movement['employee']]??null;
            $method=$movement['method']??null;
            if ($movement['type']==='repayment') {
                $days[$day]['paymentReceivedPaise']+=$amount;
                $data['actualReceipts'][]=['id'=>$movement['_id'],'kind'=>'employee-advance-repayment','customerName'=>$name,'receivedAt'=>$day,'method'=>$method,'amountPaise'=>$amount];
            } elseif ($movement['type']==='advance'&&$this->expenseMatches(['category'=>'payroll','subcategory'=>'payroll/payroll','source'=>'payroll','status'=>'active','paymentMethod'=>$method],$query)) {
                $days[$day]['salaryAdvanceCashPaise']+=$amount;
                $days[$day]['cashOutflowPaise']+=$amount;
                $data['salaryPayments'][]=['id'=>$movement['_id'],'kind'=>'advance','name'=>$name,'month'=>null,'date'=>$day,'method'=>$method,'reference'=>$movement['_id'],'amountPaise'=>$amount,'advanceRecoveredPaise'=>0];
            }
        }
        $charges=[];
        $pgNames=array_column($this->store->all('pgstudents'),'name','_id');
        foreach ($this->store->all('pgcharges') as $charge) {
            if (in_array(strtolower($charge['status']??''),['cancelled','canceled','void','reversed'],true)) continue;
            $id=$charge['_id'];
            $charges[$id]=$charge;
            // PG charges are monthly fees. The cycle start is also the due date, with no daily allocation.
            if (!isset($months[$charge['month']??''])) continue;
            $data['pgCharges'][]=only($charge,['_id','student','month','periodStart','periodEnd','feePaise','paidPaise'])
                + ['customerName'=>$pgNames[$charge['student']??'']??null];
        }
        foreach ($this->store->all('pgpayments') as $p) {
            $day=$p['date']??'';
            if (!isset($days[$day])||in_array(strtolower($p['status']??''),['cancelled','canceled','reversed','void'],true)) continue;
            $amount=(int)$p['amountPaise'];
            $days[$day]['pgReceiptsPaise']+=$amount;
            $days[$day]['paymentReceivedPaise']+=$amount;
            $charge=$charges[$p['charge']??'']??[];
            $month=$charge['month']??$p['month']??'';
            $data['actualReceipts'][]=['id'=>$p['_id'],'kind'=>'pg-payment','customer'=>$p['student'],'customerName'=>$p['snapshot']['name']??null,'billId'=>$p['charge']??null,'invoice'=>$charge['invoiceNo']??$p['charge']??null,'year'=>$month?(int)substr($month,0,4):null,'month'=>$month?(int)substr($month,5,2):null,'cycle'=>null,'amountPaise'=>$amount,'receivedAt'=>$day,'method'=>$p['method']??null,'reference'=>$p['receiptNo']??null];
        }
    }
    private function websiteActivity(array &$days,array &$data,array $query):void {
        $data['websiteActivity']=[];
        $seen=[];
        foreach ($this->store->all('websiteorders') as $order) {
            if (($order['channel']??null)!=='web-prepaid'||empty($order['capture']['id'])||$order['paymentStatus']!=='Paid') continue;
            $p=$order['capture'];
            $q=$order['quote'];
            if (isset($seen[$p['id']])||$p['amount']!==$q['totalPaise']||$p['order_id']!==$order['gatewayOrder']) continue;
            $seen[$p['id']]=true;
            $paid=$this->receiptDay($p['at']);
            $served=$order['orderStatus']==='Delivered'?$this->receiptDay($order['deliveredAt']??null):'';
            $amount=$p['amount'];
            if (isset($days[$paid])) {
                $days[$paid]['paymentReceivedPaise']+=$amount;
                $days[$paid]['websiteReceiptsPaise']+=$amount;
                $days[$paid]['websiteAdvanceChangePaise']+=$amount;
                $data['actualReceipts'][]=['id'=>$p['id'],'kind'=>'website-payment','customer'=>null,'billId'=>$order['_id'],
                    'invoice'=>$order['_id'],'year'=>null,'month'=>null,'cycle'=>null,'amountPaise'=>$amount,'receivedAt'=>$p['at'],'method'=>'Razorpay','reference'=>$p['id']];
                $row=['_id'=>'gateway-web-'.$order['_id'],'category'=>'gateway','categoryName'=>'Razorpay fees','subcategory'=>'gateway/fees',
                    'subcategoryName'=>'Website checkout fee including tax','date'=>$paid,'recognizedOn'=>$paid,'title'=>$p['id'],'source'=>'gateway','status'=>'active','businessUse'=>'tiffin'];
                if ($this->expenseMatches($row,$query)) {
                    $fee=$p['fee']??null;
                    if (!is_int($fee)||$fee<0||$fee>$amount) $fee=null;
                    $tax=$p['tax']??null;
                    if ($fee===null||!is_int($tax)||$tax<0||$tax>$fee) $tax=null;
                    $data['gatewayCosts'][]=['date'=>$paid,'payment'=>$p['id'],'grossPaise'=>$amount,'feePaise'=>$fee,
                        'basePaise'=>$tax===null?null:$fee-$tax,'gstPaise'=>$tax,'settlement'=>null,'utr'=>null,'netPaise'=>null];
                    if ($fee!==null) {
                        $row['amountPaise']=$fee;
                        $days[$paid]['expensePaise']+=$fee;
                        $data['expenses'][]=$data['expenseEntries'][]=$row;
                    }
                }
            }
            $refund=0;$reversal=0;$beforeDelivery=0;
            foreach ($order['refunds']??[] as $entry) {
                if ($entry['status']!=='processed') continue;
                $when=$this->receiptDay($entry['at']);
                $priorToService=!$served||$when<$served;
                if ($priorToService) $beforeDelivery+=$entry['amount'];
                if (!isset($days[$when])) continue;
                $refund+=$entry['amount'];
                $days[$when]['websiteRefundPaise']+=$entry['amount'];
                $days[$when]['cashOutflowPaise']+=$entry['amount'];
                if ($priorToService) $days[$when]['websiteAdvanceChangePaise']-=$entry['amount'];
                else {
                    $days[$when]['websiteRevenuePaise']-=$entry['amount'];
                    $reversal+=$entry['amount'];
                }
            }
            $earned=$amount-$beforeDelivery;
            if (isset($days[$served])) {
                $days[$served]['websiteRevenuePaise']+=$earned;
                $days[$served]['websiteAdvanceChangePaise']-=$earned;
                if(empty($order['ownerTest'])) $days[$served]['websiteQty']+=$q['quantity'];
                $days[$served]['totalQty']+=$q['quantity'];
                $days[$served][strtolower($q['meal']).'Qty']+=$q['quantity'];
            }
            if ($refund||isset($days[$paid])||isset($days[$served])||isset($days[$q['date']])) {
                $data['websiteActivity'][]=['id'=>$order['_id'],'date'=>$q['date'],'area'=>$q['areaName'],'meal'=>$q['meal'],
                    'items'=>$q['items'],'status'=>$order['orderStatus'],'quantity'=>$q['quantity'],'feePaise'=>$q['feePaise'],
                    'foodPaise'=>$q['subtotalPaise']??null,'discountPaise'=>$q['promotion']['discount']??0,'rewardsPaise'=>$q['promotion']['redeemed']??0,
                    'paid'=>$paid,'served'=>$served,'collectionPaise'=>isset($days[$paid])?$amount:0,'refundPaise'=>$refund,'earnedPaise'=>(isset($days[$served])?$earned:0)-$reversal];
            }
        }
    }
    private function emptyDay(string $day):array {
        return ['date'=>$day,'breakfastQty'=>0,'lunchQty'=>0,'dinnerQty'=>0,'totalQty'=>0,'chargedExtraItems'=>0,
            'liveRevenuePaise'=>0,'unbilledRevenuePaise'=>0,'unpricedEntries'=>0,'uncertainCoverageEntries'=>0,
            'approvedExtrasPaise'=>0,'specialRevenuePaise'=>0,'specialReceiptsPaise'=>0,'websiteQty'=>0,'websiteRefundPaise'=>0,'websiteReceiptsPaise'=>0,'websiteAdvanceChangePaise'=>0,'websiteRevenuePaise'=>0,'regularQty'=>0,'walkInQty'=>0,'walkInOrders'=>0,'walkInMissingMeals'=>0,'walkInRevenuePaise'=>0,'walkInReceiptsPaise'=>0,'pgRevenuePaise'=>0,'pgReceiptsPaise'=>0,'businessRevenuePaise'=>0,
            'estimatedPaise'=>0,'salaryRows'=>0,'salaryExpensePaise'=>0,'salaryCashPaise'=>0,'salaryAdvanceCashPaise'=>0,'cashOutflowPaise'=>0,
            'paymentReceivedPaise'=>0,'expensePaise'=>0,'operatingResultPaise'=>0,'cashResultPaise'=>0];
    }
    private function days(array $period,array $query):array {
        $start=$period['start']??new \DateTimeImmutable('2000-01-01',new \DateTimeZone('Asia/Kolkata'));
        $end=$period['end']?->modify('-1 day')??$period['todayStart'];
        if(isset($query['from'])||isset($query['to'])){
            $start=new \DateTimeImmutable(dayKey($query['from']??''),new \DateTimeZone('Asia/Kolkata'));
            $end=new \DateTimeImmutable(dayKey($query['to']??''),new \DateTimeZone('Asia/Kolkata'));
            if($end<$start||$end>=$start->modify('+366 days'))throw new HttpError(400,'Select an ordered date range of at most 366 days.');
        }
        $days=[];
        for($date=$start;$date<=$end;$date=$date->modify('+1 day')){
            $key=$date->format('Y-m-d');
            $cycle=(int)$date->format('j')<=15?1:2;
            if((!isset($query['from'],$query['to'])||($query['scope']??null)==='range')&&$period['cycle']!==null&&$period['cycle']!==$cycle)continue;
            $days[$key]=$this->emptyDay($key);
        }
        if (!$days) throw new HttpError(400,'The selected dates do not overlap the selected billing cycle.');
        return $days;
    }
    public function regularMealDays(array $dates,array $bills):array {
        $days=[];$coverage=[];$warnings=[];
        foreach($dates as $date)$days[$date]=$this->emptyDay($date);
        foreach($bills as $bill){
            if(($bill['status']??'')!=='Cancelled')$this->addInvoiceCoverage($coverage,$bill);
        }
        $this->addTiffinActivity($days,$coverage,$warnings);
        return $days;
    }
    private function addInvoiceCoverage(array &$coverage,array $bill):void {
        foreach($bill['dailyDetails']??[] as $detail){
            $day=$this->receiptDay($detail['date']??null);
            if($day!=='')$coverage[$bill['customer']][$day][]=$detail;
        }
    }
    private function addTiffinActivity(array &$days,array $coverage,array &$warnings):void {
        $wallet=new Wallet($this->store);
        $entries=sorted($this->store->find('dailyentries',fn($row)=>isset($days[$this->receiptDay($row['date']??null)])),['createdAt'=>1,'_id'=>1]);
        $seen=[];
        foreach($entries as $entry){
            $day=$this->receiptDay($entry['date']);
            $customer=$entry['customer']??'';
            if(!$customer||in_array(strtolower((string)($entry['status']??'')),['cancelled','canceled','skipped','invalid'],true))continue;
            if(isset($seen[$customer][$day])){
                $warnings[]="Duplicate daily entry {$entry['_id']} on $day was excluded.";
                continue;
            }
            $seen[$customer][$day]=true;
            $keys=['breakfastQty','lunchQty','dinnerQty'];
            try {
                $quantities=array_map(fn($key)=>numeric($entry[$key]??0),$keys);
                $extraAmounts=array_map(fn($item)=>Wallet::paise($item['amount']??0),$entry['extraItems']??[]);
                $extras=array_sum($extraAmounts);
                if(min($quantities)<0||min([0,...$extraAmounts])<0)throw new HttpError(400,'Negative quantity or amount');
            } catch(HttpError){
                $warnings[]="Invalid quantities or amounts in daily entry {$entry['_id']} on $day.";
                continue;
            }
            if(array_sum($quantities)===0.0&&$extras===0)continue;
            foreach($keys as $index=>$key)$days[$day][$key]+=$quantities[$index];
            $days[$day]['totalQty']+=array_sum($quantities);
            $days[$day]['regularQty']+=array_sum($quantities);
            $days[$day]['chargedExtraItems']+=count(array_filter($extraAmounts,fn($amount)=>$amount>0));
            $details=$coverage[$customer][$day]??[];
            $detail=count($details)===1?$details[0]:null;
            $rates=$entry['walletBasis']['rates']??$entry['entryRates']??null;
            try {
                $sameQuantities=$detail&&$quantities===array_map(fn($key)=>numeric($detail[$key]??0),$keys);
                $unmatched=$detail?$this->unmatchedExtras($entry,$detail):$extras;
                $charge=$entry['walletBasis']['chargePaise']??($rates?$wallet->charge($entry,$rates):null);
                if($charge===null&&$sameQuantities&&$unmatched===0&&isset($detail['dailyTotal']))$charge=Wallet::paise($detail['dailyTotal']);
                if($charge===null)throw new HttpError(409,'Missing rate evidence');
                $days[$day]['liveRevenuePaise']+=$charge;
                if(count($details)>1)throw new HttpError(409,'Overlapping invoice details');
                if(!$detail){
                    $days[$day]['unbilledRevenuePaise']+=$charge;
                    continue;
                }
                $unbilled=$unmatched;
                if(!$sameQuantities){
                    foreach($keys as $index=>$key){
                        $meal=substr($key,0,-3);
                        $unbilled+=(int)round(max(0,$quantities[$index]-numeric($detail[$key]??0))*($rates[$meal]??0));
                    }
                }
                $days[$day]['unbilledRevenuePaise']+=min($charge,$unbilled);
            } catch(HttpError $error){
                $metric=isset($charge)?'uncertainCoverageEntries':'unpricedEntries';
                $days[$day][$metric]++;
                $warnings[]="Daily entry {$entry['_id']} on $day: ".$error->getMessage().'.';
            } finally {
                unset($charge);
            }
        }
    }
    private function unmatchedExtras(array $entry,array $detail):int {
        $billed=[];
        foreach($detail['extraItems']??[] as $item){
            $key=serialize([$item['description']??'',Wallet::paise($item['amount']??0)]);
            $billed[$key]=($billed[$key]??0)+1;
        }
        $unbilled=0;
        foreach($entry['extraItems']??[] as $item){
            $amount=Wallet::paise($item['amount']??0);
            $key=serialize([$item['description']??'',$amount]);
            if(($billed[$key]??0)>0)$billed[$key]--;
            else $unbilled+=$amount;
        }
        return $unbilled;
    }
    public function report(array $query):array {
        return $this->store->readSnapshot(fn()=>$this->buildReport($query));
    }
    private function buildReport(array $query):array {
        $period=$this->period($query);$year=$period['year'];$month=$period['month'];$cycle=$period['cycle'];$report=$this->buildFinancialData($query);
        $cycles=[1=>['cycle'=>1,'incomePaise'=>0,'collectionPaise'=>0,'expensePaise'=>0,'netPaise'=>0],2=>['cycle'=>2,'incomePaise'=>0,'collectionPaise'=>0,'expensePaise'=>0,'netPaise'=>0]];
        $categories=[];$breakdown=[];
        foreach($report['expenses']as $row){
            $amount=(int)$row['amountPaise'];
            if ($row['recognizedOn']!==null) {
                $c=(int)substr($row['recognizedOn'],8,2)<=15?1:2;
                $cycles[$c]['expensePaise']+=$amount;
            }
            foreach ($row['allocations']??[] as $date=>$part) {
                $cycles[(int)substr($date,8,2)<=15?1:2]['expensePaise']+=$part;
            }
            $category=$row['category'];$subcategory=$row['subcategory']??'';
            $categories[$category]=($categories[$category]??0)+$amount;
            $bucket=&$breakdown[$category][$subcategory];
            $bucket??=['category'=>$category,'subcategory'=>$subcategory,'categoryName'=>$row['categoryName'],'subcategoryName'=>$row['subcategoryName'],'amountPaise'=>0,'count'=>0,'quantities'=>[]];
            $bucket['amountPaise']+=$amount;$bucket['count']++;
            if (!empty($row['quantity'])&&!empty($row['unit'])) $bucket['quantities'][$row['unit']]=($bucket['quantities'][$row['unit']]??0)+(int)round((float)$row['quantity']*1000);
            unset($bucket);
        }
        foreach($report['revenue']as $row)$cycles[$row['cycle']]['incomePaise']+=Wallet::paise($row['grossAmount']);
        foreach($report['collections']as $row)$cycles[$row['cycle']]['collectionPaise']+=Wallet::paise($row['amount']);
        foreach($cycles as &$row)$row['netPaise']=$row['incomePaise']-$row['expensePaise'];unset($row);
        $entries=sorted($report['expenseEntries'],['date'=>-1,'createdAt'=>-1]);
        return success(['year'=>$year,'month'=>$month,'cycle'=>$cycle,'label'=>$period['label'],'categories'=>self::CATEGORIES,'messaging'=>$report['messaging'],'summary'=>$report['expenseSummary'],'daily'=>$report['daily'],'monthlyAdjustments'=>$report['monthlyAdjustments'],'dateRange'=>$report['dateRange'],'todayTiffins'=>$report['todayTiffins'],'snapshot'=>$report['snapshot'],'cycles'=>array_values(array_filter($cycles,fn($row)=>$cycle===null||$row['cycle']===$cycle)),'invoices'=>$report['revenue'],'receipts'=>$report['collections'],'actualReceipts'=>$report['actualReceipts'],'salaryPayments'=>$report['salaryPayments'],'pgCharges'=>$report['pgCharges'],'customers'=>$report['customers'],'basisWarnings'=>$report['basisWarnings'],'budgets'=>$report['budgets'],'suppliers'=>$report['suppliers'],'websiteActivity'=>$report['websiteActivity'],'gatewayCosts'=>$report['gatewayCosts'],'categoryTotalsPaise'=>$categories,'categoryBreakdown'=>array_merge([], ...array_map('array_values',array_values($breakdown))),'missingExpensePaymentEvidence'=>$report['missingExpensePaymentEvidence'],'expensePaymentEvidenceGaps'=>$report['expensePaymentEvidenceGaps'],'walkInMealEvidenceGaps'=>$report['walkInMealEvidenceGaps'],'entries'=>$entries,'incomeBasis'=>'Original invoice billing month and cycle. Receipt dates are retained unchanged.','expenseBasis'=>'Operating costs follow the applicable expense period. Cash outflow requires recorded payment evidence.']);
    }
    private function input(array $body):array {
        $date=dayKey((string)($body['date']??''));$today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if($date>$today||$date<'2000-01-01')throw new HttpError(400,'Use an actual expense date on or before today');
        $amount=$body['amount']??null;
        if(!is_scalar($amount)||!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',(string)$amount)||Wallet::paise($amount)<=0)throw new HttpError(400,'Enter a positive expense amount with at most two decimal places');
        $category=$this->expenseText($body,'category',100);
        $subcategory=$this->expenseText($body,'subcategory',100);
        $title=$this->expenseText($body,'title',300);$note=$this->expenseText($body,'note',1500);
        $method=$body['paymentMethod']??'Cash';if(!in_array($method,['Cash','UPI','Bank'],true))throw new HttpError(400,'Choose Cash, UPI or Bank');
        $input=['date'=>$date,'amountPaise'=>Wallet::paise($amount),'category'=>$category,'title'=>$title,'note'=>$note,'paymentMethod'=>$method];
        if ($subcategory !== '') $input['subcategory']=$subcategory;
        $period=$this->expenseText($body,'expensePeriod',7);
        if ($period !== '') {
            dayKey($period.'-01');
            if ($period<'2000-01'||$period>substr($today,0,7)) throw new HttpError(400,'Choose an expense month on or before this month');
        }
        $paymentDate=$this->expenseText($body,'paymentDate',10);
        if ($paymentDate !== '') {
            dayKey($paymentDate);
            if ($paymentDate<'2000-01-01'||$paymentDate>$today) throw new HttpError(400,'Choose an actual payment date on or before today');
        }
        $status=$body['paymentStatus']??null;
        if ($status!==null&&!in_array($status,['paid','unpaid','unknown'],true)) throw new HttpError(400,'Choose a valid payment status');
        if ($status!=='paid'&&$paymentDate!=='') throw new HttpError(400,'An actual payment date requires a paid expense');
        if ($status!==null) {
            $input['paymentStatus']=$status;
            $input['paymentDate']=$status==='paid'?($paymentDate?:$date):null;
        }
        $qty=$this->expenseText($body,'quantity',13);
        $unit=$this->expenseText($body,'unit',20);
        if ($qty!==''||$unit!=='') {
            if (!preg_match('/^\d{1,8}(?:\.\d{1,3})?$/D',$qty)||(float)$qty<=0||
                !in_array($unit,['kg','g','l','ml','piece','packet','bag','bottle','cylinder','other'],true)) {
                throw new HttpError(400,'Enter a positive quantity and choose its unit');
            }
        }
        foreach (['expensePeriod'=>$period,'quantity'=>$qty,'unit'=>$unit,'supplier'=>$this->expenseText($body,'supplier',200),'reference'=>$this->expenseText($body,'reference',200)] as $key=>$value) {
            if ($value!==''||array_key_exists($key,$body)) $input[$key]=$value!==''?$value:null;
        }
        if (isset($body['allocation'])) {
            $mode=$body['allocation'];
            if (!in_array($mode,['period','daily','estimate'],true)) throw new HttpError(400,'Invalid allocation');
            $input['allocationFrom']=$input['allocationTo']=null;
            $input['provisional']=$mode==='estimate';
            if ($mode!=='period') {
                if (!$period || !in_array($category,['rent','electricity','communication'],true) || $qty!=='')
                    throw new HttpError(400,'Daily allocation needs a fixed monthly cost without quantity');
                if ($mode==='estimate' && ($category!=='electricity'||$status!=='unpaid'))
                    throw new HttpError(400,'Only unpaid electricity estimates are supported');
                $from=dayKey(($body['allocationFrom']??'')?:$period.'-01');
                $to=dayKey(($body['allocationTo']??'')?:(new \DateTimeImmutable($period.'-01'))->format('Y-m-t'));
                if ($from>$to || substr($from,0,7)!==$period || substr($to,0,7)!==$period)
                    throw new HttpError(400,'Choose ordered dates inside the expense month');
                $input['allocationFrom']=$from;
                $input['allocationTo']=$to;
            }
        }
        if (isset($body['businessUse'])) {
            if (!in_array($body['businessUse'],['unallocated','tiffin','pg'],true)) throw new HttpError(400,'Invalid business use');
            $input['businessUse']=$body['businessUse'];
        }
        return $input;
    }
    private function checkOverlap(array $input,?string $id):void {
        if (empty($input['expensePeriod'])) return;
        foreach ($this->store->all('businessexpenses') as $other) {
            if ($other['_id']===$id || ($other['status']??'active')!=='active' ||
                ($other['expensePeriod']??null)!==$input['expensePeriod'] ||
                ($other['subcategory']??null)!==($input['subcategory']??null) ||
                (empty($input['allocationFrom']) && empty($other['allocationFrom']))) continue;
            if (($other['allocationFrom']??'')<=($input['allocationTo']??'9999') &&
                ($input['allocationFrom']??'')<=($other['allocationTo']??'9999'))
                throw new HttpError(409,'Overlapping fixed cost. Correct the existing source to replace an estimate.');
        }
    }
    private function expenseText(array $body,string $key,int $limit):string {
        $value=$body[$key]??'';
        if (!is_string($value)||strlen($value)>$limit||str_contains($value,"\0")) throw new HttpError(400,'Invalid expense field: '.$key);
        return trim($value);
    }
    private function validateClassification(array $input,?array $old):void {
        if (!isset($input['subcategory'])&&$old&&!isset($old['subcategory'])&&$old['category']===$input['category']) return;
        (new ExpenseCategories($this->store))->select($input['category'],$input['subcategory']??'',$old);
    }
    private function requestKey(array $body):string {
        $key=$body['requestId']??'';if(!is_string($key)||!preg_match('/^[a-z0-9-]{16,100}$/iD',$key))throw new HttpError(400,'A unique request ID is required');return $key;
    }
    public function save(array $body,string $actor,?string $id=null):array {
        $input=$this->input($body);$key=$this->requestKey($body);$fingerprint=hash('sha256',serialize($input));
        return $this->store->transaction(function()use($body,$actor,$id,$input,$key,$fingerprint){
            $this->store->prepareExpenseCollection();
            if($id===null){
                $existing=$this->store->first('businessexpenses',fn($row)=>($row['requestId']??null)===$key);
                if($existing){if(($existing['requestFingerprint']??'')!==$fingerprint)throw new HttpError(409,'This request was already used for a different expense');return success($existing);}
                $this->validateClassification($input,null);
                $this->checkOverlap($input,null);
                if (($input['paymentStatus']??null)==='unknown') throw new HttpError(400,'Choose paid or unpaid for a new expense');
                if (!isset($input['paymentStatus'])) {
                    $input['paymentStatus']='paid';
                    $input['paymentDate']=$input['date'];
                }
                $row=[...$input,'status'=>'active','revision'=>1,'requestId'=>$key,'requestFingerprint'=>$fingerprint,'createdBy'=>$actor,'history'=>[['action'=>'created','actor'=>$actor,'at'=>gmdate(DATE_ATOM)]]];
                return success($this->store->put('businessexpenses',$row,true),'Expense recorded',201);
            }
            $row=$this->store->get('businessexpenses',$id)??throw new HttpError(404,'Expense not found');
            $reason=trim((string)($body['reason']??''));if(strlen($reason)<5||strlen($reason)>500)throw new HttpError(400,'Explain this correction in 5–500 characters');
            $mutation=hash('sha256',serialize([$input,$reason]));
            if(isset($row['mutationRequests'][$key])){if($row['mutationRequests'][$key]!==$mutation)throw new HttpError(409,'Correction request already used');return success($row);}
            if(($row['status']??'')!=='active')throw new HttpError(409,'A cancelled expense cannot be edited');
            if (self::supplierPaid($row['supplierPayments']??[])) throw new HttpError(409,'Reverse the linked supplier payment before correcting or cancelling.');
            if(!is_int($body['revision']??null)||$body['revision']!==$row['revision'])throw new HttpError(409,'This expense changed. Refresh before editing');
            $this->validateClassification($input,$row);
            if (!empty($row['allocationFrom']) && !array_key_exists('allocationFrom',$input)) throw new HttpError(409,'Refresh and choose allocation');
            $this->checkOverlap($input,$id);
            $before=only($row,array_keys($input));
            if (isset($row['subcategory'])&&!isset($input['subcategory'])) {
                $before['subcategory']=$row['subcategory'];
                unset($row['subcategory']);
            }
            $row=array_replace($row,$input);$row['revision']++;$row['updatedBy']=$actor;$row['mutationRequests'][$key]=$mutation;
            $row['history'][]=['action'=>'corrected','actor'=>$actor,'at'=>gmdate(DATE_ATOM),'reason'=>$reason,'before'=>$before];
            return success($this->store->put('businessexpenses',$row),'Expense corrected');
        });
    }
    public function cancel(string $id,array $body,string $actor):array {
        $this->requestKey($body);$reason=trim((string)($body['reason']??''));if(strlen($reason)<5||strlen($reason)>500)throw new HttpError(400,'Enter a cancellation reason in 5–500 characters');
        return $this->store->transaction(function()use($id,$body,$reason,$actor){
            $row=$this->store->get('businessexpenses',$id)??throw new HttpError(404,'Expense not found');
            if(($row['status']??'')==='cancelled')return success($row);
            if (self::supplierPaid($row['supplierPayments']??[])) throw new HttpError(409,'Reverse the linked supplier payment before correcting or cancelling.');
            if(!is_int($body['revision']??null)||$body['revision']!==$row['revision'])throw new HttpError(409,'This expense changed. Refresh before cancelling');
            $row['status']='cancelled';$row['revision']++;$row['cancelledBy']=$actor;$row['cancelledAt']=gmdate(DATE_ATOM);$row['cancellationReason']=$reason;
            $row['history'][]=['action'=>'cancelled','actor'=>$actor,'at'=>$row['cancelledAt'],'reason'=>$reason];
            return success($this->store->put('businessexpenses',$row),'Expense cancelled; history retained');
        });
    }
}
