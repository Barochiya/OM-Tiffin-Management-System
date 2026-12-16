<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/billing.php';
require_once __DIR__.'/documents.php';
require_once __DIR__.'/employee-notifications.php';
require_once __DIR__.'/employee-accounts.php';
final class Employees {
    public function __construct(private readonly Store $store,private readonly ?string $clock=null){}
    private function today():string{return $this->clock??(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');}
    private function person(string $id):array{return $this->store->get('employees',$id)??throw new HttpError(404,'Employee not found');}
    private function audit(string $type,string $id,array $before,array $after,string $actor):void{$this->store->put('employeeaudit',['type'=>$type,'target'=>$id,'before'=>$before,'after'=>$after,'actor'=>$actor],true);}
    private function paise(mixed $v):int{if(!is_numeric($v)||!is_finite((float)$v)||(float)$v<0||(float)$v>10000000||abs((float)$v*100-round((float)$v*100))>.0001)throw new HttpError(400,'Use a non-negative amount with at most two decimals');return (int)round((float)$v*100);}
    private function month(string $v):string{if(!preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/D',$v))throw new HttpError(400,'Use YYYY-MM');return $v;}
    private function terms(array $e,string $day):array{$current=null;foreach($e['terms']as $t)if($t['from']<=$day)$current=$t;return $current??$e['terms'][0];}
    private function cycleDay(array $e):int{
        if(isset($e['salaryCycleDay']))return (int)$e['salaryCycleDay'];
        // Existing paid calendar payroll keeps its original accounting basis.
        if($this->store->first('salarypayments',fn($p)=>$p['employee']===$e['_id'])||$this->store->first('employeepayroll',fn($p)=>$p['employee']===$e['_id']))return 1;
        return (int)substr($e['joiningDate'],8,2);
    }
    private function pinCycle(array $e,string $actor):array{if(isset($e['salaryCycleDay']))return $e;$old=$e;$e['salaryCycleDay']=$this->cycleDay($e);$e['revision']++;$e=$this->store->put('employees',$e);$this->audit('employee',$e['_id'],$old,$e,$actor);return $e;}
    private function anchor(string $month,int $day):string{$d=new \DateTimeImmutable($month.'-01');return $d->format('Y-m-').sprintf('%02d',min($day,(int)$d->format('t')));}
    private function cycle(array $e,string $month):array{
        $this->month($month);$day=$this->cycleDay($e);$changes=$e['salaryCycleChanges']??[];
        $start=$this->anchor($month,$day);
        // A change begins on the old cycle boundary. Its transition cycle ends
        // at the new day in the following month, with no gap or overlapping day.
        foreach($changes as $change){$fromMonth=substr($change['from'],0,7);if($month<$fromMonth)break;$day=(int)$change['day'];$start=$month===$fromMonth?$change['from']:$this->anchor($month,$day);}
        $nextMonth=(new \DateTimeImmutable($month.'-01'))->modify('+1 month')->format('Y-m');$next=$this->anchor($nextMonth,$day);
        foreach($changes as $change)if(substr($change['from'],0,7)===$nextMonth){$next=$change['from'];break;}
        $end=(new \DateTimeImmutable($next))->modify('-1 day')->format('Y-m-d');
        return ['month'=>$month,'start'=>$start,'end'=>$end,'nextStart'=>$next,'days'=>(int)(new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($next))->days,'day'=>$day];
    }
    private function currentMonth(array $e):string{$m=substr($this->today(),0,7);return $this->cycle($e,$m)['start']>$this->today()?(new \DateTimeImmutable($m.'-01'))->modify('-1 month')->format('Y-m'):$m;}
    private function working(array $e,string $d):bool{return $d>=$e['joiningDate']&&$d<=$this->today()&&(empty($e['endDate'])||$d<=$e['endDate']);}
    public function listing():array{return success(['today'=>$this->today(),'employees'=>sorted($this->store->all('employees'),['name'=>1])]);}
    public function save(array $b,string $actor,?string $id=null):array{
        return $this->store->transaction(function()use($b,$actor,$id){
            $this->store->prepareEmployeeCollections();$old=$id?$this->person($id):null;$revision=$b['revision']??0;if(!is_int($revision)||$revision!==($old['revision']??0))throw new HttpError(409,'Employee changed. Refresh and retry.');
            $name=trim((string)($b['name']??''));$phone=trim((string)($b['phone']??''));if(preg_match_all('/./us',$name)<2||preg_match_all('/./us',$name)>100||!preg_match('/^[0-9+ ()-]{10,20}$/D',$phone))throw new HttpError(400,'Enter a name and valid mobile number');
            $joining=dayKey($b['joiningDate']??'');$end=empty($b['endDate'])?null:dayKey($b['endDate']);if($end&&$end<$joining)throw new HttpError(400,'Last working day cannot precede joining');
            if($old&&$joining!==$old['joiningDate'])throw new HttpError(400,'Joining date cannot change after employee creation');
            if($old&&$end&&$end<$this->today()&&$end!==$old['endDate'])throw new HttpError(400,'Use today or a future last working day');
            $resignationReason=trim((string)($b['resignationReason']??($old['resignationReason']??'')));if(strlen($resignationReason)>500)throw new HttpError(400,'Employment end note must be at most 500 characters');$shifts=$b['shifts']??[];if(!is_array($shifts)||count($shifts)!==2||count(array_unique($shifts))!==2||array_diff($shifts,['Morning','Afternoon','Night']))throw new HttpError(400,'Select exactly two different shifts');
            sort($shifts);$deduct=true;
            $term=['from'=>$old?max($joining,(new \DateTimeImmutable($this->today()))->modify('+1 day')->format('Y-m-d')):$joining,'salaryPaise'=>$this->paise($b['salary']??null),'shifts'=>$shifts,'deductAbsence'=>$deduct];
            $terms=$old['terms']??[];$last=$terms?end($terms):null;
            if(!$last||$last['salaryPaise']!==$term['salaryPaise']||$last['shifts']!==$shifts||$last['deductAbsence']!==$deduct){if($last&&$last['from']===$term['from'])array_pop($terms);$terms[]=$term;}
            if($old&&isset($b['termsEffectiveDate'])){$from=dayKey($b['termsEffectiveDate']);if($from<$joining)throw new HttpError(400,'Salary effective date cannot precede joining');$chosen=['from'=>$from,'salaryPaise'=>$term['salaryPaise'],'shifts'=>$shifts,'deductAbsence'=>$deduct];$active=$this->terms($old,$from);$changes=$active['salaryPaise']!==$chosen['salaryPaise']||$active['shifts']!==$shifts;foreach($old['terms']as $future)if($future['from']>$from&&($future['salaryPaise']!==$chosen['salaryPaise']||$future['shifts']!==$shifts))$changes=true;if($changes){foreach($this->store->find('salarypayments',fn($p)=>$p['employee']===$id)as $payment)foreach($payment['snapshot']['attendance']as $row)if($row['date']>=$from)throw new HttpError(409,'This date is included in a salary slip. Choose a date after the paid attendance.');$terms=array_values(array_filter($old['terms'],fn($t)=>$t['from']<$from));$terms[]=$chosen;}else $terms=$old['terms'];}
            $cycleDay=$b['salaryCycleDay']??($old?(($old['salaryCycleChanges']??[])?end($old['salaryCycleChanges'])['day']:$this->cycleDay($old)):(int)substr($joining,8,2));if(filter_var($cycleDay,FILTER_VALIDATE_INT)===false||(int)$cycleDay<1||(int)$cycleDay>31)throw new HttpError(400,'Salary cycle start day must be 1 to 31');$cycleDay=(int)$cycleDay;
            $baseDay=$old?$this->cycleDay($old):$cycleDay;$changes=$old['salaryCycleChanges']??[];$lastCycleDay=$changes?end($changes)['day']:$baseDay;
            if($old&&$cycleDay!==$lastCycleDay){$current=$this->cycle($old,$this->currentMonth($old));$from=$current['nextStart'];if($changes&&end($changes)['from']===$from)array_pop($changes);$changes[]=['from'=>$from,'day'=>$cycleDay];}
            $e=array_replace($old??[],['salaryCycleDay'=>$baseDay,'salaryCycleChanges'=>$changes,'name' =>$name,'phone'=>$phone,'joiningDate'=>$joining,'endDate'=>$end,'resignationReason'=>$resignationReason,'terms'=>$terms,'revision'=>$revision+1]);
            $e=$this->store->put('employees',$e,$old===null);if($old&&preg_replace('/\D/','',$old['phone'])!==preg_replace('/\D/','',$e['phone'])){foreach($this->store->find('employeeotps',fn($o)=>$o['employee']===$e['_id']&&empty($o['usedAt']))as $otp){$otp['usedAt']=gmdate('c');$otp['resetTokenHash']=null;$this->store->put('employeeotps',$otp);}$account=$this->store->first('employeeaccounts',fn($a)=>$a['employee']===$e['_id']);if($account){$account['sessionVersion']=($account['sessionVersion']??0)+1;$this->store->put('employeeaccounts',$account);}}$this->audit('employee',$e['_id'],$old??[],$e,$actor);if(!$old)(new EmployeeAccounts($this->store))->ensure($e['_id'],$actor);return success($e);
        });
    }
    private function attendance(array $e,string $month):array{
        $period=$this->cycle($e,$month);$start=new \DateTimeImmutable($period['start']);$end=$period['end'];$overrides=[];
        foreach($this->store->find('employeeattendance',fn($a)=>$a['employee']===$e['_id']&&$a['date']>=$period['start']&&$a['date']<=$period['end'])as $a)$overrides[$a['date']]=$a;
        $rows=[];for($d=$start->format('Y-m-d');$d<=$end&&$d<=$this->today();$d=(new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')){
            if(!$this->working($e,$d))continue;$t=$this->terms($e,$d);$a=$overrides[$d]??null;$states=array_fill_keys($t['shifts'],'Present');foreach($states as $shift=>$_)if(isset($a['states'][$shift]))$states[$shift]=$a['states'][$shift];
            $rows[]=['date'=>$d,'states'=>$states,'automatic'=>$a===null,'revision'=>$a['revision']??0,'salaryPaise'=>$t['salaryPaise'],'deductAbsence'=>$t['deductAbsence']];
        }return $rows;
    }
    public function mark(string $id,array $b,string $actor):array{
        return $this->store->transaction(function()use($id,$b,$actor){$e=$this->person($id);$day=dayKey($b['date']??'');if(!$this->working($e,$day))throw new HttpError(400,'Attendance is available only from joining through today / last working day');
            if($this->store->first('salarypayments',fn($p)=>$p['employee']===$id&&in_array($day,array_column($p['snapshot']['attendance'],'date'),true)))throw new HttpError(409,'This day is included in a salary payment slip. Its attendance is locked; later days can still be edited.');
            $key=substr(hash('sha256','attendance:'.$id.':'.$day),0,24);$old=$this->store->get('employeeattendance',$key);if(($b['revision']??null)!==($old['revision']??0))throw new HttpError(409,'Attendance changed. Refresh and retry.');
            $states=$b['states']??[];$shifts=$this->terms($e,$day)['shifts'];if(!is_array($states)||count($states)!==2||array_diff(array_keys($states),$shifts)||array_diff($states,['Present','Absent']))throw new HttpError(400,'Set Present or Absent for both assigned shifts');
            $a=['_id'=>$key,'employee'=>$id,'date'=>$day,'states'=>$states,'revision'=>($old['revision']??0)+1];if(($old['states']??null)===$states)return success($old);
            $a=$this->store->put('employeeattendance',$a,$old===null);$this->audit('attendance',$key,$old??[],$a,$actor);$absent=array_keys(array_filter($states,fn($v)=>$v==='Absent'));if($absent){$m=substr($day,0,7);if($this->cycle($e,$m)['start']>$day)$m=(new \DateTimeImmutable($m.'-01'))->modify('-1 month')->format('Y-m');$cycle=$this->cycle($e,$m);$deduction=(int)round($this->terms($e,$day)['salaryPaise']/$cycle['days']/2*count($absent));(new EmployeeNotifications($this->store))->enqueue('absence',$e,$key,$a['revision'],[$e['name'],EmployeeNotifications::date($day),implode(' and ',$absent),EmployeeNotifications::amount($deduction),EmployeeNotifications::date($cycle['start']).' - '.EmployeeNotifications::date($cycle['end'])],$day);}return success($a);
        });
    }
    private function advanceBalance(string $id,?array $cash=null,?array $payments=null):int{$balance=0;foreach($cash??$this->store->find('employeecash',fn($a)=>$a['employee']===$id)as $a)$balance+=($a['type']==='advance'?1:-1)*$a['amountPaise'];foreach($payments??$this->store->find('salarypayments',fn($p)=>$p['employee']===$id)as $p)$balance-=($p['advanceRecoveredPaise']??0);return $balance;}
    public function cash(string $id,array $b,string $actor):array{return $this->store->transaction(function()use($id,$b,$actor){$e=$this->person($id);$this->store->prepareEmployeeCollections();$request=(string)($b['requestId']??'');if(!preg_match('/^[a-f0-9-]{36}$/Di',$request))throw new HttpError(400,'Entry request identity is required');$amount=$this->paise($b['amount']??null);$date=dayKey($b['date']??'');$type=$b['type']??'';$method=$b['method']??'';$note=trim((string)($b['note']??''));if(!$amount||!in_array($type,['advance','repayment'],true)||!in_array($method,['Cash','UPI','Bank transfer'],true)||$date>$this->today()||$date<$e['joiningDate']||strlen($note)<3||strlen($note)>500)throw new HttpError(400,'Enter a positive amount, valid date, method and reason');$key=substr(hash('sha256','employee-cash:'.$id.':'.$request),0,24);$fingerprint=hash('sha256',serialize([$id,$amount,$date,$type,$method,$note]));$existing=$this->store->get('employeecash',$key);if($existing){if($existing['fingerprint']!==$fingerprint)throw new HttpError(409,'Entry request already used with different details');return success($existing);}if($type==='repayment'&&$amount>$this->advanceBalance($id))throw new HttpError(400,'Deposit exceeds outstanding advance');$data=['_id'=>$key,'employee'=>$id,'amountPaise'=>$amount,'date'=>$date,'type'=>$type,'method'=>$method,'note'=>$note,'fingerprint'=>$fingerprint,'actor'=>$actor];$data=$this->store->put('employeecash',$data,true);$this->audit('cash',$key,[],$data,$actor);$nt=$type==='advance'?'advance':'deposit';(new EmployeeNotifications($this->store))->enqueue($nt,$e,$key,1,[$e['name'],EmployeeNotifications::amount($amount),EmployeeNotifications::date($date),$method,EmployeeNotifications::amount($this->advanceBalance($id)),strtoupper(substr($key,-8))],$date);return success($data);});}
    private function payroll(array $e,string $month,array $rows,?array $cash=null,?array $salaryPayments=null,bool $finance=false):array{
        $period=$this->cycle($e,$month);$days=$period['days'];$gross=0;$absence=0;$absent=0;$present=0;
        $weights=[];
        foreach($rows as $row){$previous=$absence;$gross+=$row['salaryPaise']/$days;foreach($row['states']as $status){if($status==='Absent'){$absent++;if($row['deductAbsence'])$absence+=$row['salaryPaise']/$days/2;}else $present++;}
            $weights[$row['date']]=['gross'=>$row['salaryPaise']/$days,'absence'=>$absence-$previous];
        }
        $settings=$this->store->first('employeepayroll',fn($p)=>$p['employee']===$e['_id']&&$p['month']===$month)??['revision'=>0,'allowancePaise'=>0,'deductionPaise'=>0,'note'=>''];
        $salaryPayments??=$this->store->find('salarypayments',fn($p)=>$p['employee']===$e['_id']);
        $payments=sorted(array_filter($salaryPayments,fn($p)=>$p['month']===$month),['createdAt'=>-1]);$paid=array_sum(array_map(fn($p)=>$p['amountPaise']+($p['advanceRecoveredPaise']??0),$payments));$gross=(int)round($gross);$absence=(int)round($absence);$net=max(0,$gross-$absence+$settings['allowancePaise']-$settings['deductionPaise']);
        $advance=$this->advanceBalance($e['_id'],$cash,$salaryPayments);$remaining=$net-$paid;return ($finance ? ['daily'=>self::allocatePayroll($weights,$gross,$absence)] : []) + ['advanceOutstandingPaise'=>$advance,'advanceToRecoverPaise'=>min(max(0,$remaining),max(0,$advance)),'cashPayablePaise'=>max(0,$remaining-$advance),'month'=>$month,'periodStart'=>$period['start'],'periodEnd'=>$period['end'],'calendarDays'=>$days,'accruedDays'=>count($rows),'presentShifts'=>$present,'absentShifts'=>$absent,'grossPaise'=>$gross,'absenceDeductionPaise'=>$absence,'netPaise'=>$net,'paidPaise'=>$paid,'balancePaise'=>$net-$paid,'settings'=>$settings,'payments'=>$payments];
    }
    // Round over the entire payroll cycle before filtering dates. Assign the
    // independent gross/deduction rounding difference only to an earning day.
    private static function allocatePayroll(array $weights,int $gross,int $absence):array {
        $earnedTotal=$absenceTotal=0.0;
        $earnedRounded=$absenceRounded=0;
        $daily=[];
        foreach ($weights as $date=>$weight) {
            $earnedTotal+=max(0,$weight['gross']-$weight['absence']);
            $absenceTotal+=$weight['absence'];
            $earned=(int)round($earnedTotal)-$earnedRounded;
            $lost=(int)round($absenceTotal)-$absenceRounded;
            $daily[$date]=['earnedPaise'=>$earned,'absencePaise'=>$lost,'grossPaise'=>$earned+$lost];
            $earnedRounded+=$earned;
            $absenceRounded+=$lost;
        }
        $delta=$gross-$absence-$earnedRounded;
        if ($delta) foreach (array_reverse($daily,true) as $date=>$row) {
            if ($weights[$date]['gross']-$weights[$date]['absence']<0.000001 || $row['earnedPaise']+$delta<0) continue;
            $daily[$date]['earnedPaise']+=$delta;
            $daily[$date]['grossPaise']+=$delta;
            break;
        }
        return $daily;
    }
    public function financePayroll(array $months): iterable {
        foreach ($this->store->all('employees') as $employee) {
            foreach ($months as $month) {
                $period=$this->cycle($employee,$month);
                if ($period['end']<$employee['joiningDate']||$period['start']>$this->today()) continue;
                $attendance=$this->attendance($employee,$month);
                if (!$attendance) continue;
                $payroll=$this->payroll($employee,$month,$attendance,finance:true);
                yield ['employee'=>$employee['_id'],'name'=>$employee['name'],'attendance'=>$attendance]+$payroll;
            }
        }
    }
    public function detail(string $id,string $month,bool $includeAdmin=true):array {
        $employee=$this->person($id);
        $e=array_replace($employee,['salaryCycleDay'=>$this->cycleDay($employee)]);
        $current=$this->currentMonth($e);
        if($month==='current')$month=$current;
        $rows=$this->attendance($e,$month);
        $payments=$this->store->find('salarypayments',fn($p)=>$p['employee']===$id);
        $cash=$this->store->find('employeecash',fn($a)=>$a['employee']===$id);
        $options=[];
        $first=substr($e['joiningDate'],0,7);
        if($this->cycle($e,$first)['start']>$e['joiningDate'])$first=(new \DateTimeImmutable($first.'-01'))->modify('-1 month')->format('Y-m');
        for($m=$first;$m<=max($current,substr($e['joiningDate'],0,7));$m=(new \DateTimeImmutable($m.'-01'))->modify('+1 month')->format('Y-m'))$options[]=$this->cycle($e,$m);
        $data=['employee'=>$employee,'today'=>$this->today(),'currentCycleMonth'=>$current,
            'salaryPayments'=>sorted($payments,['createdAt'=>-1]),'cashEntries'=>sorted($cash,['createdAt'=>-1]),
            'advanceRecoveries'=>array_values(array_filter($payments,fn($p)=>($p['advanceRecoveredPaise']??0)>0)),
            'cycles'=>array_reverse($options),'attendance'=>$rows,'payroll'=>$this->payroll($e,$month,$rows,$cash,$payments)];
        if($includeAdmin){
            $data['loginAccount']=(new EmployeeAccounts($this->store))->status($id);
            $data['notifications']=array_slice(sorted($this->store->find('employeenotifications',fn($n)=>$n['employee']===$id),['createdAt'=>-1]),0,100);
            $data['audit']=array_slice(sorted($this->store->find('employeeaudit',fn($a)=>($a['target']??'')===$id||($a['after']['employee']??'')===$id),['createdAt'=>-1]),0,100);
        }
        return success($data);
    }
    public function adjustments(string $id,array $b,string $actor):array{
        return $this->store->transaction(function()use($id,$b,$actor){$this->pinCycle($this->person($id),$actor);$m=$this->month((string)($b['month']??''));if($this->cycle($this->person($id),$m)['start']>$this->today())throw new HttpError(400,'Future payroll is not available');$key=substr(hash('sha256','payroll:'.$id.':'.$m),0,24);$old=$this->store->get('employeepayroll',$key);if(($b['revision']??null)!==($old['revision']??0))throw new HttpError(409,'Payroll changed. Refresh and retry.');$note=trim((string)($b['note']??''));if(strlen($note)<3||strlen($note)>500)throw new HttpError(400,'Add a reason (3–500 characters)');$p=['_id'=>$key,'employee'=>$id,'month'=>$m,'allowancePaise'=>$this->paise($b['allowance']??0),'deductionPaise'=>$this->paise($b['deduction']??0),'note'=>$note,'revision'=>($old['revision']??0)+1];$e=$this->person($id);$preview=$this->payroll($e,$m,$this->attendance($e,$m));if(max(0,$preview['grossPaise']-$preview['absenceDeductionPaise']+$p['allowancePaise']-$p['deductionPaise'])<$preview['paidPaise'])throw new HttpError(409,'Adjustment would reduce earned salary below the amount already paid.');$p=$this->store->put('employeepayroll',$p,$old===null);$this->audit('payroll',$key,$old??[],$p,$actor);return success($p);});
    }
    public function payment(string $id,array $b,string $actor):array{
        return $this->store->transaction(function()use($id,$b,$actor){$e=$this->pinCycle($this->person($id),$actor);$m=$this->month((string)($b['month']??''));$request=(string)($b['requestId']??'');if(!preg_match('/^[a-f0-9-]{36}$/Di',$request))throw new HttpError(400,'Payment request identity is required');
            $key=substr(hash('sha256','salary:'.$id.':'.$request),0,24);$amount=$this->paise($b['amount']??null);$method=$b['method']??'';$date=dayKey($b['date']??'');$note=trim((string)($b['note']??''));if(!in_array($method,['Cash','UPI','Bank transfer'],true)||strlen($note)>500||$date>$this->today()||$date<$e['joiningDate']||$this->cycle($e,$m)['start']>$this->today())throw new HttpError(400,'Enter a valid payment amount, date and method');
            $fingerprint=hash('sha256',serialize([$id,$m,$amount,$method,$date,$note]));$existing=$this->store->get('salarypayments',$key);if($existing){if($existing['fingerprint']!==$fingerprint)throw new HttpError(409,'Payment request was already used with different details');return success($existing);}
            $rows=$this->attendance($e,$m);$p=$this->payroll($e,$m,$rows);if($amount>$p['cashPayablePaise']||($amount===0&&$p['advanceToRecoverPaise']===0))throw new HttpError(400,'Payment exceeds earned salary remaining for this salary cycle');
            $data=['_id'=>$key,'employee'=>$id,'month'=>$m,'advanceRecoveredPaise'=>$p['advanceToRecoverPaise'],'amountPaise'=>$amount,'method'=>$method,'date'=>$date,'note'=>$note,'fingerprint'=>$fingerprint,'slipNo'=>'SAL-'.str_replace('-','',$m).'-'.strtoupper(substr($key,-8)),'snapshot'=>['employee'=>['name'=>$e['name'],'phone'=>$e['phone'],'joiningDate'=>$e['joiningDate']],'payroll'=>array_diff_key($p,['payments'=>true]),'attendance'=>$rows,'paidAfterPaise'=>$p['paidPaise']+$amount+$p['advanceToRecoverPaise'],'balanceAfterPaise'=>$p['balancePaise']-$amount-$p['advanceToRecoverPaise']],'actor'=>$actor];
            $data=$this->store->put('salarypayments',$data,true);$this->audit('salarypayment',$key,[],$data,$actor);(new EmployeeNotifications($this->store))->enqueue('salary',$e,$key,1,[$e['name'],EmployeeNotifications::date($p['periodStart']).' - '.EmployeeNotifications::date($p['periodEnd']),$data['slipNo'],EmployeeNotifications::amount($amount),EmployeeNotifications::amount($data['advanceRecoveredPaise']),EmployeeNotifications::date($date),$method],$date);return success($data);
        });
    }
    public function slip(string $id):array{$p=$this->store->get('salarypayments',$id)??throw new HttpError(404,'Salary payment not found');return [200,new PdfResponse((new PdfRenderer())->run(['type'=>'salary','data'=>$p,'design'=>(new Documents($this->store))->settings()[1]['data']['salary']]),$p['slipNo'].'.pdf')];}
}
