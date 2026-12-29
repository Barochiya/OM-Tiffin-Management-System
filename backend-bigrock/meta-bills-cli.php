<?php
declare(strict_types=1);
namespace OMT;
// Private operator command. Lists what would be recorded. Writes only with --apply.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/config.php';
require_once __DIR__.'/router.php';
try {
    $input=json_decode(file_get_contents($argv[1]??''),true,16,JSON_THROW_ON_ERROR);
    $account=config()['WHATSAPP_BUSINESS_ACCOUNT_ID']??MetaCharges::ACCOUNT;
    $result=(new MetaCharges(new Store(db())))->importBills($input,$account,($argv[2]??'')==='--apply');
    $rupees=fn($p)=>number_format($p/100,2,'.','');
    foreach ($result['rows'] as $r) echo implode(' | ',[$r['result'],$r['sourceDate'],$r['reference']??'no invoice ID',($r['totalPaise']<0?'refunded ':'paid ').$rupees(abs($r['totalPaise'])),$r['reason']??$r['status']]).PHP_EOL;
    echo ($result['applied']?'Recorded ':'Would record ').$result['new'].', duplicates '.$result['same'].', held '.$result['held'].PHP_EOL;
    echo 'Net cash paid to Meta INR '.$rupees($result['cashPaise']).', expense added INR 0.00'.PHP_EOL;
} catch (\Throwable $e) {
    fwrite(STDERR,'STOPPED, nothing recorded. '.($e instanceof HttpError?$e->getMessage():'Check the file and private configuration.').PHP_EOL);
    exit(1);
}
