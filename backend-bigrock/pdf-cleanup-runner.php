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
    $argv = [__FILE__, '--apply-cleanup', $gate['snapshot'] ?? '', $gate['manifestSha256'] ?? ''];
    require __DIR__.'/storage-audit.php';
} catch (Throwable) {
    fwrite(STDERR, "OM TIFFIN PDF cleanup stopped before applying an unverified approval.\n");
    exit(1);
}
