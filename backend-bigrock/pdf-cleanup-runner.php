<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077);
$base = '/home1/maapn1f6/omtiffin-private';
$private = $base.'/private';
$approval = $private.'/pdf-cleanup-approval.json';
if (!is_file($approval)) exit;

try {
    if (is_link($approval) || (fileperms($approval) & 0077) !== 0 || filesize($approval) > 1024 * 1024) {
        throw new RuntimeException();
    }
    $gate = json_decode((string)file_get_contents($approval), true, 16, JSON_THROW_ON_ERROR);
    $revision = trim((string)file_get_contents($base.'/current-release.txt'));
    if (!preg_match('/^[a-f0-9]{40}$/D', $revision) || realpath(__DIR__) !== $base.'/releases/'.$revision.'/php'
        || ($gate['release'] ?? null) !== $revision) throw new RuntimeException();
    $lock = fopen($private.'/pdf-cleanup.lock', 'c');
    if ($lock === false) throw new RuntimeException();
    if (!flock($lock, LOCK_EX | LOCK_NB)) exit;
    putenv('OMTIFFIN_CONFIG='.$private.'/config.local.json');
    require_once __DIR__.'/storage-audit.php';
    $summary = OMT\runStorageAudit([__FILE__, '--apply-cleanup', $gate['snapshot'] ?? '', $gate['manifestSha256'] ?? '']);
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "OM TIFFIN PDF cleanup stopped before applying an unverified approval.\n");
    exit(1);
}

$requestPath = $private.'/pdf-lifecycle-stage-request.json';
if (!is_file($requestPath) && !is_link($requestPath)) exit;
try {
    if (is_link($requestPath) || !is_file($requestPath) || (fileperms($requestPath) & 0077) !== 0
        || filesize($requestPath) > 8192) throw new RuntimeException();
    $request = json_decode((string)file_get_contents($requestPath), true, 8, JSON_THROW_ON_ERROR);
    $rollback = trim((string)file_get_contents($base.'/previous-release.txt'));
    if (($request['release'] ?? null) !== $revision || ($request['rollback'] ?? null) !== $rollback
        || trim((string)file_get_contents($base.'/current-release.txt')) !== $revision) throw new RuntimeException();
    $snapshot = $request['snapshot'] ?? '';
    $digest = $request['manifestSha256'] ?? '';
    if (!is_string($snapshot) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}-[0-9]{2}Z-[a-f0-9]{8}$/D', $snapshot)
        || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new RuntimeException();
    if (($request['followVerifiedBackups'] ?? false) === true) {
        [$snapshot, $digest] = OMT\latestVerifiedStorageSnapshot($base.'/backups', $snapshot) ?? [$snapshot, $digest];
    }
    $review = OMT\runStorageAudit([__FILE__, '--stage-cleanup', $snapshot, $digest]);
    $report = [
        'release' => $revision, 'rollback' => $rollback,
        'snapshot' => $snapshot, 'manifestSha256' => $digest,
        'generatedAt' => gmdate(DATE_ATOM), 'status' => 'pending-review', 'review' => $review,
    ];
    $temporary = tempnam($private, '.pdf-lifecycle-review-');
    if ($temporary === false) throw new RuntimeException();
    try {
        $bytes = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
        if (!chmod($temporary, 0600) || file_put_contents($temporary, $bytes) !== strlen($bytes)
            || !rename($temporary, $private.'/pdf-lifecycle-review.json')) throw new RuntimeException();
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
} catch (Throwable) {
    fwrite(STDERR, "OM TIFFIN PDF staging held. Verify the private stage request and restore evidence.\n");
    exit(1);
}
