<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/website-checkout.php';
require_once __DIR__.'/announcement-parts.php';

final class WebsiteFulfillment {
    public function __construct(private Store $store, private array $settings, private ?\DateTimeImmutable $clock=null) {}
    private function now():\DateTimeImmutable {
        return ($this->clock??new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Asia/Kolkata'));
    }
    public function expired(array $order):bool {
        return $order['expires']<=$this->now()->getTimestamp();
    }
    private function admin():string {
        $phone=$this->settings['websiteCheckout']['adminPhone']??'';
        return is_string($phone)&&preg_match('/^91[6-9]\d{9}$/D',$phone)?$phone:'';
    }
    // Internal only. Identity must come from the verified guest session, never request fields.
    public function reserve(array $body,array $identity,string $attempt):array {
        if (isset($body['specialInstructions']) && (!is_string($body['specialInstructions'])||strlen($body['specialInstructions'])>500)) throw new HttpError(400,'Please shorten the instructions.');
        if (!$this->admin() || !preg_match('/^[a-f0-9]{32}$/D',$attempt)
            || !preg_match('/^91[6-9]\d{9}$/D',$identity['phone']??'')
            || ($identity['verifiedUntil']??0)<=$this->now()->getTimestamp() || ($body['consent']??false)!==true
            || !is_string($body['customerName']??null) || !trim($body['customerName']) || strlen($body['customerName'])>160)
            throw new HttpError(403,'Verified guest and notification consent required.');
        return $this->store->transaction(function()use($body,$identity,$attempt){
            $checkout=new WebsiteCheckout($this->store,$this->now());
            if (!$checkout->settings(false)[1]['data']['enabled']) throw new HttpError(403,'Ordering is off.');
            $id=substr(hash('sha256','web:'.$identity['phone'].':'.$attempt),0,24);
            $prior=$this->store->get('websiteorders',$id);
            if ($prior) {
                if (($prior['quote']['digest']??null)!==($body['digest']??'')) throw new HttpError(409,'Attempt already used.');
                if ($prior['orderStatus']!=='Pending'||isset($prior['capture'])||$prior['expires']<=$this->now()->getTimestamp())
                    throw new HttpError(409,'Reservation closed. Check your payment status.');
                return $prior;
            }
            $q=$checkout->quote($body,$identity['phone'],$pending)[1]['data'];
            if ($q['digest']!==($body['digest']??null)) throw new HttpError(409,'Refresh price and delivery details.');
            if ($pending) {
                if (empty($pending['gatewayOrder'])) throw new HttpError(409,'Payment setup in progress. Please retry shortly.');
                return $pending;
            }
            $expires=min($this->now()->getTimestamp()+600,(new \DateTimeImmutable($this->now()->format('Y-m-d').' '.$q['cutoff'],new \DateTimeZone('Asia/Kolkata')))->getTimestamp());
            $order=['_id'=>$id,'channel'=>'web-prepaid','quote'=>$q,'items'=>$q['items'],'orderDate'=>$q['date'],'serviceDate'=>$q['date'],
                'customerName'=>trim($body['customerName']),'mobileNumber'=>$identity['phone'],'consent'=>true,'deliveryAddress'=>$body['deliveryAddress'],
                'gps'=>array_intersect_key($body['gps'],array_flip(['lat','lng','timestamp','accuracy'])),'totalAmount'=>$q['totalPaise']/100,
                'specialInstructions'=>is_string($body['specialInstructions']??null)&&strlen($body['specialInstructions'])<=500?$body['specialInstructions']:'','paymentStatus'=>'Pending','orderStatus'=>'Pending','expires'=>$expires,'history'=>[]];
            if(isset($body['_member'])) $order['member']=$body['_member'];
            $this->payload($order,'admin');
            $this->payload($order,'confirmed');
            (new WebsiteOffers($this->store,$this->now()))->record($order);
            return $this->store->put('websiteorders',$order,true);
        });
    }
    // Only the server-side provider adapter can bind a created gateway order.
    public function bind(string $id,array $gateway):void {
        $this->store->transaction(function()use($id,$gateway){
            $o=$this->store->get('websiteorders',$id);
            if (($o['channel']??'')!=='web-prepaid'||$o['orderStatus']!=='Pending'||$o['expires']<=$this->now()->getTimestamp()
                || !preg_match('/^order_[a-zA-Z0-9]+$/D',$gateway['id']??'') || ($gateway['receipt']??null)!==$id
                || ($gateway['currency']??null)!=='INR'||($gateway['amount']??null)!==$o['quote']['totalPaise']
                || ($gateway['notes']['purpose']??null)!=='website-order'
                || ($o['gatewayOrder']??$gateway['id'])!==$gateway['id']
                || $this->store->first('websiteorders',fn($r)=>($r['gatewayOrder']??null)===$gateway['id']&&$r['_id']!==$id))
                throw new HttpError(409,'Invalid payment binding.');
            $this->store->put('websiteorders',$o+['gatewayOrder'=>$gateway['id']]);
        });
    }
    // The signed merchant feed also includes wallet recharges and bill links.
    // An unknown payment may be an early website callback. Keep it retryable.
    private function otherIntegration(string $payment, int $amount, ?string $order=null): bool {
        $gateway=$this->settings['razorpayWallet']??[];
        $account=$this->settings['websiteCheckout']['accountId'];
        $environment=$gateway['environment']??null;
        if (($gateway['accountId']??null)!==$account || !in_array($environment,['live','test'],true)
            || $amount<=0 || ($order!==null && !preg_match('/^order_[a-zA-Z0-9]+$/D',$order))) return false;
        if ($this->store->first('websiteorders',fn($row)=>($row['channel']??null)==='web-prepaid'
            && (($row['capture']['id']??null)===$payment || isset($row['captureExceptions'][$payment])))) return false;

        $wallet=$this->store->first('wallettopups',fn($row)=>($row['gateway']??null)==='razorpay'
            && ($row['gatewayAccountId']??null)===$account && ($row['gatewayEnvironment']??null)===$environment
            && ($order===null ? ($row['gatewayPaymentId']??null)===$payment
                : ($row['gatewayOrderId']??null)===$order && ($row['gatewayPaymentId']??$payment)===$payment));
        if ($wallet) return $order===null ? $amount<=($wallet['amountPaise']??0) : $amount===($wallet['amountPaise']??null);

        $matches=fn($row)=>($row['gatewayPaymentId']??null)===$payment;
        $receipt=$this->store->first('payments',$matches)??$this->store->first(RazorpayPilotBill::RECEIPTS,$matches);
        $linkId=$receipt['gatewayLinkId']??null;
        if ($order===null && !$linkId) return false;
        // A bill link may have multiple partial payments.
        return (bool)$this->store->first('razorpaybilllinks',fn($link)=>($link['account']??null)===$account
            && ($link['environment']??null)===$environment && !empty($link['linkId'])
            && (!$linkId || $link['linkId']===$linkId)
            && ($order===null || ($link['orderId']??null)===$order)
            && $amount<=($link['amount']??0));
    }
    public function webhook(string $raw,array $headers):array {
        $config=$this->settings['websiteCheckout']??[];
        $secret=$config['webhookSecret']??'';
        if (strlen($secret)<32||empty($config['accountId'])||$secret===($this->settings['razorpayWallet']['webhookSecret']??'')||$secret===($this->settings['razorpayBills']['webhookSecret']??'')) throw new HttpError(503,'Website payment verification unavailable.');
        if (!hash_equals(hash_hmac('sha256',$raw,$secret),$headers['x-razorpay-signature']??'')) throw new HttpError(401,'Invalid signature.');
        $event=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (($event['account_id']??null)!==$config['accountId']) throw new HttpError(403,'Merchant mismatch.');
        if (in_array($event['event']??'', ['refund.created','refund.processed','refund.failed'],true))
            return $this->refundEvent($event);
        if (($event['event']??'')==='payment.failed') {
            $failed=$event['payload']['payment']['entity']??[];
            return $this->store->transaction(function()use($failed){
                $o=$this->store->first('websiteorders',fn($x)=>($x['channel']??'')==='web-prepaid'&&isset($x['gatewayOrder'])&&$x['gatewayOrder']===($failed['order_id']??null));
                if (!$o||$o['orderStatus']!=='Pending'||($failed['status']??'')!=='failed'||($failed['currency']??'')!=='INR'
                    ||($failed['amount']??null)!==$o['quote']['totalPaise']||!preg_match('/^pay_[a-zA-Z0-9]+$/D',$failed['id']??'')) return success(['ignored'=>true]);
                if (!isset($o['failedAttempts'][$failed['id']])) {
                    $o['failedAttempts'][$failed['id']]=$this->now()->format(DATE_ATOM);
                    $o['paymentStatus']='Attempt failed';
                    if (!empty($o['quote']['promotion'])) {
                        $o['expires']=min($o['expires'],$this->now()->getTimestamp());
                        (new WebsiteOffers($this->store,$this->now()))->record($o);
                    }
                    $this->store->put('websiteorders',$o);
                }
                return success(['recorded'=>true]);
            });
        }
        if (($event['event']??'')!=='payment.captured') return success(['ignored'=>true]);
        $p=$event['payload']['payment']['entity']??[];
        return $this->store->transaction(function()use($p,$event){
            $o=$this->store->first('websiteorders',fn($r)=>($r['channel']??'')==='web-prepaid'&&isset($r['gatewayOrder'])&&$r['gatewayOrder']===($p['order_id']??null));
            if (($p['captured']??false)!==true
                || ($p['status']??'')!=='captured'||!preg_match('/^pay_[a-zA-Z0-9]+$/D',$p['id']??'')||!is_int($event['created_at']??null))
                throw new HttpError(409,'Unmatched website capture.');
            if (!$o) {
                if (($p['currency']??null)==='INR' && is_int($p['amount']??null) && is_string($p['order_id']??null)
                    && $this->otherIntegration($p['id'],$p['amount'],$p['order_id'])) return [204,[]];
                throw new HttpError(409,'Unmatched website capture.');
            }
            if (($p['currency']??'')!=='INR'||($p['amount']??null)!==$o['quote']['totalPaise']||
                (isset($o['capture'])&&$o['capture']['id']!==$p['id'])) {
                $o['captureExceptions'][$p['id']]=only($p,['id','amount','currency','order_id'])+['at'=>gmdate(DATE_ATOM,$event['created_at'])];
                if (!isset($o['capture'])) $o['orderStatus']='Payment Review';
                $this->store->put('websiteorders',$o);
                return success(['review'=>true]);
            }
            if (($o['capture']['id']??null)===$p['id']) return success(['duplicate'=>true]);
            if (isset($o['capture'])||$this->store->first('websiteorders',fn($r)=>($r['capture']['id']??null)===$p['id']))
                throw new HttpError(409,'Payment needs review.');
            $o['capture']=only($p,['id','amount','fee','tax','order_id','method'])+['account'=>$event['account_id'],'environment'=>$this->settings['razorpayWallet']['environment']??null,'at'=>gmdate(DATE_ATOM,$event['created_at'])];
            $late=!empty($o['ownerTest'])||$o['expires']<=$this->now()->getTimestamp()||$o['orderStatus']!=='Pending';
            $o['paymentStatus']='Paid';
            OnlinePayments::website($this->store,$this->settings,$o,$p+['created_at'=>$event['created_at']]);
            $o['orderStatus']=$late?'Payment Review':'Confirmed';
            $o['history'][]=['status'=>$o['orderStatus'],'at'=>$this->now()->format(DATE_ATOM),'source'=>'razorpay'];
            if (!$late) (new WebsiteOffers($this->store,$this->now()))->record($o);
            if (!$late) {
                $this->enqueue($o,'confirmed');
                $this->enqueue($o,'admin');
            }
            $this->store->put('websiteorders',$o);
            return success(['review'=>$late]);
        });
    }
    // Administrative decisions never initiate a transfer. Settlement requires signed provider evidence.
    public function review(string $id,array $body,string $actor):array {
        return $this->store->transaction(function()use($id,$body,$actor){
            $o=$this->store->get('websiteorders',$id);
            $action=$body['action']??'';
            $reason=trim((string)($body['reason']??''));
            $state=$o['refundStatus']??'None';
            $balance=($o['capture']['amount']??0)-($o['refundedPaise']??0);
            if (($o['channel']??'')!=='web-prepaid'||empty($o['capture']['id'])||$balance<=0
                ||($body['revision']??null)!==count($o['history'])||$reason===''||strlen($reason)>600)
                throw new HttpError(409,'Provide a reason and check current paid order details.');
            if ($action==='Cancel'&&in_array($o['orderStatus'],['Confirmed','Payment Review','Out for Delivery'],true)){
                $o['orderStatus']='Cancelled';
                $o['assigned']='';
                (new WebsiteOffers($this->store,$this->now()))->record($o);
            } elseif ($action==='Request'&&in_array($state,['None','Rejected','Failed','Partially refunded'],true)){
                $amount=$body['amountPaise']??null;
                if (!is_int($amount)||$amount<=0||$amount>$balance) throw new HttpError(400,'Check the remaining refundable balance.');
                $o['requestedPaise']=$amount;
                $o['refundStatus']='Requested';
            } elseif ($state==='Requested'&&in_array($action,['Approve','Reject'],true)){
                $o['refundStatus']=$action==='Approve'?'Approved':'Rejected';
            } else throw new HttpError(409,'Action unavailable for this order.');
            $o['history'][]=['action'=>$action,'reason'=>$reason,'amountPaise'=>$o['requestedPaise']??null,
                'source'=>$actor,'at'=>$this->now()->format(DATE_ATOM)];
            return success($this->store->put('websiteorders',$o));
        });
    }
    private function refundEvent(array $event):array {
        $r=$event['payload']['refund']['entity']??[];
        $status=substr($event['event'],7);
        $id=$r['id']??'';
        if (!preg_match('/^rfnd_[a-zA-Z0-9]+$/D',$id)||!preg_match('/^pay_[a-zA-Z0-9]+$/D',$r['payment_id']??'')
            ||($r['currency']??'')!=='INR'||!is_int($r['amount']??null)||$r['amount']<=0
            ||!is_int($event['created_at']??null)||($status!=='created'&&($r['status']??'')!==$status))
            throw new HttpError(409,'Invalid refund evidence.');
        return $this->store->transaction(function()use($r,$event,$id,$status){
            $o=$this->store->first('websiteorders',fn($x)=>($x['channel']??'')==='web-prepaid'&&($x['capture']['id']??null)===$r['payment_id']);
            if (!$o) {
                if ($this->otherIntegration($r['payment_id'],$r['amount'])) return [204,[]];
                throw new HttpError(409,'Unmatched website refund.');
            }
            $prior=$o['refunds'][$id]??null;
            if (($prior&&$prior['amount']!==$r['amount'])||$this->store->first('websiteorders',fn($x)=>isset($x['refunds'][$id])&&$x['_id']!==$o['_id']))
                throw new HttpError(409,'Conflicting refund evidence.');
            if ($prior&&($status==='created'||$prior['status']===$status||$prior['status']==='processed')) return success(['duplicate'=>true]);
            $at=gmdate(DATE_ATOM,$event['created_at']);
            $o['refunds'][$id]=['amount'=>$r['amount'],'status'=>$status,'at'=>$at];
            $total=0;$pending=false;
            foreach ($o['refunds'] as $entry) {
                if ($entry['status']==='processed') $total+=$entry['amount'];
                if ($entry['status']==='created') $pending=true;
            }
            if ($total>$o['capture']['amount']) throw new HttpError(409,'Refund exceeds capture.');
            $o['refundedPaise']=$total;
            OnlinePayments::website($this->store,$this->settings,$o,$o['capture']+['currency'=>'INR','captured'=>true,'status'=>'captured',
                'amount_refunded'=>$total,'created_at'=>strtotime($o['capture']['at'])]);
            $full=$total===$o['capture']['amount'];
            $o['refundStatus']=$full?'Refunded':($pending?'Pending':($status==='failed'?'Failed':'Partially refunded'));
            if ($full&&in_array($o['orderStatus'],['Confirmed','Out for Delivery','Payment Review'],true)) {
                $o['orderStatus']='Cancelled';
                $o['assigned']='';
            }
            (new WebsiteOffers($this->store,$this->now()))->record($o);
            $o['history'][]=['source'=>'razorpay','action'=>$event['event'],'reference'=>$id,'amountPaise'=>$r['amount'],'at'=>$at];
            $this->store->put('websiteorders',$o);
            return success(['recorded'=>true]);
        });
    }
    private function payload(array $o,string $kind):array {
        $q=$o['quote'];
        $items=implode(', ',array_map(fn($line)=>$line['quantity'].' x '.$line['name'],$o['items']));
        $window=$q['from'].' - '.$q['by'].' IST';
        $amount=number_format(($o['capture']['amount']??$q['totalPaise'])/100,2,'.','');
        $name=$o['customerName'];$id=$o['_id'];$day=$o['serviceDate'];$meal=$q['meal'];$address=$o['deliveryAddress'];
        $map='https://www.google.com/maps/search/?api=1&query='.$o['gps']['lat'].','.$o['gps']['lng'];
        [$template,$language,$params]=match($kind){
            'admin'=>['om_admin_new_online_order','en_US',[$id,$name,$o['mobileNumber'],$day,$meal,$items,$window,$amount,$q['areaName'],$address,$map]],
            'confirmed'=>['om_online_order_confirmation','en_US',[$name,$id,$day,$meal,$items,$window,$amount,$address]],
            'delivered'=>['om_tiffin_delivered','en_GB',[$name,$meal,$day]],
            'out'=>['om_tiffin_out_for_delivery','en_GB',[$name,$meal,$day]]
        };
        $params=array_map([AnnouncementParts::class,'parameter'],$params);
        if (in_array('',$params,true)||AnnouncementParts::length(implode('',$params))>640) throw new HttpError(422,'Order details exceed notification space.');
        $components=[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>$v],$params)]];
        if ($kind==='admin') foreach (['out','delivered'] as $index=>$action) {
            $components[]=['type'=>'button','sub_type'=>'quick_reply','index'=>(string)$index,
                'parameters'=>[['type'=>'payload','payload'=>'web:'.$id.':'.$action.':'.bin2hex(random_bytes(16))]]];
        }
        return ['kind'=>'website-order','documentId'=>$id,'notice'=>$kind,'to'=>$kind==='admin'?$this->admin():$o['mobileNumber'],
            'templateName'=>$template,'languageCode'=>$language,'components'=>$components];
    }
    private function enqueue(array &$o,string $kind):void {
        $payload=$this->payload($o,$kind);
        $o['notices'][$kind]=['status'=>'pending'];
        if ($kind==='admin') foreach (array_slice($payload['components'],1) as $button) {
            $o['actions'][$button['index']]=hash('sha256',$button['parameters'][0]['payload']);
        }
        $this->store->queue('web:'.$o['_id'].':'.$kind,$payload);
    }
    public function eligible(array $payload):bool {
        $o=$this->store->get('websiteorders',$payload['documentId']);
        return ($o['channel']??'')==='web-prepaid'&&isset($o['capture'])&&$o['paymentStatus']==='Paid'
            &&$o['orderStatus']!=='Cancelled'&&($o['notices'][$payload['notice']]['status']??null)==='pending'
            && !empty($payload['to']) && ($payload['notice']==='admin'?$this->admin()=== $payload['to']:($o['consent']&&$o['mobileNumber']===$payload['to']));
    }
    public function button(string $sender,string $context,string $button,string $provider,int $sent):void {
        if (!$this->admin()||$sender!==$this->admin()||!preg_match('/^web:([0-9a-f]{24}):(out|delivered):[a-f0-9]{32}$/D',$button,$m)) return;
        // Webhook::receive holds the same business lock as the admin route.
        $id=$m[1];
        $o=$this->store->get('websiteorders',$id);
        $index=$m[2]==='out'?0:1;
        $key=hash('sha256',$provider);
        $age=$this->now()->getTimestamp()-$sent;
        if (!$context || !$provider || $age>900 || $age< -60 || ($o['channel']??'')!=='web-prepaid'
            || ($o['notices']['admin']['messageId']??null)!==$context
            || ($o['actions'][$index]??null)!==hash('sha256',$button) || isset($o['deliveryReplies'][$key])) return;
        $next=$index===0?'Out for Delivery':'Delivered';
        $error=$this->deliveryError($o,$next);
        if (!$error) $o=$this->transition($id,$next,'whatsapp')[1]['data'];
        $message='Order '.$id.' - '.($error?'No change. '.$error:'Updated to '.$next.'.');
        $o['deliveryReplies'][$key]=$sent;
        $this->store->put('websiteorders',$o);
        $this->store->queue('web:'.$id.':reply:'.$key,[
            'kind'=>'website-action-reply','documentId'=>$id,'to'=>$sender,'message'=>$message,
            'context'=>$context,'callback'=>$key,'expires'=>$sent+900
        ]);
    }
    public function replyEligible(array $payload):bool {
        $o=$this->store->get('websiteorders',$payload['documentId']);
        return $payload['to']!=='' && $payload['to']===$this->admin() && $payload['expires']>$this->now()->getTimestamp()
            && ($o['notices']['admin']['messageId']??null)===$payload['context']
            && isset($o['deliveryReplies'][$payload['callback']]);
    }
    public function staff(string $date):array {
        return success(array_values(array_map(fn($e)=>only($e,['name']),$this->store->find('employees',
            fn($e)=>$e['joiningDate']<=$date&&(empty($e['endDate'])||$e['endDate']>=$date)))));
    }
    public function assign(string $id,array $body,string $actor):array {
        return $this->store->transaction(function()use($id,$body,$actor){
            $o=$this->store->get('websiteorders',$id);
            $who=$body['employee']??null;
            if (($o['channel']??'')!=='web-prepaid'||empty($o['capture']['id'])||$o['paymentStatus']!=='Paid'
                || !in_array($o['orderStatus'],['Confirmed','Out for Delivery'],true)
                || ($o['assigned']??'')!==($body['previous']??'')
                || !is_string($who)||($who!==''&&!in_array($who,array_column($this->staff($o['serviceDate'])[1]['data'],'_id'),true)))
                throw new HttpError(409,'Check the order and employee availability.');
            $o['assigned']=$who;
            $o['history'][]=['assigned'=>$who,'at'=>$this->now()->format(DATE_ATOM),'source'=>$actor];
            return success($this->store->put('websiteorders',$o));
        });
    }
    public function assigned(string $employee):array {
        $today=$this->now()->format('Y-m-d');
        $rows=[];
        if ($employee!=='' && in_array($employee,array_column($this->staff($today)[1]['data'],'_id'),true)) {
            foreach ($this->store->all('websiteorders') as $o) {
                if (($o['channel']??'')==='web-prepaid' && ($o['assigned']??null)===$employee && $o['serviceDate']===$today
                    && $o['paymentStatus']==='Paid'&&isset($o['capture']['id'])&&in_array($o['orderStatus'],['Confirmed','Out for Delivery'],true))
                    $rows[]=only($o,['customerName','mobileNumber','items','orderStatus','deliveryAddress','gps'])+only($o['quote'],['meal','from','by']);
            }
        }
        return success($rows);
    }
    private function deliveryError(?array $o,string $next):?string {
        if (!empty($o['ownerTest'])||($o['channel']??'')!=='web-prepaid'||$o['paymentStatus']!=='Paid'||empty($o['capture']['id'])
            ||!empty($o['captureExceptions'])||in_array($o['refundStatus']??'',['Pending','Approved','Refunded'],true))
            return 'Check payment or refund status.';
        if ($o['serviceDate']!==$this->now()->format('Y-m-d')) return 'Delivery is only allowed on '.$o['serviceDate'].' IST.';
        $allowed=['Confirmed'=>'Out for Delivery','Out for Delivery'=>'Delivered'][$o['orderStatus']]??null;
        return $allowed===$next?null:'Current status is '.$o['orderStatus'].'.'.($allowed?' Next status is '.$allowed.'.':'');
    }
    public function transition(string $id,string $next,string $actor):array {
        return $this->store->transaction(function()use($id,$next,$actor){
            $o=$this->store->get('websiteorders',$id);
            if ($error=$this->deliveryError($o,$next)) throw new HttpError(409,$error);
            $at=$this->now()->format(DATE_ATOM);
            $o['orderStatus']=$next;
            $o['history'][]=['status'=>$next,'at'=>$at,'source'=>$actor];
            if ($next==='Delivered') {
                $o['deliveredAt']=$at;
                (new WebsiteOffers($this->store,$this->now()))->record($o);
            }
            if ($o['consent']) $this->enqueue($o,$next==='Delivered'?'delivered':'out');
            return success($this->store->put('websiteorders',$o));
        });
    }
}
