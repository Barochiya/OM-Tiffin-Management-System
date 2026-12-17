<?php
declare(strict_types=1);
namespace OMT;

final class LegalRecovery {
    private const COLLECTION='recoverydrafts';
    private \DateTimeImmutable $today;

    public function __construct(private Store $store) {
        $this->today=new \DateTimeImmutable('today',new \DateTimeZone('Asia/Kolkata'));
    }

    private function rows():array {
        $people=array_column($this->store->all('tiffins'),null,'_id');
        $bills=$this->store->all('bills');
        $rolled=array_fill_keys(array_filter(array_column($bills,'previousPendingBill')),true);
        $rows=[];
        foreach($bills as $bill){
            $id=$bill['_id'];
            $customer=$bill['customer']??'';
            $person=$people[$customer]??null;
            if(!$person||isset($rolled[$id])||!empty($bill['carriedForward'])||empty($bill['invoiceNo'])
                ||!in_array($bill['status']??'', ['Partial','Pending'],true))continue;
            foreach(['totalAmount','paidAmount','pendingAmount'] as $field)
                if(!is_numeric($bill[$field]??null))continue 2;
            $total=Wallet::paise($bill['totalAmount']);
            $paid=Wallet::paise($bill['paidAmount']);
            $balance=Wallet::paise($bill['pendingAmount']);
            if($paid<0||$balance<=0||$total-$paid!==$balance)continue;
            $due=$bill['dueDate']??'';
            $date=is_string($due)?\DateTimeImmutable::createFromFormat('!Y-m-d',$due,$this->today->getTimezone()):false;
            $days=$date&&$date->format('Y-m-d')===$due?max(0,(int)$date->diff($this->today)->format('%r%a')):null;
            try{$period=(new ReadModels($this->store))->period($bill);}catch(HttpError){continue;}
            $rows[$customer]??=['id'=>$customer,'code'=>preg_match('/^[A-Za-z0-9-]{1,18}$/D',(string)($person['barcode']??''))?$person['barcode']:'','name'=>$person['customerName']??'','phone'=>$person['phone']??'',
                'address'=>$person['address']??'','bills'=>[]];
            $rows[$customer]['bills'][]=[
                'id'=>$id,'invoice'=>$bill['invoiceNo'],'issued'=>$bill['generatedAt']??$bill['createdAt']??null,
                'period'=>substr($period['startDate'],0,10).' – '.(new \DateTimeImmutable($period['endDate']))->modify('-1 day')->format('Y-m-d'),
                'due'=>$days===null?null:$due,'days'=>$days,'total'=>$total,'paid'=>$paid,'balance'=>$balance,
                'carry'=>Wallet::paise($bill['previousPendingAmount']??0)
            ];
        }
        return $rows;
    }

    private function history():array {
        $bills=array_column($this->store->all('bills'),null,'_id');
        $history=$this->store->all(self::COLLECTION);
        foreach($history as &$draft){
            $resolved=true;
            foreach($draft['snapshot']['bills'] as $row){
                $bill=$bills[$row['id']]??[];
                if(($bill['status']??'')!=='Paid'||!empty($bill['carriedForward'])||($bill['pendingAmount']??null)===null
                    ||Wallet::paise($bill['pendingAmount'])!==0)$resolved=false;
            }
            $draft['resolved']=$resolved;
            unset($draft['priorSnapshots'],$draft['audit']);
        }
        return array_reverse($history);
    }

    public function index():array {
        return success(['today'=>$this->today->format('Y-m-d'),'customers'=>array_values($this->rows()),'history'=>$this->history()]);
    }

    public function change(array $body,string $actor):array {
        return $this->store->transaction(function()use($body,$actor){
            $action=$body['action']??'';
            if(!in_array($action,['draft','cancel','verify'],true))throw new HttpError(403,'Issuing and messaging are disabled.');
            $this->store->prepareCollections([self::COLLECTION]);
            $id=$body['id']??null;
            if(($id!==null&&(!is_string($id)||!preg_match('/^[a-f0-9]{24}$/D',$id)))||!is_string($body['customer']??''))throw new HttpError(400,'Invalid selection.');
            $old=$id?$this->store->get(self::COLLECTION,$id):null;
            if(($id&&(!$old||$old['status']!=='Draft'||$old['revision']!==($body['revision']??null)))||(!$id&&$action!=='draft'))
                throw new HttpError(409,'Refresh notice history first.');
            $draft=$old??['createdBy'=>$actor,'revision'=>0,'status'=>'Draft','version'=>1];
            if($action==='cancel')$draft['status']='Cancelled Draft';
            else {
                $input=$action==='verify'?$old:$body;
                $person=$this->rows()[$input['customer']??'']??null;
                $ids=$input['ids']??[];
                $days=$input['days']??0;
                if(!$person||!is_array($ids)||!$ids||!is_int($days)||$days<1||$days>36500
                    ||!in_array($input['language']??'',['gu','hi','en'],true))
                    throw new HttpError(409,'Check outstanding bills, language and deadline.');
                $person['bills']=array_values(array_filter($person['bills'],fn($b)=>in_array($b['id'],$ids,true)));
                if(count($person['bills'])!==count($ids))throw new HttpError(409,'Balance changed. Refresh and preview again.');
                if($action==='draft'&&isset($body['expectedAmount'])&&$body['expectedAmount']!==array_sum(array_column($person['bills'],'balance')))
                    throw new HttpError(409,'Outstanding balance changed. Review the invoices again.');
                if($action==='verify'){
                    $snapshot=$old['snapshot'];
                    if(!array_key_exists('code',$snapshot))unset($person['code']);
                    if($person!==$snapshot||$old['date']!==$this->today->format('Y-m-d'))
                        throw new HttpError(409,'Details changed. Edit and preview again.');
                    return success($old);
                }
                foreach($this->history() as $other)
                    if($other['_id']!==$id&&in_array($other['status'],['Draft','Issued'],true)&&array_intersect($ids,$other['ids']))
                        throw new HttpError(409,'Edit the existing draft for this bill.');
                $draft=array_replace($draft,['customer'=>$person['id'],'ids'=>$ids,'language'=>$input['language'],'days'=>$days,
                    'date'=>$this->today->format('Y-m-d'),'deadline'=>$this->today->modify("+$days days")->format('Y-m-d'),
                    'snapshot'=>$person,'amount'=>array_sum(array_column($person['bills'],'balance'))]);
            }
            if($old)$draft['priorSnapshots'][]=array_intersect_key($old,array_flip(['snapshot','date','deadline','language','revision','amount']));
            $draft['reference']??='D-'.strtoupper(bin2hex(random_bytes(5)));
            $draft['revision']++;
            $draft['audit'][]=['actor'=>$actor,'action'=>$action,'at'=>gmdate('c')];
            return success($this->store->put(self::COLLECTION,$draft,!$old));
        });
    }
}
