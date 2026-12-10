<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';

$pdo = new PDO('sqlite::memory:', options:[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$schema = file_get_contents(dirname(__DIR__).'/analytics-schema.sql');
$start = strpos($schema, 'CREATE TABLE');
$end = strpos($schema, '  INDEX');
$pdo->exec(rtrim(substr($schema, $start, $end - $start), ", \r\n").')');
$store = new WalletStore();
$admin = ['_id'=>str_repeat('a',24)];
$settings = ['analytics'=>['enabled'=>false, 'fullIpAdminIds'=>[$admin['_id']], 'ipEncryptionKey'=>str_repeat('a',32)]];
$analytics = new OMT\VisitorAnalytics($settings, $store);
(new ReflectionProperty($analytics, 'pdo'))->setValue($analytics, $pdo);
$cipher = (new ReflectionMethod($analytics, 'encryptIp'))->invoke($analytics, '192.0.2.45');
$statement = $pdo->prepare('INSERT INTO visitor_sessions(session_id,visitor_hash,ip_hash,ip_cipher,first_seen,last_activity,entry_page,last_page,user_agent,device_category,os_name,browser_name,browser_version,screen_resolution,viewport_resolution,orientation) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
foreach (['/plans_special%', '/plansXspecialZ'] as $i => $path) {
    $statement->execute(['session'.$i,'v','h',$cipher,'2026-12-10 02:00:00','2026-12-10 02:00:00','/',$path,'','Mobile','Android','Chrome','','360x800','360x800','portrait']);
}

$restricted = ['_id'=>str_repeat('b',24)];
denied(fn() => $analytics->logs([], $restricted, true), 403);
$masked = $analytics->logs(['path'=>'plans_special%', 'sort'=>'unsupported'], $restricted)[1];
check($masked['total'] === 1 && $masked['data'][0]['ip'] === '192.0.***.***', 'Literal path filtering preserves masking');
$export = $analytics->logs(['path'=>'plans_special%', 'page'=>2], $admin, true);
check(substr_count($export->text,"\r\n") === 2 && str_contains($export->text,'"192.0.2.45"')
    && str_contains($export->text,'"2026-12-10 07:30:00"') && str_contains($export->text,'"/plans_special%"'), 'Authorized OFF-state export ignores list page and contains the exact matching row');
check($analytics->trackingStatus()[1]['data']['enabled'] === false
    && (int)$pdo->query('SELECT COUNT(*) FROM visitor_sessions')->fetchColumn() === 2, 'No tracking or historical data changes');
echo "PASS Visitor Analytics CSV with native positional parameters, literal search, authorized access, masked logs, IST and tracking OFF.\n";
