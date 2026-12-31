<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/razorpay-pilot-bill.php';
require_once __DIR__.'/read-models.php';
require_once __DIR__.'/document-originals.php';
final class PdfResponse {
    public function __construct(public readonly string $bytes,public readonly string $filename){}
}
final class PdfRenderer {
    public function __construct(private readonly ?string $node=null,private readonly ?string $script=null){}
    public function run(array $payload,bool $pdf=true):string {
        if(!function_exists('proc_open'))throw new HttpError(503,'Document renderer is unavailable.');
        $node=$this->node??(getenv('OMTIFFIN_NODE')?:'/home1/maapn1f6/omtiffin-private/tools/bin/node');$script=$this->script??(getenv('OMTIFFIN_RENDERER')?:dirname(__DIR__).'/render/renderer.cjs');
        if(!is_file($node)||!is_file($script))throw new HttpError(503,'Document renderer is not installed.');
        $input=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);if(strlen($input)>5*1024*1024)throw new HttpError(413,'Document data is too large.');
        $output=tmpfile();$errors=tmpfile();$process=null;$pipes=[];
        try{
            $environment=['TZ'=>'Asia/Kolkata','LANG'=>'en_US.UTF-8'];if(PHP_OS_FAMILY==='Windows')$environment['SystemRoot']=getenv('SystemRoot')?:'C:\\Windows';
            $process=proc_open([$node,$script],[0=>['pipe','r'],1=>$output,2=>$errors],$pipes,null,$environment,['bypass_shell'=>true]);
            if(!is_resource($process))throw new HttpError(503,'Document renderer could not start.');
            $offset=0;while($offset<strlen($input)){$written=fwrite($pipes[0],substr($input,$offset));if($written===false||$written===0)throw new HttpError(503,'Document renderer input failed.');$offset+=$written;}
            fclose($pipes[0]);unset($pipes[0]);$deadline=microtime(true)+40;
            do{$status=proc_get_status($process);if(!$status['running'])break;if(microtime(true)>$deadline){proc_terminate($process);throw new HttpError(503,'Document rendering timed out.');}usleep(50000);}while(true);
            $closed=proc_close($process);$process=null;$exit=$status['exitcode']>=0?$status['exitcode']:$closed;
            if($exit!==0)throw new HttpError($pdf?503:400,$pdf?'Unable to render document.':'Invalid design settings or signature image.');
            $size=fstat($output)['size'];if($size>20*1024*1024)throw new HttpError(413,'Rendered document is too large.');rewind($output);$bytes=stream_get_contents($output);
            if($pdf&&!str_starts_with($bytes,'%PDF-'))throw new HttpError(503,'Invalid document response.');return $bytes;
        }finally{foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process)){proc_terminate($process);proc_close($process);}if(is_resource($output))fclose($output);if(is_resource($errors))fclose($errors);}
    }
    public function validate(array $design,string $type='bill'):array{if($design!==[]&&array_is_list($design))throw new HttpError(400,'Invalid design settings');return json_decode($this->run(['operation'=>'validate-design','type'=>$type,'design'=>(object)$design],false),true,512,JSON_THROW_ON_ERROR);}
}
final class Documents {
    private const DEFAULTS=['enabled'=>false,'primary'=>'#1d4ed8','text'=>'#0f172a','font'=>'Helvetica','fontSize'=>10,'logoPosition'=>'left','showLogo'=>true,'layout'=>'modern','businessName'=>'OM TIFFIN SERVICE','tagline'=>'Healthy • Fresh • Homemade','contact'=>'+91 70162 97983','footer'=>'Thank you for choosing OM Tiffin Service.','terms'=>'Payment due within 7 days. Meals once delivered cannot be refunded.','showQr'=>true,'signatureImage'=>'','upiId'=>'malaybarochiya-5@oksbi'];
    public function __construct(private readonly Store $store,private readonly PdfRenderer $renderer=new PdfRenderer(),private readonly DocumentOriginals $originals=new DocumentOriginals()){}
    public function settings():array {
        $saved=$this->store->first('documentdesigns',fn($d)=>($d['key']??null)==='documents');
        $signature=($saved['receipt']['signatureImage']??'')?:($saved['bill']['signatureImage']??'');
        return success(['bill'=>array_replace(self::DEFAULTS,$saved['bill']??[]),'receipt'=>array_replace(self::DEFAULTS,$saved['receipt']??[]),'salary'=>array_replace(self::DEFAULTS,['primary'=>'#163f35','text'=>'#18372e','showQr'=>false,'footer'=>'Thank you for your contribution to OM Tiffin Service.','terms'=>'This slip records a salary payment. Figures reflect the saved payment-time snapshot.'],$saved['salary']??[]),'pg'=>array_replace(self::DEFAULTS,['enabled'=>true,'primary'=>'#142d50','text'=>'#203b56','fontSize'=>11,'businessName'=>'OM PG','tagline'=>'MONTHLY ACCOMMODATION','contact'=>'','footer'=>'OM PG','terms'=>'This receipt records the payment and balance shown above.','showQr'=>false,'signatureImage'=>$signature,'logoImage'=>''],$saved['pg']??[]),'walk-in'=>array_replace(self::DEFAULTS,['enabled'=>true,'primary'=>'#152c52','showQr'=>false,'signatureImage'=>$signature],$saved['walk-in']??[]),'revision'=>$saved['revision']??0]);
    }
    public function update(array $body):array {
        if(!is_array($body['bill']??null)||!is_array($body['receipt']??null)||(array_key_exists('salary',$body)&&!is_array($body['salary']))||(array_key_exists('pg',$body)&&!is_array($body['pg'])))throw new HttpError(400,'Invalid design settings');
        $bill=$this->renderer->validate($body['bill']);$receipt=$this->renderer->validate($body['receipt']);$salary=array_key_exists('salary',$body)?$this->renderer->validate($body['salary'],'salary'):null;$pg=array_key_exists('pg',$body)?$this->renderer->validate($body['pg'],'pg'):null;$walkIn=isset($body['walk-in'])&&is_array($body['walk-in'])?$this->renderer->validate($body['walk-in']):null;$revision=$body['revision']??null;
        if(!is_int($revision)||$revision<0)throw new HttpError(400,'Invalid revision');
        return $this->store->transaction(function()use($bill,$receipt,$salary,$pg,$walkIn,$revision){
            $saved=$this->store->first('documentdesigns',fn($d)=>($d['key']??null)==='documents');
            if(($saved===null&&$revision!==0)||($saved!==null&&($revision===0||($saved['revision']??0)!==$revision)))throw new HttpError(409,'Settings changed on another device. Reload before saving.');
            $this->store->put('documentdesigns',array_replace($saved??[],['key'=>'documents','bill'=>$bill,'receipt'=>$receipt,'salary'=>$salary??($saved['salary']??[]),'pg'=>$pg??($saved['pg']??[]),'walk-in'=>$walkIn??($saved['walk-in']??[]),'revision'=>$revision+1]),$saved===null);return $this->settings();
        });
    }
    /** The authorized stamp and signature already saved for recovery letters and special orders. */
    private function signing(array $design):array {
        $assets=$this->store->all('recoveryassets')[0]??[];
        $images=[];
        foreach(['stamp','signature'] as $key)$images[$key]=match($assets['sources'][$key]??'invoice'){
            'upload'=>$assets['uploads'][$key]??'','invoice'=>$design[$key.'Image']??'',default=>''
        };
        if($images['signature']==='')$images['signature']=$design['signatureImage']??'';
        return $images;
    }
    public function bill(string $id,?string $customerId=null):array {
        $r=new ReadModels($this->store);$bill=$this->store->get('bills',$id);if(!$bill||($customerId!==null&&($bill['customer']??null)!==$customerId))throw new HttpError(404,'Bill not found.');
        // An archived PDF predates any approved adjustment, so render an adjusted invoice again.
        $bytes=empty($bill['extraAdjustments'])?$this->originals->restore('bill',$id,$bill['customer']):null;
        if ($bytes===null) {
            $customer=$this->store->get('tiffins',$bill['customer'])??[];$design=$this->settings()[1]['data']['bill'];
            $bytes=$this->renderer->run(['type'=>'bill','data'=>$r->hydrate('bills',$bill),'customer'=>$customer,'design'=>$design,'images'=>$this->signing($design)]);
        }
        return [200,new PdfResponse($bytes,'OM-Tiffin-Bill-'.preg_replace('/[^A-Za-z0-9_-]/','_',($bill['invoiceNo']??$id)).'.pdf')];
    }
    public function receipt(string $id,?string $customerId=null,bool $pilot=false):array {
        $r=new ReadModels($this->store);$payment=$this->store->get($pilot?RazorpayPilotBill::RECEIPTS:'payments',$id);if(!$payment||($customerId!==null&&($payment['customer']??null)!==$customerId))throw new HttpError(404,'Payment not found.');if(($payment['status']??'Success')!=='Success')throw new HttpError(409,'This payment is no longer approved. Its history is retained; an active receipt cannot be issued.');$bill=$this->store->get($pilot?RazorpayPilotBill::BILLS:'bills',$payment['bill'])??[];if(($pilot||($customerId!==null&&$bill))&&($bill['customer']??null)!==$payment['customer'])throw new HttpError(409,'Payment invoice needs review. Please contact OM Tiffin Service.');
        $bytes=$pilot?null:$this->originals->restore('receipt',$id,$payment['customer']);
        if ($bytes===null) {
            $payment=$r->hydrate('payments',$payment);$customer=$this->store->get('tiffins',$payment['customer'])??[];$payment['customer']=$customer;$payment['bill']=$bill?$r->hydrate('bills',$bill):[];
            $bytes=$this->renderer->run(['type'=>'receipt','data'=>$payment,'customer'=>$customer,'design'=>$this->settings()[1]['data']['receipt']]);
        }
        return [200,new PdfResponse($bytes,($pilot?'OM-Tiffin-Test-Receipt-':'OM-Tiffin-Receipt-').$id.'.pdf')];
    }
    public function financialReport(array $query,string $merchant=''):array {
        $data=($query['basis']??'')==='bill-period'?(new Expenses($this->store,$merchant))->financialData($query):(new Dashboard($this->store))->financialReport($query)[1]['data'];
        if(isset($data['snapshot'],$query['snapshot'])&&$data['snapshot']!==$query['snapshot'])throw new HttpError(409,'Financial activity changed. Refresh the report before downloading.');
        $brand=$this->settings()[1]['data']['bill'];
        return [200,new PdfResponse($this->renderer->run(['type'=>'financial-report','data'=>$data,'brand'=>['businessName'=>$brand['businessName']]]),'OM-Tiffin-Financial-Report.pdf')];
    }
    public function preview(array $body):array {
        $type=$body['type']??null;if(!in_array($type,['bill','receipt','salary','pg','walk-in'],true))throw new HttpError(400,'Invalid document type');if(!is_array($body['design']??null))throw new HttpError(400,'Invalid design settings');$design=$this->renderer->validate($body['design'],$type);
        if($type==='walk-in'){return [200,new PdfResponse($this->renderer->run(['type'=>'walk-in','data'=>['receiptNo'=>'PREVIEW-WI-001','paymentDate'=>'2026-11-14','paymentMethod'=>'UPI','amount'=>150,'orderTotalPaise'=>150000,'paidAfterPaise'=>15000,'remainingPaise'=>135000],'customer'=>['customerName'=>'Demo Customer'],'design'=>array_replace($design,['enabled'=>true])]),'Walk-in-Receipt-Preview.pdf')];}
        if($type==='pg'){$data=['receiptNo'=>'DEMO-PG-001','month'=>'2026-11','periodStart'=>'2026-10-29','periodEnd'=>'2026-11-28','date'=>'2026-10-28','method'=>'UPI','amountPaise'=>810000,'reference'=>'DEMO ONLY - no actual payment','snapshot'=>['name'=>'Demo PG Student','phone'=>'910000000000','feePaise'=>810000,'paidAfterPaise'=>810000,'pendingAfterPaise'=>0]];return [200,new PdfResponse($this->renderer->run(['type'=>'pg','data'=>$data,'design'=>array_replace($design,['enabled'=>true])]),'OM-PG-Receipt-Preview.pdf')];}
        if($type==='salary'){$data=['slipNo'=>'DEMO-SALARY-001','month'=>'2026-10','date'=>'2026-11-14','method'=>'Cash','amountPaise'=>3020000,'advanceRecoveredPaise'=>80000,'snapshot'=>['employee'=>['name'=>'Demo Employee','phone'=>'0000000000','joiningDate'=>'2026-10-15'],'payroll'=>['periodStart'=>'2026-10-15','periodEnd'=>'2026-11-14','accruedDays'=>31,'absentShifts'=>0,'grossPaise'=>3100000,'absenceDeductionPaise'=>0,'netPaise'=>3100000,'settings'=>['allowancePaise'=>0,'deductionPaise'=>0]],'paidAfterPaise'=>3100000,'balanceAfterPaise'=>0]];return [200,new PdfResponse($this->renderer->run(['type'=>'salary','data'=>$data,'design'=>array_replace($design,['enabled'=>true])]),'OM-Tiffin-Salary-Preview.pdf')];}
        $customer=['customerName'=>'Demo Customer','phone'=>'0000000000','address'=>'Demo address, Gandhinagar'];$bill=['invoiceNo'=>'PREVIEW-001','month'=>10,'year'=>2026,'cycle'=>'1','totalAmount'=>2400,'paidAmount'=>1200,'pendingAmount'=>1200,'status'=>'Partial','dailyDetails'=>[['date'=>'2026-10-10','breakfastQty'=>0,'lunchQty'=>1,'dinnerQty'=>1,'dailyTotal'=>240]]];$data=$type==='bill'?$bill:['receiptNo'=>'PREVIEW-001','paymentDate'=>'2026-10-10','amount'=>1200,'paymentMethod'=>'UPI','bill'=>$bill,'customer'=>$customer];
        return [200,new PdfResponse($this->renderer->run(['type'=>$type,'data'=>$data,'customer'=>$customer,'design'=>$design]+($type==='bill'?['images'=>$this->signing($design)]:[])),'OM-Tiffin-Preview.pdf')];
    }
}
