<?php
declare(strict_types=1);
namespace OMT;
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/config.php';
require_once __DIR__.'/router.php';
try {
    // Activation is a private, deployment-specific control, never a field from the import.
    $cfg=config();
    $scope=$cfg['metaBilling']??[];
    if (($scope['enabled']??false)!==true || !isset($scope['account'],$scope['activation'])) throw new \RuntimeException();
    $root=dirname(getenv('OMTIFFIN_CONFIG')?:dirname(__DIR__).'/private/config.local.json').'/meta-evidence';
    $name=$argv[1]??'';
    if (!preg_match('/^[A-Za-z0-9_-]{4,80}$/D',$name)) throw new \RuntimeException();
    foreach (['pdf','json'] as $ext) {
        $file="$root/$name.$ext";
        if (!is_file($file)||is_link($file)||(fileperms($file)&0077)!==0) throw new \RuntimeException();
    }
    $pdf="$root/$name.pdf";
    $input=json_decode(file_get_contents("$root/$name.json"),true,16,JSON_THROW_ON_ERROR);
    if (file_get_contents($pdf,false,null,0,5)!=='%PDF-' || !hash_equals(hash_file('sha256',$pdf),$input['sha256']??''))
        throw new \RuntimeException();
    $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $posted=(new MetaCharges(new Store(db())))->reconcile($input,$scope['account'],$scope['activation'],$input['sha256'],$today);
    echo $posted?"Reconciled.\n":"Already reconciled.\n";
} catch (\Throwable $error) {
    fwrite(STDERR,"Pending verification. Check activation, evidence, amount, duplicate references and period.\n");
    exit(1);
}
