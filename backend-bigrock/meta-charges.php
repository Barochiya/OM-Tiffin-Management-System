<?php
declare(strict_types=1);
namespace OMT;

/** Append-only, operator-reconciled statements. Never use delivery status for pricing. */
final class MetaCharges {
    const TABLE='metastatements';
    const NAME='WhatsApp / Meta Messaging Charges';
    const TYPES=['Utility','Marketing','Authentication','Other','Unavailable'];
    const MESSAGES='metamessages';
    const VOLUMES='metavolumes';
    const SYNC='metasyncstate';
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
     * Copies Meta's message volumes, read-only, at most every six hours. Meta calls its API costs approximate and its
     * invoice the source of truth, so costs are not requested and nothing here ever reaches an expense.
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
        try{$data=$fetch($start->getTimestamp(),$now->getTimestamp());$days=self::volumes($data,$start,$now);}
        catch(\Throwable){$days=null;}
        return $this->store->transaction(function()use($claimed,$days,$now){
            $state=$this->store->get(self::SYNC,self::SYNC_ID);
            if (($state['attemptAt']??null)!==$claimed['attemptAt']) return 'superseded';
            if ($days===null) {
                $this->store->put(self::SYNC,[...$state,'error'=>'Meta message volumes could not be read. The next attempt is automatic.']);
                return 'failed';
            }
            foreach ($days as $day=>$rows) {
                $id=substr(hash('sha256','meta-volume:'.$day),0,24);$old=$this->store->get(self::VOLUMES,$id);
                $this->store->put(self::VOLUMES,['_id'=>$id,'day'=>$day,'rows'=>$rows,'syncedAt'=>$now->format(DATE_ATOM)],$old===null);
            }
            $this->store->put(self::SYNC,[...$state,'error'=>null,'successAt'=>$now->format(DATE_ATOM),'through'=>$now->format('Y-m-d'),'nextAt'=>$now->getTimestamp()+21600]);
            return 'synced';
        });
    }
    /** Half-hour buckets fit exactly into IST days. One unexpected value rejects the whole answer. */
    private static function volumes(mixed $data,\DateTimeImmutable $start,\DateTimeImmutable $now):array {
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
            $days[$day][$category.'|'.$billing]['count']+=$p['volume'];
        }
        return array_map('array_values',$days);
    }

    /** Admin entry of one final invoice or settlement. The same checks as the operator command apply. */
    public function record(array $body,array $settings,string $actor):array {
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
        if ($info['partial']) $data['basisWarnings'][]='Meta statement spans a wider period. Select the full period to include it. No daily allocation.';
        $volumes=[];$covered=0;
        foreach ($this->store->all(self::VOLUMES) as $row) if (isset($days[$row['day']])) {
            $covered++;
            foreach ($row['rows'] as $part) {
                $volumes[$part['category'].$part['billing']]??=['category'=>$part['category'],'billing'=>$part['billing'],'count'=>0];
                $volumes[$part['category'].$part['billing']]['count']+=$part['count'];
            }
        }
        $state=$this->store->get(self::SYNC,self::SYNC_ID)??[];
        $info['meta']=['volumes'=>array_values($volumes),'days'=>$covered,'of'=>count($days),'successAt'=>$state['successAt']??null,'error'=>$state['error']??null];
        $info['usage']=array_values(array_filter($info['usage'],fn($group)=>isset($days[$group['date']])));
        $data['messaging']=$info;
    }
}
