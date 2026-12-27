<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/read-models.php';
require_once __DIR__.'/announcement-parts.php';
final class Announcements {
    private const REQUIRED = [
        'service'=>['message'], 'festival'=>['festivalName'], 'holiday'=>['holidayDate','reason','resumeDate'],
        'delay'=>['delayReason','expectedTime'], 'menu'=>['breakfast','lunch','dinner'], 'custom'=>['title','message'],
    ];
    public function __construct(private readonly Store $store, private readonly string $secret = '',private readonly ?\Closure $lookup=null){}
    public function template(string $type,array $customer,array $data):array {
        $name=$customer['customerName']??$customer['name']??'Customer';
        [$template,$variables]=match($type){
            'holiday'=>['om_tiffin_holiday_notice',[$name,$data['holidayDate']?:'Tomorrow',$data['reason']?:'a scheduled holiday',$data['resumeDate']?:'the next working day']],
            'festival'=>['om_tiffin_festival_wishes',[$name,$data['festivalName']?:'Festival']],
            'delay'=>['om_tiffin_delivery_delay',[$name,$data['delayReason']?:'an unexpected reason',$data['expectedTime']?:'later today']],
            'menu'=>['om_tiffin_todays_menu',[$name,$data['breakfast']?:'Not available',$data['lunch']?:'Not available',$data['dinner']?:'Not available']],
            'reminder'=>['om_tiffin_payment_reminder',[$name,number_format(($customer['paise']??0)/100,2,'.','')]],
            'service'=>['om_tiffin_service_update',[$name,trim(preg_replace('/ {5,}/',' ',preg_replace('/[\r\n\t]+/',' ',$data['message']))) ]],
            'custom'=>['om_tiffin_general_announcement',[$name,$data['message']]],
            default=>throw new HttpError(400,'Invalid announcement template type.')
        };
        return ['templateName'=>$template,'languageCode'=>'en_GB','components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>AnnouncementParts::parameter((string)$v)],$variables)]]];
    }
    private function enqueue(array $customer,array $template,string $title,string $message,array $audit=[]):array {
        $delivery=$this->store->put('announcementdeliveries',['customer'=>$customer['_id'],'customerName'=>$customer['customerName']??'Customer','phoneNumber'=>$customer['phone'],'templateName'=>$template['templateName'],'title'=>$title,'message'=>$message,'status'=>'pending','notificationArchived'=>false,'whatsappMessageId'=>'','failureReason'=>'',...$audit],true);
        $key='announcement:'.$delivery['_id'];$this->store->queue($key,[...$template,'kind'=>'announcement','documentId'=>$delivery['_id'],'to'=>$customer['phone']]);return ['customerId'=>$customer['_id'],'customerName'=>$customer['customerName']??'Customer','phone'=>$customer['phone'],'success'=>true,'status'=>'queued','eventKey'=>$key];
    }
    public static function matches(string $value,array $person,bool $service):bool {
        $active=($person['status']??'')==='Active';
        $meal=$person['mealType']??'';
        return match($value) {
            'all'=>true,'active'=>$active,
            'lunch'=>(!$service||$active)&&in_array($meal,['Lunch','Both'],true),
            'dinner'=>(!$service||$active)&&in_array($meal,['Dinner','Both'],true),
            'both'=>$service?($active&&in_array($meal,['Lunch','Dinner','Both'],true)):$meal==='Both',
            'custom','pending'=>$service,default=>false
        };
    }
    private function audience(mixed $value,array $request=[],bool $listing=false): array {
        $service=in_array($request['templateType']??'service',['service','reminder'],true);
        $manual=in_array($value,['custom','pending'],true);
        if ($manual && !$service) throw new HttpError(400,'Selection is only available for Service Update.');
        if ($value==='pending' && !$listing && ($request['templateType']??'')!=='reminder') throw new HttpError(409,'Service Update is not approved for customized payment requests.');
        $ids=$request['selectedIds']??[];
        if ($listing && is_string($ids)) $ids=$ids===''?[]:explode(',',$ids);
        if (!is_array($ids) || count($ids)>1000 || array_filter($ids,fn($id)=>!is_string($id))) throw new HttpError(400,'Invalid selection.');
        $selected=array_fill_keys($ids,true);
        $dues=$value==='pending'?(new BillDues($this->store))->open():[];
        $options=[];
        $phoneCounts=array_count_values(array_map(fn($p)=>WalletTopUps::phone($p['phone']??''),$this->store->all('tiffins')));
        if (!in_array($value, ['all','active','lunch','dinner','both','custom','pending'], true)) throw new HttpError(400, 'Choose a valid customer audience.');
        $customers = $this->store->all('tiffins');
        $userIds=$manual && $listing?array_column($this->store->all('customeraccounts'),'userId','customer'):[];
        $groups = [];
        $counts = ['totalCustomers'=>count($customers),'activeCustomers'=>0,'selectedCustomers'=>0,'validNumbers'=>0,
            'invalidNumbers'=>0,'optedOut'=>0,'duplicateNumbers'=>0,'eligibleRecipients'=>0,'selectedInactive'=>0];
        foreach ($customers as $customer) {
            $active = ($customer['status'] ?? null) === 'Active';
            $counts['activeCustomers'] += (int)$active;
            if (!self::matches($value,$customer,$service)) continue;
            if ($manual) {
                $id=$customer['_id'];
                $balance=$dues[$id]??[];
                if ($value==='pending' && (empty($balance['paise']) || !empty($balance['review']))) continue;
                if ($listing) $options[]=only($customer,['_id','customerName','phone','barcode','customerId','status'])+['userId'=>$userIds[$id]??'']+$balance;
                if (!isset($selected[$id])) continue;
            }
            $counts['selectedCustomers']++;
            $counts['selectedInactive'] += (int)!$active;
            $phone = WalletTopUps::phone((string)($customer['phone'] ?? ''));
            if (!preg_match('/^91[6-9][0-9]{9}$/D',$phone)) {
                $counts['invalidNumbers']++;
                continue;
            }
            $counts['validNumbers']++;
            if (($customer['whatsappOptOut'] ?? false) === true || ($customer['whatsappConsent'] ?? true) === false) {
                $counts['optedOut']++;
                continue;
            }
            if ($value==='pending' && ($phoneCounts[$phone]??0)!==1) continue;
            $groups[$phone][$customer['_id']] = only($customer,['_id','customerName','barcode'])+($value==='pending'?$balance:[]);
        }
        ksort($groups,SORT_STRING);
        foreach ($groups as &$group) ksort($group,SORT_STRING);
        unset($group);
        $counts['eligibleRecipients'] = count($groups);
        $counts['duplicateNumbers'] = $counts['validNumbers'] - $counts['optedOut'] - count($groups);
        if ($manual && $listing) $counts['options']=$options;
        return [$counts,$groups];
    }

    // Preview only. Never infer marketing permission from a valid service number.
    public function campaignAudience(array $request,bool $internal=false):array {
        $group=$request['audience']??'';
        $ids=$request['selectedIds']??[];
        if (!in_array($group,['active','all','lunch','dinner','both','custom'],true) ||
            !is_array($ids) || count($ids)>1000 || array_filter($ids,fn($v)=>!is_string($v)))
            throw new HttpError(400,'Invalid audience.');
        $selected=array_fill_keys($ids,true);
        $people=$this->store->all('tiffins');
        $frequency=array_count_values(array_map(fn($p)=>WalletTopUps::phone($p['phone']??''),$people));
        $groups=$options=$recipients=[];
        foreach ($people as $person) {
            $phone=WalletTopUps::phone($person['phone']??'');
            if (($person['status']??'')!=='Active'||($person['marketingConsent']??false)!==true
                || ($person['whatsappConsent']??false)!==true || ($person['whatsappOptOut']??false)!==false
                || !preg_match('/^91[6-9][0-9]{9}$/D',$phone) || $frequency[$phone]!==1
                || !self::matches($group,$person,true)) continue;
            $id=$person['_id'];
            $item=['id'=>$id,'name'=>$person['customerName']??'','ending'=>substr($phone,-4)];
            if ($group==='custom') {
                $options[]=$item;
                if (!isset($selected[$id])) continue;
            }
            $recipients[]=$item;
            $groups[$id]=$item+['phone'=>$phone];

        }
        if ($internal) {ksort($groups);return $groups;}
        return success(['count'=>count($recipients),'preview'=>array_slice($recipients,0,20),'options'=>array_slice($options,0,1000),'limited'=>count($options)>1000]);
    }
    public static function campaignOptions(array $rows):array {
        $result=[];
        foreach ($rows as $row) {
            if (($row['status']??'')!=='APPROVED'||($row['category']??'')!=='MARKETING'
                || ($row['parameter_format']??'POSITIONAL')!=='POSITIONAL'
                || !preg_match('/^[a-z0-9_]{1,512}$/D',$row['name']??'')
                || !preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?$/D',$row['language']??'')) continue;
            $header='TEXT';$body=$footer='';
            foreach ($row['components']??[] as $component) {
                $type=$component['type']??'';
                if ($type==='BODY' && !$body) $body=$component['text']??'';
                elseif ($type==='FOOTER' && !$footer) $footer=$component['text']??'';
                elseif ($type==='HEADER' && $header==='TEXT' && in_array($component['format']??'',['IMAGE','DOCUMENT','VIDEO'],true))
                    $header=$component['format'];
                else continue 2;
            }
            if (!$body||str_contains($footer,'{{')) continue;
            preg_match_all('/\{\{([1-9][0-9]?)\}\}/',$body,$matches);
            if (str_contains(str_replace($matches[0],'',$body),'{{') || ($matches[1] && array_map('intval',$matches[1])!==range(1,count($matches[1])))) continue;
            $result[]=only($row,['name','language','category'])+compact('header','body','footer')+['variables'=>count($matches[1])];
        }
        return $result;
    }
    private const MEDIA_HEADERS=[
        'om_tiffin_seasonal_poster'=>'IMAGE',
        'om_tiffin_seasonal_menu_pdf'=>'DOCUMENT',
        'om_tiffin_seasonal_video'=>'VIDEO'
    ];
    public static function mediaInfo(string $bytes,string $header):array {
        if ($bytes==='' || strlen($bytes)>5242880 || stripos($bytes,'<?php')!==false)
            throw new HttpError(400,'Choose a valid campaign file up to 5 MB.');
        if (!class_exists(\finfo::class)) throw new HttpError(503,'Media validation unavailable.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $extension=null;
        if ($header==='DOCUMENT' && $mime==='application/pdf' && str_starts_with($bytes,'%PDF-')
            && str_ends_with(rtrim($bytes),'%%EOF') && str_contains($bytes,'startxref')
            && !preg_match('~/(?:JS|JavaScript|OpenAction|AA|Launch|EmbeddedFile|RichMedia|XFA|Encrypt|ObjStm)\b|/[a-z]*#[0-9a-f]{2}~i',$bytes))
            $extension='pdf';
        if ($header==='IMAGE' && in_array($mime,['image/jpeg','image/png'],true)) {
            $size=@getimagesizefromstring($bytes);
            if ($size && $size['mime']===$mime && $size[0]*$size[1]<=24000000) {
                if ($mime==='image/png' && str_ends_with($bytes,"IEND\xae\x42\x60\x82")) $extension='png';
                if ($mime==='image/jpeg' && str_ends_with($bytes,"\xff\xd9")) $extension='jpg';
            }
        }
        if ($header==='VIDEO' && $mime==='video/mp4' && substr($bytes,4,4)==='ftyp' && str_contains($bytes,'avc1')
            && str_contains($bytes,'moov') && str_contains($bytes,'mdat') && str_contains($bytes,'vide')) $extension='mp4';
        if (!$extension) throw new HttpError(400,'Use a matching JPEG, PNG, plain PDF or H.264 MP4.');
        return compact('mime','extension')+['hash'=>hash('sha256',$bytes)];
    }
    public static function templateDigest(array $template):string {
        return hash('sha256',json_encode([$template['name'],$template['language'],$template['category'],
            $template['header'],$template['body'],$template['footer']],JSON_THROW_ON_ERROR));
    }
    public function campaign(array $request,string $actor,bool $send):array {
        $name=$request['template']??'';
        $allowed=['om_tiffin_general_announcement'=>2,'om_tiffin_custom_announcement'=>2,
            'om_tiffin_todays_menu'=>4,'om_tiffin_festival_wishes'=>2,'om_tiffin_holiday_notice'=>4];
        $allowed+=array_fill_keys(array_keys(self::MEDIA_HEADERS),2);
        if (!is_string($name)||!isset($allowed[$name])||!$this->lookup||isset($request['attachment']))
            throw new HttpError(400,'Choose a supported Marketing template.');
        $template=self::campaignOptions([($this->lookup)($name)])[0]??null;
        if (!$template||$template['name']!==$name||$template['header']!==(self::MEDIA_HEADERS[$name]??'TEXT')||$template['language']!=='en_GB'||$template['variables']!==$allowed[$name])
            throw new HttpError(409,'Template unavailable or changed.');
        $bytes=$media=null;
        if ($template['header']!=='TEXT') {
            $encoded=$request['media']??null;
            if (!is_string($encoded)||strlen($encoded)>6990508||($bytes=base64_decode($encoded,true))===false||base64_encode($bytes)!==$encoded)
                throw new HttpError(400,'Choose a valid media file.');
            $media=self::mediaInfo($bytes,$template['header']);
        } elseif (isset($request['media'])) throw new HttpError(400,'Text templates do not accept media.');
        $title=$request['name']??'';
        $values=$request['values']??null;
        if (!is_string($title)||!trim($title)||mb_strlen($title)>100||!is_array($values)||!array_is_list($values)||count($values)!==$allowed[$name]-1)
            throw new HttpError(400,'Check campaign fields.');
        foreach ($values as $v) if (!is_string($v)||!trim($v)||mb_strlen($v)>200||AnnouncementParts::parameter($v)!==$v||str_contains($v,'{{'))
            throw new HttpError(400,'Check the template variables.');
        $when=$request['when']??'';
        $due=null;
        if ($when!=='') {
            $time=is_string($when)?\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$when,new \DateTimeZone('Asia/Kolkata')):false;
            if (!$time||$time->format('Y-m-d\TH:i')!==$when||$time->getTimestamp()<=time()) throw new HttpError(400,'Choose a future time in IST.');
            $due=$time->getTimestamp();
        }
        $groups=$this->campaignAudience($request,true);
        if (!$groups||count($groups)>1000) throw new HttpError(409,'Select between 1 and 1,000 eligible customers.');
        $audience=$request['audience'];
        $draft=compact('template','title','values','due','media');
        $messages=[];
        foreach ($groups as $id=>$item) {
            $params=[AnnouncementParts::parameter($item['name']),...$values];
            $message=preg_replace_callback('/\{\{(\d+)\}\}/',fn($m)=>$params[(int)$m[1]-1],$template['body']);
            if (!$params[0]||mb_strlen($message)>1024) throw new HttpError(400,'Check recipient names and message length.');
            $messages[$id]=[$params,$message];
        }
        if (!$send) {
            $nonce=bin2hex(random_bytes(16));$expiry=time()+300;
            $signature=$this->previewSignature($nonce,$expiry,$actor,$audience,$draft,$groups);
            return success(['confirmation'=>"$nonce.$expiry.$signature",'message'=>reset($messages)[1],'footer'=>$template['footer'],
                'recipients'=>array_map(fn($p)=>only($p,['name','ending']),array_values($groups))]);
        }
        $token=$request['confirmation']??null;
        if (!is_string($token)||!preg_match('/^([a-f0-9]{32})\.(\d{10})\.([a-f0-9]{64})$/D',$token,$m)||($request['confirmed']??false)!==true)
            throw new HttpError(400,'Review and confirm the recipients first.');
        [, $nonce,$expiry,$signature]=$m;
        return $this->store->operation(hash('sha256','campaign:'.$actor.':'.$nonce),hash('sha256',serialize([$draft,$token,$audience,$groups])),
            function()use($request,$actor,$nonce,$expiry,$signature,$audience,$draft,$groups,$name,$title,$messages,$due,$bytes){
                if ($expiry<time()||($due!==null&&$due<=time())||$groups!==$this->campaignAudience($request,true)
                    ||!hash_equals($this->previewSignature($nonce,(int)$expiry,$actor,$audience,$draft,$groups),$signature))
                    throw new HttpError(409,'Preview expired or changed. Check recipients again.');
                $attachment=$bytes===null?null:(new DocumentNotifications($this->store,new Documents($this->store)))
                    ->storeCampaignMedia($bytes,$draft['template']['header']);
                foreach ($groups as $id=>$person) {
                    [$params,$message]=$messages[$id];
                    $template=['templateName'=>$name,'languageCode'=>'en_GB','components'=>[['type'=>'body',
                        'parameters'=>array_map(fn($text)=>['type'=>'text','text'=>$text],$params)]]];
                    $template['campaignDigest']=self::templateDigest($draft['template']);
                    if ($attachment) $template+=['attachment'=>$attachment,'campaignMedia'=>$draft['template']['header'],
                        'filename'=>'OM-Tiffin-Menu.'.$draft['media']['extension'],'mediaMime'=>$draft['media']['mime']];
                    if ($due!==null) $template['campaignDue']=$due;
                    $this->enqueue(['_id'=>$id,'phone'=>$person['phone'],'customerName'=>$person['name']],$template,$title,$message,[
                        'customerIds'=>[$id],'marketingCampaign'=>true,'serviceAudience'=>true,'announcementBatch'=>$nonce,'audience'=>$audience,
                        'eligibleRecipients'=>count($groups),'queuedAt'=>gmdate(DATE_ATOM),'initiatedBy'=>$actor,'scheduledAt'=>$due?gmdate(DATE_ATOM,$due):null,
                        'partNumber'=>1,'partCount'=>1,'partText'=>$message]);
                }
                return success(['queued'=>count($groups),'batch'=>$nonce]);
            });
    }
    public function audienceCounts(mixed $audience,array $query=[]): array {
        return success($this->audience($audience,$query,true)[0]);
    }

    private function draft(array $body): array {
        $type = $body['templateType'] ?? null;
        if ($type==='reminder' && ($body['audience']??'')==='pending' && empty($body['message']))
            return ['reminder',['title'=>'Payment Reminder','message'=>'Standard pending tiffin payment reminder']];
        if (!is_string($type) || !isset(self::REQUIRED[$type])) throw new HttpError(400, 'Choose an announcement type.');
        $data = [];
        foreach (['title','message','holidayDate','reason','resumeDate','festivalName','delayReason','expectedTime','breakfast','lunch','dinner'] as $field) {
            $value = $body[$field] ?? '';
            if (!is_string($value) || !preg_match('//u',$value)) throw new HttpError(400,'Announcement fields must contain valid Unicode text.');
            if ($field!=='message' && strlen($value)>1024) throw new HttpError(400,'Title and structured fields must each fit within 1,024 bytes.');
            $data[$field] = $value;
        }
        foreach (self::REQUIRED[$type] as $field) {
            if (trim($data[$field]) === '') throw new HttpError(400, 'Complete the required announcement fields.');
        }
        return [$type, $data];
    }

    private function previewSignature(string $nonce, int $expires, string $actor, string $audience, array $draft, array $groups): string {
        if (strlen($this->secret) < 32) throw new HttpError(503, 'Announcement confirmations are unavailable.');
        return hash_hmac('sha256', serialize(['announcement-preview-v1',$nonce,$expires,$actor,$audience,$draft,$groups]), $this->secret);
    }

    private function message(string $type,array $data): string {
        return $data['message'] !== '' ? $data['message'] : match ($type) {
            'holiday'=>'Holiday Notice: '.($data['holidayDate']?:'Tomorrow').'. '.($data['reason']?:'Scheduled holiday').'. Service will resume on '.($data['resumeDate']?:'the next working day').'.',
            'festival'=>($data['festivalName']?:'Festival').' wishes from OM Tiffin Service.',
            'delay'=>'Delivery Update: '.($data['delayReason']?:'There is a delay').($data['expectedTime']?' Expected delivery time: '.$data['expectedTime'].'.':'.'),
            'menu'=>"Today's Menu - Breakfast: ".($data['breakfast']?:'Not available').' | Lunch: '.($data['lunch']?:'Not available').' | Dinner: '.($data['dinner']?:'Not available'),
            default=>'Service update from OM Tiffin Service.',
        };
    }

    private function plan(array $draft,array $groups):array {
        [$type,$data]=$draft;
        $free=in_array($type,['service','custom'],true);
        $text=$free?trim($data['title']."\n\n".$data['message']):$this->message(...$draft);
        $template=$this->template($type,[],$data);
        $definition=$this->lookup?($this->lookup)($template['templateName']):[];
        if ($type==='service' && (($definition['category']??'')!=='UTILITY' || ($definition['id']??'')!=='4577724432500720'))
            throw new HttpError(503,'Service Update is unavailable or its approved category changed.');
        if ($type==='reminder') {
            SpecialOrders::verifyTemplate($definition,$template['templateName'],2,false);
            foreach ($definition['components'] as $part) if ($part['type']==='BODY') return [$part['text']];
        }
        $parts=AnnouncementParts::plan($template,$definition,$groups,$text,$free);
        if (count($groups)*count($parts)>5000 || strlen($text)*count($groups)>32*1024*1024) {
            throw new HttpError(413,'Delivery batch too large. Reduce the audience or message size before sending.');
        }
        return $parts;
    }

    public function preview(array $body, string $actor): array {
        $draft = $this->draft($body);
        $audience = $body['audience'] ?? 'all';
        [$counts,$groups] = $this->audience($audience,$body);
        if (!$groups || count($groups) > 1000) throw new HttpError(409, 'Select an audience with 1 to 1,000 eligible recipients.');
        $parts=$this->plan($draft,$groups);
        $nonce = bin2hex(random_bytes(16));
        $expires = time() + 300;
        $recipientPreview = [];
        foreach ($groups as $phone=>$group) {
            $recipientPreview[] = ['number'=>'••••••'.substr((string)$phone,-4),'names'=>implode(', ',array_column($group,'customerName')).($draft[0]==='reminder'?' INR '.number_format(reset($group)['paise']/100,2,'.',''):''),'customers'=>count($group)];
        }
        return success(['parts'=>$parts,'counts'=>$counts,'recipientPreview'=>$recipientPreview,'message'=>$this->message(...$draft),
            'confirmation'=>$nonce.'.'.$expires.'.'.$this->previewSignature($nonce,$expires,$actor,$audience,[$draft,$parts],$groups)]);
    }

    public function sendConfirmed(array $body, string $actor): array {
        $confirmation = $body['confirmation'] ?? '';
        if (!is_string($confirmation) || !preg_match('/^([a-f0-9]{32})\\.([0-9]{10})\\.([a-f0-9]{64})$/D',$confirmation,$parts)) {
            throw new HttpError(400, 'Preview the announcement before sending.');
        }
        [, $nonce, $expiry, $signature] = $parts;
        $audience = $body['audience'] ?? 'all';
        $draft = $this->draft($body);
        $groupsAtSend=$this->audience($audience,$body)[1];
        $plan=$this->plan($draft,$groupsAtSend);
        $operation = hash('sha256','announcement-confirmation:'.$actor.':'.$nonce);
        return $this->store->operation($operation, hash('sha256', serialize([$confirmation,$audience,$draft])),
            function () use ($nonce,$expiry,$signature,$actor,$audience,$draft,$plan,$groupsAtSend,$body) {
                [$counts,$groups] = $this->audience($audience,$body);
                if ($groupsAtSend!==$groups) throw new HttpError(409,'Audience changed. Preview again.');
                $parts=$plan;
                if ((int)$expiry < time() || !$groups || count($groups) > 1000
                    || !hash_equals($this->previewSignature($nonce,(int)$expiry,$actor,$audience,[$draft,$parts],$groups),$signature)) {
                    throw new HttpError(409,'The confirmation expired or the audience or message changed. Review a new preview.');
                }
                [$type,$data] = $draft;
                $message = $this->message($type,$data);
                $templateData = $data;
                $sentAt = gmdate(DATE_ATOM);
                foreach ($groups as $phone=>$group) {
                    $first = reset($group);
                    $customer = [...$first,'phone'=>(string)$phone];
                    $previous=null;
                    foreach ($parts as $index=>$part) {
                        $templateData['message']=$part;
                        $result=$this->enqueue($customer,$this->template($type,$customer,$templateData),$data['title']?:'OM Tiffin Announcement',$index===0?$message:$part,[
                        'expectedReminderPaise'=>$first['paise']??null,'partText'=>$part,'partNumber'=>$index+1,'partCount'=>count($parts),'previousPart'=>$previous,
                        'customerIds'=>array_keys($group),'serviceAudience'=>in_array($type,['service','reminder'],true),'announcementBatch'=>$nonce,'audience'=>$audience,
                        'eligibleRecipients'=>$counts['eligibleRecipients'],'queuedAt'=>$sentAt,'initiatedBy'=>$actor,
                        ]);
                        $previous=substr($result['eventKey'],strlen('announcement:'));
                    }
                }
                return success(['queued'=>count($groups),'counts'=>$counts,'audience'=>$audience,'batch'=>$nonce],
                    'Announcement queued for WhatsApp delivery.');
            });
    }
    public function reminders():array {
        return $this->store->transaction(function(){$customers=$this->store->find('tiffins',fn($c)=>!empty($c['phone']));$latest=[];
            foreach(sorted($this->store->all('bills'),['createdAt'=>-1])as $bill)$latest[$bill['customer']]??=$bill;
            $results=[];foreach($customers as $customer){$pending=(float)($latest[$customer['_id']]['pendingAmount']??$customer['pendingAmount']??0);if($pending<=0)continue;
                $template=['templateName'=>'om_tiffin_payment_reminder','languageCode'=>'en_GB','components'=>[['type'=>'body','parameters'=>[['type'=>'text','text'=>$customer['customerName']??'Customer'],['type'=>'text','text'=>(string)$pending]]]]];
                $results[]=[...$this->enqueue($customer,$template,'Payment Reminder','Payment reminder for pending amount ₹'.$pending),'pendingAmount'=>$pending];
            }
            return [200,['success'=>true,'message'=>$results?'Payment reminders queued.':'No customers have pending payments.','data'=>['totalCustomers'=>count($customers),'pendingCustomers'=>count($results),'sent'=>0,'queued'=>count($results),'failed'=>0,'skipped'=>$results?0:count($customers),'results'=>$results]]];
        });
    }
}
