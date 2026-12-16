<?php
declare(strict_types=1);
require dirname(__DIR__).'/storage-telemetry.php';

if (DIRECTORY_SEPARATOR === '\\') {
    // The application runs on BigRock Linux. POSIX privacy checks run in CI.
    echo "SKIP POSIX storage telemetry on Windows.\n";
    exit;
}

$private = sys_get_temp_dir().'/omt-storage-'.bin2hex(random_bytes(8));
if (!mkdir($private, 0700)) throw new RuntimeException('Unable to create storage fixture');
$write = static function (string $name, array|string $data) use ($private): void {
    $path = $private.'/'.$name;
    file_put_contents($path, is_array($data) ? json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL : $data);
    chmod($path, 0600);
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$revision = str_repeat('a', 40);
$rollback = '/rollback/web';
$path = '/home1/maapn1f6/omtiffin-private/releases/'.$revision.'/php/';
$cron = '47 0 * * * umask 077; /usr/local/bin/php '.$path.'pdf-cleanup-runner.php'
    .' >> /home1/maapn1f6/omtiffin-private/private/pdf-cleanup-cron.log 2>&1; /usr/local/bin/php '
    .$path.'storage-telemetry.php # omtiffin-pdf-daily-cleanup'.PHP_EOL;
$now = strtotime('2026-12-11T01:00:00+05:30');
$last = strtotime('2026-12-11T00:47:01+05:30');
$initial = ['deletedFiles'=>31, 'deletedFileAllocatedBytes'=>4616192, 'retainedFiles'=>294, 'categories'=>[]];
$report = ['deletedFiles'=>0, 'deletedFileAllocatedBytes'=>0, 'retainedFiles'=>294, 'categories'=>[]];
$quota = ['result'=>['status'=>1, 'data'=>['megabyte_limit'=>102400, 'megabytes_used'=>'19876.39']]];
$telemetry = new OMT\StorageTelemetry($private);
try {
    $write('pdf-cleanup-approval.json', ['release'=>$revision, 'rollback'=>$rollback]);
    $write('pdf-cleanup-initial-f9cf82d.json', $initial);
    $write('pdf-cleanup-cron.log', $report);
    touch($private.'/pdf-cleanup-cron.log', $last);
    $status = $telemetry->collect($revision, $rollback, $cron, $quota, $now);
    $write('storage-telemetry.json', $status);
    $read = $telemetry->read($now, $revision);
    $check($read['schedulerState'] === 'active' && strtotime($read['lastSuccessfulAt']) === $last, 'Legacy scheduled run timestamp');
    $check(strtotime($read['nextScheduledAt']) === strtotime('2026-12-12T00:47:00+05:30'), 'Next run uses IST');
    $check($read['deletedFiles'] === 31 && $read['reclaimedBytes'] === 4616192 && $read['lastDeletedFiles'] === 0, 'Initial and daily results stay distinct');
    $check($read['quota']['limitBytes'] === 107374182400 && $read['quota']['usedPercent'] === 19.41, 'Reports host account quota');
    $check($telemetry->read($now, str_repeat('b', 40))['schedulerState'] === 'unknown', 'A prior release cannot claim its old schedule is active');
    $aged=$telemetry->read($now+31*3600,$revision);
    $check($aged['stale'] && $aged['schedulerState']==='unknown' && $aged['deletedFiles']===31 && !$aged['nextScheduledAt'],'Preserve history without claiming health');
    $stable="47 0 * * * umask 077; /bin/sh /home1/maapn1f6/omtiffin-private/private/omt-pdf-daily.sh # omtiffin-pdf-daily-cleanup".PHP_EOL;
    $check($telemetry->collect($revision,$rollback,$stable,null,$now)['schedulerState']==='active','Stable cron');
    $check($telemetry->collect($revision,$rollback,$stable.$cron,null,$now)['schedulerState']==='inactive','Duplicate cron');
    $check($telemetry->collect($revision, '/other/web', $cron, null, $now)['schedulerState'] === 'held', 'Rollback invalidates stale approval');
    $check($telemetry->collect($revision, $rollback, $cron.$cron, null, $now)['schedulerState'] === 'inactive', 'Ambiguous schedule cannot look active');
    $write('pdf-cleanup-cron.log', json_encode($report+['completedAt'=>gmdate(DATE_ATOM,$last)],JSON_PRETTY_PRINT).PHP_EOL."Failed run\n");
    $later = strtotime('2026-12-12T01:10:00+05:30');
    $write('storage-telemetry.json', $telemetry->collect($revision, $rollback, $cron, null, $later));
    $check($telemetry->read($later, $revision)['schedulerState'] === 'overdue', 'Failure output never counts as success');
} finally {
    foreach (glob($private.'/*') as $path) unlink($path);
    rmdir($private);
}
echo "PASS storage telemetry: cron evidence, IST schedule, report totals, stale and held states, cPanel quota.\n";
