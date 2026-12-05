<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/http.php';
require_once dirname(__DIR__).'/catalog.php';
require_once dirname(__DIR__).'/store.php';
require_once dirname(__DIR__).'/expense-categories.php';
require_once dirname(__DIR__).'/expense-classification.php';

$socket=getenv('OMT_CLASSIFICATION_TEST_SOCKET');
if (!$socket) {
    echo "SKIP classification SQL. Supply an isolated test socket to exercise real MySQL.\n";
    exit;
}
if (!preg_match('#^/tmp/omt-classification\.[a-zA-Z0-9]+/mysql\.sock$#D',$socket)) {
    throw new RuntimeException('Refusing a socket outside a disposable classification fixture.');
}
$pdo=new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4','root','',[PDO::ATTR_EMULATE_PREPARES=>false]);
$pdo->exec('CREATE DATABASE finance_classification_fixture');
$pdo->exec('USE finance_classification_fixture');
$pdo->exec("CREATE TABLE omt_documents (collection_name VARCHAR(64), id CHAR(24), document JSON NOT NULL, revision BIGINT NOT NULL, updated_at DATETIME(3) NOT NULL, PRIMARY KEY (collection_name,id))");
$insert=$pdo->prepare("INSERT INTO omt_documents VALUES ('businessexpenses',?,?,1,'2026-11-30')");
$id='000000000000000000000001';
$ambiguous='000000000000000000000002';
$insert->execute([$id,json_encode(['_id'=>$id,'amountPaise'=>220000,'category'=>'groceries','title'=>'તેલ','date'=>'2026-11-30'])]);
$insert->execute([$ambiguous,json_encode(['_id'=>$ambiguous,'amountPaise'=>50000,'category'=>'utilities','title'=>'Gas Bill','note'=>'Gas Cylinder'])]);
$store=new OMT\Store($pdo);
$before=$store->all('businessexpenses');
$plan=OMT\HistoricalExpenseClassification::preview($store);
$expect=static function(bool $match):void {if (!$match) throw new RuntimeException('Synthetic classification did not reconcile');};
$expect($plan['activeTotalPaise']===270000&&count($plan['proposed'])===1&&$plan['uncertain']===1);
$applied=OMT\HistoricalExpenseClassification::change($store,$pdo,$plan,false);
$expect($applied['changed']===1&&$store->get('businessexpenses',$id)['subcategory']==='groceries/oil');
$expect(OMT\HistoricalExpenseClassification::change($store,$pdo,$plan,false)['unchanged']===1);
$expect(OMT\HistoricalExpenseClassification::change($store,$pdo,$plan,true)['changed']===1);
$expect($store->all('businessexpenses')===$before);
$edit=$pdo->prepare("UPDATE omt_documents SET document=JSON_SET(document,'$.amountPaise',220001) WHERE collection_name='businessexpenses' AND id=?");
$edit->execute([$id]);
$changed=$store->all('businessexpenses');
$denied=false;
try {OMT\HistoricalExpenseClassification::change($store,$pdo,$plan,false);}
catch (RuntimeException) {$denied=true;}
$expect($denied&&$store->all('businessexpenses')===$changed);
echo "PASS synthetic MySQL classification apply, repeat, targeted rollback, protected financial fields and concurrent edit rejection.\n";
