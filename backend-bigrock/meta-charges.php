<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/meta-insights.php';

/** Append-only, operator-reconciled statements. Never use delivery status for pricing. */
final class MetaCharges {
    const TABLE='metastatements';
    const NAME='WhatsApp / Meta Messaging Charges';
    const TYPES=['Utility','Marketing','Authentication','Other','Unavailable'];
    const MESSAGES='metamessages';
    const VOLUMES='metavolumes';
    const SYNC='metasyncstate';
    const BILLS='metabills';
    /** Kept apart from the payments, so an older release cannot count a refund as money paid. */
    const REFUNDS='metarefunds';
    const ACCOUNT='1377779504456450';
    /** Earliest day the owner approved for Meta history. */
    const HISTORY='2026-08-01';
    private const SYNC_ID='6d6574612d766f6c756d6531';
    public function __construct(private Store $store) {}

    /** Meta's own category and billing type for one message. Anything else stays unknown. */
    public static function pricing(mixed $pricing):array {
        if (!is_array($pricing)) return [];
        $type=strtolower(is_string($pricing['type']??null)?$pricing['type']:'');
        $billing=$type==='regular'?'billable':(str_starts_with($type,'free_')?'free':null);
        $name=strtolower(is_string($pricing['category']??null)?$pricing['category']:'');
        return array_filter(['category'=>$name===''?null:self::category($name),'billing'=>$billing]);
    }
    private static function category(string $name):string {
        foreach (['authentication'=>'Authentication','marketing'=>'Marketing','utility'=>'Utility'] as $key=>$label)
            if (str_contains(strtolower($name),$key)) return $label;
        return 'Other';
    }
    /** Keeps status and pricing from signed callbacks beside the message history, which is never edited. */
    public static function observe(Store $store,array $event):void {
        $id=$event['id']??null;$status=$event['status']??null;$rank=['sent'=>1,'delivered'=>2,'read'=>3];
        if (!is_string($id)||$id===''||strlen($id)>512||!in_array($status,['sent','delivered','read','failed'],true)) return;
        $hash=hash('sha256',$id);$key=substr($hash,0,24);
        $row=$store->get(self::MESSAGES,$key);$next=$row??['_id'=>$key,'hash'=>$hash];
        $current=$next['status']??null;
        if ($status==='failed'?!in_array($current,['delivered','read'],true):($rank[$status]>($rank[$current]??0))) $next['status']=$status;
        $time=$event['timestamp']??null;
        if (is_scalar($time)&&ctype_digit((string)$time)&&strlen((string)$time)<=10) $next[$status.'At']??=gmdate(DATE_ATOM,(int)$time);
        $next=[...$next,...self::pricing($event['pricing']??null)];
        if ($next===$row) return;
        $store->prepareCollections([self::MESSAGES]);
        $store->put(self::MESSAGES,$next,$row===null);
    }

    /**
     * Copies Meta's message volumes and approximate costs, read-only, at most every six hours. Meta's invoice is the
     * source of truth, so nothing here ever reaches an expense. Older days are filled 30 at a time.
     */
    public function sync(callable $fetch,\DateTimeImmutable $now):string {
        $zone=new \DateTimeZone('Asia/Kolkata');$now=$now->setTimezone($zone);
        $claimed=$this->store->transaction(function()use($now){
            $row=$this->store->get(self::SYNC,self::SYNC_ID);
            if ($row&&$now->getTimestamp()<$row['nextAt']) return null;
            $this->store->prepareCollections([self::SYNC,self::VOLUMES]);
            // The next run moves first, so a second worker cannot overlap and a crash cannot loop.
            return $this->store->put(self::SYNC,[...($row??['_id'=>self::SYNC_ID]),'nextAt'=>$now->getTimestamp()+3600,'attemptAt'=>$now->format(DATE_ATOM)],$row===null);
        });
        if (!$claimed) return 'waiting';
        // Recent days are read again because Meta can still update them. The first run covers 30 days.
        $last=isset($claimed['through'])?(new \DateTimeImmutable($claimed['through'],$zone))->modify('-2 days'):$now->modify('-29 days');
        $start=max($last->setTime(0,0),$now->modify('-29 days')->setTime(0,0));
        try{
            $data=$fetch($start->getTimestamp(),$now->getTimestamp(),true);$cost=$data!==null;
            // Counts keep working if Meta refuses the cost figure.
            $data??=$fetch($start->getTimestamp(),$now->getTimestamp(),false);
            $days=self::volumes($data,$start,$now,$cost);
        }catch(\Throwable){$days=null;}
        $older=[];$more=false;
        if ($days!==null&&$cost) {
            $known=[];
            foreach ($this->store->all(self::VOLUMES) as $row) if (!array_filter($row['rows'],fn($r)=>!array_key_exists('costMicro',$r))) $known[$row['day']]=true;
            $gaps=[];
            for ($d=$start->modify('-1 day');$d->format('Y-m-d')>=self::HISTORY&&$d>$now->modify('-360 days');$d=$d->modify('-1 day')) if (!isset($known[$d->format('Y-m-d')])) $gaps[]=$d;
            if ($gaps) {
                $from=max($gaps[0]->modify('-29 days'),end($gaps));$to=$gaps[0]->modify('+1 day')->modify('-1 second');
                try{$older=self::volumes($fetch($from->getTimestamp(),$to->getTimestamp()+1,true),$from,$to,true);$more=end($gaps)<$from;}catch(\Throwable){$older=null;}
            }
        }
        return $this->store->transaction(function()use($claimed,$days,$older,$more,$now){
            $state=$this->store->get(self::SYNC,self::SYNC_ID);
            if (($state['attemptAt']??null)!==$claimed['attemptAt']) return 'superseded';
            if ($days===null) {
                $this->store->put(self::SYNC,[...$state,'error'=>'Meta message volumes could not be read. The next attempt is automatic.']);
                return 'failed';
            }
            foreach ($days+($older??[]) as $day=>$rows) {
                $id=substr(hash('sha256','meta-volume:'.$day),0,24);$old=$this->store->get(self::VOLUMES,$id);
                $this->store->put(self::VOLUMES,['_id'=>$id,'day'=>$day,'rows'=>$rows,'syncedAt'=>$now->format(DATE_ATOM)],$old===null);
            }
            $this->store->put(self::SYNC,[...$state,'error'=>$older===null?'Older Meta figures could not be read. The next attempt is automatic.':null,'successAt'=>$now->format(DATE_ATOM),'through'=>$now->format('Y-m-d'),'nextAt'=>$now->getTimestamp()+($more?900:21600)]);
            return 'synced';
        });
    }
    /** Half-hour buckets fit exactly into IST days. One unexpected value rejects the whole answer. */
    private static function volumes(mixed $data,\DateTimeImmutable $start,\DateTimeImmutable $now,bool $cost):array {
        $sets=$data['pricing_analytics']['data']??null;
        if (!is_array($sets)||isset($data['pricing_analytics']['paging']['next'])) throw new \RuntimeException('Unexpected answer');
        $days=[];
        for ($d=$start;$d<=$now;$d=$d->modify('+1 day')) $days[$d->format('Y-m-d')]=[];
        foreach ($sets as $set) foreach ($set['data_points']??throw new \RuntimeException('Unexpected answer') as $p) {
            $type=$p['pricing_type']??null;$category=$p['pricing_category']??null;$at=$p['start']??null;
            if (!is_int($at)||!is_int($p['volume']??null)||$p['volume']<0||!is_string($type)||!is_string($category)) throw new \RuntimeException('Unexpected answer');
            $day=(new \DateTimeImmutable('@'.$at))->setTimezone($start->getTimezone())->format('Y-m-d');
            if (!isset($days[$day])) continue;
            $billing=self::pricing(['type'=>$type])['billing']??'unknown';$category=self::category($category);
            $days[$day][$category.'|'.$billing]??=['category'=>$category,'billing'=>$billing,'count'=>0];
            $part=&$days[$day][$category.'|'.$billing];
            $part['count']+=$p['volume'];
            if ($cost) {
                // Meta may leave the cost out of a free row. A billable row without one stays unknown.
                $value=MetaInsights::micro($p['cost']??null)??($billing==='free'||$p['volume']===0?0:null);
                $part['costMicro']=$value===null||array_key_exists('costMicro',$part)&&$part['costMicro']===null?null:($part['costMicro']??0)+$value;
            }
            unset($part);
        }
        return array_map('array_values',$days);
    }

    /** One paid Meta document. Cash is counted on the payment date. The expense waits until its service period is known. */
    private static function bill(array $input,string $account,string $today):array {
        $row=['transaction'=>$input['transaction']??null,'reference'=>$input['reference']??null,'sourceDate'=>$input['sourceDate']??null,'currency'=>$input['currency']??null,
            'subtotalPaise'=>$input['subtotalPaise']??null,'taxPaise'=>$input['taxPaise']??null,'totalPaise'=>$input['totalPaise']??null,'evidenceHash'=>$input['sha256']??null,'accountHash'=>hash('sha256',$account)];
        $amount=fn($v)=>is_int($v)&&$v>=0&&$v<=1000000000;
        self::requireValid(($input['account']??null)===$account&&($input['verifiedFinal']??false)===true&&($input['checkedForDuplicates']??false)===true
            &&is_string($row['transaction'])&&preg_match('/^\d{10,25}-\d{10,25}$/D',$row['transaction'])===1
            &&($row['reference']===null||is_string($row['reference'])&&preg_match('/^[A-Z0-9][A-Z0-9_-]{3,90}$/D',$row['reference'])===1)
            &&is_string($row['sourceDate'])&&self::date($row['sourceDate'])&&$row['sourceDate']>=self::HISTORY&&$row['sourceDate']<=$today
            &&$row['currency']==='INR'&&$amount($row['taxPaise'])&&$amount($row['totalPaise'])&&$row['totalPaise']>0
            &&is_string($row['evidenceHash'])&&preg_match('/^[a-f0-9]{64}$/D',$row['evidenceHash'])===1
            &&($row['reference']===null?$row['subtotalPaise']===null:$amount($row['subtotalPaise'])&&$row['subtotalPaise']+$row['taxPaise']===$row['totalPaise']));
        return ['_id'=>substr(hash('sha256','meta-bill:'.$row['transaction']),0,24),'kind'=>'bill',...$row,'status'=>$row['reference']===null?'purpose-pending':'period-pending'];
    }
    /** Null when new, false when already recorded, otherwise the reason to hold it. */
    private function billState(array $row):string|false|null {
        foreach ($this->store->all(self::BILLS) as $old) if ($old['kind']==='bill') {
            if ($old['_id']===$row['_id']) return array_diff_key($old,array_flip(['__v','createdAt','updatedAt','recordedAt']))==$row?false:'This transaction is already recorded with different details.';
            if ($row['reference']!==null&&$old['reference']===$row['reference']||$old['evidenceHash']===$row['evidenceHash']) return 'The same invoice or PDF is recorded under another transaction.';
        }
        foreach ($this->store->all(self::TABLE) as $old) {
            if ($row['reference']!==null&&($old['against']??null)===$row['reference']) return 'A payment for this invoice is already recorded.';
            if ($row['reference']!==null&&$old['reference']===$row['reference']&&$old['totalPaise']!==$row['totalPaise']||$old['reference']===$row['transaction']) return 'A statement with this reference is already recorded.';
        }
        foreach ($this->store->all('businessexpenses') as $old) {
            if (($old['status']??'')==='cancelled') continue;
            $text=implode(' ',array_filter(only($old,['title','category','subcategory','supplier','reference','notes','description']),'is_string'));
            $gap=abs(strtotime($old['date']??'1970-01-01')-strtotime($row['sourceDate']))/86400;
            $named=preg_match('/whats.?app|facebook|\bmeta\b/i',$text)===1;$ids=array_filter([$row['reference'],$row['transaction']]);
            foreach ($ids as $id) if (stripos($text,$id)!==false) return 'Daily Expenses already has an entry with this reference, dated '.($old['date']??'unknown').'.';
            if ($named&&$gap<=20) return 'Daily Expenses already has a Meta or WhatsApp entry dated '.$old['date'].'. Check it first.';
            if ($gap<=7&&in_array($old['amountPaise']??null,array_filter([$row['totalPaise'],$row['subtotalPaise']]),true)) return 'Daily Expenses already has the same amount dated '.$old['date'].'. Check it first.';
        }
        return null;
    }
    /** One completed refund of a recorded Meta payment. The payment itself is never changed. */
    private static function refund(array $input,string $account,string $today):array {
        $row=['transaction'=>$input['transaction']??null,'against'=>$input['against']??null,'sourceDate'=>$input['sourceDate']??null,'currency'=>$input['currency']??null,
            'totalPaise'=>$input['totalPaise']??null,'reason'=>is_string($input['reason']??null)?trim($input['reason']):null,'evidenceHash'=>$input['sha256']??null,'accountHash'=>hash('sha256',$account)];
        $id=fn($v)=>is_string($v)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{5,90}$/D',$v)===1;
        self::requireValid(($input['account']??null)===$account&&($input['ownerApprovedAdjustment']??false)===true&&($input['completed']??false)===true
            &&$id($row['transaction'])&&$id($row['against'])&&is_string($row['sourceDate'])&&self::date($row['sourceDate'])&&$row['sourceDate']<=$today
            &&$row['currency']==='INR'&&is_int($row['totalPaise'])&&$row['totalPaise']>0&&strlen((string)$row['reason'])>=5&&strlen($row['reason'])<=300
            &&is_string($row['evidenceHash'])&&preg_match('/^[a-f0-9]{64}$/D',$row['evidenceHash'])===1);
        return ['_id'=>substr(hash('sha256','meta-refund:'.$row['against'].':'.$row['transaction']),0,24),...$row,'ownerApprovedAdjustment'=>true];
    }
    /** $bills and $refunds are the recorded rows plus the new ones already accepted in this run. */
    private static function refundState(array $row,array $bills,array $refunds):string|false|null {
        $bill=null;$back=0;
        foreach ($bills as $b) if ($b['transaction']===$row['against']) $bill=$b;
        foreach ($refunds as $old) {
            if ($old['_id']===$row['_id']) return array_diff_key($old,array_flip(['__v','createdAt','updatedAt','recordedAt']))==$row?false:'This refund is already recorded with different details.';
            if ($old['transaction']===$row['transaction']) return 'This refund is recorded against another payment.';
            if ($old['against']===$row['against']) $back+=$old['totalPaise'];
        }
        if (!$bill) return 'The original payment is not recorded.';
        if ($row['sourceDate']<$bill['sourceDate']) return 'The refund is dated before the payment.';
        return $back+$row['totalPaise']>$bill['totalPaise']?'Refunds would exceed the payment.':null;
    }
    /** Approved historical documents. A dry run reads only. Held rows are never written. */
    public function importBills(array $input,string $account,bool $apply):array {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $rows=array_map(fn($b)=>self::bill($b+['account'=>$input['account']??null],$account,$today),$input['bills']??[]);
        $refunds=array_map(fn($r)=>self::refund($r+['account'=>$input['account']??null],$account,$today),$input['refunds']??[]);
        self::requireValid($rows+$refunds!==[]&&count(array_unique(array_column($refunds,'_id')))===count($refunds)&&count(array_unique(array_column($rows,'_id')))===count($rows)&&count(array_unique(array_column($rows,'evidenceHash')))===count($rows));
        $balance=$input['balance']??null;
        if ($balance!==null) self::requireValid(is_int($balance['paise']??null)&&$balance['paise']>=0&&self::date($balance['asOf']??'')&&$balance['asOf']<=$today);
        $run=function()use($rows,$refunds,$balance,$apply){
            $bills=array_values(array_filter($this->store->all(self::BILLS),fn($b)=>$b['kind']==='bill'));$known=$this->store->all(self::REFUNDS);
            $out=['rows'=>[],'new'=>0,'same'=>0,'held'=>0,'cashPaise'=>0,'applied'=>$apply];
            foreach ($rows as $row) {
                $state=$this->billState($row);
                $key=$state===null?'new':($state===false?'same':'held');$out[$key]++;
                $out['rows'][]=$row+['result'=>['new'=>'NEW','same'=>'DUPLICATE, SKIPPED','held'=>'HELD'][$key],'reason'=>$state?:null];
                if ($key!=='new') continue;
                $out['cashPaise']+=$row['totalPaise'];$bills[]=$row;
                if ($apply) $this->store->put(self::BILLS,$row+['recordedAt'=>gmdate(DATE_ATOM)],true);
            }
            foreach ($refunds as $row) {
                $state=self::refundState($row,$bills,$known);
                $key=$state===null?'new':($state===false?'same':'held');$out[$key]++;
                $out['rows'][]=['totalPaise'=>-$row['totalPaise'],'reference'=>'refund of '.$row['against'],'status'=>'refund','result'=>['new'=>'NEW','same'=>'DUPLICATE, SKIPPED','held'=>'HELD'][$key],'reason'=>$state?:null]+$row;
                if ($key!=='new') continue;
                $out['cashPaise']-=$row['totalPaise'];$known[]=$row;
                if ($apply) $this->store->put(self::REFUNDS,$row+['recordedAt'=>gmdate(DATE_ATOM)],true);
            }
            if ($apply&&$balance!==null) {
                $id=substr(hash('sha256','meta-balance:'.$balance['asOf']),0,24);
                if (!$this->store->get(self::BILLS,$id)) $this->store->put(self::BILLS,['_id'=>$id,'kind'=>'balance','asOf'=>$balance['asOf'],'paise'=>$balance['paise'],'recordedAt'=>gmdate(DATE_ATOM)],true);
            }
            return $out;
        };
        if (!$apply) return $run();
        return $this->store->transaction(function()use($run){$this->store->prepareCollections([self::BILLS,self::REFUNDS]);return $run();});
    }
    private function recordBill(array $body,string $account,string $actor):array {
        if (!is_string($body['content']??null)||($file=ExpenseReceipts::verify($body['content']))['mime']!=='application/pdf') throw new HttpError(400,'Attach the original Meta PDF.');
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $row=self::bill(['account'=>$account,'sha256'=>$file['sha256']]+$body,$account,$today);
        return $this->store->transaction(function()use($row,$body,$actor){
            $state=$this->billState($row);
            if ($state) throw new HttpError(409,$state);
            if ($state===null) {
                $this->store->prepareCollections([self::BILLS,'metaevidence']);
                $this->store->put(self::BILLS,$row+['recordedAt'=>gmdate(DATE_ATOM)],true);
                $this->store->put('metaevidence',['reference'=>$row['reference']??$row['transaction'],'sha256'=>$row['evidenceHash'],'content'=>$body['content'],'actor'=>$actor,'at'=>gmdate(DATE_ATOM)],true);
            }
            return success(['posted'=>$state===null],$state===null?'Meta payment recorded. Its expense period is pending.':'This payment was already recorded.');
        });
    }

    /** Admin entry of one final invoice or settlement. The same checks as the operator command apply. */
    public function record(array $body,array $settings,string $actor):array {
        if (($body['kind']??null)==='bill') return $this->recordBill($body,$settings['WHATSAPP_BUSINESS_ACCOUNT_ID']??self::ACCOUNT,$actor);
        $scope=$settings['metaBilling']??[];
        if (($scope['enabled']??false)!==true||!is_string($scope['account']??null)||!is_string($scope['activation']??null))
            throw new HttpError(503,'Statement entry is not activated. The owner must first confirm the Meta billing account and the first date to cover.');
        if (!in_array($body['kind']??null,['invoice','payment'],true)) throw new HttpError(422,'Only a final invoice or its payment can be entered here.');
        if (!is_string($body['content']??null)) throw new HttpError(400,'Attach the original Meta PDF.');
        $file=ExpenseReceipts::verify($body['content']);
        if ($file['mime']!=='application/pdf') throw new HttpError(400,'Attach the original Meta PDF.');
        $input=array_intersect_key($body,array_flip(['kind','reference','against','from','to','sourceDate','currency','totalPaise','lines','taxTreatment','market','verifiedFinal','checkedForDuplicates']));
        $input['account']=$scope['account'];
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        return $this->store->transaction(function()use($input,$scope,$file,$today,$body,$actor){
            $posted=$this->reconcile($input,$scope['account'],$scope['activation'],$file['sha256'],$today);
            if ($posted) {
                $this->store->prepareCollections(['metaevidence']);
                $this->store->put('metaevidence',['reference'=>$input['reference'],'sha256'=>$file['sha256'],'content'=>$body['content'],'actor'=>$actor,'at'=>gmdate(DATE_ATOM)],true);
            }
            return success(['posted'=>$posted],$posted?'Verified statement recorded.':'This statement was already recorded.');
        });
    }

    private static function requireValid(bool $ok):void {
        if (!$ok) throw new HttpError(422,'Incomplete or inconsistent statement. Verify the original provider evidence.');
    }
    private static function date(string $day):bool {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$day);
        return $d && $d->format('Y-m-d')===$day;
    }
    public function reconcile(array $input,string $account,string $activation,string $digest,string $today):bool {
        self::requireValid($account!=='' && self::date($activation) && ($input['account']??null)===$account
            && ($input['verifiedFinal']??false)===true && ($input['checkedForDuplicates']??false)===true
            && preg_match('/^[a-f0-9]{64}$/D',$digest)===1);
        $row=only($input,['reference','kind','against','from','to','sourceDate','currency','totalPaise','lines','taxTreatment','market']);
        unset($row["_id"]);
        $row['status']='verified';
        $row['accountHash']=hash('sha256',$account);
        $row['evidenceHash']=$digest;
        $kind=$row['kind']??'';
        $amount=$row['totalPaise']??null;
        $cash=in_array($kind,['payment','refund'],true);
        self::requireValid(in_array($kind,['invoice','credit','payment','refund'],true)
            && preg_match('/^[A-Z0-9][A-Z0-9_-]{3,90}$/D',$row['reference']??'')===1
            && ($row['currency']??'')==='INR' && is_int($amount) && $amount>=0 && $amount<=1000000000
            && ($kind==='invoice'||$amount>0) && self::date($row['sourceDate']??'')
            && $row['sourceDate']>=$activation && $row['sourceDate']<=$today);
        if ($kind==='credit' || $kind==='refund') {
            self::requireValid(($input['ownerApprovedAdjustment']??false)===true);
            $row['ownerApprovedAdjustment']=true;
        }
        if (!$cash) {
            self::requireValid(self::date($row['from']??'') && self::date($row['to']??'')
                && $row['from']>=$activation && $row['from']<=$row['to'] && $row['to']<=$row['sourceDate']
                && in_array($row['taxTreatment']??'', ['included','exempt','unavailable'],true)
                && preg_match('/^[A-Z]{2}$|^Unavailable$/D',$row['market']??'')===1
                && is_array($row['lines']??null) && array_is_list($row['lines']) && count($row['lines'])>0);
            $seen=[];$sum=0;
            foreach ($row['lines'] as $i=>$line) {
                $type=$line['category']??'';
                self::requireValid(in_array($type,self::TYPES,true) && !isset($seen[$type]));
                $seen[$type]=true;
                foreach (['paise','taxPaise','feePaise','billable','free'] as $field)
                    self::requireValid(!isset($line[$field]) || (is_int($line[$field]) && $line[$field]>=0 && $line[$field]<=1000000000));
                self::requireValid(isset($line['paise']) && ($line['taxPaise']??0)+($line['feePaise']??0)<=$line['paise']
                    && ($row['taxTreatment']==='included'||empty($line['taxPaise']))
                    && ($kind==='invoice'||!isset($line['billable'])&&!isset($line['free']))
                    && (($line['billable']??null)!==0||$line['paise']===0||$line['paise']===($line['feePaise']??0)+($line['taxPaise']??0)));
                $sum+=$line['paise'];
                unset($line["_id"]);
                // Only a provider-supplied complete ID list may close individual pending checks.
                if (isset($line['messageIds'])) {
                    $ids=$line['messageIds'];
                    self::requireValid($kind==='invoice' && is_array($ids) && array_is_list($ids)
                        && isset($line['billable'],$line['free']) && count($ids)===$line['billable']+$line['free']);
                    foreach ($ids as $id) {
                        self::requireValid(is_string($id) && preg_match('/^wamid\.[a-zA-Z0-9_+=.\/-]{1,500}$/D',$id)===1);
                        $hash=hash('sha256',$id);
                        self::requireValid(!isset($row['links'][$hash]));
                        $row['links'][$hash]=$type;
                    }
                }
                $row['lines'][$i]=only($line,['category','paise','taxPaise','feePaise','billable','free']);
            }
            self::requireValid($sum===$amount && (!isset($seen['Unavailable']) || count($seen)===1));
        } else {
            self::requireValid(!isset($row['from'])&&!isset($row['to'])&&!isset($row['lines']));
        }
        return $this->store->transaction(function()use($row,$kind,$amount){
            $all=$this->store->all(self::TABLE);
            $balance=$paid=0;$invoice=null;
            foreach ($all as $prior) {
                self::requireValid($prior['accountHash']===$row['accountHash']);
                if ($prior['reference']===$row['reference']) {
                    if (array_diff_key($prior,array_flip(['_id','__v','verifiedAt','createdAt','updatedAt']))==$row) return false;
                    throw new HttpError(409,'Conflicting provider reference.');
                }
                if (array_intersect_key($row['links']??[],$prior['links']??[])) throw new HttpError(409,'Duplicate message evidence.');
                if ($kind===$prior['kind'] && $prior['evidenceHash']===$row['evidenceHash'])
                    throw new HttpError(409,'Duplicate evidence.');
                if ($prior['kind']==='invoice' && $kind==='invoice' && $prior['from']<=$row['to'] && $prior['to']>=$row['from'])
                    throw new HttpError(409,'Overlapping statement. Reconcile before posting.');
                if ($kind==='invoice') continue;
                if ($prior['kind']==='invoice' && $prior['reference']===($row['against']??null)) {
                    $invoice=$prior;$balance+=$prior['totalPaise'];
                } elseif (isset($prior['against']) && $prior['against']===($row['against']??null)) {
                    if ($prior['kind']==='credit') $balance-=$prior['totalPaise'];
                    else $paid+=($prior['kind']==='refund'?-1:1)*$prior['totalPaise'];
                }
            }
            if ($kind==='invoice') {
                foreach ($this->store->all('businessexpenses') as $old) {
                    if (($old['status']??'')==='cancelled') continue;
                    if (strcasecmp(trim($old['reference']??''),$row['reference'])===0 ||
                        (($old['date']??'')>=$row['from'] && ($old['date']??'')<=$row['to']
                        && preg_match('/whatsapp|meta.messaging/i',implode(' ',only($old,['title','category','subcategory','supplier'])))))
                        throw new HttpError(409,'Check existing messaging expense first.');
                }
            }
            // A paid Meta document already counted its cash. A later statement may only add its period, for the same total.
            foreach ($this->store->all(self::BILLS) as $bill) if ($bill['kind']==='bill'&&$bill['reference']!==null) {
                if ($kind==='payment'&&$bill['reference']===($row['against']??null)) throw new HttpError(409,'This payment is already recorded.');
                if ($kind==='invoice'&&$bill['reference']===$row['reference']&&$bill['totalPaise']!==$amount) throw new HttpError(409,'The total differs from the recorded Meta payment.');
            }
            if ($kind!=='invoice') {
                self::requireValid($invoice!==null && $row['sourceDate']>=$invoice['sourceDate']);
                self::requireValid(match($kind){
                    'credit'=>$amount<=$balance,
                    'payment'=>$amount+$paid<=$balance,
                    'refund'=>$amount<=$paid
                });
            } else self::requireValid(!isset($row['against']));
            $this->store->prepareCollections([self::TABLE]);
            $this->store->put(self::TABLE,$row+['verifiedAt'=>gmdate(DATE_ATOM)],true);
            return true;
        });
    }

    public function includeIn(array &$data,array &$days,callable $matches):void {
        $key='meta-messaging';
        foreach ($data['expenseCatalog']['items'] as $item)
            if (!$item['parent'] && preg_replace('/[^a-z]/','',strtolower($item['name']))==='whatsappmetamessagingcharges') $key=$item['id'];
        $base=['category'=>$key,'categoryName'=>self::NAME,'source'=>'meta','status'=>'active','businessUse'=>'unallocated'];
        $entries=array_filter($this->store->all(self::TABLE),fn($r)=>($r['status']??'')==='verified');
        $links=[];
        foreach ($entries as $entry) $links+=($entry['links']??[]);
        $info=['lines'=>[],'partial'=>false,'latest'=>null,'usage'=>$this->store->metaUsage(array_key_first($days),array_key_last($days),$links)];
        foreach ($entries as $entry) {
            $kind=$entry['kind'];
            $date=$entry['sourceDate'];
            $amount=$entry['totalPaise'];
            if (in_array($kind,['payment','refund'],true)) {
                if (isset($days[$date]) && $matches($base)) {
                    $days[$date]['cashOutflowPaise']+=$kind==='refund'?-$amount:$amount;
                    $info['latest']=max($info['latest'],$entry['verifiedAt']);
                    $info['cash'][]=['date'=>$date,'kind'=>$kind,'paise'=>$amount];
                }
                continue;
            }
            $from=$entry['from'];$to=$entry['to'];
            if ($to<array_key_first($days)||$from>array_key_last($days)) continue;
            if (!isset($days[$from],$days[$to]) || count(array_filter(array_keys($days),fn($d)=>$d>=$from&&$d<=$to))!==1+(int)((strtotime($to)-strtotime($from))/86400)) {
                $info['partial']=true;
                continue;
            }
            $daily=$from===$to;
            $sign=$kind==='credit'?-1:1;
            foreach ($entry['lines'] as $line) {
                $value=$sign*$line['paise'];
                $row=$base+['_id'=>$entry['_id'].'-'.$line['category'],'subcategoryName'=>$line['category'],'subcategory'=>$key.'/'.strtolower($line['category']),
                    'amountPaise'=>$value,'recognizedOn'=>$daily?$from:null,'date'=>$date,'expensePeriod'=>$daily?$from:$from.' – '.$to,
                    'title'=>'Meta '.$kind.' · '.$line['category'],'createdAt'=>$entry['verifiedAt'],'paymentDate'=>null];
                if (!$matches($row)) continue;
                $info['lines'][]=array_intersect_key($entry,array_flip(['kind','from','to','sourceDate','currency','verifiedAt','taxTreatment','market']))+['paise'=>$value,'taxPaise'=>isset($line['taxPaise'])?$sign*$line['taxPaise']:null,'feePaise'=>isset($line['feePaise'])?$sign*$line['feePaise']:null]+$line;
                $info['latest']=max($info['latest'],$entry['verifiedAt']);
                if ($value===0) continue;
                $data['expenses'][]=$row;
                if ($daily) {
                    $days[$from]['expensePaise']+=$value;
                    $info['dailyEntries'][]=$row;
                }
                else $data['monthlyAdjustments'][]=$row;
            }
        }
        $refunds=$this->store->all(self::REFUNDS);$back=[];
        foreach ($refunds as $r) $back[$r['against']]=($back[$r['against']]??0)+$r['totalPaise'];
        $allocated=array_column(array_filter($entries,fn($e)=>$e['kind']==='invoice'),'reference','reference');
        foreach ($this->store->all(self::BILLS) as $bill) {
            if ($bill['kind']==='balance') {
                if ($bill['asOf']<=array_key_last($days)&&$bill['asOf']>($info['balance']['asOf']??'')) $info['balance']=['asOf'=>$bill['asOf'],'paise'=>$bill['paise']];
                continue;
            }
            if (!isset($days[$bill['sourceDate']])||!$matches($base)) continue;
            $days[$bill['sourceDate']]['cashOutflowPaise']+=$bill['totalPaise'];
            $info['bills'][]=array_intersect_key($bill,array_flip(['sourceDate','reference','transaction','currency','subtotalPaise','taxPaise','totalPaise']))
                +['status'=>isset($allocated[$bill['reference']??''])?'allocated':(($back[$bill['transaction']]??0)===$bill['totalPaise']?'refunded':$bill['status'])];
        }
        foreach ($refunds as $r) if (isset($days[$r['sourceDate']])&&$matches($base)) {
            $days[$r['sourceDate']]['cashOutflowPaise']-=$r['totalPaise'];
            $info['bills'][]=['sourceDate'=>$r['sourceDate'],'reference'=>null,'transaction'=>$r['transaction'],'against'=>$r['against'],'currency'=>$r['currency'],
                'subtotalPaise'=>null,'taxPaise'=>null,'totalPaise'=>-$r['totalPaise'],'status'=>'refund'];
        }
        if (isset($info['bills'])) usort($info['bills'],fn($a,$b)=>[$a['sourceDate'],$b['totalPaise']]<=>[$b['sourceDate'],$a['totalPaise']]);
        if ($info['partial']) $data['basisWarnings'][]='Meta statement spans a wider period. Select the full period to include it. No daily allocation.';
        $volumes=[];$covered=$costDays=0;$insights=(new MetaInsights($this->store))->summary($days);$both=['days'=>0,'categoryMicro'=>0,'templateMicro'=>0];
        foreach ($this->store->all(self::VOLUMES) as $row) if (isset($days[$row['day']])) {
            $covered++;
            $priced=!array_filter($row['rows'],fn($r)=>!isset($r['costMicro']));
            if ($priced) {
                $costDays++;
                // Only days known on both sides are compared.
                if (isset($insights['daily'][$row['day']])) {
                    $both['days']++;$both['categoryMicro']+=array_sum(array_column($row['rows'],'costMicro'));$both['templateMicro']+=$insights['daily'][$row['day']];
                }
            }
            foreach ($row['rows'] as $part) {
                $volumes[$part['category'].$part['billing']]??=['category'=>$part['category'],'billing'=>$part['billing'],'count'=>0];
                $volumes[$part['category'].$part['billing']]['count']+=$part['count'];
                if (isset($part['costMicro'])) $volumes[$part['category'].$part['billing']]['costMicro']=($volumes[$part['category'].$part['billing']]['costMicro']??0)+$part['costMicro'];
            }
        }
        $state=$this->store->get(self::SYNC,self::SYNC_ID)??[];
        $info['meta']=['volumes'=>array_values($volumes),'days'=>$covered,'of'=>count($days),'successAt'=>$state['successAt']??null,'error'=>$state['error']??null,
            'costDays'=>$costDays,'compare'=>$both,'templates'=>array_diff_key($insights,['daily'=>1])];
        $info['usage']=array_values(array_filter($info['usage'],fn($group)=>isset($days[$group['date']])));
        $data['messaging']=$info;
    }
}
