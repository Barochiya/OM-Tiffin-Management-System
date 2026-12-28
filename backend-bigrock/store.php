<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/outbox-crypto.php';
class Store {
    private array $instantDocumentEvents=[];
    private ?string $verifiedBillLinkRecord = null;
    public function instantDocumentEvents():array{return $this->instantDocumentEvents;}
    public function __construct(private readonly \PDO $pdo,private readonly ?string $outboxSecret=null) {}
    public function usesNativePrepares(): bool {
        return isset($this->pdo) && $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
            && !(bool)$this->pdo->getAttribute(\PDO::ATTR_EMULATE_PREPARES);
    }
    private function outboxKey():string {return $this->outboxSecret??(function_exists(__NAMESPACE__.'\\config')?(config()['JWT_SECRET']??''):'');}
    /** Return counts only. Never expose recipients, message IDs or payloads. */
    public function metaUsage(string $from,string $to,array $links):array {
        $messages=[];
        $template=fn($name)=>is_string($name)&&preg_match('/^[a-z_][a-z0-9_]{0,127}$/D',$name)?$name:'Unavailable';
        $zone=new \DateTimeZone('Asia/Kolkata');
        if (isset($this->pdo) && $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql') {
            $q=$this->pdo->prepare("SELECT event_key,payload,provider_id,completed_at FROM omt_outbox WHERE provider_id IS NOT NULL AND completed_at>=? AND completed_at<?");
            $utc=new \DateTimeZone('UTC');
            $q->execute([(new \DateTimeImmutable($from,$zone))->setTimezone($utc)->format('Y-m-d H:i:s'),
                (new \DateTimeImmutable($to,$zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')]);
            foreach ($q as $row) if ($row['provider_id']) {
                $day=(new \DateTimeImmutable($row['completed_at'],$utc))->setTimezone($zone)->format('Y-m-d');
                // The template name was always in the encrypted queue record. Nothing else is taken from it.
                try{$name=OutboxCrypto::decode($row['event_key'],$row['payload'],$this->outboxKey())['templateName']??null;}catch(\Throwable){$name=null;}
                $messages[$row['provider_id']]=[$day,$template($name),null,null];
            }
        }
        foreach (['specialorderdeliveries','announcementdeliveries','whatsappmessages','customerloginiddeliveries','employeenotifications','pgnotifications','customerotps','employeeotps','reviewinvitationdeliveries','reviewthankyoudeliveries','bills','payments','customermodificationdeliveries','walletfailurenotices'] as $table) {
            foreach ($this->metaFields($table) as $m) {
                if ($table==='whatsappmessages' && ($m['direction']??'')!=='outgoing') continue;
                $d=$m['whatsappDelivery']??$m;
                $id=$d['whatsappMessageId']??$d['messageId']??null;
                if (!$id) continue;
                $time=$d['sentAt']??$d['whatsappSentAt']??null;
                $day=$messages[$id][0]??null;
                if (!$day && is_string($time) && strtotime($time)!==false)
                    $day=(new \DateTimeImmutable($time))->setTimezone($zone)->format('Y-m-d');
                if (!$day || $day<$from || $day>$to) continue;
                $name=$template($d['templateName']??$d['template']??null);
                if ($name==='Unavailable') $name=$messages[$id][1]??$name;
                $status=null;
                foreach (['status','whatsappStatus','deliveryStatus'] as $key) if (in_array($d[$key]??null,['accepted','sent','delivered','read','failed'],true)) $status=$d[$key];
                $pricing=$d['meta']['pricing']??['category'=>$d['meta.pricing.category']??null,'type'=>$d['meta.pricing.type']??null];
                $messages[$id]=[$day,$name,$status,MetaCharges::pricing($pricing)];
            }
        }
        $observed=array_column($this->all(MetaCharges::MESSAGES),null,'hash');
        $groups=[];
        foreach($messages as $id=>[$day,$name,$status,$pricing]) {
            $hash=hash('sha256',$id);$seen=$observed[$hash]??[];
            $pricing=isset($seen['category'])||isset($seen['billing'])?$seen:$pricing;
            $verified=isset($links[$hash]);
            // Only Meta's own callback or statement names a billing category. The template's category is not proof.
            $category=$links[$hash]??$pricing['category']??'Unavailable';
            $billing=$pricing['billing']??null;$status=$seen['status']??$status??'unknown';
            $key=implode('|',[$day,$name,$category,(int)$verified,$billing,$status]);
            $groups[$key]??=compact('category','verified','billing','status')+['date'=>$day,'template'=>$name,'count'=>0];
            $groups[$key]['count']++;
        }
        krsort($groups);
        return array_values($groups);
    }
    private function metaFields(string $table):iterable {
        if (!isset($this->pdo)||$this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql') {
            yield from $this->all($table);
            return;
        }
        // No message content, OTP, phone or customer details leave the database.
        $fields=['direction','whatsappMessageId','messageId','sentAt','whatsappSentAt','templateName','template','status','whatsappStatus','deliveryStatus','meta.pricing.category','meta.pricing.type'];
        $projection=implode(',',array_map(fn($f)=>"COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(document,'$.whatsappDelivery.$f')),'null'),NULLIF(JSON_UNQUOTE(JSON_EXTRACT(document,'$.$f')),'null')) AS `$f`",$fields));
        $q=$this->pdo->prepare("SELECT $projection FROM omt_documents WHERE collection_name=? AND (document LIKE '%whatsappMessageId%' OR document LIKE '%messageId%')");
        $q->execute([$table]);
        while ($row=$q->fetch(\PDO::FETCH_ASSOC)) yield $row;
    }
    /** Ordered, approved rows only. Never load moderation history into public responses. */
    public function publishedReviews(bool $highest):iterable {
        if (!isset($this->pdo) || $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql') {
            yield from sorted($this->find('websitereviews',fn($r)=>($r['status']??'')==='Approved'),
                ($highest?['rating'=>-1]:[])+['createdAt'=>-1,'_id'=>1]);
            return;
        }
        $order=$highest?"JSON_EXTRACT(document,'$.rating')+0 DESC,":'';
        $q=$this->pdo->query("SELECT JSON_REMOVE(document,'$.history','$.invitation') FROM omt_documents
            WHERE collection_name='websitereviews' AND JSON_UNQUOTE(JSON_EXTRACT(document,'$.status'))='Approved'
            ORDER BY $order JSON_UNQUOTE(JSON_EXTRACT(document,'$.createdAt')) DESC,id");
        while (($row=$q->fetchColumn())!==false) yield json_decode($row,true,32,JSON_THROW_ON_ERROR);
    }

    public function all(string $collection): array {
        $q=$this->pdo->prepare('SELECT document FROM omt_documents WHERE collection_name=? ORDER BY id');$q->execute([$collection]);
        return array_map(fn($row)=>json_decode($row,true,512,JSON_THROW_ON_ERROR),$q->fetchAll(\PDO::FETCH_COLUMN));
    }
    /** Project conversation keys and match flags only. Fetch bodies for the requested page separately. */
    public function inboxIndex(string $term):iterable {
        if (!isset($this->pdo) || $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql') {
            foreach ($this->all('whatsappmessages') as $m) {
                $m['matched']=$term!=='' && stripos(($m['message']??'').' '.($m['mediaCaption']??''),$term)!==false;
                yield $m;
            }
            return;
        }
        $fields=['customer','phoneNumber','direction','inboxStatus','whatsappTimestamp','createdAt'];
        $projection=implode(',',array_map(fn($f)=>"NULLIF(JSON_UNQUOTE(JSON_EXTRACT(document,'$.$f')),'null') AS $f",$fields));
        $match=$term===''?'0':"LOCATE(LOWER(?),LOWER(CONCAT_WS(' ',JSON_UNQUOTE(JSON_EXTRACT(document,'$.message')),JSON_UNQUOTE(JSON_EXTRACT(document,'$.mediaCaption')))))";
        $q=$this->pdo->prepare("SELECT id AS _id,$projection,$match AS matched FROM omt_documents WHERE collection_name='whatsappmessages'");
        $q->execute($term===''?[]:[$term]);
        while ($row=$q->fetch(\PDO::FETCH_ASSOC)) yield $row;
    }
    public function inboxPage(array $ids):array {
        if (!$ids) return [];
        if (!isset($this->pdo)) return array_map(fn($id)=>$this->get('whatsappmessages',$id),$ids);
        $q=$this->pdo->prepare("SELECT document FROM omt_documents WHERE collection_name='whatsappmessages' AND id IN (".implode(',',array_fill(0,count($ids),'?')).")");
        $q->execute($ids);
        $rows=[];
        foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $raw) {
            $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            $rows[$m['_id']]=$m;
        }
        return array_values(array_filter(array_map(fn($id)=>$rows[$id]??null,$ids)));
    }
    public function get(string $collection,string $id): ?array {
        $q=$this->pdo->prepare('SELECT document FROM omt_documents WHERE collection_name=? AND id=?');$q->execute([$collection,$id]);
        $row=$q->fetchColumn();return $row===false?null:json_decode($row,true,512,JSON_THROW_ON_ERROR);
    }
    public function find(string $collection, callable $predicate): array { return array_values(array_filter($this->all($collection),$predicate)); }
    public function customerDailyEntries(string $customer, string $start, string $end): array {
        if (!isset($this->pdo) || $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $this->find('dailyentries', fn($d) => ($d['customer'] ?? null) === $customer
                && ($d['date'] ?? '') >= $start && ($d['date'] ?? '') < $end);
        }
        $query = $this->pdo->prepare("SELECT document FROM omt_documents WHERE collection_name='dailyentries'
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(document, '$.customer')) = BINARY ?
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(document, '$.date')) >= BINARY ?
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(document, '$.date')) < BINARY ? ORDER BY id");
        $query->execute([$customer, $start, $end]);
        return array_map(fn($row) => json_decode($row, true, 512, JSON_THROW_ON_ERROR), $query->fetchAll(\PDO::FETCH_COLUMN));
    }
    public function first(string $collection, callable $predicate): ?array { foreach($this->all($collection) as $doc)if($predicate($doc))return $doc;return null; }
    public function readSnapshot(callable $callback): mixed {
        if(!isset($this->pdo)||$this->pdo->inTransaction())return $callback();
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $this->pdo->beginTransaction();
        try {
            return $callback();
        } finally {
            $this->pdo->rollBack();
        }
    }
    public function transaction(callable $callback): mixed {
        if($this->pdo->inTransaction())return $callback($this);
        // All business writes serialize across the app and workers, never across Hemadri.
        $q=$this->pdo->prepare('SELECT GET_LOCK(?,15)');$q->execute(['omtiffin-business-writes']);
        if((int)$q->fetchColumn()!==1)throw new HttpError(503,'Busy; please retry');
        $this->pdo->beginTransaction();
        try{$result=$callback($this);$this->pdo->commit();return $result;}
        catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
        finally{$q=$this->pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute(['omtiffin-business-writes']);}
    }
    public function put(string $collection,array $document,bool $insert=false): array {
        if(!$this->pdo->inTransaction())throw new \LogicException('Write requires a business transaction');
        $id=$document['_id']??bin2hex(random_bytes(12));
        if(!is_string($id)||!preg_match('/^[a-f0-9]{24}$/iD',$id))throw new HttpError(400,'Invalid identity');
        $now=gmdate('Y-m-d\TH:i:s').'.'.sprintf('%03d',(int)((microtime(true)*1000)%1000)).'Z';
        $document['_id']=$id;$document['updatedAt']=$now;
        if($insert){$document['createdAt']??=$now;$document['__v']??=0;}
        $this->assertUnique($collection,$document);
        $json=json_encode($document,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
        if ($collection === 'bills' && !$insert) $this->protectBillBalance($id, $document);
        if($insert){$q=$this->pdo->prepare('INSERT INTO omt_documents(collection_name,id,document,updated_at) VALUES(?,?,?,UTC_TIMESTAMP(3))');$q->execute([$collection,$id,$json]);}
        else{$q=$this->pdo->prepare('UPDATE omt_documents SET document=?,revision=revision+1,updated_at=UTC_TIMESTAMP(3) WHERE collection_name=? AND id=?');$q->execute([$json,$collection,$id]);if($q->rowCount()!==1)throw new HttpError(404,'Record not found');}
        return $document;
    }
    private function assertUnique(string $collection,array $doc): void {
        $q=$this->pdo->prepare('SELECT source_metadata FROM omt_collections WHERE name=?');$q->execute([$collection]);
        $metadata=json_decode($q->fetchColumn()?:'{}',true,512,JSON_THROW_ON_ERROR);
        foreach($metadata['indexes']??[] as $index){
            if(empty($index['unique'])||($index['name']??'')==='_id_')continue;
            $key=[];$missing=false;
            foreach(array_keys($index['key']) as $field){$value=$doc;foreach(explode('.',$field)as $part){if(!is_array($value)||!array_key_exists($part,$value)){$missing=true;$value=null;break;}$value=$value[$part];}$key[]=$value;}
            if(!empty($index['sparse'])&&$missing)continue;
            // Imported collections are small; compare existing records until typed index projections are verified.
            foreach($this->all($collection)as $existing){
                if($existing['_id']===$doc['_id'])continue;
                $other=[];
                foreach(array_keys($index['key'])as $field){$value=$existing;foreach(explode('.',$field)as $part)$value=is_array($value)?($value[$part]??null):null;$other[]=$value;}
                if($key===$other)throw new HttpError(409,'Duplicate '.$index['name']);
            }
        }
    }
    public function delete(string $collection,string $id): bool {
        if(!$this->pdo->inTransaction())throw new \LogicException('Write requires a business transaction');
        if ($collection === 'bills') $this->protectBillBalance($id, null);
        $q=$this->pdo->prepare('DELETE FROM omt_documents WHERE collection_name=? AND id=?');$q->execute([$collection,$id]);return $q->rowCount()===1;
    }
    public function withVerifiedBillLink(string $recordId, callable $allocate): mixed {
        $previous = $this->verifiedBillLinkRecord;
        $this->verifiedBillLinkRecord = $recordId;
        try { return $allocate(); }
        finally { $this->verifiedBillLinkRecord = $previous; }
    }

    private function protectBillBalance(string $id, ?array $next): void {
        if (!function_exists(__NAMESPACE__.'\\config')) return;
        require_once __DIR__.'/router.php';
        $before = $this->get('bills', $id);
        if (!RazorpayBills::changesPayableBalance($before, $next)) return;
        $settings = config();
        $wallet = new Wallet($this);
        $gateway = new RazorpayWallet($this, $wallet, new WalletTopUps($this, $wallet, $settings), $settings);
        (new RazorpayBills($this, new Billing($this), $gateway, $settings))
            ->closeLinksBeforeBalanceChange($id, $this->verifiedBillLinkRecord);
    }
    public function preparePgCollections():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $q=$this->pdo->prepare("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES(?,'{}',0,UTC_TIMESTAMP(3))");
        foreach(['pgstudents','pgcharges','pgpayments','pgnotifications','pgaudit']as $name)$q->execute([$name]);
    }
    public function deferPgOutbox(array $event):void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status='pending',available_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL 120 SECOND),claimed_at=NULL WHERE id=? AND status='processing'");$q->execute([$event['id']]);
        $n=$this->get('pgnotifications',$event['payload']['notificationId']);if($n){$n['whatsappStatus']='waiting_template';$n['failureReason']='Waiting for an approved Utility template';$this->put('pgnotifications',$n);}
    }
    public function prepareEmployeeCollections():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Employee setup requires a business transaction');
        $q=$this->pdo->prepare("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES(?,'{}',0,UTC_TIMESTAMP(3))");
        foreach(['employees','employeeattendance','employeepayroll','salarypayments','employeeaudit','employeecash','employeesettings','employeenotifications','employeeaccounts','employeeotps','employeefirstloginlogs']as $name)$q->execute([$name]);
    }
    public function prepareDeliveryLocationCollection():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $this->pdo->exec("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES('deliverylocationevents','{}',0,UTC_TIMESTAMP(3))");
    }
    public function prepareExpenseCollection():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $this->pdo->exec("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES('businessexpenses','{}',0,UTC_TIMESTAMP(3))");
    }
    public function prepareExpenseCategoryCollection():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $this->pdo->exec("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES('expensecategories','{}',0,UTC_TIMESTAMP(3))");
    }
    public function prepareWalkInCollection():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $this->pdo->exec("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES('walkincustomers','{}',0,UTC_TIMESTAMP(3))");
    }
    public function prepareReviewCollections():void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Review setup requires a transaction');
        $q=$this->pdo->prepare("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES(?,'{}',0,UTC_TIMESTAMP(3))");
        foreach(['reviewinvitations','reviewinvitationdeliveries','reviewthankyoudeliveries']as $name)$q->execute([$name]);
    }
    public function deferReviewOutbox(array $event):void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Transaction required');
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status='pending',available_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL 120 SECOND),claimed_at=NULL WHERE id=? AND status='processing'");$q->execute([$event['id']]);
    }
    public function prepareWalletCollections():void {
        $this->prepareCollections(['walletaccounts','wallettransactions','wallettopups']);
    }
    public function prepareCollections(array $names): void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Collection setup requires a business transaction');
        $q=$this->pdo->prepare("INSERT IGNORE INTO omt_collections(name,source_metadata,source_count,imported_at) VALUES(?,'{}',0,UTC_TIMESTAMP(3))");
        foreach($names as $name)$q->execute([$name]);
    }
    public function operation(string $key,string $hash,callable $callback):array {
        return $this->transaction(function()use($key,$hash,$callback){
            $q=$this->pdo->prepare('SELECT request_sha256,response FROM omt_operations WHERE operation_key=? FOR UPDATE');$q->execute([$key]);$existing=$q->fetch(\PDO::FETCH_ASSOC);
            if($existing){if(!hash_equals($existing['request_sha256'],$hash))throw new HttpError(409,'Idempotency key was already used with another request.');if($existing['response']===null)throw new HttpError(409,'Request is still processing.');return json_decode($existing['response'],true,64,JSON_THROW_ON_ERROR);}
            $result=$callback();$encoded=json_encode($result,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);$q=$this->pdo->prepare('INSERT INTO omt_operations(operation_key,request_sha256,response,created_at) VALUES(?,?,?,UTC_TIMESTAMP(3))');$q->execute([$key,$hash,$encoded]);return $result;
        });
    }
    public function queue(string $eventKey,array $payload):void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Outbox enqueue requires a business transaction');
        if(strlen($eventKey)>191||!preg_match('/^[A-Za-z0-9:._-]+$/D',$eventKey))throw new \LogicException('Invalid internal event key');
        $q=$this->pdo->prepare('SELECT payload FROM omt_outbox WHERE event_key=?');$q->execute([$eventKey]);$existing=$q->fetchColumn();
        if($existing!==false){if(OutboxCrypto::decode($eventKey,$existing,$this->outboxKey())!=$payload)throw new HttpError(409,'Notification event already exists with different data');return;}
        $q=$this->pdo->prepare('INSERT INTO omt_outbox(event_key,payload,available_at) VALUES(?,?,UTC_TIMESTAMP(3))');$q->execute([$eventKey,OutboxCrypto::encode($eventKey,$payload,$this->outboxKey())]);
        if (($payload['kind']??null)==='announcement' && isset($payload['campaignDue'])) {
            $schedule=$this->pdo->prepare("UPDATE omt_outbox SET available_at=? WHERE event_key=? AND status='pending'");
            $schedule->execute([gmdate('Y-m-d H:i:s',$payload['campaignDue']),$eventKey]);
        }
        if(in_array($payload['kind']??null,['special-reminder','inbox-reply','website-otp','website-order','website-action-reply','walk-in-receipt','wallet-qr','wallet-credit','wallet-failure','pg-notification','document-template','receipt-auto','employee-notification','employee-otp','customer-otp','login-id','review-invitation','review-thank-you','modification-admin','modification-approved','modification-rejected'],true))$this->instantDocumentEvents[]=$eventKey;
    }
    public function claimOutbox(string $eventKey):?array {
        if(!$this->pdo->inTransaction())throw new \LogicException('Outbox claim requires a business transaction');
        $q=$this->pdo->prepare("SELECT id,event_key,payload FROM omt_outbox WHERE event_key=? AND status='pending' AND available_at<=UTC_TIMESTAMP(3) FOR UPDATE");$q->execute([$eventKey]);$event=$q->fetch(\PDO::FETCH_ASSOC);
        if(!$event)return null;
        if (str_starts_with($eventKey,'announcement:')) {
            $row=$this->get('announcementdeliveries',substr($eventKey,13));
            if (!empty($row['previousPart'])) {
                $prior=$this->get('announcementdeliveries',$row['previousPart']);
                if (!$prior || in_array($prior['status']??'',['failed','unknown'],true) || strtotime($row['queuedAt']??'')<time()-86400) {
                    $stop=$this->pdo->prepare("UPDATE omt_outbox SET status='failed',completed_at=UTC_TIMESTAMP(3) WHERE id=? AND status='pending'");
                    $stop->execute([$event['id']]);
                    $row['status']='failed';
                    $row['failureReason']='Previous part unconfirmed or delivery window expired. No send attempted.';
                    $this->put('announcementdeliveries',$row);
                    return null;
                }
                if (!in_array($prior['status']??'',['delivered','read'],true)) {
                    $wait=$this->pdo->prepare("UPDATE omt_outbox SET available_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL 1 MINUTE) WHERE id=? AND status='pending'");
                    $wait->execute([$event['id']]);
                    return null;
                }
            }
        }
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status='processing',attempts=attempts+1,claimed_at=UTC_TIMESTAMP(3) WHERE id=? AND status='pending'");$q->execute([$event['id']]);
        if($q->rowCount()!==1)return null;
        $event['payload']=OutboxCrypto::decode($event['event_key'],$event['payload'],$this->outboxKey());return $event;
    }
    public function deferEmployeeOutbox(array $event,string $reason):void {
        if(!$this->pdo->inTransaction()||($event['payload']['kind']??null)!=='employee-notification')throw new \LogicException('Only unsent employee events may await template approval');
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status='pending',available_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL 120 SECOND),claimed_at=NULL WHERE id=? AND status='processing'");$q->execute([$event['id']]);if($q->rowCount()!==1)throw new \RuntimeException('Outbox claim no longer active');
        $record=$this->get('employeenotifications',$event['payload']['notificationId']);if($record){$record['whatsappStatus']='waiting_template';$record['failureReason']=$reason;$this->put('employeenotifications',$record);}
    }
    public function deferWalletFailureOutbox(array $event,string $reason):void {
        if (!$this->pdo->inTransaction() || ($event['payload']['kind']??null)!=='wallet-failure') throw new \LogicException('Invalid failure notice retry');
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status='pending',available_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL 15 MINUTE),claimed_at=NULL WHERE id=? AND status='processing' AND attempts<5");
        $q->execute([$event['id']]);
        if ($q->rowCount()!==1) {
            $this->finishOutbox($event,['status'=>'failed','error'=>$reason.' Retry limit reached.']);
            return;
        }
        $record=$this->get('walletfailurenotices',$event['payload']['documentId']);
        if ($record) $this->put('walletfailurenotices',[...$record,'status'=>'retry_pending','failureReason'=>$reason]);
    }
    public function deferModificationOutbox(array $event): bool {
        if(!$this->pdo->inTransaction())throw new \LogicException('Outbox retry requires a business transaction');
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status='pending',available_at=TIMESTAMPADD(SECOND,120*attempts,UTC_TIMESTAMP(3)),claimed_at=NULL WHERE id=? AND status='processing' AND attempts<3");
        $q->execute([$event['id']]);
        return $q->rowCount()===1;
    }
    public function finishOutbox(array $event,array $notification):void {
        if(!$this->pdo->inTransaction())throw new \LogicException('Outbox completion requires a business transaction');
        $status=$notification['status']??'unknown';
        if(!in_array($status,['accepted','failed','unknown'],true))throw new \LogicException('Invalid notification outcome');
        $q=$this->pdo->prepare("UPDATE omt_outbox SET status=?,provider_id=?,completed_at=UTC_TIMESTAMP(3) WHERE id=? AND status='processing'");$q->execute([$status,$notification['messageId']??null,$event['id']]);
        if($q->rowCount()!==1)throw new \RuntimeException('Outbox claim is no longer active');
        $p=$event['payload'];
        if (($p['kind']??'')==='website-order') {
            $o=$this->get('websiteorders',$p['documentId']);
            if (($o['channel']??'')!=='web-prepaid') throw new \LogicException('Missing website order');
            $o['notices'][$p['notice']]=['status'=>$status,'messageId'=>$notification['messageId']??null,'at'=>gmdate(DATE_ATOM)];
            $this->put('websiteorders',$o);
        }
        if(in_array($p['kind']??null,['modification-admin','modification-approved','modification-rejected'],true)){
            $this->prepareCollections([Modifications::DELIVERIES]);
            $this->put(Modifications::DELIVERIES,[
                'eventKey'=>$event['event_key'],'request'=>$p['requestId'],'kind'=>$p['kind'],
                'status'=>$status==='accepted'?'sent':$status,'whatsappMessageId'=>$notification['messageId']??null,
                'providerCode'=>$notification['providerCode']??null,'dispatchRecordedAt'=>gmdate(DATE_ATOM),
            ],true);
        }
        if (($p['kind']??null)==='wallet-failure') {
            $record=$this->get('walletfailurenotices',$p['documentId']);
            if ($record) {
                $record['status']=$status==='accepted'?'sent':$status;
                $record['failureReason']=$status==='accepted'?null:($notification['error']??'Provider acknowledgement unavailable.');
                $record['whatsappMessageId']=$notification['messageId']??null;
                $record[$status==='accepted'?'sentAt':'failedAt']=gmdate(DATE_ATOM);
                $this->put('walletfailurenotices',$record);
            }
        }
        if(($p['kind']??null)==='pg-notification'){
            $n=$this->get('pgnotifications',$p['notificationId']);if($n){$n['whatsappStatus']=$status==='accepted'?'sent':$status;$n['failureReason']=$notification['error']??'';if($status==='accepted'){$n['whatsappMessageId']=$notification['messageId'];$n['sentAt']=gmdate('c');}$this->put('pgnotifications',$n);}
        }
        if(($p['kind']??null)==='employee-notification'){
            $record=$this->get('employeenotifications',$p['notificationId']);if(!$record)throw new \RuntimeException('Employee notification target missing');
            $record['whatsappStatus']=$notification['employeeStatus']??($status==='accepted'?'sent':$status);$record['failureReason']=$status==='accepted'?'Message sent to Meta':($notification['error']??'Delivery could not be confirmed');
            if($status==='accepted'){$record['whatsappMessageId']=$notification['messageId'];$record[isset($record['announcementBatch'])?'acceptedAt':'sentAt']=gmdate('Y-m-d\TH:i:s.000\Z');}else $record['failedAt']=gmdate('Y-m-d\TH:i:s.000\Z');$this->put('employeenotifications',$record);
        }

          if(in_array($p['kind']??null,['document-template','receipt-auto'],true)&&in_array($p['documentType']??null,['bill','receipt'],true)){
              $collection=$p['documentType']==='bill'?'bills':'payments';
              if(!empty($p['pilotBillReceipt'])){require_once __DIR__.'/razorpay-pilot-bill.php';$collection=RazorpayPilotBill::RECEIPTS;}
              $bill=$this->get($collection,$p['documentId']);if(!$bill)throw new \RuntimeException('Bill notification target missing');
              if(($bill['whatsappDelivery']['eventKey']??null)===$event['event_key']){$bill['whatsappDelivery']=array_replace($bill['whatsappDelivery'],['messageId'=>$notification['messageId']??null,'status'=>$status==='accepted'?'sent':($status==='failed'?'failed':'pending'),'reason'=>$status==='accepted'?'Message sent to Meta':($notification['error']??'Provider acknowledgement uncertain')]);$bill['whatsappDelivery'][$status==='accepted'?'sentAt':'failedAt']=gmdate('Y-m-d\TH:i:s.000\Z');$this->put($collection,$bill);}
          }
          if (isset($p['specialDelivery'])) {
              $row=$this->get('specialorderdeliveries',$p['specialDelivery']);
              $row['status']=$status;
              $row['whatsappMessageId']=$notification['messageId']??null;
              $this->put('specialorderdeliveries',$row);
          }
          if(($p['kind']??null)==='inbox-reply'){
              $reply=$this->get('whatsappmessages',$p['documentId']);if(!$reply)throw new \RuntimeException('Reply record missing');
              if($status==='accepted')$reply['whatsappMessageId']=$notification['messageId'];$reply['deliveryStatus']=$status;$this->put('whatsappmessages',$reply);
          }
          if(($p['kind']??null)==='announcement'){
              $record=$this->get('announcementdeliveries',$p['documentId']);if(!$record)throw new \RuntimeException('Announcement delivery missing');
              $record['status']=isset($record['announcementBatch'])?$status:($status==='accepted'?'sent':($status==='failed'?'failed':'pending'));
              if($status==='accepted'){$record['whatsappMessageId']=$notification['messageId'];$record['sentAt']=gmdate('Y-m-d\TH:i:s.000\Z');}
              if($status!=='accepted')$record['failureReason']=$notification['error']??'Provider acknowledgement uncertain; check before resending.';
              $this->put('announcementdeliveries',$record);
          }
        if(in_array($p['kind']??null,['review-invitation','review-thank-you'],true)){
            $collection=$p['kind']==='review-thank-you'?'reviewthankyoudeliveries':'reviewinvitationdeliveries';$r=$this->get($collection,$p['documentId']);if($r){$r['whatsappStatus']=$status==='accepted'?'sent':$status;$r['failureReason']=$notification['error']??'';if($status==='accepted'){$r['whatsappMessageId']=$notification['messageId'];$r['sentAt']=gmdate('c');}$this->put($collection,$r);}
        }
        if(($p['kind']??null)==='meal-delivery'){
            if(($p['collection']??null)!=='mealdeliveries'||!in_array($p['notificationField']??null,['dispatchNotification','notification'],true))throw new \LogicException('Invalid delivery notification target');
            $record=$this->get('mealdeliveries',$p['documentId']);
            if(!$record)throw new \RuntimeException('Notification delivery record missing');
            $record[$p['notificationField']]=$notification;$this->put('mealdeliveries',$record);
        }
        if(($p['kind']??null)==='modification-admin'&&$status==='accepted'){
            $providerId=$notification['messageId']??null;if(!is_string($providerId)||$providerId==='')throw new \LogicException('Missing provider acknowledgement');
            if(!$this->get('customermodificationrequests',$p['requestId']))throw new \RuntimeException('Modification request missing');
            $existing=$this->first('customermodificationwhatsappactions',fn($d)=>($d['whatsappMessageId']??null)===$providerId);
            if($existing){if(($existing['request']??null)!==$p['requestId']||($existing['adminPhone']??null)!==$p['to'])throw new \RuntimeException('Provider acknowledgement belongs to another action');}
            else {
                $this->prepareCollections(['customermodificationwhatsappactions']);
                $this->put('customermodificationwhatsappactions',['request'=>$p['requestId'],'whatsappMessageId'=>$providerId,'adminPhone'=>$p['to'],'actions'=>$p['actions']??['APPROVE'],'expiresAt'=>time()+86400,'status'=>'PENDING','usedAt'=>null],true);
            }
        }
        if(($p['kind']??null)==='login-id'&&$status==='accepted'){
            $providerId=$notification['messageId']??null;if(!is_string($providerId)||$providerId==='')throw new \LogicException('Missing provider acknowledgement');
            $existing=$this->first('customerloginiddeliveries',fn($d)=>($d['whatsappMessageId']??null)===$providerId);
            if(!$existing)$this->put('customerloginiddeliveries',['customer'=>$p['customerId'],'customerAccount'=>$p['accountId'],'customerName'=>$p['customerName'],'userId'=>$p['userId'],'phone'=>$p['to'],'templateName'=>$p['templateName'],'whatsappMessageId'=>$providerId,'whatsappStatus'=>'accepted','sentAt'=>null,'deliveredAt'=>null,'readAt'=>null,'failedAt'=>null,'failureReason'=>''],true);
        }
        if(($p['kind']??null)==='walk-in-receipt'){
            $row=$this->get('walkincustomers',$p['customerId']);
            if($row){
                $row['whatsappStatus']=$status;
                $row['whatsappMessageId']=$notification['messageId']??null;
                $row['failureReason']=$notification['error']??'';
                $this->put('walkincustomers',$row);
            }
        }
        if(($p['kind']??null)==='wallet-qr'){
            $row=$this->get('wallettopups',$p['requestId']);
            if($row){
                $row['whatsappStatus']=$status;
                $row['whatsappMessageId']=$notification['messageId']??null;
                $row['failureReason']=$notification['error']??'';
                $this->put('wallettopups',$row);
            }
        }
        if(in_array($p['kind']??null,['customer-otp','employee-otp'],true)){$otpCollection=$p['kind']==='employee-otp'?'employeeotps':'customerotps';
            $otp=$this->get($otpCollection,$p['otpId']);if(!$otp)throw new \RuntimeException('OTP record missing');$otp['whatsappStatus']=$status;
            $now=(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
            if($status==='accepted'){$otp['whatsappMessageId']=$notification['messageId']??null;$otp['whatsappSentAt']=$now;}
            elseif($status==='failed'){$otp['whatsappFailedAt']=$now;$otp['whatsappFailureReason']=$notification['error']??'Notification failed';}
            $this->put($otpCollection,$otp);
        }
    }
}
