<?php
declare(strict_types=1);
require dirname(__DIR__).'/http.php';
final class HttpStore extends OMT\Store {
    public function __construct(){}
    public function all(string $c):array{return [];}
    public function get(string $c,string $id):?array{return null;}
}
$app=new OMT\HttpApplication(new OMT\Router(new HttpStore(),['JWT_SECRET'=>'synthetic-admin-secret','CUSTOMER_JWT_SECRET'=>'synthetic-customer-secret','migration'=>['writesEnabled'=>false]]));
function check(bool $test):void{if(!$test)throw new RuntimeException('HTTP boundary assertion failed');}
check($app->handle('GET','/api',[],'')[0]===200);
$cors=$app->handle('OPTIONS','/api/payments',['Origin'=>'https://www.omtiffinservices.com'],'');check($cors[0]===204&&$cors[1]['Access-Control-Allow-Origin']==='https://www.omtiffinservices.com');
check($app->handle('GET','/api',['Origin'=>'https://attacker.invalid'],'')[0]===403);
foreach(['{broken','[]','null','"scalar"']as $raw)check($app->handle('POST','/api/admin/login',['Content-Type'=>'application/json'],$raw)[0]===400);
check($app->handle('POST','/api/admin/login',['Content-Type'=>'application/json'],str_repeat(' ',102401))[0]===413);
check($app->handle('POST','/api/admin/login',['Content-Type'=>'text/plain'],'hello')[0]===415);
check($app->handle('GET','/api/payments',['Authorization'=>'Basic password'],'')[0]===401);
check($app->handle('GET','/api/payments',[],'')[0]===401);
check($app->handle('GET','/api/operational-status/security',[],'')[0]===401);
check($app->handle('GET','/api/missing',[],'')[0]===404);
check(!str_contains($app->handle('GET','/api/payments',[],'')[2],'password'));

$secrets = ['razorpayWallet'=>['webhookSecret'=>str_repeat('a',32)], 'razorpayBills'=>['webhookSecret'=>str_repeat('b',32)]];
$checks = (new OMT\OperationalStatus($secrets, new HttpStore()))->security()[1]['data'];
check($checks['sessionExpiryRequired'] && $checks['razorpayWebhookSecretsDistinct'] && strtotime($checks['checkedAt']) !== false);
$secrets['razorpayBills'] = $secrets['razorpayWallet'];
check(!(new OMT\OperationalStatus($secrets, new HttpStore()))->security()[1]['data']['razorpayWebhookSecretsDistinct']);
echo "PASS HTTP boundary: strict OM origins, preflight, JSON object/size/type limits, authorization, missing routes, no secret disclosure.\n";

foreach(['/api/payments/123/reverse','/api/bills/123/cancel','/api/wallets/123/adjustments','/api/payments/approve-whatsapp-payment']as $path)check($app->handle('POST',$path,['Content-Type'=>'application/json'],'{}')[0]===401);
check($app->handle('GET','/api/dashboard/financial-report',[],'')[0]===401);
echo "PASS financial write and reconciliation routes reject unauthenticated callers before side effects.\n";

check($app->handle("GET","/api/dashboard/financial-report/pdf",[],"")[0]===401);

check($app->handle('GET','/api/expenses',[],'')[0]===401);
check($app->handle('GET','/api/expense-categories',[],'')[0]===401);
check($app->handle('PUT','/api/expense-categories',['Content-Type'=>'application/json'],'{}')[0]===401);
check($app->handle('POST','/api/expenses',['Content-Type'=>'application/json'],'{}')[0]===401);
check($app->handle('PUT','/api/expenses/123',['Content-Type'=>'application/json'],'{}')[0]===401);
check($app->handle('POST','/api/expenses/123/cancel',['Content-Type'=>'application/json'],'{}')[0]===401);
