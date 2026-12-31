<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/security.php';require_once __DIR__.'/store.php';
final class OutboxWorker {
    public function __construct(private readonly Store $store,private readonly array $settings,private readonly \Closure $send,private readonly ?\Closure $employeeReady=null){}
    // Only exact event keys approved for sending may be passed. No catch-all queue drain.
    public function runApproved(array $eventKeys):array {
        if(empty($this->settings['migration']['workersEnabled'])||empty($this->settings['migration']['externalMessagesEnabled']))throw new HttpError(503,'External messages and workers are disabled.');
        if(!$eventKeys||count($eventKeys)>100)throw new \InvalidArgumentException('Provide the exact approved notification event keys');
        $outcomes=[];$employeeTemplateStatuses=[];
        foreach(array_unique($eventKeys)as $key){
            if(!is_string($key)||strlen($key)>191||!preg_match('/^[A-Za-z0-9:._-]+$/D',$key))throw new \InvalidArgumentException('Invalid event key');
            $event=$this->store->transaction(fn()=>$this->store->claimOutbox($key));
            if(!$event){$outcomes[$key]='not-claimed';continue;}
            $payload=$event['payload'];
            if(($payload['kind']??null)==='pg-notification'){
                require_once __DIR__.'/pg.php';$pg=new Pg($this->store,$this->settings);
                try{
                    $prepared=$pg->prepare($payload);
                    if(!$prepared){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Cancelled: fee paid, student inactive, messages OFF or phone changed']));$outcomes[$key]='cancelled';continue;}
                    if($pg->templateStatus($payload['notificationType'])!=='APPROVED'){$this->store->transaction(fn()=>$this->store->deferPgOutbox($event));$outcomes[$key]='waiting_template';continue;}
                    $payload=$prepared;
                }catch(\Throwable){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'PG notification could not be prepared']));$outcomes[$key]='failed';continue;}
            }
            if(($payload['kind']??null)==='employee-notification'){
                require_once __DIR__.'/employee-notifications.php';$notifier=new EmployeeNotifications($this->store);
                if(!$notifier->enabled($payload['notificationType'])){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','employeeStatus'=>'cancelled','error'=>'Cancelled: employee messages were turned OFF before sending.']));$outcomes[$key]='cancelled';continue;}
                try{$template=$payload['templateId'];$ready=$employeeTemplateStatuses[$template]??=($this->employeeReady?($this->employeeReady)($payload):(new WhatsAppTransport($this->settings))->employeeTemplateStatus($payload));}
                catch(\Throwable){$ready='UNKNOWN';}
                if($ready!=='APPROVED'){$this->store->transaction(fn()=>$this->store->deferEmployeeOutbox($event,'Waiting for Meta template approval / availability: '.(in_array($ready,['PENDING','REJECTED','PAUSED','DISABLED'],true)?$ready:'UNKNOWN')));$outcomes[$key]='waiting_template';continue;}
                try{$payload=$notifier->prepare($payload);}
                catch(\Throwable){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Employee message or salary PDF could not be prepared; no message was sent.']));$outcomes[$key]='failed';continue;}
                if(!$notifier->enabled($payload['notificationType'])){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','employeeStatus'=>'cancelled','error'=>'Cancelled: employee messages were turned OFF before sending.']));$outcomes[$key]='cancelled';continue;}
            }

            if(($payload['kind']??null)==='review-thank-you'){
                require_once __DIR__.'/review-invitations.php';$reviews=new ReviewInvitations($this->store,$this->settings);
                if(!$reviews->eligibleThanks($payload)){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Review approval or recipient changed. No thank-you sent.']));$outcomes[$key]='cancelled';continue;}
                if($reviews->status(true)!=='APPROVED'){$this->store->transaction(fn()=>$this->store->deferReviewOutbox($event));$outcomes[$key]='waiting_template';continue;}
            }
            if(($payload['kind']??null)==='review-invitation'){
                require_once __DIR__.'/review-invitations.php';$reviews=new ReviewInvitations($this->store,$this->settings);
                if(!$reviews->eligible($payload)||$reviews->status()!=='APPROVED'){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Review received, recipient changed, or review template unavailable. No invitation sent.']));$outcomes[$key]='cancelled';continue;}
            }
            if(($payload['kind']??null)==='receipt-auto'){
                try{require_once __DIR__.'/catalog.php';require_once __DIR__.'/document-notifications.php';$payload=(new DocumentNotifications($this->store,new Documents($this->store)))->prepareAutomaticReceipt($payload['documentId'],$payload['approvedRecipient']??null,!empty($payload['pilotBillReceipt']));}
                catch(\Throwable){$this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Receipt PDF could not be prepared; no message was sent.']));$outcomes[$key]='failed';continue;}
            }
            if (($payload['kind']??null)==='wallet-failure') {
                require_once __DIR__.'/router.php';
                $notice = new WalletFailureNotices($this->store,$this->settings);
                $wallet = new Wallet($this->store);
                $provider = new RazorpayWallet($this->store,$wallet,new WalletTopUps($this->store,$wallet,$this->settings),$this->settings);
                try {
                    $approved = (new WhatsAppTransport($this->settings))->walletFailureTemplateApproved();
                    if (!$approved) {
                        $this->store->transaction(fn()=>$this->store->deferWalletFailureOutbox($event,'Waiting for approved Meta Utility template.'));
                        $outcomes[$key]='waiting_template';
                        continue;
                    }
                    $prepared = $notice->prepare($payload,$provider);
                } catch (\Throwable) {
                    $this->store->transaction(fn()=>$this->store->deferWalletFailureOutbox($event,'Provider state could not be rechecked.'));
                    $outcomes[$key]='waiting_provider';
                    continue;
                }
                if (!$prepared) {
                    $this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Cancelled: wallet payment or recipient is no longer eligible.']));
                    $outcomes[$key]='cancelled';
                    continue;
                }
                $payload=$prepared;
            }
            // Claim commits BEFORE HTTP. A crash or ambiguous provider response must never auto-resend.
            try{
                $eligible=true;
                if (($payload['documentType']??'')==='bill') {
                    require_once __DIR__.'/router.php';
                    $bill=$this->store->get('bills',$payload['documentId']);
                    $reason='Skipped: invoice balance or recipient changed.';
                    try {
                        $amount=$bill?(new BillDues($this->store))->check($bill,$payload['to']):0;
                        $eligible=$amount>0 && $amount===($payload['expectedDue']??$payload['payOnlineAmountPaise']??null)
                            && ($bill['whatsappDelivery']['eventKey']??null)===$key;
                    } catch (HttpError $e) {
                        $eligible=false;
                        if (in_array($e->getMessage(),[BillDues::SETTLED,BillDues::REVIEW],true)) $reason=$e->getMessage();
                    }
                    if (!$eligible) {
                        $this->store->transaction(function()use($event,$bill,$reason) {
                            $this->store->finishOutbox($event,['status'=>'failed','error'=>$reason]);
                            if ($bill) BillDues::recordSkip($this->store,$bill,$reason,'before sending');
                        });
                        $outcomes[$key]='cancelled';
                        continue;
                    }
                }
                if (($payload['kind']??null)==='website-otp') {
                    require_once __DIR__.'/router.php';
                    $challenge=$this->store->get('websitechallenges',$payload['documentId']);
                    $eligible=($challenge['nonce']??null)===$payload['nonce'] && $challenge['expires']>time()
                        && !isset($challenge['usedAt']) && $challenge['phone']===$payload['to']
                        && (new WebsiteCheckout($this->store))->settings(false)[1]['data']['enabled'];
                }
                if (($payload['kind']??null)==='website-action-reply') {
                    require_once __DIR__.'/website-fulfillment.php';
                    $eligible=(new WebsiteFulfillment($this->store,$this->settings))->replyEligible($payload);
                }
                if (($payload['kind']??null)==='website-order') {
                    require_once __DIR__.'/website-fulfillment.php';
                    $eligible=(new WebsiteFulfillment($this->store,$this->settings))->eligible($payload);
                }
                if (($payload['kind']??null)==='announcement') {
                    $row=$this->store->get('announcementdeliveries',$payload['documentId']);
                    if (isset($payload['campaignDigest']) && (empty($row['marketingCampaign']) ||
                        empty($row['announcementBatch']) || ($row['status']??'')!=='pending' ||
                        ($row['templateName']??'')!==$payload['templateName'] ||
                        ($row['customerIds']??[])!==[$row['customer']??null])) {
                        $eligible=false;
                    } elseif (isset($row['announcementBatch'])) {
                        require_once __DIR__.'/router.php';
                        $eligible=false;
                        foreach ($row['customerIds'] as $id) {
                            if (($row['audience']??'')==='pending') {
                                $balance=(new BillDues($this->store))->open()[$id]??[];
                                if (!empty($balance['review']) || ($balance['paise']??0)!==$row['expectedReminderPaise']
                                    || count($this->store->find('tiffins',fn($p)=>WalletTopUps::phone($p['phone']??'')===$payload['to']))!==1) break;
                            }
                            $person=$this->store->get('tiffins',$id);
                            if (!$person||WalletTopUps::phone((string)($person['phone']??''))!==$payload['to']) continue;
                            if (!empty($person['whatsappOptOut'])||($person['whatsappConsent']??true)===false) {
                                $eligible=false;
                                break;
                            }
                            if (!empty($row['marketingCampaign']) && (($person['marketingConsent']??false)!==true ||
                                ($person['whatsappConsent']??false)!==true || ($person['status']??'')!=='Active' ||
                                ($person['customerName']??'')!==$row['customerName'] ||
                                count($this->store->find('tiffins',fn($p)=>WalletTopUps::phone($p['phone']??'')===$payload['to']))!==1)) break;
                            if (Announcements::matches($row['audience'],$person,$row['serviceAudience']??false)) $eligible=true;
                        }
                    }
                }
                if(in_array($payload['kind']??null,['modification-admin','modification-approved','modification-rejected'],true)){
                    require_once __DIR__.'/modifications.php';
                    $eligible=(new Modifications($this->store,$this->settings))->eligibleNotification($payload);
                }
                if (($payload['templateName'] ?? null) === 'om_tiffin_bill_pay_online') {
                    require_once __DIR__.'/razorpay-bills.php';
                    require_once __DIR__.'/wallet.php';
                    $bill = $this->store->get('bills', $payload['documentId']);
                    $person = $bill ? $this->store->get('tiffins', $bill['customer']) : null;
                    if (!RazorpayBills::notificationModeEnabled($this->store, $this->settings)
                        || !$bill || !empty($bill['carriedForward']) || in_array($bill['status'] ?? '', ['Cancelled', 'Paid'], true)
                        || Wallet::paise($bill['pendingAmount'] ?? 0) !== $payload['payOnlineAmountPaise']
                        || ($person['phone'] ?? null) !== $payload['to'] || $payload['payOnlineExpiry'] <= time()) {
                        $this->store->transaction(fn()=>$this->store->finishOutbox($event,['status'=>'failed','error'=>'Bill payment link changed before delivery.']));
                        $outcomes[$key]='cancelled';continue;
                    }
                }
                if(($payload['documentType']??null)==='receipt'){
                    $collection=empty($payload['pilotBillReceipt'])?'payments':RazorpayPilotBill::RECEIPTS;
                    $receiptPayment=$this->store->get($collection,(string)($payload['documentId']??''));
                    if($receiptPayment&&($receiptPayment['status']??'Success')!=='Success')throw new \RuntimeException('Payment is no longer approved');
                }
                if(($payload['kind']??null)==='walk-in-receipt'){
                    require_once __DIR__.'/document-notifications.php';
                    $walkIn=$this->store->get('walkincustomers',$payload['customerId']);
                    $payment=$walkIn['payment']??null;
                    if(isset($payload['paymentKey'])){
                        $payment=null;
                        foreach($walkIn['payments']??[] as $item)if($item['requestId']===$payload['paymentKey']){$payment=$item;break;}
                    }
                    if(isset($payload['receiptNo'])){
                        require_once __DIR__.'/walk-ins.php';
                        $payment=WalkIns::receipt($walkIn??[],(string)$payload['receiptNo']);
                    }
                    $eligible=$payment&&$walkIn['phone']===$payload['to'];
                    if($eligible&&!empty($payload['textOnly'])){
                        $values=[$walkIn['customerName'],number_format($payment['amount'],2,'.',''),$payment['paymentMethod']];
                        $payload=array_replace($payload,['kind'=>'template','templateName'=>'om_tiffin_walk_in_payment_confirmation','languageCode'=>'en_GB',
                            'components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>$v],$values)]]]);
                    }elseif($eligible){
                        $documents=new Documents($this->store);
                        $design=$documents->settings()[1]['data']['walk-in'];
                        $design['showQr']=false;
                        $pdf=(new PdfRenderer())->run(['type'=>'walk-in','data'=>$payment,'customer'=>$walkIn,'design'=>$design]);
                        $date=(new \DateTimeImmutable($payment['paymentDate']))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d/m/Y');
                        $values=[$walkIn['customerName'],$payment['receiptNo'],number_format($payment['amount'],2,'.',''),$payment['paymentMethod'],$date];
                        $payload=array_replace($payload,['kind'=>'document-template','templateName'=>'om_tiffin_walk_in_payment_receipt','languageCode'=>'en',
                            'attachment'=>(new DocumentNotifications($this->store,$documents))->storePdf($pdf),'filename'=>'Walk-in-Payment-Receipt.pdf',
                            'components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>$v],$values)]]]);
                    }
                }
                if(($payload['kind']??null)==='wallet-credit'){
                    require_once __DIR__.'/wallet-topups.php';
                    $row=$this->store->get('wallettopups',$payload['requestId']);
                    $phone=$row?WalletTopUps::phone($this->store->get('tiffins',$row['customer'])['phone']??''):'';
                    $eligible=$row&&$row['status']==='approved'&&$phone===$payload['to'];
                }
                if(($payload['kind']??null)==='wallet-qr'){
                    require_once __DIR__.'/wallet-topups.php';
                    require_once __DIR__.'/document-notifications.php';
                    require_once __DIR__.'/documents.php';
                    $row=$this->store->get('wallettopups',$payload['requestId']);
                    $phone=$row?WalletTopUps::phone($this->store->get('tiffins',$row['customer'])['phone']??''):'';
                    $eligible=$row&&$row['status']==='pending'&&$phone===$payload['to']
                        &&($this->settings['WALLET_QR_TEMPLATE']??null)===$payload['templateName'];
                    if($eligible){
                        if(!(new WhatsAppTransport($this->settings))->walletTemplateApproved($payload['templateName'])){
                            $result=['status'=>'failed','error'=>'Wallet QR Utility template is not approved or available.'];
                            $this->store->transaction(fn()=>$this->store->finishOutbox($event,$result));
                            $outcomes[$key]='failed';
                            continue;
                        }
                        $payload['imageBytes']=(new PdfRenderer())->run(['type'=>'wallet-qr','uri'=>$row['upiUri']],false);
                        $payload['components']=[['type'=>'body','parameters'=>[
                            ['type'=>'text','text'=>$row['name']?:'Customer'],
                            ['type'=>'text','text'=>$row['userId']?:'Customer account'],
                            ['type'=>'text','text'=>number_format($row['amountPaise']/100,2,'.','')],
                            ['type'=>'text','text'=>$row['_id']],
                        ]]];
                    }
                }
                if(in_array($payload['kind']??null,['customer-otp','employee-otp'],true)){$otp=$this->store->get($payload['kind']==='employee-otp'?'employeeotps':'customerotps',$payload['otpId']);$eligible=$otp&&empty($otp['usedAt'])&&!empty($otp['expiresAt'])&&(float)(new \DateTimeImmutable($otp['expiresAt']))->format('U.u')>microtime(true);}
                if(($payload['kind']??null)==='login-id'){
                    $customer=$this->store->get('tiffins',$payload['customerId']);$account=$this->store->get('customeraccounts',$payload['accountId']);
                    $eligible=$customer&&$account&&!empty($account['loginEnabled'])&&($account['customer']??null)===$customer['_id']&&($account['userId']??null)===$payload['userId']&&preg_replace('/\D/','',$customer['phone']??'')===preg_replace('/\D/','',$payload['to']??'');
                    if($eligible&&!empty($payload['pendingLoginOnly']))$eligible=empty($account['lastLoginAt'])&&empty($account['firstLoginAt'])&&$this->store->first('customerfirstloginlogs',fn($log)=>($log['customerAccount']??null)===$payload['accountId']||($log['customer']??null)===$payload['customerId'])===null;
                }
                if (($payload['kind']??'')==='inbox-reply') {
                    require_once __DIR__.'/router.php';
                    $eligible=(new Inbox($this->store))->eligible($payload);
                }
                if (isset($payload['specialDelivery'])) {
                    require_once __DIR__.'/router.php';
                    $eligible=(new SpecialOrders($this->store))->stillEligible($payload);
                }
                $notification=$eligible?($this->send)($payload):['status'=>'failed','error'=>'Notification target expired, was removed, or changed before delivery.'];
            }
            catch(\Throwable){$notification=['status'=>'unknown','error'=>'Provider acknowledgement could not be confirmed. Check provider logs before any resend.'];}
            if(in_array($payload['kind']??null,['modification-admin','modification-approved','modification-rejected','announcement','website-order','website-action-reply'],true)
                && ($notification['status']??null)==='failed' && ($notification['httpStatus']??null)===429
                && $this->store->transaction(fn()=>$this->store->deferModificationOutbox($event))){
                $outcomes[$key]='retry_pending';
                continue;
            }
            if(!in_array($notification['status']??null,['accepted','failed','unknown'],true))$notification=['status'=>'unknown','error'=>'Provider acknowledgement missing. Check provider logs before resending.'];
            $this->store->transaction(fn()=>$this->store->finishOutbox($event,$notification));
            $outcomes[$key]=$notification['status'];
        }
        return $outcomes;
    }
}
final class WhatsAppTransport {
    public function __construct(private readonly array $settings){}
    public function employeeTemplateStatus(array $payload):string {
        require_once __DIR__.'/employee-notifications.php';$expected=EmployeeNotifications::TEMPLATES[$payload['notificationType']??'']??null;
        if(!$expected||($payload['templateId']??'')!==$expected['id']||($payload['templateName']??'')!==$expected['name'])return 'UNKNOWN';
        $token=$this->settings['WHATSAPP_ACCESS_TOKEN']??'';$version=$this->settings['WHATSAPP_API_VERSION']??'v26.0';if(!$token||!preg_match('/^v\d+\.\d+$/D',$version)||!function_exists('curl_init'))return 'UNKNOWN';
        $h=curl_init('https://graph.facebook.com/'.$version.'/'.$expected['id'].'?fields=name,language,status');curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token]]);$raw=curl_exec($h);$status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);$data=is_string($raw)?json_decode($raw,true):null;
        if($status!==200||($data['name']??'')!==$expected['name']||($data['language']??'')!=='en_GB')return 'UNKNOWN';return in_array($data['status']??'',['APPROVED','PENDING','REJECTED','PAUSED','DISABLED'],true)?$data['status']:'UNKNOWN';
    }
    public function walletTemplateApproved(string $name):bool {
        return $this->utilityTemplateApproved($name,$this->settings['WALLET_QR_TEMPLATE_ID']??'');
    }
    public function walletFailureTemplateApproved():bool {
        $config = $this->settings['walletFailureNotifications'] ?? [];
        $digest = $config['approvedBodySha256'] ?? null;
        if (($config['templateId'] ?? null) !== WalletFailureNotices::TEMPLATE_ID
            || !WalletFailureNotices::validBodyDigest($digest)) return false;
        $template = $this->templateDefinition(WalletFailureNotices::TEMPLATE_ID, 'id,name,language,status,category,parameter_format,components');
        return $template !== null && WalletFailureNotices::matchesApprovedTemplate($template, $digest);
    }
    private function utilityTemplateApproved(string $name,mixed $id):bool {
        $data = $this->templateDefinition($id, 'name,language,status,category');
        return ($data['name']??null)===$name&&($data['language']??null)==='en_GB'
            &&($data['category']??null)==='UTILITY'&&($data['status']??null)==='APPROVED';
    }
    public function campaignTemplates():array {
        $account=$this->settings['WHATSAPP_BUSINESS_ACCOUNT_ID']??'1377779504456450';
        $result=$this->templateDefinition($account,'name,status,category,language,parameter_format,components','/message_templates','&limit=100');
        if (!is_array($result['data']??null)) throw new HttpError(503,'Template approval could not be verified.');
        return success(['templates'=>Announcements::campaignOptions($result['data']),'limited'=>!empty($result['paging']['next'])]);
    }
    public function announcementDefinition(string $name):array {
        if (!preg_match('/^om_tiffin_[a-z_]+$/D',$name) && !isset(SpecialOrders::MANUAL_BODIES[$name])) return [];
        $account=$this->settings['WHATSAPP_BUSINESS_ACCOUNT_ID']??'1377779504456450';
        $result=$this->templateDefinition($account,'id,name,status,category,language,components','/message_templates','&name='.$name);
        foreach ($result['data']??[] as $row) if (($row['name']??null)===$name && ($row['language']??null)==='en_GB') return $row;
        return [];
    }
    public function recoveryDefinition(string $name):?array {
        $account=$this->settings['WHATSAPP_BUSINESS_ACCOUNT_ID']??'1377779504456450';
        if((string)$account!=='1377779504456450')return null;
        return $this->templateDefinition($account,'id,name,language,status,category,parameter_format,components',
            '/message_templates','&name='.rawurlencode($name));
    }
    /** Read-only message counts, with Meta's approximate cost when asked. */
    public function pricingVolumes(int $start,int $end,bool $cost=false): ?array {
        return $this->templateDefinition($this->settings['WHATSAPP_BUSINESS_ACCOUNT_ID']??'1377779504456450',rawurlencode("pricing_analytics.start($start).end($end).granularity(HALF_HOUR).metric_types(".($cost?'VOLUME,COST':'VOLUME').").dimensions(PRICING_CATEGORY,PRICING_TYPE)"),timeout:20);
    }
    /** Read-only account, template list and template analytics. Nothing else can be reached from here. */
    public function metaRead(string $path,array $query): ?array {
        if (!in_array($path,['','/message_templates','/template_analytics'],true)) return null;
        $fields=rawurlencode((string)($query['fields']??''));unset($query['fields']);
        return $this->templateDefinition($this->settings['WHATSAPP_BUSINESS_ACCOUNT_ID']??'1377779504456450',$fields,$path,$query?'&'.http_build_query($query):'',20);
    }
    private function templateDefinition(mixed $id, string $fields,string $path='',string $filter='',int $timeout=5): ?array {
        $token=$this->settings['WHATSAPP_ACCESS_TOKEN']??'';
        $version=$this->settings['WHATSAPP_API_VERSION']??'v26.0';
        if(!$token||!ctype_digit((string)$id)||!preg_match('/^v\d+\.\d+$/D',$version)||!function_exists('curl_init'))return null;
        $handle=curl_init('https://graph.facebook.com/'.$version.'/'.$id.$path.'?fields='.$fields.$filter);
        curl_setopt_array($handle,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>$timeout,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token]]);
        $raw=curl_exec($handle);
        $http=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $data=is_string($raw)?json_decode($raw,true):null;
        return $http===200&&is_array($data) ? $data : null;
    }
    public function template(array $payload):array {
        $token=$this->settings['WHATSAPP_ACCESS_TOKEN']??'';$phoneId=$this->settings['WHATSAPP_PHONE_NUMBER_ID']??'';$version=$this->settings['WHATSAPP_API_VERSION']??'v26.0';
        if(!$token||!preg_match('/^\d+$/D',$phoneId)||!preg_match('/^v\d+\.\d+$/D',$version))throw new \RuntimeException('WhatsApp configuration unavailable');
        $phone=preg_replace('/\D/','',(string)($payload['to']??''));if(strlen($phone)===10)$phone='91'.$phone;
        if(strlen($phone)<11||strlen($phone)>15)throw new \InvalidArgumentException('Invalid notification recipient');
        $campaign=isset($payload['campaignDigest']);
        if ($campaign) {
            $current=Announcements::campaignOptions([$this->announcementDefinition($payload['templateName'])])[0]??null;
            if (!$current || $current['header']!==($payload['campaignMedia']??'TEXT') ||
                !hash_equals($payload['campaignDigest'],Announcements::templateDigest($current)))
                return ['status'=>'failed','error'=>'Marketing approval or template changed. Review before creating another campaign.'];
        }
        if(($payload['kind']??null)==='document-template'||($campaign && isset($payload['campaignMedia']))){
            $format=strtolower($payload['campaignMedia']??'DOCUMENT');
            $mime=$payload['mediaMime']??'application/pdf';
            $name=$payload['templateName']??'';
            if (str_starts_with($name,'om_manual_')) {
                try {
                    if (empty($payload['specialDelivery']) || ($payload['languageCode']??'')!=='en_GB' ||
                        count($payload['components'][0]['parameters']??[])!==7) throw new \RuntimeException();
                    SpecialOrders::verifyTemplate($this->announcementDefinition($name),$name,7,true);
                } catch (\Throwable) {
                    return ['status'=>'failed','error'=>'Unable to verify approved payment template before PDF upload.'];
                }
            }
            $base=realpath(getenv('OMTIFFIN_UPLOADS')?:'/home1/maapn1f6/omtiffin-private/private/uploads');$file=realpath($payload['attachment']['path']??'');
            if(!$base||!$file||dirname($file)!==$base||filesize($file)>10*1024*1024||!hash_equals($payload['attachment']['sha256']??'',hash_file('sha256',$file)))throw new \RuntimeException('Private document integrity check failed');
            $upload=curl_init('https://graph.facebook.com/'.$version.'/'.$phoneId.'/media');
            curl_setopt_array($upload,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>60,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],CURLOPT_POSTFIELDS=>['messaging_product'=>'whatsapp','type'=>$mime,'file'=>new \CURLFile($file,$mime,$payload['filename'])]]);
            $raw=curl_exec($upload);$http=(int)curl_getinfo($upload,CURLINFO_RESPONSE_CODE);$failed=curl_errno($upload)!==0;curl_close($upload);$uploaded=is_string($raw)?json_decode($raw,true):null;
            if($failed)return ['status'=>'unknown','error'=>'Media upload acknowledgement uncertain; check provider logs before resending.'];
            if($http<200||$http>=300||empty($uploaded['id']))return ['status'=>'failed','error'=>'WhatsApp Media upload failed.'];
            $media=['id'=>$uploaded['id']];
            if ($format==='document') $media['filename']=$payload['filename'];
            array_unshift($payload['components'],['type'=>'header','parameters'=>[['type'=>$format,$format=>$media]]]);
        }
        if(($payload['kind']??null)==='wallet-qr'){
            $bytes=$payload['imageBytes']??'';
            if(!str_starts_with($bytes,"\x89PNG\r\n\x1a\n")||strlen($bytes)>5*1024*1024)throw new \RuntimeException('Invalid QR image');
            $image=tmpfile();
            if(!$image)throw new \RuntimeException('QR image temporary storage unavailable');
            try {
                if(fwrite($image,$bytes)!==strlen($bytes))throw new \RuntimeException('Could not store QR image');
                $upload=curl_init('https://graph.facebook.com/'.$version.'/'.$phoneId.'/media');
                curl_setopt_array($upload,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],CURLOPT_POSTFIELDS=>['messaging_product'=>'whatsapp','type'=>'image/png','file'=>new \CURLFile(stream_get_meta_data($image)['uri'],'image/png','Wallet-top-up-QR.png')]]);
                $raw=curl_exec($upload);
                $http=curl_getinfo($upload,CURLINFO_RESPONSE_CODE);
                curl_close($upload);
                $media=is_string($raw)?json_decode($raw,true):null;
                if($http<200||$http>=300||empty($media['id']))return ['status'=>'failed','error'=>'Wallet QR image upload failed.'];
                array_unshift($payload['components'],['type'=>'header','parameters'=>[['type'=>'image','image'=>['id'=>$media['id']]]]]);
            } finally {fclose($image);}
        }
        $body=in_array($payload['kind']??null,['text','website-action-reply'],true) || (($payload['kind']??null)==='inbox-reply' && empty($payload['templateName']))
            ?['messaging_product'=>'whatsapp','to'=>$phone,'type'=>'text','text'=>['preview_url'=>false,'body'=>$payload['message']]]
            :['messaging_product'=>'whatsapp','to'=>$phone,'type'=>'template','template'=>['name'=>$payload['templateName'],'language'=>['code'=>$payload['languageCode']],'components'=>$payload['components']]];
        $handle=curl_init('https://graph.facebook.com/'.$version.'/'.$phoneId.'/messages');
        curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR)]);
        $raw=curl_exec($handle);$http=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);$failed=curl_errno($handle)!==0;curl_close($handle);
        if($failed||$raw===false)return ['status'=>'unknown','error'=>'WhatsApp response could not be confirmed. Check provider logs.'];
        $response=json_decode($raw,true);$id=$response['messages'][0]['id']??null;
        if($http>=200&&$http<300&&is_string($id)&&$id!=='')return ['status'=>'accepted','messageId'=>$id];
        return ['status'=>isset($response['error'])?'failed':'unknown','error'=>'WhatsApp notification could not be confirmed. Check provider logs.',
            'providerCode'=>is_int($response['error']['code']??null)?$response['error']['code']:null,'httpStatus'=>$http];
    }
}
