<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/router.php';
final class HttpApplication {
    public function __construct(private readonly Router $router,private readonly ?Webhook $webhook=null,private readonly ?WhatsApp $whatsapp=null,private readonly bool $stagingOrigin=false){}
    public function handle(string $method,string $uri,array $headers,string $raw,array $query=[],array $form=[],array $files=[],array $context=[]):array {
        $headers=array_change_key_case($headers,CASE_LOWER);$method=strtoupper($method);
        $path = '';
        $response=['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff','Referrer-Policy'=>'same-origin'];
        try {
            $origin=$headers['origin']??null;
            if($origin!==null){
                $origins=['https://omtiffinservices.com','https://www.omtiffinservices.com'];if($this->stagingOrigin)$origins[]='https://omtiffinservices.com.aapnutaxsolutions.com';
                if(!in_array($origin,$origins,true))throw new HttpError(403,'Origin is not allowed.');
                $response['Access-Control-Allow-Origin']=$origin;$response['Vary']='Origin';$response['Access-Control-Allow-Credentials']='true';
            }
            if($method==='OPTIONS')return [204,[...$response,'Access-Control-Allow-Methods'=>'GET, POST, PUT, PATCH, DELETE, OPTIONS','Access-Control-Allow-Headers'=>'Content-Type, Authorization, X-Bill-ID, X-Payment-ID, Idempotency-Key','Access-Control-Max-Age'=>'600'],''];
            $path=parse_url($uri,PHP_URL_PATH);if(!is_string($path)||str_contains($path,"\0"))throw new HttpError(400,'Invalid request path.');
            if($method==='POST'&&in_array(rtrim($path,'/'),['/api/whatsapp/webhook','/whatsapp/webhook'],true)){if(!$this->webhook)throw new HttpError(503,'Webhook verification is unavailable.');$this->webhook->authenticate($raw,$headers['x-hub-signature-256']??null);}
            if($method==='POST'&&$path==='/api/whatsapp/send'){if(!$this->whatsapp)throw new HttpError(503,'WhatsApp service is unavailable.');$this->whatsapp->authenticate($headers['x-whatsapp-send-secret']??null);}
            if($method==='GET'&&in_array($path,['/','/api','/api/'],true))return $this->json(200,$response,['message'=>'OM Tiffin API']);
            $body=[];
            $contentType=strtolower(trim(explode(';',$headers['content-type']??'')[0]));
            if($method==='POST'&&$path==='/api/bills/send-whatsapp'&&$contentType==='multipart/form-data'){
                $body=$form;$body['_pdfBytes']=$files['pdf']??'';if(!is_string($body['_pdfBytes'])||strlen($body['_pdfBytes'])>10*1024*1024)throw new HttpError(413,'PDF file is too large.');$raw='';
            }
            if($method==='POST'&&$path==='/api/payments/send-whatsapp'&&$contentType==='application/pdf'){
                if(strlen($raw)>10*1024*1024)throw new HttpError(413,'PDF file is too large.');$body=['paymentId'=>$headers['x-payment-id']??'','_pdfBytes'=>$raw];$raw='';
            }
            if($raw!==''){
                $type=strtolower(trim(explode(';',$headers['content-type']??'')[0]));
                $limit=str_starts_with($path,'/api/document-design')?1200*1024:100*1024;
                if ($method==='POST' && $type==='application/json' && in_array($path,['/api/announcements/campaign-preview','/api/announcements/campaign-confirm'],true)) $limit=7*1024*1024;
                if (in_array($path,['/api/announcements/preview','/api/announcements/send'],true)) $limit=10*1024*1024;
                if ($method==='POST' && preg_match('~^/api/expenses/[a-f0-9]{24}/receipts$~D',$path) && $type==='application/json') $limit=3*1024*1024;
                if ($method==='POST' && $path==='/api/expenses/meta-statements' && $type==='application/json') $limit=3*1024*1024;
                if (in_array($method,['POST','PUT'],true)&&preg_match('~^/api/website-menu(?:/[a-f0-9]{24})?$~D',$path)) $limit=256*1024;
                if ($path==='/api/legal-recovery/assets' && $method==='POST') $limit=720*1024;
                if(strlen($raw)>$limit)throw new HttpError(413,'Request body is too large.');
                if($type==='application/json'){
                    try{$value=json_decode($raw,false,64,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpError(400,'Invalid JSON request.');}
                    if(!is_object($value))throw new HttpError(400,'JSON request must be an object.');
                    $body=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
                }elseif($type==='application/x-www-form-urlencoded'){parse_str($raw,$body);}
                else throw new HttpError(415,'Unsupported request content type.');
            }
            $token=null;$authorization=$headers['authorization']??'';
            if($authorization!==''){if(!preg_match('/^Bearer ([A-Za-z0-9._-]+)$/D',$authorization,$match))throw new HttpError(401,'Token Failed');$token=$match[1];}
            if ($method === 'POST' && in_array(rtrim($path, '/'), ['/api/razorpay/wallet/webhook', '/api/razorpay/bills/webhook','/api/razorpay/website/webhook'], true)) $context['rawWebhook'] = $raw;
            $data=$this->router->dispatch($method,$path,$query,$body,$token,$headers['idempotency-key']??null,[...$context,'headers'=>$headers]);
            if($data instanceof CsvResponse)return [200,[...$response,'Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>'attachment; filename="'.$data->filename.'"'],$data->text];
            [$status,$data]=$data;
            if($status===204)return [204,$response,''];
            if($data instanceof TextResponse)return [$status,[...$response,'Content-Type'=>'text/plain; charset=utf-8'],$data->text];
            if($data instanceof BinaryResponse)return [$status,[...$response,'Content-Type'=>$data->mime,'Content-Disposition'=>'attachment','Content-Length'=>(string)strlen($data->bytes)],$data->bytes];
            if($data instanceof PdfResponse)return [$status,[...$response,'Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$data->filename.'"','Content-Length'=>(string)strlen($data->bytes)],$data->bytes];
            $this->logSecuritySignal($status, $method, $path);
            return $this->json($status,$response,$data);
        }catch(HttpError $e){$this->logSecuritySignal($e->status,$method,is_string($path)?$path:'');return $this->json($e->status,$response,['success'=>false,'message'=>$e->getMessage(),...$e->details]);}
        catch(\Throwable){error_log('OM_TIFFIN_RUNTIME REQUEST_FAILED');return $this->json(500,$response,['success'=>false,'message'=>'Unable to complete request.']);}
    }
    private function logSecuritySignal(int $status, string $method, string $path): void {
        if ($method !== 'POST' || !in_array($status, [400, 401, 403, 409, 423, 429], true)) return;
        $path = rtrim($path, '/');
        $signal = match (true) {
            in_array($path, ['/api/admin/login', '/api/customer-auth/login', '/api/employee-auth/login'], true) => 'LOGIN_REJECTED',
            preg_match('~^/api/(?:customer-auth|employee-auth)/.+/(?:send-otp|verify-otp)$~D', $path) === 1 => 'OTP_REJECTED',
            $path === '/api/whatsapp/webhook' => 'META_WEBHOOK_REJECTED',
            in_array($path, ['/api/razorpay/wallet/webhook', '/api/razorpay/bills/webhook'], true) => 'RAZORPAY_WEBHOOK_REJECTED',
            str_starts_with($path, '/api/customer-portal/wallet/razorpay/') => 'WALLET_CHECKOUT_REJECTED',
            default => null,
        };
        if ($signal !== null) error_log('OM_TIFFIN_SECURITY '.$signal.' '.$status);
    }
    private function json(int $status,array $headers,mixed $data):array{return [$status,[...$headers,'Content-Type'=>'application/json; charset=utf-8'],json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)];}
}
