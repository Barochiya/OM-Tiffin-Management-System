<?php
declare(strict_types=1);
namespace OMT;

final class WebsiteGuest {
    private const OTP_SECONDS=600; // Matches the approved en_GB authentication template.
    public function __construct(private Store $store, private array $settings, private RazorpayWallet $gateway,
        private WebsiteCheckout $checkout, private WebsiteFulfillment $orders) {}

    private function prerequisites():array {
        $w=$this->settings['websiteCheckout']??[];
        $flags=$this->settings['migration']??[];
        $secret=$w['webhookSecret']??'';
        try { $provider=$this->gateway->credentials(); } catch (HttpError) { $provider=[]; }
        // Only booleans reach the admin panel. Configuration is separate from provider proof.
        return [
            'Available tiffins for scheduled meals'=>$this->checkout->catalogReady(),
            'Owner confirmation and policies'=>$this->checkout->policy()!=='',
            'Guest verification'=>($w['guestVerified']??false)===true,
            'Payment verification'=>($w['paymentVerified']??false)===true,
            'WhatsApp verification'=>($w['templatesVerified']??false)===true,
            'Razorpay live credential configuration'=>($provider['environment']??'')==='live' && ($provider['liveVerified']??false)===true,
            'Website Razorpay merchant match'=>!empty($provider['accountId']) && ($w['accountId']??'')===$provider['accountId'],
            'Dedicated website webhook secret'=>is_string($secret) && strlen($secret)>=32
                && $secret!==($this->settings['razorpayWallet']['webhookSecret']??'') && $secret!==($this->settings['razorpayBills']['webhookSecret']??''),
            'Messaging and order workers'=>!empty($flags['workersEnabled']) && !empty($flags['externalMessagesEnabled']) && !empty($flags['writesEnabled']),
            'WhatsApp credential configuration'=>!empty($this->settings['WHATSAPP_PHONE_NUMBER_ID']) && !empty($this->settings['WHATSAPP_ACCESS_TOKEN'])
                && strlen($this->settings['META_APP_SECRET']??'')>=16,
            'Guest signing key configured'=>strlen($this->settings['JWT_SECRET']??'')>=32,
            'Order notification recipient'=>(bool)preg_match('/^91[6-9][0-9]{9}$/D',$w['adminPhone']??''),
            'Server policy approval'=>($w['policiesApproved']??false)===true,
            'Final launch approval'=>($w['launchApproved']??false)===true,
        ];
    }
    public function ready():bool {
        return !in_array(false,$this->prerequisites(),true);
    }
    public function options(bool $admin,bool $withSlots=true):array {
        $data=$this->checkout->settings($admin)[1]['data'];
        $checks=$admin||$data['enabled']?$this->prerequisites():[];
        $ready=$data['configured'] && !in_array(false,$checks,true);
        if ($admin) $data['checks']=['Delivery areas and hours'=>$data['configured']]+$checks+
            ['All checks including provider credentials and launch approval'=>$ready];
        $data['accepting']=$data['enabled'] && $ready;
        if ($withSlots && !$admin) $data['rewardsEnabled']=(new WebsiteOffers($this->store))->enabled();
        if ($withSlots && !$admin && $data['enabled'] && $data['configured']) $data+=$this->checkout->availability($data);
        if ($data['accepting']) $data['policyText']=$this->checkout->policy();
        return success($data);
    }
    private function guard():void {
        if (!$this->options(false,false)[1]['data']['accepting']) throw new HttpError(403,'Prepaid ordering is unavailable.');
    }
    private function digest(string $data):string {
        return hash_hmac('sha256','website-guest:'.$data,$this->settings['JWT_SECRET']);
    }
    public function request(array $body,string $ip):array {
        $this->guard();
        $phone=$body['mobileNumber']??null;
        if (!is_string($phone)||!preg_match('/^[6-9]\d{9}$/D',$phone)||!$ip||($body['consent']??false)!==true)
            throw new HttpError(400,'Enter a valid mobile number and confirm consent.');
        return $this->store->transaction(function()use($phone,$ip,$body){
            $this->guard();
            $q=$this->checkout->quote($body,'91'.$phone,$pending)[1]['data'];
            if ($q['digest']!==($body['digest']??null)) throw new HttpError(409,'Refresh the quote.');
            $now=time();
            $to='91'.$phone;
            $source=$this->digest($ip);
            $this->store->prepareCollections(['websitechallenges']);
            foreach (['phone'=>$to,'source'=>$source] as $key=>$value) {
                $id=substr($this->digest($key.$value),0,24);
                $row=$this->store->get('websitechallenges',$id);
                $times=array_values(array_filter($row['times']??[],fn($t)=>$t>$now-3600));
                if (count($times)>=($key==='phone'?4:12)||($key==='phone'&&$times&&end($times)>$now-60))
                    throw new HttpError(429,'Please wait before requesting another code.');
                $times[]=$now;
                $doc=['_id'=>$id,'times'=>$times];
                if ($key==='source') { $this->store->put('websitechallenges',$doc,!$row); continue; }
                $code=(string)random_int(100000,999999);
                $nonce=bin2hex(random_bytes(16));
                $challenge=$id.$nonce;
                $doc+=['nonce'=>$nonce,'phone'=>$to,'digest'=>$q['digest'],'expires'=>$now+self::OTP_SECONDS,'attempts'=>0,
                    'member'=>$body['_member']??null,'pendingId'=>$pending['_id']??null,'proof'=>$this->digest($challenge.$code),'policy'=>$this->digest($this->checkout->policy())];
                $this->store->put('websitechallenges',$doc,!$row);
                $this->store->queue('web-otp:'.$nonce,['kind'=>'website-otp','documentId'=>$id,'nonce'=>$nonce,'to'=>$to,
                    'templateName'=>'om_tiffin_customer_otp','languageCode'=>'en_GB','components'=>[
                        ['type'=>'body','parameters'=>[['type'=>'text','text'=>$code]]],
                        ['type'=>'button','sub_type'=>'url','index'=>'0','parameters'=>[['type'=>'text','text'=>$code]]]]]);
            }
            return success(['challenge'=>$challenge,'expiresInSeconds'=>self::OTP_SECONDS]);
        });
    }
    public function start(array $body):array {
        $this->guard();
        $challenge=$body['challenge']??'';
        $code=$body['code']??'';
        if (!is_string($challenge)||!preg_match('/^[a-f0-9]{56}$/D',$challenge)||!is_string($code)||!preg_match('/^\d{6}$/D',$code))
            throw new HttpError(400,'Enter the six-digit code.');
        $result=$this->store->transaction(function()use($body,$challenge,$code){
            $this->guard();
            $row=$this->store->get('websitechallenges',substr($challenge,0,24));
            if (!$row||($row['nonce']??'')!==substr($challenge,24)||$row['expires']<=time()||$row['attempts']>=5||isset($row['usedAt'])) return null;
            if (!hash_equals($row['proof'],$this->digest($challenge.$code))) {
                $row['attempts']++;
                $this->store->put('websitechallenges',$row);
                return null;
            }
            if (($row['member']??null)!==($body['_member']??null)||$row['digest']!==($body['digest']??null)||$row['policy']!==$this->digest($this->checkout->policy()))
                throw new HttpError(409,'Review the latest terms and quote.');
            $order=$this->orders->reserve($body,['phone'=>$row['phone'],'verifiedUntil'=>$row['expires']],$row['nonce']);
            if (isset($row['pendingId']) && $order['_id']!==$row['pendingId'])
                throw new HttpError(409,'Previous reservation closed. Check your order before starting again.');
            $row['usedAt']=time();
            unset($row['proof']);
            $this->store->put('websitechallenges',$row);
            $token=bin2hex(random_bytes(32));
            if (isset($order['trackingHash'])) {
                // Keep earlier tabs usable, without renewing their access or the capacity hold.
                $order['previousTracking']=array_slice(array_merge($order['previousTracking']??[],[$order['trackingHash']]),-10);
            }
            $order['trackingHash']=hash('sha256',$token);
            $order['trackingExpires']??=time()+30*86400;
            $order['policyText']=$this->checkout->policy();
            $order['policyHash']=$row['policy'];
            $this->store->put('websiteorders',$order);
            return [$order,$token];
        });
        if (!$result) throw new HttpError(403,'Invalid, expired or already used code.');
        [$o,$token]=$result;
        $this->guard();
        if (isset($o['gatewayOrder'])) {
            $tracking=$o['_id'].'.'.$token;
            return success(['tracking'=>$tracking]+$this->track(['tracking'=>$tracking],false,true)[1]['data']);
        }
        $this->checkout->verifyReservation($o);
        $config=$this->gateway->credentials();
        $gateway=$this->gateway->api($config,'/orders',['receipt'=>$o['_id'],'amount'=>$o['quote']['totalPaise'],
            'currency'=>'INR','notes'=>['purpose'=>'website-order']]);
        $this->orders->bind($o['_id'],$gateway);
        $this->guard();
        $this->checkout->verifyReservation($o);
        return success(['tracking'=>$o['_id'].'.'.$token,'orderId'=>$gateway['id'],'amount'=>$o['quote']['totalPaise'],'keyId'=>$config['keyId']]);
    }
    public function design(?array $b=null,bool $preview=false):array {
        $id='000000000000000000000001';
        $current=$this->store->get('webreceiptdesign',$id)??['_id'=>$id,'revision'=>0,'primary'=>'#036753',
            'contact'=>$this->settings['websiteCheckout']['publicContact']??(new Documents($this->store))->settings()[1]['data']['receipt']['contact'],
            'footer'=>'Thank you for choosing OM Tiffin Service'];
        if ($b===null)return success($current);
        if(!is_string($b['primary']??null)||!preg_match('/^#[a-f0-9]{6}$/iD',$b['primary'])
            ||!is_string($b['contact']??null)||mb_strlen($b['contact'])>60
            ||!is_string($b['footer']??null)||mb_strlen($b['footer'])>80)throw new HttpError(400,'Check receipt details.');
        $values=array_intersect_key($b,array_flip(['primary','contact','footer']));
        if ($preview) {
            $bytes=(new PdfRenderer())->run(['type'=>'website-receipt','data'=>$values+['_id'=>'SAMPLE','paidAt'=>gmdate(DATE_ATOM),
                'customerName'=>'Sample customer','paymentReference'=>'SAMPLE','serviceDate'=>gmdate('Y-m-d',time()+19800),'meal'=>'Lunch',
                'from'=>'12:30','by'=>'13:00','items'=>[['quantity'=>1,'name'=>'Sample meal','unitPaise'=>10000,'linePaise'=>10000]],
                'subtotalPaise'=>10000,'feePaise'=>3000,'totalPaise'=>13000]]);
            return [200,new PdfResponse($bytes,'Website-preview.pdf')];
        }
        return $this->store->transaction(function()use($b,$values,$id){
            $row=$this->store->get('webreceiptdesign',$id);
            if (($b['revision']??null)!==($row['revision']??0)) throw new HttpError(409,'Reload the design.');
            $this->store->prepareCollections(['webreceiptdesign']);
            return success($this->store->put('webreceiptdesign',$values+['_id'=>$id,'revision'=>$b['revision']+1],!$row));
        });
    }
    public function track(array $body,bool $receipt=false,bool $resume=false):array {
        $token=$body['tracking']??'';
        if (!is_string($token)||!preg_match('/^([a-f0-9]{24})\.([a-f0-9]{64})$/D',$token,$m)) throw new HttpError(403,'Invalid order access.');
        $o=$this->store->get('websiteorders',$m[1]);
        if (($o['channel']??'')!=='web-prepaid'||($o['trackingExpires']??0)<=time()||(!hash_equals($o['trackingHash']??'',hash('sha256',$m[2])) && !in_array(hash('sha256',$m[2]),$o['previousTracking']??[],true)))
            throw new HttpError(403,'Invalid order access.');
        return $this->present($o,$receipt,$resume);
    }
    public function present(array $o,bool $receipt=false,bool $resume=false):array {
        if ($resume) {
            $this->guard();
            if ($o['orderStatus']!=='Pending'||isset($o['capture'])||empty($o['gatewayOrder'])||$this->orders->expired($o))
                throw new HttpError(409,'This payment cannot be resumed.');
            $this->checkout->verifyReservation($o);
            return success(['keyId'=>$this->gateway->credentials()['keyId'],'amount'=>$o['quote']['totalPaise'],'orderId'=>$o['gatewayOrder']]);
        }
        $view=only($o,['refundStatus','refundedPaise','orderStatus','paymentStatus','serviceDate','items'])+only($o['quote'],['meal','from','by','totalPaise','feePaise','areaName','subtotalPaise','promotion']);
        if ($o['orderStatus']==='Pending'&&$this->orders->expired($o)) $view['orderStatus']='Reservation expired';
        unset($view['promotion']['lots']);
        $view['paidAt']=$o['capture']['at']??null;
        $view['timeline']=[];
        foreach ($o['history']??[] as $event) if(isset($event['status'],$event['at']))
            $view['timeline'][]=['status'=>$event['status'],'at'=>$event['at']];
        $view['canResume']=false;
        if (!$receipt) {
            if ($view['orderStatus']==='Pending'&&!isset($o['capture'])&&!empty($o['gatewayOrder'])) {
                try {
                    $this->guard();
                    $this->checkout->verifyReservation($o);
                    $view['canResume']=true;
                } catch (HttpError) {}
            }
            return success($view);
        }
        if (empty($o['capture']['id'])||$o['paymentStatus']!=='Paid') throw new HttpError(409,'Verified payment required.');
        $view['paidAt']=$o['capture']['at'];
        $view['customerName']=$o['customerName']??'';
        $view['mobileNumber']=$o['mobileNumber']??'';
        $view+=$this->design()[1]['data'];
        $view['method']=$o['capture']['method']??'Razorpay';
        $view['paymentReference']=$o['capture']['id'];
        $view['areaName']=$o['quote']['areaName'];
        $id=$o['_id'];
        $saved=$this->store->get('websitereceipts',$id);
        if (!$saved) {
            $bytes=(new PdfRenderer())->run(['type'=>'website-receipt','data'=>$view]);
            $saved=$this->store->transaction(function()use($id,$bytes){
                $this->store->prepareCollections(['websitereceipts']);
                return $this->store->get('websitereceipts',$id)??$this->store->put('websitereceipts',
                    ['_id'=>$id,'content'=>base64_encode($bytes),'sha256'=>hash('sha256',$bytes)],true);
            });
        }
        $bytes=base64_decode($saved['content'],true);
        if (!$bytes||!hash_equals($saved['sha256'],hash('sha256',$bytes))) throw new HttpError(503,'Receipt verification failed.');
        return [200,new PdfResponse($bytes,'OM-Web-'.$id.'.pdf')];
    }
}
