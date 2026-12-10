<?php
declare(strict_types=1);
namespace OMT;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/config.php';
require_once __DIR__.'/security.php';
require_once __DIR__.'/store.php';
require_once __DIR__.'/document-originals.php';

try {
    $private = '/home1/maapn1f6/omtiffin-private/private';
    $uploads = $private.'/uploads';
    $archive = $private.'/document-originals';
    if (realpath($private) !== $private || realpath($uploads) !== $uploads) throw new \RuntimeException();
    $mode = $argv[1] ?? '';
    $backupUploads = null;
    $backupFiles = [];
    if ($mode !== '') {
        [$command, $snapshot, $manifestHash] = array_pad(array_slice($argv, 1), 3, '');
        if (count($argv) !== 4 || !in_array($command, ['--plan-archive', '--preserve-archive'], true)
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
        foreach ($verifiedManifest['uploads'] as $entry) {
            $name = $entry['file'];
            if (isset($backupFiles[$name])) throw new \RuntimeException();
            $backupFiles[$name] = $entry;
        }
    }
    $settings = config();
    $pdo = db();
    $store = new Store($pdo);
    $originals = new DocumentOriginals($archive, cache: null);
    $summary = $store->readSnapshot(function () use ($pdo, $store, $settings, $uploads, $originals, $backupUploads, $backupFiles, $mode) {
        $references = [];
        $documentDigests = [];
        $unreadablePayloads = 0;
        $queue = $pdo->query('SELECT event_key, payload, status FROM omt_outbox');
        while ($row = $queue->fetch(\PDO::FETCH_ASSOC)) {
            try { $event = OutboxCrypto::decode($row['event_key'], $row['payload'], $settings['JWT_SECRET'] ?? ''); }
            catch (\Throwable) { $unreadablePayloads++; continue; }
            $attachment = $event['attachment'] ?? [];
            $digest = $attachment['sha256'] ?? '';
            if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) continue;
            $type = $event['documentType'] ?? null;
            $id = $event['documentId'] ?? null;
            if (($event['kind'] ?? null) === 'document-template' && in_array($type, ['bill', 'receipt'], true)
                && is_string($id) && preg_match('/^[a-f0-9]{24}$/D', $id)) $documentDigests[$type.':'.$id][$digest] = true;
            $references[$digest][] = ['kind' => $event['kind'] ?? null, 'type' => $type, 'id' => $id,
                'status' => $row['status'], 'path' => $attachment['path'] ?? null, 'recipient' => $event['to'] ?? null];
        }

        $totals = [];
        $archiveCounts = ['bill' => 0, 'receipt' => 0];
        $cutoff = time() - 30 * 86400;
        foreach (new \FilesystemIterator($uploads, \FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== 'pdf') continue;
            $digest = $file->getBasename('.pdf');
            $category = 'retained_unclassified';
            $links = $references[$digest] ?? [];
            if ($file->getMTime() >= $cutoff) $category = 'retained_under_30_days';
            elseif ($links !== [] && preg_match('/^[a-f0-9]{64}$/D', $digest) && $file->getSize() <= 10 * 1024 * 1024
                && hash_equals($digest, (string)hash_file('sha256', $file->getPathname()))) {
                $category = 'retained_unclassified';
                $document = null;
                foreach ($links as $link) {
                    if ($link['kind'] !== 'document-template' || !in_array($link['type'], ['bill', 'receipt'], true)
                        || $link['status'] !== 'accepted' || $link['path'] !== $file->getPathname()
                        || !is_string($link['id']) || !preg_match('/^[a-f0-9]{24}$/D', $link['id'])) { $document = null; break; }
                    $key = $link['type'].':'.$link['id'];
                    if (count($documentDigests[$key] ?? []) !== 1 || ($document !== null && $document !== $key)) {
                        $category = 'retained_ambiguous_original'; $document = null; break;
                    }
                    $document = $key;
                }
                if ($document !== null) {
                    [$type, $id] = explode(':', $document);
                    $category = reviewOriginal($store, $originals, $type, $id, $digest, $file, $links,
                        $backupUploads, $backupFiles[$digest.'.pdf'] ?? [], $mode, $unreadablePayloads);
                    if (in_array($category, ['archive_plan_requires_access_review', 'archive_preserved_requires_access_review'], true)) $archiveCounts[$type]++;
                }
            }
            $totals[$category] ??= ['files' => 0, 'bytes' => 0];
            $totals[$category]['files']++;
            $totals[$category]['bytes'] += $file->getSize();
        }
        return ['categories' => $totals, 'archiveDocuments' => $archiveCounts,
            'unreadableOutboxPayloads' => $unreadablePayloads, 'deletedFiles' => 0];
    });
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (\Throwable) {
    fwrite(STDERR, 'OM Tiffin read-only document audit could not complete. Private details withheld.'.PHP_EOL);
    exit(1);
}

function reviewOriginal(Store $store, DocumentOriginals $originals, string $type, string $id, string $digest,
    \SplFileInfo $file, array $links, ?string $backupUploads, array $backupEntry, string $mode, int $unreadablePayloads): string {
    $record = $store->get($type === 'bill' ? 'bills' : 'payments', $id);
    $customer = $record['customer'] ?? null;
    $bill = $type === 'receipt' && is_string($record['bill'] ?? null) ? $store->get('bills', $record['bill']) : null;
    if (!is_string($customer) || !preg_match('/^[a-f0-9]{24}$/D', $customer) || protectedDocument($record)
        || ($type === 'receipt' && (($record['status'] ?? 'Success') !== 'Success' || !$bill
            || ($bill['customer'] ?? null) !== $customer || protectedDocument($bill)))) return 'retained_protected_or_unmatched';
    $profile = $store->get('tiffins', $customer);
    $contact = documentPhone($profile['phone'] ?? null);
    foreach ($links as $link) {
        if ($contact === '' || $contact !== documentPhone($link['recipient'])) return 'retained_recipient_unmatched';
    }
    try { $archived = $originals->restore($type, $id, $customer); }
    catch (HttpError) { return 'retained_archive_requires_repair'; }
    if ($archived !== null) return hash_equals($digest, hash('sha256', $archived))
        ? 'archive_matches_requires_policy_review' : 'retained_ambiguous_original';
    if ($backupUploads === null) return 'retained_missing_verified_archive';
    if ($unreadablePayloads > 0) return 'retained_unreadable_delivery_history';
    $copy = $backupUploads.'/'.$digest.'.pdf';
    if (($backupEntry['sha256'] ?? null) !== $digest || ($backupEntry['bytes'] ?? null) !== $file->getSize()
        || is_link($copy) || !is_file($copy) || filesize($copy) !== $file->getSize()
        || !hash_equals($digest, (string)hash_file('sha256', $copy))) return 'retained_backup_unverified';
    if ($mode === '--plan-archive') return 'archive_plan_requires_access_review';
    $originals->preserve($type, $id, $customer, $digest, $copy);
    return 'archive_preserved_requires_access_review';
}

function protectedDocument(array $record): bool {
    return !empty($record['legalHold']) || !empty($record['dispute'])
        || in_array(strtolower((string)($record['status'] ?? '')), ['cancelled', 'reversed', 'disputed', 'failed', 'refunded'], true);
}

function documentPhone(mixed $phone): string {
    $digits = is_string($phone) ? preg_replace('/\D/', '', $phone) : '';
    if (strlen($digits) === 10) return '91'.$digits;
    return strlen($digits) === 12 && str_starts_with($digits, '91') ? $digits : '';
}
