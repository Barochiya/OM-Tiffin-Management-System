<?php
declare(strict_types=1);
namespace OMT;

/** Reads only originals matched to a document and owner in the private archive index. */
final class DocumentOriginals {
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly string $archive = '/home1/maapn1f6/omtiffin-private/private/document-originals',
        private readonly ?string $cache = '/home1/maapn1f6/omtiffin-private/private/document-cache',
    ) {}

    public function restore(string $type, string $id, string $customer): ?string {
        if (!in_array($type, ['bill', 'receipt'], true) || !preg_match('/^[a-f0-9]{24}$/D', $id)) return null;
        $root = realpath($this->archive);
        if ($root === false || is_link($this->archive)) return null;
        $index = $root.DIRECTORY_SEPARATOR.$type.'-'.$id.'.json';
        if (!file_exists($index) && !is_link($index)) return null;
        if (is_link($index) || !is_file($index)) throw new HttpError(503, 'The archived document requires verification.');
        try {
            $entry = json_decode((string)file_get_contents($index, false, null, 0, 8192), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(503, 'The archived document requires verification.');
        }
        $hash = $entry['sha256'] ?? '';
        if (($entry['documentId'] ?? null) !== $id || ($entry['type'] ?? null) !== $type
            || ($entry['customerId'] ?? null) !== $customer || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new HttpError(503, 'The archived document requires verification.');
        }

        $name = $hash.'.pdf';
        $cache = $this->cache !== null && is_dir($this->cache) && !is_link($this->cache)
            ? realpath($this->cache) : false;
        if ($cache !== false && ($saved = $this->verifiedBytes($cache.DIRECTORY_SEPARATOR.$name, $hash)) !== null) return $saved;
        $bytes = $this->verifiedBytes($root.DIRECTORY_SEPARATOR.$name, $hash);
        if ($bytes === null) throw new HttpError(503, 'The archived document could not be verified.');
        if ($cache !== false) $this->cacheOriginal($cache, $name, $bytes);
        return $bytes;
    }

    private function verifiedBytes(string $path, string $hash): ?string {
        if (is_link($path) || !is_file($path) || filesize($path) > self::MAX_BYTES) return null;
        $bytes = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (is_string($bytes) && str_starts_with($bytes, '%PDF-') && hash_equals($hash, hash('sha256', $bytes))) return $bytes;
        return null;
    }

    public function preserve(string $type, string $id, string $customer, string $hash, string $backupFile): void {
        if (!in_array($type, ['bill', 'receipt'], true) || !preg_match('/^[a-f0-9]{24}$/D', $id)
            || !preg_match('/^[a-f0-9]{24}$/D', $customer) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new \InvalidArgumentException('Invalid archive identity');
        }
        $bytes = $this->verifiedBytes($backupFile, $hash);
        if ($bytes === null) throw new \RuntimeException('Backup PDF verification failed');
        if (!is_dir($this->archive) && !is_link($this->archive)) @mkdir($this->archive, 0700);
        if (realpath($this->archive) !== $this->archive || is_link($this->archive)
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($this->archive) & 0077) !== 0)) {
            throw new \RuntimeException('Archive directory is not private');
        }

        $index = $this->archive.DIRECTORY_SEPARATOR.$type.'-'.$id.'.json';
        $pdf = $this->archive.DIRECTORY_SEPARATOR.$hash.'.pdf';
        if (!file_exists($index) && !is_link($index)) {
            if ($this->verifiedBytes($pdf, $hash) === null) $this->publishOriginal($pdf, $bytes);
            if ($this->verifiedBytes($pdf, $hash) === null) throw new \RuntimeException('Archive PDF verification failed');
            $this->publishOriginal($index, json_encode(['type' => $type, 'documentId' => $id,
                'customerId' => $customer, 'sha256' => $hash], JSON_THROW_ON_ERROR));
        }
        $reader = new self($this->archive, cache: null);
        if ($reader->restore($type, $id, $customer) !== $bytes) throw new \RuntimeException('Archive index verification failed');
    }

    private function publishOriginal(string $destination, string $bytes): void {
        $temporary = tempnam($this->archive, 'original-');
        if ($temporary === false) throw new \RuntimeException('Archive temporary file unavailable');
        try {
            if (dirname($temporary) !== $this->archive || !chmod($temporary, 0600)
                || file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)
                || (DIRECTORY_SEPARATOR === '/' && !chmod($temporary, 0400))) {
                throw new \RuntimeException('Archive file could not be written');
            }
            if (!@link($temporary, $destination) && (is_link($destination) || !is_file($destination)
                || filesize($destination) !== strlen($bytes) || file_get_contents($destination) !== $bytes)) {
                throw new \RuntimeException('Archive file already exists or could not be published');
            }
        } finally {
            unlink($temporary);
        }
    }

    private function cacheOriginal(string $directory, string $name, string $bytes): void {
        $destination = $directory.DIRECTORY_SEPARATOR.$name;
        if (file_exists($destination) || is_link($destination)) return;
        $temporary = tempnam($directory, 'restore-');
        if ($temporary === false) return;
        try {
            if (dirname($temporary) !== $directory || !chmod($temporary, 0600)) return;
            if (file_put_contents($temporary, $bytes, LOCK_EX) === strlen($bytes)) {
                // Publish once, retaining the first restoration timestamp under concurrent requests.
                @link($temporary, $destination);
            }
        } finally {
            unlink($temporary);
        }
    }
}
