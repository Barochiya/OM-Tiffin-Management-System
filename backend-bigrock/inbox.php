<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/read-models.php';
final class Inbox {
    public function __construct(private readonly Store $store){}
    public function messages(bool $outgoing=false,bool $unread=false,bool $reviews=false):array {
        $r=new ReadModels($this->store);
        $payableByCustomer=[];
        if($reviews){
            foreach($this->store->all('bills') as $bill){
                if(empty($bill['customer'])||!empty($bill['carriedForward'])||strcasecmp((string)($bill['status']??''),'paid')===0||(float)($bill['pendingAmount']??0)<=0)continue;
                $payableByCustomer[$bill['customer']][]=$bill;
            }
        }
        $messages=sorted($this->store->find('whatsappmessages',fn($d)=>($outgoing||($d['direction']??null)==='incoming')&&(!$unread||($d['inboxStatus']??null)==='unread')&&(!$reviews||($d['paymentStatus']??null)==='pending_review')),['createdAt'=>-1]);
        $data=[];foreach($messages as $message){
            $message=$r->hydrate('whatsappmessages',$message);
            $message=$r->populate($message,'customer','tiffins',$reviews?['customerName','phone','address','advanceBalance']:['customerName','phone','address']);
            if(!$unread){
                $message=$r->populate($message,'linkedBill','bills',$reviews?['invoiceNo','month','year','cycle','totalAmount','paidAmount','pendingAmount','status']:['invoiceNo','totalAmount','paidAmount','pendingAmount','status']);
                if(!$reviews)$message=$r->populate($message,'linkedPayment','payments',['amount','paymentMethod','paymentDate','status']);
            }
            if($reviews){$customer=$message['customer']['_id']??null;$bills=$payableByCustomer[$customer]??[];
                if(!$bills)continue;
                $linked=$message['linkedBill']['_id']??null;
                if($linked){
                    $bills=array_values(array_filter($bills,fn($bill)=>$bill['_id']===$linked));
                    if(!$bills)continue;
                }
                $message['pendingBills']=array_map(fn($b)=>only($r->hydrate('bills',$b),['invoiceNo','month','year','cycle','totalAmount','paidAmount','pendingAmount','status']),sorted($bills,['year'=>-1,'month'=>-1,'cycle'=>-1]));
            }
            $data[]=$message;
        }
        return [200,['success'=>true,'count'=>count($data),'data'=>$data]];
    }
    public function announcements():array {
        $r=new ReadModels($this->store);return [200,['success'=>true,'data'=>array_map(fn($d)=>$r->hydrate('announcementdeliveries',$d),sorted(AnnouncementParts::consolidate($this->store->all('announcementdeliveries')),['createdAt'=>-1]))]];
    }
    public function read(string $id):array {
        return $this->store->transaction(function()use($id){$doc=$this->store->get('whatsappmessages',$id);if(!$doc)throw new HttpError(404,'WhatsApp message not found.');$doc['inboxStatus']='read';$doc=$this->store->put('whatsappmessages',$doc);return [200,['success'=>true,'message'=>'WhatsApp message marked as read.','data'=>(new ReadModels($this->store))->hydrate('whatsappmessages',$doc)]];});
    }
    public function remove(string $id):array {
        return $this->store->transaction(function()use($id){if(!$this->store->delete('whatsappmessages',$id))throw new HttpError(404,'WhatsApp message not found.');return [200,['success'=>true,'message'=>'WhatsApp message deleted successfully.']];});
    }
    public function reject(string $id,array $body):array {
        $reason=$body['reason']??'Payment screenshot rejected by admin.';if(!is_string($reason))throw new HttpError(400,'Invalid rejection reason.');$reason=trim($reason)?:'Payment screenshot rejected by admin.';
        return $this->store->transaction(function()use($id,$reason){$doc=$this->store->get('whatsappmessages',$id);if(!$doc)throw new HttpError(404,'WhatsApp payment message not found.');
            if(in_array($doc['paymentStatus']??null,['payment_received','rejected'],true))throw new HttpError(400,'This payment has already been approved or rejected.');
            $doc=array_replace($doc,['paymentStatus'=>'rejected','inboxStatus'=>'closed','note'=>$reason]);$doc=$this->store->put('whatsappmessages',$doc);
            if(!empty($doc['phoneNumber']))$this->store->queue('payment-rejection:'.$id,['kind'=>'text','to'=>$doc['phoneNumber'],'message'=>"🧾 *OM TIFFIN SERVICE*\n\n❌ *Payment Screenshot Rejected*\n\nYour payment screenshot could not be approved.\n\n📝 Reason : ".$reason."\n\nPlease send a valid payment screenshot or contact OM TIFFIN SERVICE.\n\n🙏 Thank you."]);
            return [200,['success'=>true,'message'=>'WhatsApp payment rejected successfully.','data'=>(new ReadModels($this->store))->hydrate('whatsappmessages',$doc)]];
        });
    }
    private function directory(string $term):array {
        $people=$this->store->all('tiffins');
        $owners=$groups=[];
        $userIds=array_column($this->store->all('customeraccounts'),'userId','customer');
        foreach ($people as $p) $owners[WalletTopUps::phone($p['phone']??'')][]=$p['_id'];
        foreach ($people as $p) {
            $phone=WalletTopUps::phone($p['phone']??'');
            $key='c-'.$p['_id'].'-'.$phone;
            $groups[$key]=['key'=>$key,'name'=>$p['customerName']??'Customer','phone'=>$phone,'id'=>$p['_id'],
                'code'=>$p['customerId']??$userIds[$p['_id']]??$p['barcode']??'','barcode'=>$p['barcode']??'','status'=>$p['status']??'','meal'=>$p['mealType']??'',
                'blocked'=>count($owners[$phone])!==1 || !empty($p['whatsappOptOut']) || ($p['whatsappConsent']??true)===false,
                'consent'=>($p['whatsappConsent']??false)===true,'unread'=>0,'ids'=>[]];
        }
        foreach ($this->store->inboxIndex($term) as $m) {
            $phone=WalletTopUps::phone($m['phoneNumber']??'');
            $ids=$owners[$phone]??[];
            $linked=$m['customer']??null;
            $id=$linked?: (count($ids)===1?$ids[0]:null);
            $key='c-'.$id.'-'.$phone;
            if (!$phone || !$id || !isset($groups[$key])) {
                $key='u-'.$linked.'-'.($phone?:$m['_id']);
                $groups[$key]??=['key'=>$key,'phone'=>$phone,'name'=>'Contact '.substr($phone,-4),
                    'blocked'=>!!$linked || !!$ids,'unread'=>0,'ids'=>[]];
            }
            $g=&$groups[$key];
            $stamp=strtotime($m['whatsappTimestamp']??$m['createdAt']??'1970-01-01')?:0;
            $rank=sprintf('%012d',$stamp).$m['_id'];
            $g['ids'][$rank]=$m['_id'];
            if ($m['matched'] && $rank>($g['match']??'')) $g['match']=$rank;
            if (($m['direction']??'')==='incoming') {
                if (($m['inboxStatus']??'')==='unread') $g['unread']++;
                if (!empty($m['whatsappTimestamp']) && $stamp<=time()) $g['last']=max($g['last']??0,$stamp);
            }
            unset($g);
        }
        foreach ($groups as &$g) {
            krsort($g['ids'],SORT_STRING);
            $g['rank']=array_key_first($g['ids'])??'';
            $g['mode']=$g['blocked'] || !preg_match('/^91[6-9]\d{9}$/D',$g['phone'])?'blocked':
                (($g['last']??0)>time()-86400?'reply':(!empty($g['consent'])?'service':'closed'));
        }
        return $groups;
    }

    public function browse(array $q):array {
        $term=trim(mb_substr((string)($q['search']??''),0,256));
        $groups=$this->directory($term);
        $key=$q['chat']??'';
        $selected=$groups[$key]??null;
        $offset=max(0,(int)($q['offset']??0));
        $filter=$q['filter']??'All';
        $digits=preg_replace('/\D/','',$term);
        $list=array_filter($groups,function($g)use($filter,$term,$digits){
            if ($filter==='Unread' && !$g['unread']) return false;
            if ($filter==='New' && empty($g['id'])) return false;
            if (in_array($filter,['Active','Inactive'],true) && ($g['status']??'')!==$filter) return false;
            if ($term==='') return $filter!=='All'||!!$g['ids'];
            return !empty($g['match']) || ($digits!==''&&str_contains($g['phone'],$digits))
                || stripos(implode(' ',[$g['name'],$g['id']??'',$g['code']??'',$g['barcode']??'']),$term)!==false;
        });
        usort($list,fn($a,$b)=>$b['rank']<=>$a['rank'] ?: [$a['name'],$a['key']]<=>[$b['name'],$b['key']]);
        $page=array_slice($list,$offset,30);
        $latest=[];
        foreach ($page as $g) if ($g['ids']) $latest[]=$g['ids'][$g['match']??$g['rank']];
        $messages=array_column($this->store->inboxPage($latest),null,'_id');
        foreach ($page as &$g) {
            $m=$messages[$g['ids'][$g['match']??$g['rank']]??'']??[];
            $g['latest']=only($m,['message','mediaCaption','direction','type','createdAt','whatsappTimestamp']);
            unset($g['ids'],$g['rank']);
        }
        if ($selected) {
            $limit=40;
            $ids=array_values($selected['ids']);
            $start=max(0,(int)($q['historyOffset']??0));
            $selected['older']=count($ids)>$start+$limit;
            $selected['messages']=array_map(fn($m)=>only($m,['_id','direction','message','type','mediaId','mediaFilename','mediaCaption','inboxStatus','paymentStatus','whatsappTimestamp','createdAt','deliveryStatus']),
                $this->store->inboxPage(array_reverse(array_slice($ids,$start,$limit))));
            unset($selected['ids'],$selected['rank']);
            if (!empty($selected['id']) && !$selected['blocked']) {
                $balance=(new BillDues($this->store))->open()[$selected['id']]??[];
                if (empty($balance['review'])) $selected['due']=$balance['paise']??0;
            }
        }
        return success(['rows'=>$page,'total'=>count($list),'chat'=>$selected]);
    }

    public function eligible(array $payload):bool {
        $g=$this->directory('')[$payload['chat']??'']??null;
        return $g && $g['phone']===$payload['to'] && $g['name']===$payload['name'] &&
            ($payload['mode']==='reply'?$g['mode']==='reply':($g['mode']==='service' && ($payload['templateName']??'')==='om_tiffin_service_update'));
    }

    public function reply(string $id,array $body,string $actor='',?Announcements $announcements=null):array {
        if (!is_string($body['message']??null) || trim($body['message'])==='') throw new HttpError(400,'Reply message is required.');
        $text=trim($body['message']);
        if (AnnouncementParts::length($text)>4096) throw new HttpError(400,'Reply is too long.');
        $token=$body['requestId']??'';
        if (!is_string($token)||!preg_match('/^[a-zA-Z0-9-]{16,64}$/D',$token)) throw new HttpError(400,'Preview and confirm before sending.');
        $mode=$body['mode']??'';
        $g=$this->directory('')[$id]??null;
        if (!$g || !in_array($mode,['reply','service'],true) || $g['mode']!==$mode || $g['name']!==($body['name']??null))
            throw new HttpError(409,'Recipient, permission or messaging window changed. Refresh before sending.');
        $template=[];
        if ($mode==='service') {
            if (!$announcements || ($body['serviceConfirmed']??false)!==true) throw new HttpError(409,'Only a requested service update is permitted.');
            $draft=['templateType'=>'service','audience'=>'custom','selectedIds'=>[$g['id']],'message'=>$text];
            $view=$announcements->preview($draft,$actor)[1]['data'];
            if (count($view['parts'])!==1 || $view['parts'][0]!==$text) throw new HttpError(400,'Use one short single-line service update.');
            $template=$announcements->template('service',['customerName'=>$g['name']],['message'=>$text]);
        }
        $payload=$template+['kind'=>'inbox-reply','chat'=>$id,'to'=>$g['phone'],'message'=>$text,'mode'=>$mode,'name'=>$g['name']];
        return $this->store->operation(hash('sha256','inbox:'.$actor.':'.$token),hash('sha256',serialize($payload)),function()use($payload,$actor,$g,$text,$mode){
            if (!$this->eligible($payload)) throw new HttpError(409,'Recipient or window changed.');
            $reply=$this->store->put('whatsappmessages',['customer'=>$g['id']??null,'phoneNumber'=>$g['phone'],
                'type'=>'text','message'=>$mode==='reply'?$text:"Hello ".$g['name'].", This is a service update from OM Tiffin Service: ".$text,
                'direction'=>'outgoing','inboxStatus'=>'read','paymentStatus'=>'not_payment_related','initiatedBy'=>$actor,
                'deliveryStatus'=>'queued','whatsappMessageId'=>null,'whatsappTimestamp'=>gmdate(DATE_ATOM)],true);
            $this->store->queue('reply:'.$reply['_id'],$payload+['documentId'=>$reply['_id']]);
            return success(['queued'=>true,'reply'=>$reply],'WhatsApp message queued.');
        });
    }
}
