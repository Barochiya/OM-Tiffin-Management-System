<?php
declare(strict_types=1);
namespace OMT;

final class WebsiteAccount {
    public function __construct(private Store $store,private WebsiteGuest $guest) {}
    public function checkout(array $body,?array $user):array {
        unset($body['_member']);
        if (empty($body['memberCheckout'])) return $body;
        if (!$user) throw new HttpError(403,'Please sign in again or choose guest checkout.');
        $this->match($user['customer'],'91'.($body['mobileNumber']??''));
        $body['_member']=$user['customer'];
        return $body;
    }
    private function match(string $id,string $phone):void {
        $raw=preg_replace('/\D/','',(string)($this->store->get('tiffins',$id)['phone']??''));
        if (!preg_match('/^91[6-9]\d{9}$/D',$phone)||!in_array($raw,[$phone,substr($phone,2)],true))
            throw new HttpError(403,'Use your account mobile or continue as a guest.');
    }
    public function link(string $id,array $body):array {
        return $this->store->transaction(function()use($id,$body){
            $view=$this->guest->track($body)[1]['data'];
            $o=$this->store->get('websiteorders',$view['_id']);
            $this->match($id,$o['mobileNumber']);
            if (($o['member']??$id)!==$id||empty($o['consent'])) throw new HttpError(403,'Cannot link this order.');
            if (!isset($o['member'])) {
                $o['member']=$id;
                $o['linkedAt']=gmdate(DATE_ATOM);
                $this->store->put('websiteorders',$o);
            }
            return success(['linked'=>true]);
        });
    }
    public function addresses(string $id,array $b):array {
        return $this->store->transaction(function()use($id,$b){
            $row=$this->store->get('webaddresses',$id);
            if (($row['version']??0)!==($b['version']??null)) throw new HttpError(409,'Reload addresses first.');
            $list=$b['addresses']??null;
            if (!is_array($list)||!array_is_list($list)||count($list)>10) throw new HttpError(400,'Save up to ten addresses.');
            foreach ($list as $line) if(!is_string($line)||!trim($line)||strlen($line)>500) throw new HttpError(400,'Check address.');
            $this->store->prepareCollections(['webaddresses']);
            return success($this->store->put('webaddresses',['_id'=>$id,'version'=>$b['version']+1,'addresses'=>$list],!$row));
        });
    }
    public function listing(string $id):array {
        $rows=[];
        foreach ($this->store->all('websiteorders') as $o)
            if (($o['member']??'')===$id&&($o['channel']??'')==='web-prepaid')
                $rows[]=$this->guest->present($o)[1]['data'];
        return success(['wallet'=>(new WebsiteOffers($this->store))->wallet($id),'orders'=>sorted($rows,['serviceDate'=>-1]),'book'=>$this->store->get('webaddresses',$id)??['addresses'=>[],'version'=>0]]);
    }
    public function receipt(string $id,string $ref):array {
        $o=$this->store->get('websiteorders',$ref);
        if (($o['member']??'')!==$id||($o['channel']??'')!=='web-prepaid') throw new HttpError(404,'Receipt unavailable.');
        return $this->guest->present($o,true);
    }
}
