<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
umask(0077);
require_once __DIR__.'/config.php';
require_once __DIR__.'/http.php';
require_once __DIR__.'/catalog.php';
require_once __DIR__.'/store.php';
require_once __DIR__.'/expense-categories.php';
require_once __DIR__.'/expense-classification.php';

function verifyExpenseBackup(string $private,string $candidate,array $plan):void {
    $root=realpath(dirname($private).'/backups');
    $backup=realpath($candidate);
    if (!$root||!$backup||dirname($backup)!==$root||(fileperms($backup)&0077)!==0) {
        throw new RuntimeException('Use the private directory of a verified OM Tiffin backup.');
    }
    $manifest=json_decode(file_get_contents($backup.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
    $verification=json_decode(file_get_contents($backup.'/verification.json'),true,512,JSON_THROW_ON_ERROR);
    $table=array_column($manifest['tables'],null,'name')['omt_documents']??null;
    $archive=$backup.'/omt_documents.jsonl.gz';
    if (($manifest['database']??null)!=='maapn1f6_omtiffin'||!($verification['restoreProbe']['allValuesMatched']??false)||
        !$table||!is_file($archive)||!hash_equals($table['fileSha256'],hash_file('sha256',$archive))) {
        throw new RuntimeException('The expense backup or its isolated restore verification did not pass.');
    }
    $remaining=array_column($plan['proposed'],'fingerprint','id');
    $stream=gzopen($archive,'rb');
    if (!$stream) throw new RuntimeException('The verified document archive could not be opened.');
    try {
        while ($remaining&&($line=gzgets($stream))!==false) {
            $row=json_decode($line,true,512,JSON_THROW_ON_ERROR);
            if (base64_decode($row['collection_name'],true)!=='businessexpenses') continue;
            $id=base64_decode($row['id'],true);
            if (!isset($remaining[$id])) continue;
            $document=json_decode(base64_decode($row['document'],true),true,512,JSON_THROW_ON_ERROR);
            if (!hash_equals($remaining[$id],hash('sha256',json_encode($document,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)))) {
                throw new RuntimeException('A backed-up expense differs from the approved preview.');
            }
            unset($remaining[$id]);
        }
    } finally {
        gzclose($stream);
    }
    if ($remaining) throw new RuntimeException('The backup does not cover all proposed expense changes.');
}

$operation=$argv[1]??'';
try {
    if (!in_array($operation,['preview','apply','rollback'],true)||empty($argv[2])) {
        throw new RuntimeException('Use preview|apply|rollback with a private plan filename. Apply and rollback also require its SHA-256.');
    }
    $config=getenv('OMTIFFIN_CONFIG');
    if (!$config || !is_file($config)) throw new RuntimeException('Set OMTIFFIN_CONFIG to the verified private runtime configuration.');
    $private=realpath(dirname($config));
    $directory=realpath(dirname($argv[2]));
    if (!$private||!$directory||($directory!==$private&&!str_starts_with($directory,$private.DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('Use a plan file inside the verified private configuration directory.');
    }
    $planFile=$directory.DIRECTORY_SEPARATOR.basename($argv[2]);
    if (is_link($planFile)) throw new RuntimeException('Plan file must not be a symbolic link.');
    $pdo=OMT\db();
    $store=new OMT\Store($pdo);
    if ($operation==='preview') {
        $plan=OMT\HistoricalExpenseClassification::preview($store);
        $json=json_encode($plan,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
        $out=fopen($planFile,'xb');
        if (!$out) throw new RuntimeException('Choose a fresh private plan filename.');
        try {
            if (fwrite($out,$json)!==strlen($json)||!fflush($out)||!fsync($out)) throw new RuntimeException('Could not persist the complete classification plan.');
        } finally {
            fclose($out);
        }
        $result=array_diff_key($plan,['proposed'=>true])+['proposed'=>count($plan['proposed']),'sha256'=>hash('sha256',$json)];
    } else {
        if (!is_file($planFile)||(fileperms($planFile)&0077)!==0) throw new RuntimeException('A private, verified plan is required.');
        $json=file_get_contents($planFile);
        if ($json===false||!hash_equals(hash('sha256',$json),$argv[3]??'')) throw new RuntimeException('Plan checksum mismatch.');
        $plan=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        if ($operation==='apply') verifyExpenseBackup($private,$argv[4]??'',$plan);
        $result=OMT\HistoricalExpenseClassification::change($store,$pdo,$plan,$operation==='rollback');
    }
    echo json_encode(['operation'=>$operation]+$result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    // Avoid leaking database configuration or record details through CLI errors.
    fwrite(STDERR,($error instanceof PDOException?'Database operation failed. Inspect private server logs.':$error->getMessage()).PHP_EOL);
    exit(1);
}
