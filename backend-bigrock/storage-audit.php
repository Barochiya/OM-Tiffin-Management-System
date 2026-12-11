<?php
declare(strict_types=1);
namespace OMT;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/config.php';
require_once __DIR__.'/security.php';
require_once __DIR__.'/store.php';
require_once __DIR__.'/document-originals.php';
require_once __DIR__.'/document-retention.php';

function runStorageAudit(array $argv): array {
    $private = '/home1/maapn1f6/omtiffin-private/private';
    $uploads = $private.'/uploads';
    $archive = $private.'/document-originals';
    if (realpath($private) !== $private || realpath($uploads) !== $uploads) throw new \RuntimeException();
    $mode = $argv[1] ?? '';
    $apply = $mode === '--apply-cleanup';
    $stage = $mode === '--stage-cleanup';
    $backupUploads = null;
    $backupFiles = [];
    if ($mode !== '') {
        [$command, $snapshot, $manifestHash] = array_pad(array_slice($argv, 1), 3, '');
        if (count($argv) !== 4 || !in_array($command, ['--plan-archive', '--preserve-archive', '--verify-cleanup', '--apply-cleanup', '--stage-cleanup'], true)
            || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}-[0-9]{2}Z-[a-f0-9]{8}$/D', $snapshot)
            || !preg_match('/^[a-f0-9]{64}$/D', $manifestHash)) throw new \RuntimeException();
        $backup = dirname($private).'/backups/'.$snapshot;
        $backupUploads = $backup.'/uploads';
        $manifest = $backup.'/manifest.json';
        if (realpath($backupUploads) !== $backupUploads || is_link($manifest) || !is_file($manifest)
            || filesize($manifest) > 5 * 1024 * 1024) throw new \RuntimeException();
        $manifestBytes = file_get_contents($manifest);
        if ($manifestBytes === false || !hash_equals($manifestHash, hash('sha256', $manifestBytes))) throw new \RuntimeException();
        $verifiedManifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        if (($verifiedManifest['database'] ?? null) !== 'maapn1f6_omtiffin'
            || ($verifiedManifest['consistentSnapshot'] ?? null) !== true) throw new \RuntimeException();
        if ($apply || $stage || $mode === '--verify-cleanup') verifyStorageRestore($backup, $verifiedManifest);
        foreach ($verifiedManifest['uploads'] as $entry) {
            $name = $entry['file'];
            if (isset($backupFiles[$name])) throw new \RuntimeException();
            $backupFiles[$name] = $entry;
        }
    }
    $approved = $apply ? cleanupApproval($private, $snapshot, $manifestHash) : [];
    $settings = config();
    $pdo = db();
    $store = new Store($pdo);
    $originals = new DocumentOriginals($archive, cache: null);
    $scan = function () use ($pdo, $store, $settings, $private, $uploads, $originals, $backupUploads, $backupFiles, $mode, $apply, $stage, $approved) {
        $now = new \DateTimeImmutable();
        $retention = new DocumentRetention($store, $now);
        $references = [];
        $documentDigests = [];
        $inFlight = [];
        $unreadablePayloads = 0;
        $queue = $pdo->query('SELECT event_key, payload, status FROM omt_outbox');
        while ($row = $queue->fetch(\PDO::FETCH_ASSOC)) {
            try { $event = OutboxCrypto::decode($row['event_key'], $row['payload'], $settings['JWT_SECRET'] ?? ''); }
            catch (\Throwable) { $unreadablePayloads++; continue; }
            $type = ($event['kind'] ?? null) === 'receipt-auto' ? 'receipt' : ($event['documentType'] ?? null);
            $id = $event['documentId'] ?? null;
            if ($row['status'] !== 'accepted' && in_array($type, ['bill','receipt'], true) && is_string($id)) {
                $inFlight[$type.':'.$id] = true;
            }
            $attachment = $event['attachment'] ?? [];
            $digest = $attachment['sha256'] ?? '';
            if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) continue;
            if (($event['kind'] ?? null) === 'document-template' && in_array($type, ['bill', 'receipt'], true)
                && is_string($id) && preg_match('/^[a-f0-9]{24}$/D', $id)) $documentDigests[$type.':'.$id][$digest] = true;
            $references[$digest][] = ['kind' => $event['kind'] ?? null, 'type' => $type, 'id' => $id,
                'status' => $row['status'], 'path' => $attachment['path'] ?? null, 'recipient' => $event['to'] ?? null];
        }

        $totals = [];
        $archiveCounts = ['bill' => 0, 'receipt' => 0];
        $cutoff = $now->getTimestamp() - DocumentRetention::ACTIVE_COPY_DAYS * 86400;
        $roots = [$uploads];
        $cache = $private.'/document-cache';
        if (($mode === '--verify-cleanup' || $apply) && realpath($cache) === $cache && is_dir($cache) && !is_link($cache)) $roots[] = $cache;
        $deleted = $retained = $removedBytes = $releasedBlocks = 0;
        $freeBefore = $apply ? disk_free_space($uploads) : false;
        $removals = [];
        $review = [];
        foreach ($roots as $root) foreach (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== 'pdf') continue;
            $size = $file->getSize();
            $digest = $file->getBasename('.pdf');
            $category = 'retained_unclassified';
            $links = $references[$digest] ?? [];
            if ($retention->isPaymentProof($digest)) $category = 'retained_payment_screenshot';
            elseif ($file->getMTime() >= $cutoff) $category = 'retained_under_30_days';
            elseif ($links !== [] && preg_match('/^[a-f0-9]{64}$/D', $digest) && $file->getSize() <= 10 * 1024 * 1024
                && hash_equals($digest, (string)hash_file('sha256', $file->getPathname()))) {
                $category = 'retained_unclassified';
                $document = null;
                foreach ($links as $link) {
                    if ($link['kind'] !== 'document-template' || !in_array($link['type'], ['bill', 'receipt'], true)
                        || $link['status'] !== 'accepted' || $link['path'] !== $uploads.'/'.$digest.'.pdf'
                        || !is_string($link['id']) || !preg_match('/^[a-f0-9]{24}$/D', $link['id'])) { $document = null; break; }
                    $key = $link['type'].':'.$link['id'];
                    if (count($documentDigests[$key] ?? []) !== 1 || ($document !== null && $document !== $key)) {
                        $category = 'retained_ambiguous_original'; $document = null; break;
                    }
                    $document = $key;
                }
                if ($document !== null) {
                    [$type, $id] = explode(':', $document);
                    $category = isset($inFlight[$document]) ? 'retained_delivery_in_flight'
                        : reviewOriginal($store, $originals, $retention, $type, $id, $digest, $file, $links,
                        $backupUploads, $backupFiles[$digest.'.pdf'] ?? [], $mode, $unreadablePayloads);
                    if (in_array($category, ['archive_plan_requires_access_review', 'archive_preserved_requires_access_review'], true)) $archiveCounts[$type]++;
                    if ($stage && $category === 'archive_preserved_requires_access_review') $review[$document] = $digest;
                    if ($apply && $category === 'archive_and_backup_verified_requires_policy_review') {
                        if (($approved[$document] ?? null) !== $digest) $category = 'retained_unapproved_or_changed';
                        else { $removals[] = [$file, $digest, $size]; continue; }
                    }
                }
            }
            $retained++;
            $totals[$category] ??= ['files' => 0, 'bytes' => 0];
            $totals[$category]['files']++;
            $totals[$category]['bytes'] += $size;
        }
        // Finish examining every record before any removal so a bad scan cannot partially apply a plan.
        foreach ($removals as [$file, $digest, $size]) {
            $removed = DocumentRetention::removeVerifiedActiveCopy($file, $digest, $cutoff);
            $category = $removed === null ? 'retained_unapproved_or_changed' : 'deleted_verified_active_copy';
            $totals[$category] ??= ['files' => 0, 'bytes' => 0];
            $totals[$category]['files']++;
            $totals[$category]['bytes'] += $size;
            if ($removed === null) { $retained++; continue; }
            $deleted++;
            $removedBytes += $removed['size'];
            $releasedBlocks += max(0, $removed['blocks']);
        }
        $freeAfter = $apply ? disk_free_space($uploads) : false;
        $result = ['categories' => $totals, 'archiveDocuments' => $archiveCounts,
            'unreadableOutboxPayloads' => $unreadablePayloads, 'deletedFiles' => $deleted, 'retainedFiles' => $retained,
            'deletedFileBytes' => $removedBytes, 'deletedFileAllocatedBytes' => $releasedBlocks * 512,
            'filesystemFreeBytesDelta' => $freeBefore === false || $freeAfter === false ? null : $freeAfter - $freeBefore];
        if ($stage) $result['originalsForReview'] = $review;
        return $result;
    };
    // The business lock excludes concurrent payment updates and document enqueueing while applying a reviewed plan.
    $summary = $apply ? $store->transaction($scan) : $store->readSnapshot($scan);
    if ($apply) $summary['completedAt'] = gmdate(DATE_ATOM);
    return $summary;
}

function verifyStorageRestore(string $backup, array $manifest, ?string $digest = null): void {
    $verification = $backup.'/verification.json';
    if (is_link($verification) || !is_file($verification) || filesize($verification) > 8192) throw new \RuntimeException();
    $restore = json_decode((string)file_get_contents($verification), true, 16, JSON_THROW_ON_ERROR);
    if (($manifest['database'] ?? null) !== 'maapn1f6_omtiffin' || ($manifest['consistentSnapshot'] ?? null) !== true
        || ($restore['success'] ?? null) !== true || ($restore['backupPath'] ?? null) !== $backup
        || ($digest !== null && ($restore['manifestSha256'] ?? null) !== $digest)
        || ($restore['realProviderCalls'] ?? null) !== 0 || ($restore['restoreProbe'] ?? null) !== [
            'tables' => count($manifest['tables']), 'rows' => array_sum(array_column($manifest['tables'], 'rows')),
            'allValuesMatched' => true, 'originalTablesModified' => false,
        ]) throw new \RuntimeException();
}

function latestVerifiedStorageSnapshot(string $backups, string $after): ?array {
    if (realpath($backups) !== $backups) throw new \RuntimeException();
    $newer = [];
    foreach (new \FilesystemIterator($backups, \FilesystemIterator::SKIP_DOTS) as $entry) {
        $name = $entry->getFilename();
        if ($entry->isDir() && !$entry->isLink() && $name > $after
            && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}-[0-9]{2}-[0-9]{2}Z-[a-f0-9]{8}$/D', $name)) $newer[] = $name;
    }
    rsort($newer, SORT_STRING);
    foreach ($newer as $snapshot) {
        $backup = $backups.'/'.$snapshot;
        $file = $backup.'/manifest.json';
        if (realpath($backup.'/uploads') !== $backup.'/uploads' || is_link($file) || !is_file($file)
            || filesize($file) > 5 * 1024 * 1024 || !is_file($backup.'/verification.json')) continue;
        try {
            $bytes = file_get_contents($file);
            if ($bytes === false) continue;
            $digest = hash('sha256', $bytes);
            verifyStorageRestore($backup, json_decode($bytes, true, 512, JSON_THROW_ON_ERROR), $digest);
            return [$snapshot, $digest];
        } catch (\Exception | \TypeError) {
            // Newer unverified backups are ineligible. The pinned snapshot remains the fallback.
        }
    }
    return null;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        echo json_encode(runStorageAudit($argv), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (\Throwable) {
        fwrite(STDERR, 'OM Tiffin document audit or verified cleanup could not complete. Private details withheld.'.PHP_EOL);
        exit(1);
    }
}

function reviewOriginal(Store $store, DocumentOriginals $originals, DocumentRetention $retention, string $type, string $id, string $digest,
    \SplFileInfo $file, array $links, ?string $backupUploads, array $backupEntry, string $mode, int $unreadablePayloads): string {
    $record = $store->get($type === 'bill' ? 'bills' : 'payments', $id);
    $customer = $record['customer'] ?? null;
    $bill = $type === 'receipt' && is_string($record['bill'] ?? null) ? $store->get('bills', $record['bill']) : null;
    if (!is_string($customer) || !preg_match('/^[a-f0-9]{24}$/D', $customer)) return 'retained_protected_or_unmatched';
    $hold = $retention->holdReason($type, $record, $bill);
    if ($hold !== null) return $hold;
    $profile = $store->get('tiffins', $customer);
    $contact = documentPhone($profile['phone'] ?? null);
    foreach ($links as $link) {
        if ($contact === '' || $contact !== documentPhone($link['recipient'])) return 'retained_recipient_unmatched';
    }
    try { $archived = $originals->restore($type, $id, $customer); }
    catch (HttpError) { return 'retained_archive_requires_repair'; }
    if ($archived !== null && !hash_equals($digest, hash('sha256', $archived))) return 'retained_ambiguous_original';
    $verifyCleanup = in_array($mode, ['--verify-cleanup', '--apply-cleanup'], true);
    if ($verifyCleanup && $archived === null) return 'retained_missing_verified_archive';
    if ($archived !== null && !$verifyCleanup && $mode !== '--stage-cleanup') return 'archive_matches_requires_policy_review';
    if ($backupUploads === null) return 'retained_missing_verified_archive';
    if ($unreadablePayloads > 0) return 'retained_unreadable_delivery_history';
    $copy = $backupUploads.'/'.$digest.'.pdf';
    if (($backupEntry['sha256'] ?? null) !== $digest || ($backupEntry['bytes'] ?? null) !== $file->getSize()
        || is_link($copy) || !is_file($copy) || filesize($copy) !== $file->getSize()
        || !hash_equals($digest, (string)hash_file('sha256', $copy))) return 'retained_backup_unverified';
    if ($verifyCleanup) return 'archive_and_backup_verified_requires_policy_review';
    if ($mode === '--plan-archive') return 'archive_plan_requires_access_review';
    if ($archived === null) $originals->preserve($type, $id, $customer, $digest, $copy);
    return 'archive_preserved_requires_access_review';
}

function cleanupApproval(string $private, string $snapshot, string $manifestHash): array {
    $path = $private.'/pdf-cleanup-approval.json';
    if (is_link($path) || !is_file($path) || filesize($path) > 1024 * 1024 || (fileperms($path) & 0077) !== 0) {
        throw new \RuntimeException('The cleanup approval is unavailable or not private');
    }
    $gate = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    $base = dirname($private);
    $cache = $private.'/document-cache';
    $active = trim((string)file_get_contents($base.'/current-release.txt'));
    $rollback = trim((string)file_get_contents($base.'/previous-release.txt'));
    if (($gate['policyVersion'] ?? null) !== 1 || !preg_match('/^[a-f0-9]{40}$/D', $active)
        || ($gate['release'] ?? null) !== $active || ($gate['rollback'] ?? null) !== $rollback
        || realpath(__DIR__) !== $base.'/releases/'.$active.'/php' || !is_file($rollback.'/index.html')
        || realpath($cache) !== $cache || !is_dir($cache) || is_link($cache) || !is_writable($cache)
        || (fileperms($cache) & 0077) !== 0
        || ($gate['snapshot'] ?? null) !== $snapshot || ($gate['manifestSha256'] ?? null) !== $manifestHash
        || ($gate['verified'] ?? null) !== [
            'ownerViewAndDownload'=>true,'adminViewAndDownload'=>true,'resend'=>true,
            'retention'=>true,'rollback'=>true,'scheduler'=>true,
        ] || !is_array($gate['approvedOriginals'] ?? null) || !$gate['approvedOriginals']) {
        throw new \RuntimeException('Cleanup safety gates have not been verified');
    }
    foreach ($gate['approvedOriginals'] as $document=>$digest) {
        if (!is_string($document) || !preg_match('/^(?:bill|receipt):[a-f0-9]{24}$/D', $document)
            || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new \RuntimeException('Invalid approved original');
    }
    return $gate['approvedOriginals'];
}

function documentPhone(mixed $phone): string {
    $digits = is_string($phone) ? preg_replace('/\D/', '', $phone) : '';
    if (strlen($digits) === 10) return '91'.$digits;
    return strlen($digits) === 12 && str_starts_with($digits, '91') ? $digits : '';
}
