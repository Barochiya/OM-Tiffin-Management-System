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
    private function audience(mixed $value): array {
        if (!in_array($value, ['all','active','lunch','dinner','both'], true)) throw new HttpError(400, 'Choose a valid customer audience.');
        $customers = $this->store->all('tiffins');
        $groups = [];
        $counts = ['totalCustomers'=>count($customers),'activeCustomers'=>0,'selectedCustomers'=>0,'validNumbers'=>0,
            'invalidNumbers'=>0,'optedOut'=>0,'duplicateNumbers'=>0,'eligibleRecipients'=>0,'selectedInactive'=>0];
        foreach ($customers as $customer) {
            $active = ($customer['status'] ?? null) === 'Active';
            $counts['activeCustomers'] += (int)$active;
            $meal = $customer['mealType'] ?? null;
            $matches = match ($value) {
                'all' => true, 'active' => $active, 'lunch' => in_array($meal,['Lunch','Both'],true),
                'dinner' => in_array($meal,['Dinner','Both'],true), 'both' => $meal === 'Both',
            };
            if (!$matches) continue;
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
            $groups[$phone][$customer['_id']] = only($customer,['_id','customerName','barcode']);
        }
        ksort($groups,SORT_STRING);
        foreach ($groups as &$group) ksort($group,SORT_STRING);
        unset($group);
        $counts['eligibleRecipients'] = count($groups);
        $counts['duplicateNumbers'] = $counts['validNumbers'] - $counts['optedOut'] - count($groups);
        return [$counts,$groups];
    }

    public function audienceCounts(mixed $audience): array {
        return success($this->audience($audience)[0]);
    }

    private function draft(array $body): array {
        $type = $body['templateType'] ?? null;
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
        $parts=AnnouncementParts::plan($template,$definition,$groups,$text,$free);
        if (count($groups)*count($parts)>5000 || strlen($text)*count($groups)>32*1024*1024) {
            throw new HttpError(413,'Delivery batch too large. Reduce the audience or message size before sending.');
        }
        return $parts;
    }

    public function preview(array $body, string $actor): array {
        $draft = $this->draft($body);
        $audience = $body['audience'] ?? 'all';
        [$counts,$groups] = $this->audience($audience);
        if (!$groups || count($groups) > 1000) throw new HttpError(409, 'Select an audience with 1 to 1,000 eligible recipients.');
        $parts=$this->plan($draft,$groups);
        $nonce = bin2hex(random_bytes(16));
        $expires = time() + 300;
        $recipientPreview = [];
        foreach (array_slice($groups,0,10,true) as $phone=>$group) {
            $recipientPreview[] = ['number'=>'••••••'.substr((string)$phone,-4),'customers'=>count($group)];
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
        $groupsAtSend=$this->audience($audience)[1];
        $plan=$this->plan($draft,$groupsAtSend);
        $operation = hash('sha256','announcement-confirmation:'.$actor.':'.$nonce);
        return $this->store->operation($operation, hash('sha256', serialize([$confirmation,$audience,$draft])),
            function () use ($nonce,$expiry,$signature,$actor,$audience,$draft,$plan,$groupsAtSend) {
                [$counts,$groups] = $this->audience($audience);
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
                        'partText'=>$part,'partNumber'=>$index+1,'partCount'=>count($parts),'previousPart'=>$previous,
                        'customerIds'=>array_keys($group),'announcementBatch'=>$nonce,'audience'=>$audience,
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
