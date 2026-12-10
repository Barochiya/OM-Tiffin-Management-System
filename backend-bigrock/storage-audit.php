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
    $settings = config();
    $pdo = db();
    $store = new Store($pdo);
    $originals = new DocumentOriginals($archive, '/dev/null'); // Audit must never populate the cache.
    $summary = $store->readSnapshot(function () use ($pdo, $store, $settings, $uploads, $originals) {
        $references = [];
        $unreadablePayloads = 0;
        $queue = $pdo->query('SELECT event_key, payload, status FROM omt_outbox');
        while ($row = $queue->fetch(\PDO::FETCH_ASSOC)) {
            try { $event = OutboxCrypto::decode($row['event_key'], $row['payload'], $settings['JWT_SECRET'] ?? ''); }
            catch (\Throwable) { $unreadablePayloads++; continue; }
            $attachment = $event['attachment'] ?? [];
            $digest = $attachment['sha256'] ?? '';
            if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)
                || ($attachment['path'] ?? null) !== $uploads.'/'.$digest.'.pdf') continue;
            $references[$digest][] = ['kind' => $event['kind'] ?? null, 'type' => $event['documentType'] ?? null,
                'id' => $event['documentId'] ?? null, 'status' => $row['status']];
        }

        $totals = [];
        $cutoff = time() - 30 * 86400;
        foreach (new \FilesystemIterator($uploads, \FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== 'pdf') continue;
            $digest = $file->getBasename('.pdf');
            $category = 'retained_unclassified';
            $links = $references[$digest] ?? [];
            if ($file->getMTime() >= $cutoff) $category = 'retained_under_30_days';
            elseif ($links !== [] && preg_match('/^[a-f0-9]{64}$/D', $digest) && $file->getSize() <= 10 * 1024 * 1024
                && hash_equals($digest, (string)hash_file('sha256', $file->getPathname()))) {
                $category = 'archive_matches_requires_policy_review';
                foreach ($links as $link) {
                    if ($link['kind'] !== 'document-template' || !in_array($link['type'], ['bill', 'receipt'], true)
                        || $link['status'] !== 'accepted' || !is_string($link['id'])) { $category = 'retained_unclassified'; break; }
                    $record = $store->get($link['type'] === 'bill' ? 'bills' : 'payments', $link['id']);
                    if (!$record || !is_string($record['customer'] ?? null) || !empty($record['legalHold'])
                        || !empty($record['dispute']) || in_array($record['status'] ?? '', ['Cancelled', 'Reversed', 'Disputed'], true)) {
                        $category = 'retained_protected_or_unmatched'; break;
                    }
                    try { $pdf = $originals->restore($link['type'], $link['id'], $record['customer']); }
                    catch (HttpError) { $pdf = null; }
                    if ($pdf === null || !hash_equals($digest, hash('sha256', $pdf))) { $category = 'retained_missing_verified_archive'; break; }
                }
            }
            $totals[$category] ??= ['files' => 0, 'bytes' => 0];
            $totals[$category]['files']++;
            $totals[$category]['bytes'] += $file->getSize();
        }
        return ['categories' => $totals, 'unreadableOutboxPayloads' => $unreadablePayloads, 'deletedFiles' => 0];
    });
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (\Throwable) {
    fwrite(STDERR, 'OM Tiffin read-only document audit could not complete. Private details withheld.'.PHP_EOL);
    exit(1);
}
