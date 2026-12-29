<?php
declare(strict_types=1);
namespace OMT;

/**
 * Read-only copy of Meta's template analytics. Amounts are Meta's own approximate figures. They never reach an expense,
 * and a figure Meta does not report stays null instead of becoming zero.
 */
final class MetaInsights {
    const TEMPLATES='metatemplates';
    const DAYS='metatemplatedays';
    private const SYNC_ID='6d6574612d74656d706c6174';
    private const KOLKATA=['71','476'];
    public function __construct(private Store $store) {}

    /** Rupees from Meta as whole micro-rupees, or null when Meta gave no usable number. */
    public static function micro(mixed $value):?int {
        if (is_string($value)&&is_numeric($value)) $value=(float)$value;
        if (!is_int($value)&&!is_float($value)||!is_finite((float)$value)||$value<0||$value>1000000) return null;
        return (int)round($value*1000000);
    }

    /** $read(path, parameters) returns one decoded answer, or null. */
    public function sync(callable $read,\DateTimeImmutable $now):string {
        $now=$now->setTimezone(new \DateTimeZone('Asia/Kolkata'));$started=microtime(true);
        $claim=$this->store->transaction(function()use($now){
            $row=$this->store->get(MetaCharges::SYNC,self::SYNC_ID);
            if ($row&&$now->getTimestamp()<$row['nextAt']) return null;
            $this->store->prepareCollections([MetaCharges::SYNC,self::TEMPLATES,self::DAYS]);
            return $this->store->put(MetaCharges::SYNC,[...($row??['_id'=>self::SYNC_ID]),'nextAt'=>$now->getTimestamp()+3600,'attemptAt'=>$now->format(DATE_ATOM)],$row===null);
        });
        if (!$claim) return 'waiting';
        $get=function(string $path,array $query)use($read,$started):array {
            if (microtime(true)-$started>90) throw new \RuntimeException('Time limit');
            return $read($path,$query)??throw new \RuntimeException('No answer');
        };
        $account=null;$templates=null;$days=[];$error=null;$more=$recent=false;
        try {
            $error='Meta account settings could not be read.';
            $a=$get('',['fields'=>'currency,timezone_id,is_enabled_for_insights']);
            $account=['currency'=>is_string($a['currency']??null)?$a['currency']:null,'timezone'=>(string)($a['timezone_id']??''),'enabled'=>($a['is_enabled_for_insights']??null)===true];
            $error='The Meta template list could not be read.';
            $templates=$this->templates($get);
            if (!$account['enabled']) $error='Template cost insights are not switched on in WhatsApp Manager. Costs stay unavailable.';
            elseif (!in_array($account['timezone'],self::KOLKATA,true)) $error='The Meta account does not use India time, so its daily template figures were not stored.';
            else {
                $error='Meta template figures could not be read. The next attempt is automatic.';
                $today=$now->format('Y-m-d');$known=array_column($this->store->all(self::DAYS),'day','day');$ids=array_keys($templates);
                // Meta keeps updating recent days. Today is stored only when Meta returns something for it.
                $days=$this->days($get,$ids,$now->modify('-7 days')->format('Y-m-d'),$today,$today);$recent=true;
                $gaps=[];
                for ($i=8;$i<=88;$i++) if (!isset($known[$d=$now->modify("-$i days")->format('Y-m-d')])) $gaps[]=$d;
                if ($gaps) {
                    $to=$gaps[0];$from=max((new \DateTimeImmutable($to))->modify('-7 days')->format('Y-m-d'),end($gaps));
                    $error='Older Meta template figures could not be read. The next attempt is automatic.';
                    $days+=$this->days($get,$ids,$from,$to,null);
                    $more=end($gaps)<$from;
                }
                $error=null;
            }
        } catch (\Throwable) {}
        return $this->store->transaction(function()use($claim,$account,$templates,$days,$error,$more,$recent,$now){
            $state=$this->store->get(MetaCharges::SYNC,self::SYNC_ID);
            if (($state['attemptAt']??null)!==$claim['attemptAt']) return 'superseded';
            $stamp=$now->format(DATE_ATOM);
            if ($templates!==null) $this->saveTemplates($templates,$stamp);
            foreach ($recent?$days:[] as $day=>$rows) {
                $id=substr(hash('sha256','meta-template:'.$day),0,24);$old=$this->store->get(self::DAYS,$id);
                // The category seen first for a day is kept, so a later category change does not rewrite history.
                $was=array_column($old['rows']??[],'category','id');
                foreach ($rows as &$row) $row['category']=$was[$row['id']]??$templates[$row['id']]['category'];
                unset($row);
                $this->store->put(self::DAYS,['_id'=>$id,'day'=>$day,'rows'=>$rows,'syncedAt'=>$stamp],$old===null);
            }
            $state['error']=$error;
            if ($account) $state['account']=$account;
            if ($recent) $state['successAt']=$stamp;
            if ($error===null) $state['nextAt']=$now->getTimestamp()+($more?900:21600);
            elseif ($templates!==null) $state['nextAt']=$now->getTimestamp()+21600;
            $this->store->put(MetaCharges::SYNC,$state);
            return $recent?'synced':'failed';
        });
    }

    private function templates(callable $get):array {
        $all=[];$after=null;
        for ($page=0;$page<20;$page++) {
            $answer=$get('/message_templates',['fields'=>'id,name,language,category,status','limit'=>100]+($after?['after'=>$after]:[]));
            foreach (is_array($answer['data']??null)?$answer['data']:throw new \RuntimeException('Unexpected answer') as $t) {
                $id=(string)($t['id']??'');
                if (!ctype_digit($id)||!is_string($t['name']??null)) throw new \RuntimeException('Unexpected answer');
                $all['t'.$id]=['id'=>$id,'name'=>substr($t['name'],0,512),'language'=>is_string($t['language']??null)?$t['language']:null,
                    'category'=>is_string($t['category']??null)?MetaCharges::pricing(['category'=>$t['category']])['category']??'Unavailable':'Unavailable','status'=>is_string($t['status']??null)?$t['status']:null];
            }
            if (!isset($answer['paging']['next'])) return array_column($all,null,'id');
            $after=$answer['paging']['cursors']['after']??throw new \RuntimeException('Unexpected answer');
        }
        throw new \RuntimeException('Too many pages');
    }
    /**
     * All or nothing for the whole range. Days outside the range are ignored. Meta returns about 25 daily points a page,
     * so each request asks for five templates and at most five dates. Further pages are still followed.
     */
    private function days(callable $get,array $ids,string $from,string $to,?string $today):array {
        $days=[];$zone=new \DateTimeZone('Asia/Kolkata');
        for ($d=$from;$d<=$to;$d=(new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) $days[$d]=[];
        foreach (array_chunk(array_keys($days),4) as $dates) foreach (array_chunk(array_map('strval',$ids),5) as $batch) {
            // Meta does not say whether the end date is included, so past ranges ask for one day more.
            $until=end($dates)===$today?$today:(new \DateTimeImmutable(end($dates)))->modify('+1 day')->format('Y-m-d');
            $after=null;
            for ($page=0;;$page++) {
                if ($page>20) throw new \RuntimeException('Too many pages');
                $answer=$get('/template_analytics',['start'=>$dates[0],'end'=>$until,'granularity'=>'DAILY','metric_types'=>'cost,delivered,read,sent',
                    'template_ids'=>'['.implode(',',$batch).']','use_waba_timezone'=>'true']+($after?['after'=>$after]:[]));
                foreach (is_array($answer['data']??null)?$answer['data']:throw new \RuntimeException('Unexpected answer') as $set)
                    foreach (is_array($set['data_points']??null)?$set['data_points']:throw new \RuntimeException('Unexpected answer') as $p) {
                        $id=(string)($p['template_id']??'');$at=$p['start']??null;
                        $day=is_int($at)?(new \DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d'):(is_string($at)&&preg_match('/^\d{4}-\d\d-\d\d$/D',$at)?$at:null);
                        if (!in_array($id,$batch,true)||$day===null) throw new \RuntimeException('Unexpected answer');
                        if (!in_array($day,$dates,true)) continue;
                        if (isset($days[$day][$id])) throw new \RuntimeException('Repeated answer');
                        $row=['id'=>$id];
                        foreach (['sent','delivered','read'] as $key) {
                            $n=$p[$key]??null;
                            if ($n!==null&&(!is_int($n)||$n<0)) throw new \RuntimeException('Unexpected answer');
                            $row[$key]=$n;
                        }
                        $spent=array_column(is_array($p['cost']??null)?$p['cost']:[],'value','type')['amount_spent']??null;
                        $days[$day][$id]=$row+['costMicro'=>self::micro($spent)];
                    }
                if (!isset($answer['paging']['next'])) break;
                $after=$answer['paging']['cursors']['after']??throw new \RuntimeException('Unexpected answer');
            }
        }
        if ($today!==null&&empty($days[$today])) unset($days[$today]);
        return array_map('array_values',$days);
    }
    /** Names and categories keep their history. A template Meta no longer lists stays, marked removed. */
    private function saveTemplates(array $templates,string $stamp):void {
        $old=array_column($this->store->all(self::TEMPLATES),null,'id');
        foreach ($templates as $id=>$t) {
            $row=$old[$id]??['_id'=>substr(hash('sha256','meta-template-id:'.$id),0,24),'history'=>[]];
            $next=[...$row,...$t,'removed'=>false];
            $last=end($row['history'])?:null;
            if (!$last||$last['category']!==$t['category']||$last['name']!==$t['name']) $next['history'][]=['category'=>$t['category'],'name'=>$t['name'],'seenAt'=>$stamp];
            if ($next!=$row) $this->store->put(self::TEMPLATES,$next,!isset($old[$id]));
        }
        foreach (array_diff_key($old,$templates) as $row) if (!$row['removed']) $this->store->put(self::TEMPLATES,[...$row,'removed'=>true]);
    }

    /** Totals for the selected days. A cost is shown only when Meta gave one for every active day of that template. */
    public function summary(array $days):array {
        $state=$this->store->get(MetaCharges::SYNC,self::SYNC_ID)??[];$names=array_column($this->store->all(self::TEMPLATES),null,'id');
        $groups=[];$covered=0;$daily=[];
        foreach ($this->store->all(self::DAYS) as $doc) if (isset($days[$doc['day']])) {
            // Meta lists unused templates too, without a cost. They say nothing about the day's total.
            $active=array_filter($doc['rows'],fn($r)=>$r['sent']||$r['delivered']||$r['read']||$r['costMicro']);
            $covered++;$costs=array_column($active,'costMicro');
            $daily[$doc['day']]=in_array(null,$costs,true)?null:array_sum($costs);
            foreach ($active as $row) {
                $key=$row['id'].'|'.$row['category'];$t=$names[$row['id']]??[];
                $groups[$key]??=['id'=>(string)$row['id'],'name'=>$t['name']??'Unavailable','language'=>$t['language']??null,'category'=>$row['category'],
                    'currentCategory'=>$t['category']??null,'removed'=>$t['removed']??false,'sent'=>0,'delivered'=>0,'read'=>0,'costMicro'=>0];
                foreach (['sent','delivered','read','costMicro'] as $k) $groups[$key][$k]=$groups[$key][$k]===null||$row[$k]===null?null:$groups[$key][$k]+$row[$k];
            }
        }
        usort($groups,fn($a,$b)=>[$b['costMicro']??-1,$b['delivered']??-1,$a['name']]<=>[$a['costMicro']??-1,$a['delivered']??-1,$b['name']]);
        return ['rows'=>$groups,'days'=>$covered,'daily'=>$daily,'currency'=>$state['account']['currency']??null,'enabled'=>$state['account']['enabled']??null,
            'successAt'=>$state['successAt']??null,'error'=>$state['error']??null];
    }
}
