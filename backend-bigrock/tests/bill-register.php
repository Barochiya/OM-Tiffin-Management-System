<?php
declare(strict_types=1);
require dirname(__DIR__).'/http.php';

final class BillRegisterFixture extends OMT\Store {
    public array $collections=[];
    public int $reads=0;
    public function __construct(){}
    public function all(string $collection):array {
        ++$this->reads;
        return $this->collections[$collection]??[];
    }
}

function expectRegister(bool $ok):void {
    if (!$ok) throw new RuntimeException('Bill register regression');
}

$store=new BillRegisterFixture();
$read=new OMT\ReadModels($store);
$empty=$read->billRegister([])[1];
expectRegister($empty['data']===[] && $empty['page']===1 && $empty['total']===0);
foreach (['0','-4','2.5','1e5','100000000',['1']] as $invalid) {
    try {
        $read->billRegister(['page'=>$invalid]);
        throw new RuntimeException('Invalid page accepted');
    } catch (OMT\HttpError $e) { expectRegister($e->getMessage()==='Invalid bill page.'); }
}
$store->collections['tiffins']=[['_id'=>'member','customerName'=>'Fixture','phone'=>'private']];
for ($i=0;$i<52;$i++) {
    $store->collections['bills'][]=[
        '_id'=>(string)$i,'invoiceNo'=>'N'.$i,'customer'=>$i===2?'other':'member',
        'year'=>2026,'month'=>3,'createdAt'=>gmdate('c',1700000000+intdiv($i,2)),
        'totalAmount'=>100.25+$i,'status'=>'Partial','pendingAmount'=>25,
        'whatsappDelivery'=>['status'=>'delivered','messageId'=>'private'],
    ];
}
$original=$store->collections;
$legacy=$read->bills()[1]['data'];
$pages=[];
foreach (['1','2','3'] as $page) {
    $store->reads=0;
    $result=$read->billRegister(['page'=>$page])[1];
    expectRegister($store->reads===2 && $result['total']===52 && $result['pages']===3);
    expectRegister(count($result['data'])===($page==='3'?2:25));
    array_push($pages,...$result['data']);
}
foreach ($pages as $i=>$item) {
    foreach (['_id','invoiceNo','year','month','totalAmount','status'] as $field) {
        expectRegister($item[$field]===$legacy[$i][$field]);
    }
    expectRegister(($item['customer']['customerName']??null)===($legacy[$i]['customer']['customerName']??null));
    expectRegister($item['whatsappDelivery']===['status'=>'delivered','eventKey'=>null]);
    expectRegister(!isset($item['customer']['phone']) && !isset($item['pendingAmount']));
}
expectRegister($read->billRegister(['page'=>'75'])[1]['page']===3);
expectRegister(count($read->bills('other')[1]['data'])===1 && $original===$store->collections);
$app=new OMT\HttpApplication(new OMT\Router($store,['JWT_SECRET'=>'synthetic-admin-secret','CUSTOMER_JWT_SECRET'=>'synthetic-customer-secret','migration'=>['writesEnabled'=>false]]));
expectRegister($app->handle('GET','/api/bills?view=register&page=1',[],'')[0]===401);
echo "Bill register pagination, ordering, amounts, projection, ownership and session boundary OK\n";
