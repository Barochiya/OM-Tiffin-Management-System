<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/documents.php';
require_once __DIR__.'/billing.php';
final class DocumentNotifications {
    public function __construct(private readonly Store $store,private readonly Documents $documents,private readonly ?string $uploads=null,private readonly ?RazorpayBills $razorpayBills=null){}
    private function requirePdf(string $bytes): void {
        if(!str_starts_with($bytes,'%PDF-')||strlen($bytes)>10*1024*1024)throw new HttpError(400,'A valid PDF file up to 10 MB is required.');
    }
    public function storePdf(string $bytes):array {
        $this->requirePdf($bytes);
        return $this->publish($bytes,'pdf');
    }
    public function storeCampaignMedia(string $bytes,string $header):array {
        $media=Announcements::mediaInfo($bytes,$header);
        return $this->publish($bytes,$media['extension']);
    }
    private function publish(string $bytes,string $extension):array {
        $configured=$this->uploads??(getenv('OMTIFFIN_UPLOADS')?:'/home1/maapn1f6/omtiffin-private/private/uploads');
        if (!is_dir($configured) && !is_link($configured)) @mkdir($configured,0700,true);
        $directory=realpath($configured);
        if ($directory===false || is_link($configured) || !is_dir($directory)) throw new HttpError(503,'Private uploads are unavailable.');
        $hash=hash('sha256',$bytes);
        $path=$directory.DIRECTORY_SEPARATOR.$hash.'.'.$extension;
        if (!file_exists($path) && !is_link($path)) {
            $temporary=tempnam($directory,'upload-');
            if ($temporary===false) throw new HttpError(503,'Unable to save document.');
            try {
                if (dirname($temporary)!==$directory || !chmod($temporary,0600)
                    || file_put_contents($temporary,$bytes,LOCK_EX)!==strlen($bytes)) throw new HttpError(503,'Unable to save document.');
                // Publish a complete file without replacing a concurrent writer or a pre-existing path.
                @link($temporary,$path);
            } finally {
                unlink($temporary);
            }
            clearstatcache(true,$path);
        }
        $actual=!is_link($path) && is_file($path) && filesize($path)===strlen($bytes) ? hash_file('sha256',$path) : false;
        if (!is_string($actual) || !hash_equals($hash,$actual)) throw new HttpError(503,'Document integrity check failed.');
        return ['path'=>$path,'sha256'=>$hash];
    }
    public function send(string $type,string $id,string $bytes):array {
        $collection=$type==='bill'?'bills':'payments';$record=$this->store->get($collection,$id);if(!$record)throw new HttpError(404,ucfirst($type).' not found.');$customer=$this->store->get('tiffins',$record['customer']);if(!$customer)throw new HttpError(404,'Customer not found.');if(empty($customer['phone']))throw new HttpError(400,'Customer phone number not found.');
        if ($type==='bill') $this->guard($record,$customer['phone']);
        $this->requirePdf($bytes);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('d/m/Y');
        $number=$type==='bill'?($record['invoiceNo']??$id):($record['receiptNo']??strtoupper(substr($id,-6)));$filename='OM-Tiffin-'.($type==='bill'?'Bill-':'Payment-Receipt-').preg_replace('/[^A-Za-z0-9_-]/','_',$number).'.pdf';
        if ($type === 'bill' && $this->razorpayBills?->enabled() && Wallet::paise($record['pendingAmount'] ?? 0) >= 100
            && !in_array($record['status'] ?? '', ['Cancelled', 'Paid'], true) && empty($record['carriedForward'])) {
            $link = $this->razorpayBills->link($id, $record['customer'])[1]['data'];
            return $this->sendPayableBill($id, $record, $customer, $number, $filename, $bytes, $link);
        }
        $variables=$type==='bill'?[$customer['customerName']??'Customer',$number,(string)$record['pendingAmount'],$today]:[$customer['customerName']??'Customer',$number,(string)($record['amount']??0),$record['paymentMethod']??'Cash',(new \DateTimeImmutable($record['paymentDate']??'now'))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d/m/Y')];
        return $this->store->transaction(function()use($type,$id,$record,$customer,$bytes,$filename,$variables){
            if ($type==='bill') $this->guard($record,$customer['phone']);
            $file=$this->storePdf($bytes);$key=$type.'-pdf:'.$id.':'.bin2hex(random_bytes(12));$this->store->queue($key,['kind'=>'document-template','documentType'=>$type,...($type==='bill'?['expectedDue'=>Wallet::paise($record['pendingAmount'])]:[]),'documentId'=>$id,'to'=>$customer['phone'],'attachment'=>$file,'filename'=>$filename,'templateName'=>$type==='bill'?'om_tiffin_bill':'om_tiffin_payment_receipt','languageCode'=>'en_GB','components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>$v],$variables)]]]);
            {$record=$this->store->get($type==='bill'?'bills':'payments',$id);$record['whatsappDelivery']=['messageId'=>null,'status'=>'pending','delivered'=>false,'sentAt'=>null,'deliveredAt'=>null,'readAt'=>null,'failedAt'=>null,'reason'=>'Notification queued','eventKey'=>$key];$this->store->put($type==='bill'?'bills':'payments',$record);}
            return [200,['success'=>true,'message'=>ucfirst($type).' PDF notification queued.','data'=>['queued'=>true,'eventKey'=>$key]]];
        });
    }
    private function sendPayableBill(string $id, array $bill, array $customer, string $number, string $filename, string $bytes, array $link): array {
        $key = 'bill-pay-online:'.$link['linkId'].':'.bin2hex(random_bytes(12));
        $period = sprintf('%02d/%04d, cycle %s', $bill['month'], $bill['year'], $bill['cycle']);
        $values = [$customer['customerName'] ?? 'Customer', $number, $period,
            number_format((float)$bill['totalAmount'], 2, '.', ''), number_format(($bill['walletAppliedPaise'] ?? 0) / 100, 2, '.', ''),
            number_format($link['amountPaise'] / 100, 2, '.', ''),
        ];
        return $this->store->transaction(function () use ($id, $bill, $customer, $filename, $bytes, $link, $key, $values) {
            $current = $this->store->get('bills', $id);
            $this->guard($bill,$customer['phone']);
            if (!$this->razorpayBills->enabled() || in_array($current['status'] ?? '', ['Cancelled', 'Paid'], true)
                || !empty($current['carriedForward']) || Wallet::paise($current['pendingAmount'] ?? 0) !== $link['amountPaise']) {
                throw new HttpError(409, 'Bill payment details changed before sending.');
            }
            $this->store->queue($key, [
                'kind' => 'document-template', 'documentType' => 'bill', 'documentId' => $id,
                'to' => $customer['phone'], 'attachment' => $this->storePdf($bytes), 'filename' => $filename,
                'templateName' => 'om_tiffin_bill_pay_online', 'languageCode' => 'en_GB',
                'payOnlineAmountPaise' => $link['amountPaise'], 'payOnlineExpiry' => $link['expiresAt'],
                'components' => [
                    ['type' => 'body', 'parameters' => array_map(fn($value) => ['type' => 'text', 'text' => $value], $values)],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [
                        ['type' => 'text', 'text' => substr($link['url'], strlen('https://rzp.io/'))],
                    ]],
                ],
            ]);
            $current['whatsappDelivery'] = ['messageId' => null, 'status' => 'pending', 'delivered' => false, 'reason' => 'Payment Link notification queued', 'eventKey' => $key];
            $this->store->put('bills', $current);
            return success(['queued' => true, 'eventKey' => $key], 'Bill and Payment Link notification queued.');
        });
    }
    public function receipt(array $body):array {
        $id=(string)($body['paymentId']??'');
        $existing=$this->store->get('payments',$id);$delivery=$existing['whatsappDelivery']??[];
        if(!empty($delivery['eventKey'])&&in_array($delivery['status']??null,['pending','sent','delivered','read'],true))return [200,['success'=>true,'message'=>'Receipt delivery is already queued or sent.','data'=>['queued'=>($delivery['status']==='pending'),'status'=>$delivery['status']]]];
        $bytes=($body['renderPdf']??false)===true?$this->documents->receipt($id)[1]->bytes:(string)($body['_pdfBytes']??'');
        return $this->send('receipt',$id,$bytes);
    }
    public function prepareAutomaticReceipt(string $id,?string $approvedRecipient=null,bool $pilot=false):array {
        $payment=$this->store->get($pilot?RazorpayPilotBill::RECEIPTS:'payments',$id);if(!$payment)throw new HttpError(404,'Payment not found.');
        $customer=$this->store->get('tiffins',$payment['customer']);if(empty($customer['phone']))throw new HttpError(400,'Customer phone number not found.');
        if($pilot && (($customer['barcode']??null)!==RazorpayPilotBill::CUSTOMER_CODE || $approvedRecipient===null
            || ($payment['approvedRecipient']??null)!==$approvedRecipient))throw new HttpError(409,'The test receipt destination is unavailable.');
        if($approvedRecipient!==null&&WalletTopUps::phone((string)$customer['phone'])!==$approvedRecipient)throw new HttpError(409,'The receipt destination changed.');
        $number=$payment['receiptNo']??strtoupper(substr($id,-6));$date=(new \DateTimeImmutable($payment['paymentDate']))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('d/m/Y');
        $variables=[$customer['customerName']??'Customer',$number,(string)($payment['amount']??0),$payment['paymentMethod']??'Cash',$date];
        return ['kind'=>'document-template','documentType'=>'receipt','documentId'=>$id,'to'=>$customer['phone'],
            ...($pilot?['pilotBillReceipt'=>true]:[]),'attachment'=>$this->storePdf($this->documents->receipt($id,pilot:$pilot)[1]->bytes),'filename'=>'OM-Tiffin-Payment-Receipt-'.preg_replace('/[^A-Za-z0-9_-]/','_',$number).'.pdf','templateName'=>'om_tiffin_payment_receipt','languageCode'=>'en_GB','components'=>[['type'=>'body','parameters'=>array_map(fn($v)=>['type'=>'text','text'=>$v],$variables)]]];
    }
    private function guard(array $bill,string $phone):void {
        $current=$this->store->get('bills',$bill['_id']);
        if (!$current || $current!==$bill) throw new HttpError(409,'Invoice changed. Refresh before sending.');
        try { (new BillDues($this->store))->check($current,$phone); }
        catch (HttpError $e) { BillDues::recordSkip($this->store,$current,$e->getMessage(),'before queueing'); throw $e; }
        // An attempt that ended without confirmation carries failedAt. An admin may send that bill again.
        $last=$current['whatsappDelivery']??[];
        if (($last['status']??'')==='pending' && !empty($last['eventKey']) && empty($last['failedAt']))
            throw new HttpError(409,'Skipped: notification already queued or awaiting confirmation.');
    }
    /** Identifies the bill's latest send. Each send changes it, so one confirmation can send a bill only once. */
    public static function sendKey(array $bill):string {
        return (string)($bill['whatsappDelivery']['eventKey']??'');
    }
    /** An admin request. A recorded reason is returned, not thrown, so the request transaction keeps the record. */
    public function resend(string $id,array $body):array {
        try { return $this->retry($id,isset($body['sendKey'])?(string)$body['sendKey']:null); }
        catch (HttpError $e) {
            if (!in_array($e->getMessage(),[BillDues::SETTLED,BillDues::REVIEW],true)) throw $e;
            return [409,['success'=>false,'message'=>$e->getMessage()]];
        }
    }
    /** The attachment is always the server's own PDF. $seen is the send key the admin saw when confirming. */
    public function retry(string $id,?string $seen=null):array {
        $bill=$this->store->get('bills',$id)??throw new HttpError(404,'Bill not found.');
        if ($seen!==null && $seen!==self::sendKey($bill))
            throw new HttpError(409,'Skipped: this bill was just sent by another request. Refresh to send it again.');
        $this->guard($bill,$this->store->get('tiffins',$bill['customer'])['phone']??'');
        $bytes=$this->documents->bill($id)[1]->bytes;
        $this->guard($bill,$this->store->get('tiffins',$bill['customer'])['phone']??'');
        return $this->send('bill',$id,$bytes);
    }

    public function all(array $body):array {
        $period=(new ReadModels($this->store))->period($body);
        $completed=[];$failed=[];$skipped=[];
        $prepare=($body['prepareOnly']??false)===true;
        $index=fn($b)=>[(int)$b['year'],(int)$b['month'],(int)$b['cycle']];
        $target=$index($period);
        $byCustomer=[];
        foreach ($this->store->all('bills') as $b) {
            if (isset($b['year'],$b['month'],$b['cycle']) && $index($b)<=$target)
                $byCustomer[$b['customer']][]=$b;
        }
        foreach ($this->store->all('tiffins') as $person) {
            $id=$person['_id'];
            if (isset($body['customer']) && $body['customer']!==$id) continue;
            $name=$person['customerName']??$id;
            $history=$byCustomer[$id]??[];
            $current=array_filter($history,fn($b)=>$index($b)===$target);
            if (!$current && empty($body['sendOnly'])) {
                try {
                    $created=(new Billing($this->store))->generate([...$body,'customer'=>$id,'onlyNew'=>true])[1]['data'];
                    $history[]=$this->store->get('bills',$created['_id']);
                } catch(HttpError $e) {
                    if ($e->getMessage()!=='No meals found for selected billing cycle.') {
                        $failed[]=['customer'=>$name,'reason'=>$e->getMessage()];
                        continue;
                    }
                }
            }
            $found=false;
            foreach ($history as $bill) {
                if ($index($bill)!==$target && (!empty($bill['carriedForward']) || ($bill['status']??'')==='Cancelled'
                    || (is_numeric($bill['pendingAmount']??null) && $bill['pendingAmount']<=0))) continue;
                $found=true;
                $row=['customer'=>$name,'billId'=>$bill['_id'],'invoiceNo'=>$bill['invoiceNo']??$bill['_id']];
                try {
                    $this->guard($bill,$person['phone']??'');
                    if ($prepare) $completed[]=$row+['sendKey'=>self::sendKey($bill)];
                    else {
                        $result=$this->retry($bill['_id'],self::sendKey($bill));
                        $completed[]=$row+['status'=>'queued','eventKey'=>$result[1]['data']['eventKey']];
                    }
                } catch(HttpError $e) {
                    if (str_starts_with($e->getMessage(),'Skipped:')) $skipped[]=$row+['reason'=>$e->getMessage()];
                    else $failed[]=$row+['reason'=>$e->getMessage()];
                }
            }
            if (!$found) $skipped[]=['customer'=>$name,'reason'=>'No billable meals or previous open bill'];
        }
        return [200,['success'=>true,'message'=>'Bill eligibility checked.','completedCustomers'=>$completed,
            'failedCustomers'=>$failed,'skippedCustomers'=>$skipped,'skipped'=>count($skipped),
            'total'=>count($completed)+count($failed)+count($skipped),'completed'=>count($completed),
            'failed'=>count($failed),'sent'=>0,'queued'=>$prepare?0:count($completed)]];
    }
}
