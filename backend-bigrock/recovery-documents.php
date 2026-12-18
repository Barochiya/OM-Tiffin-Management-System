<?php
declare(strict_types=1);
namespace OMT;

final class RecoveryDocuments {
    private const OWNER='919409380470';
    private const LANG=['gu'=>'gu','hi'=>'hi','en'=>'en_US'];
    private const TEMPLATES=[
        'gu'=>['name'=>'om_payment_recovery_notice_gujarati','id'=>'1174597102103674'],
        'hi'=>['name'=>'_om_payment_recovery_notice_hindi','id'=>'1044579791288716'],
        'en'=>['name'=>'om_payment_recovery_notice_english','id'=>'2339404223502508']
    ];
    private const SETTINGS='recoveryassets';
    private const ARCHIVE='recoverypdfs';
    private const MESSAGES=[
        'gu'=>"નમસ્તે {{1}},\n\nOM Tiffin Serviceના રેકોર્ડ મુજબ આપની ₹{{2}}ની રકમ બાકી છે.\n\nનોટિસ નંબર: {{3}}\nપેમેન્ટની અંતિમ તારીખ: {{4}}\n\nકૃપા કરીને સાથે જોડેલી નોટિસ વાંચી નિયત તારીખ સુધીમાં બાકી રકમ ચૂકવશો.\n\nજો પેમેન્ટ કરી દીધું હોય અથવા રકમ અંગે કોઈ વાંધો હોય, તો અમારો સંપર્ક કરશો.\n\nOM TIFFIN SERVICE",
        'hi'=>"नमस्ते {{1}},\n\nOM Tiffin Service के रिकॉर्ड के अनुसार आपकी ₹{{2}} की राशि बकाया है।\n\nनोटिस नंबर: {{3}}\nभुगतान की अंतिम तारीख: {{4}}\n\nकृपया संलग्न नोटिस पढ़कर निर्धारित तारीख तक बकाया राशि का भुगतान करें।\n\nयदि भुगतान कर दिया है या राशि के संबंध में कोई आपत्ति है, तो कृपया हमसे संपर्क करें।\n\nOM TIFFIN SERVICE",
        'en'=>"Dear {{1}},\n\nAs per our records, an amount of ₹{{2}} is outstanding for your OM Tiffin Service account.\n\nNotice No.: {{3}}\nPayment Deadline: {{4}}\n\nPlease review the attached notice and clear the outstanding amount by the specified date.\n\nIf you have already paid or dispute the amount, please contact us.\n\nOM TIFFIN SERVICE"
    ];
    public function __construct(private Store $store,private LegalRecovery $legal,private array $approval=[],private PdfRenderer $renderer=new PdfRenderer()){}

    public function templateStatus(string $language,callable $read):array {
        $target=self::TEMPLATES[$language]??throw new HttpError(400,'Unsupported language.');
        $result=$read($target['name']);
        $status=is_array($result['data']??null)&&empty($result['paging']['next'])?'Not Found':'Unverified';
        $locale=null;
        $matches=false;
        foreach($result['data']??[] as $row){
            if(($row['id']??null)!==$target['id']||($row['name']??null)!==$target['name'])continue;
            $locale=$row['language']??null;
            $status=match($row['status']??null){
                'APPROVED'=>'Approved','PENDING','IN_APPEAL'=>'In Review','PAUSED'=>'Paused',
                'REJECTED'=>'Rejected','DISABLED'=>'Disabled',default=>'Unverified'
            };
            $parts=array_column($row['components']??[],null,'type');
            $normalize=static fn($text)=>preg_replace('/\s+/u',' ',trim($text));
            $matches=$locale===self::LANG[$language]&&($row['category']??null)==='UTILITY'
                &&($row['parameter_format']??null)==='POSITIONAL'
                &&count($row['components']??[])===3&&($parts['HEADER']['format']??null)==='DOCUMENT'
                &&($parts['FOOTER']['text']??null)==='OM TIFFIN SERVICE'
                &&$normalize(($parts['BODY']['text']??'').' OM TIFFIN SERVICE')===$normalize(self::MESSAGES[$language]);
            break;
        }
        return success($target+compact('locale','status','matches')+['expected'=>self::LANG[$language],'sendEnabled'=>false]);
    }

    private function bill():array {
        return (new Documents($this->store))->settings()[1]['data']['bill'];
    }

    public function assets():array {
        $bill=$this->bill();
        $saved=$this->store->all(self::SETTINGS)[0]??[];
        return success(['revision'=>$saved['revision']??0,
            'invoice'=>['signature'=>$bill['signatureImage']??'','stamp'=>$bill['stampImage']??''],
            'sources'=>$saved['sources']??['signature'=>'none','stamp'=>'none'],
            'uploads'=>$saved['uploads']??['signature'=>'','stamp'=>'']]);
    }

    public function saveAssets(array $body,string $actor):array {
        $sources=$uploads=[];
        foreach(['signature','stamp'] as $key){
            $source=$body['sources'][$key]??null;
            $image=$body['uploads'][$key]??'';
            if(!in_array($source,['none','invoice','upload'],true)||!is_string($image)||strlen($image)>350000)
                throw new HttpError(400,'Choose a valid asset source.');
            if($image!=='')$this->renderer->run(['type'=>'recovery-image','image'=>$image],false);
            if($source==='upload'&&!$image)throw new HttpError(400,'Upload an authorized image first.');
            $sources[$key]=$source;
            $uploads[$key]=$image;
        }
        return $this->store->transaction(function()use($sources,$uploads,$body,$actor){
            $this->store->prepareCollections([self::SETTINGS,'recoveryassetaudit']);
            $current=$this->assets()[1]['data'];
            if(($body['revision']??null)!==$current['revision'])throw new HttpError(409,'Settings changed. Reload before saving.');
            foreach($sources as $key=>$source)
                if($source==='invoice'&&!$current['invoice'][$key])throw new HttpError(409,'Invoice asset unavailable.');
            $old=$this->store->all(self::SETTINGS)[0]??[];
            $revision=$current['revision']+1;
            $this->store->put(self::SETTINGS,array_replace($old,compact('sources','uploads','revision')),!$old);
            $this->store->put('recoveryassetaudit',['actor'=>$actor,'revision'=>$revision,'sources'=>$sources,
                'hashes'=>array_map(fn($v)=>hash('sha256',$v),$uploads),'at'=>gmdate('c')],true);
            return success(['revision'=>$revision]);
        });
    }

    private function sample(string $language):array {
        if(!isset(self::LANG[$language]))throw new HttpError(400,'Unsupported language.');
        $sampleDate=new \DateTimeImmutable('2026-12-17',new \DateTimeZone('Asia/Kolkata'));
        $date=$sampleDate->format('Y-m-d');
        return ['sample'=>true,'language'=>$language,'date'=>$date,'deadline'=>$sampleDate->modify('+7 days')->format('Y-m-d'),
            'amount'=>125050,'status'=>'Sample','snapshot'=>['name'=>'Sample Customer',
            'bills'=>[['invoice'=>'SAMPLE-01','period'=>$date,'issued'=>$date,'total'=>150050,'paid'=>25000,'balance'=>125050,'due'=>null]]]];
    }

    private function verified(array $b,string $actor):array {
        return $this->legal->change(['action'=>'verify','id'=>$b['id']??null,'revision'=>$b['revision']??null],$actor)[1]['data'];
    }

    private function payload(array $d):array {
        $bill=$this->bill();
        $design=$this->store->first('documentdesigns',fn($v)=>($v['key']??'')==='documents');
        if(empty($design['bill']['contact']))$bill['contact']='+91 9409380470';
        return ['type'=>'recovery','data'=>['brand'=>['name'=>mb_substr($bill['businessName'],0,32),'contact'=>mb_substr($bill['contact'],0,50)],
            ...array_intersect_key($d,array_flip(['snapshot','language','status','date','deadline','amount','sample','number','assets','reference']))]];
    }

    private function response(array $d,string $bytes,bool $canIssue=false):array {
        $lang=$d['language'];
        $number=$d['number']??(!empty($d['sample'])?'SAMPLE-001':($d['reference']??'DRAFT'));
        $message=strtr(self::MESSAGES[$lang],['{{1}}'=>$d['snapshot']['name'],'{{2}}'=>number_format($d['amount']/100,2,'.',''),
            '{{3}}'=>$number,'{{4}}'=>implode('/',array_reverse(explode('-',$d['deadline'])))]);
        return success(['pdf'=>base64_encode($bytes),'reference'=>$d['number']??$d['reference']??$number,
            'template'=>self::TEMPLATES[$lang],'canIssue'=>$canIssue,'language'=>self::LANG[$lang],'message'=>(!empty($d['sample'])?"SAMPLE — NOT A LEGAL NOTICE\n\n":'').$message]);
    }

    private function signingAssets():array {
        $a=$this->assets()[1]['data'];
        $result=[];
        foreach($a['sources'] as $k=>$source)$result[$k]=match($source){
            'invoice'=>$a['invoice'][$k],'upload'=>$a['uploads'][$k],default=>''
        };
        return $result;
    }

    // Private, per-draft clearance. Never trust flags, wording or images in a browser request.
    private function cleared(array $d,string $actor,array $images):bool {
        $gate=$this->approval[$d['_id']]??[];
        if(empty($gate['policyClearance'])||empty($gate['assetsVerified'])||empty($gate['legalReview'])||empty($gate['ownerAuthorization'])||($gate['admin']??null)!==$actor
            ||empty($images['signature'])||empty($images['stamp'])||empty($d['snapshot']['address'])||empty($d['snapshot']['phone']))return false;
        foreach($d['snapshot']['bills'] as $b)if(!$b['due']||!$b['issued'])return false;
        $script=dirname(__DIR__).'/render/backend/utils/recoveryPdf.js';
        if(!is_file($script))return false;
        $binding=hash('sha256',json_encode([$this->payload($d),$images,$d['revision'],hash_file('sha256',$script)],JSON_THROW_ON_ERROR));
        return hash_equals($binding,(string)($gate['reviewedSha256']??''));
    }

    public function preview(array $b,string $actor):array {
        if(($b['sample']??false)===true){
            $d=$this->sample(is_string($b['language']??null)?$b['language']:'');
            return $this->response($d,$this->renderer->run($this->payload($d)));
        }
        if(!is_string($b['id']??null)||!preg_match('/^[a-f0-9]{24}$/D',$b['id']))throw new HttpError(400,'Select a notice.');
        $row=$this->store->get('recoverydrafts',$b['id'])??throw new HttpError(404,'Notice unavailable.');
        if($row['status']==='Issued'){
            $file=$this->store->get(self::ARCHIVE,$row['_id']);
            $bytes=base64_decode($file['pdf']??'',true);
            if(!$bytes||!hash_equals($row['digest'],hash('sha256',$bytes)))throw new HttpError(409,'Archive verification failed.');
            return $this->response($row,$bytes);
        }
        $d=$this->verified($b,$actor);
        // Only authenticated, revalidated drafts are retained. Samples never reach storage.
        $payload=$this->payload($d);
        $cacheId=substr(hash('sha256',json_encode([$d['_id'],$d['revision'],$payload,3],JSON_THROW_ON_ERROR)),0,24);
        $saved=$this->store->get('recoverydraftpdfs',$cacheId);
        if($saved){
            $bytes=base64_decode($saved['pdf'],true);
            if(!$bytes||$saved['draft']!==$d['_id']||!hash_equals($saved['digest'],hash('sha256',$bytes)))
                throw new HttpError(409,'Draft verification failed.');
        }else{
            $bytes=$this->renderer->run($payload);
            $this->store->transaction(function()use($cacheId,$bytes,$d,$actor,$b){
                $this->verified($b,$actor);
                if($this->store->get('recoverydraftpdfs',$cacheId))return;
                $this->store->prepareCollections(['recoverydraftpdfs']);
                $this->store->put('recoverydraftpdfs',['_id'=>$cacheId,'draft'=>$d['_id'],'revision'=>$d['revision'],
                    'actor'=>$actor,'pdf'=>base64_encode($bytes),'digest'=>hash('sha256',$bytes)],true);
            });
        }
        return $this->response($d,$bytes,$this->cleared($d,$actor,$this->signingAssets()));
    }

    public function issue(array $body,string $actor):array {
        if(!$this->approval||($body['confirm']??null)!==true)throw new HttpError(403,'Formal issuance has not been authorized.');
        return $this->store->transaction(function()use($body,$actor){
            $d=$this->verified($body,$actor);
            $images=$this->signingAssets();
            if(!$this->cleared($d,$actor,$images))throw new HttpError(403,'Approval does not match this revision.');
            $prefix='OMTS-LN-'.str_replace('-','',substr($d['date'],0,7)).'-';
            $last=0;
            foreach($this->store->all('recoverydrafts') as $prior){
                if(($prior['status']??'')!=='Issued')continue;
                if(array_intersect($d['ids'],$prior['ids']))throw new HttpError(409,'Invoice already issued.');
                if(str_starts_with($prior['number'],$prefix))$last=max($last,(int)substr($prior['number'],strlen($prefix)));
            }
            $d['number']=$prefix.str_pad((string)($last+1),4,'0',STR_PAD_LEFT);
            $d['status']='Issued';
            $bytes=$this->renderer->run($this->payload($d+['assets'=>$images]));
            $d['digest']=hash('sha256',$bytes);
            $this->store->prepareCollections([self::ARCHIVE]);
            $this->store->put(self::ARCHIVE,['_id'=>$d['_id'],'pdf'=>base64_encode($bytes),'digest'=>$d['digest']],true);
            $d['audit'][]=['actor'=>$actor,'action'=>'signed','at'=>gmdate('c'),'approval'=>$this->approval[$d['_id']],'digest'=>$d['digest']];
            $d['revision']++;
            $this->store->put('recoverydrafts',$d);
            return success(['number'=>$d['number']]);
        });
    }

    public function sendSample(array $body):array {
        if(!is_string($body['language']??null)||array_diff(array_keys($body),['language'])||!isset(self::LANG[$body['language']??'']))
            throw new HttpError(400,'Only an owner sample language may be selected.');
        // No transport, queue or alternate recipient until Meta explicitly clears this use.
        throw new HttpError(403,'Sample to +'.self::OWNER.' blocked. Policy eligibility, template approval and recipient permissions are unverified.');
    }
}
