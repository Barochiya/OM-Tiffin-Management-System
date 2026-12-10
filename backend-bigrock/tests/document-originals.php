<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';

$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'omt-document-originals-'.bin2hex(random_bytes(8));
$archive = $root.DIRECTORY_SEPARATOR.'archive';
$cache = $root.DIRECTORY_SEPARATOR.'cache';
mkdir($root, 0700);
mkdir($archive, 0700);
mkdir($cache, 0700);
$documents = new OMT\DocumentOriginals($archive, $cache);
$store = new WalletStore();
$customer = str_repeat('a', 24);
$invoice = str_repeat('d', 24);
$store->put('bills', ['_id' => $invoice, 'customer' => $customer, 'invoiceNo' => 'SAMPLE']);
$service = new OMT\Documents($store, originals: $documents);
$bytes = "%PDF-1.4\nSynthetic original for hash and ownership checks\n%%EOF\n";
$hash = hash('sha256', $bytes);
$index = $archive.DIRECTORY_SEPARATOR.'bill-'.$invoice.'.json';
$original = $archive.DIRECTORY_SEPARATOR.$hash.'.pdf';
$cached = $cache.DIRECTORY_SEPARATOR.$hash.'.pdf';
try {
    check($documents->restore('bill', $invoice, $customer) === null, 'No claim is made about a legacy document without archive proof');
    file_put_contents($index, json_encode(['type' => 'bill', 'documentId' => $invoice, 'customerId' => $customer, 'sha256' => $hash], JSON_THROW_ON_ERROR));
    file_put_contents($original, 'tampered');
    denied(fn() => $service->bill($invoice, $customer), 503);
    file_put_contents($original, $bytes);
    denied(fn() => $service->bill($invoice, str_repeat('b', 24)), 404);
    $snapshot = $store->data;
    $auditOriginals = new OMT\DocumentOriginals($archive, cache: null);
    check($auditOriginals->restore('bill', $invoice, $customer) === $bytes, 'Read-only recovery verifies the original');
    check(!file_exists($cached), 'Read-only recovery does not populate a cache');
    check($service->bill($invoice, $customer)[1]->bytes === $bytes, 'Archived bill served byte-for-byte without a renderer');
    check(file_get_contents($cached) === $bytes, 'Verified archive is cached privately');
    touch($cached, time() - 3600);
    clearstatcache();
    $first = filemtime($cached);
    check($service->bill($invoice)[1]->bytes === $bytes && filemtime($cached) === $first, 'Later views do not extend retention');
    check($store->data === $snapshot, 'Recovery performs no financial write');
} finally {
    foreach ([$cached, $original, $index] as $file) if (is_file($file)) unlink($file);
    foreach ([$cache, $archive, $root] as $directory) rmdir($directory);
}
echo "PASS archive recovery: exact bytes, tenant ownership, integrity, stable cache age and no financial writes.\n";
