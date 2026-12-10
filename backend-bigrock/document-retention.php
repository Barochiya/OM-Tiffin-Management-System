<?php
declare(strict_types=1);
namespace OMT;

require_once __DIR__.'/online-payments.php';

final class DocumentRetention {
    public const ACTIVE_COPY_DAYS = 30;
    private readonly \DateTimeImmutable $cycleStart;
    private readonly int $cycle;
    private array $paymentHolds = [];
    private array $paymentProofs = [];

    public function __construct(Store $store, ?\DateTimeImmutable $now = null) {
        $zone = new \DateTimeZone('Asia/Kolkata');
        $today = ($now ?? new \DateTimeImmutable('now', $zone))->setTimezone($zone);
        $this->cycle = (int)$today->format('j') <= 15 ? 1 : 2;
        $this->cycleStart = $today->setDate((int)$today->format('Y'), (int)$today->format('n'), $this->cycle === 1 ? 1 : 16)->setTime(0, 0);

        foreach ($store->all('payments') as $payment) {
            $this->preserveProof($payment['proofSha256'] ?? null);
            if ($this->flagged($payment) || strtolower((string)($payment['status'] ?? '')) !== 'success') {
                $this->holdBill($payment['bill'] ?? null);
            }
        }
        foreach ($store->all(OnlinePayments::PAYMENTS) as $payment) {
            if (($payment['environment'] ?? null) !== 'live') continue;
            // Any recorded dispute merits retention, including disputes later closed by the provider.
            if (!empty($payment['exceptions']) || !in_array($payment['status'] ?? null, ['captured', 'failed'], true)) {
                $this->holdBill($payment['bill'] ?? null);
            }
        }
        foreach ($store->all('razorpaybilllinks') as $link) {
            if (($link['environment'] ?? null) === 'test') continue;
            if (!in_array($link['status'] ?? null, ['cancelled', 'expired', 'paid'], true)) {
                $this->holdBill($link['bill'] ?? null);
            }
        }
        foreach ($store->all('whatsappmessages') as $message) {
            $this->preserveProof($message['proofSha256'] ?? null);
            if (($message['paymentStatus'] ?? '') === 'pending_review') {
                $this->holdBill($message['linkedBill'] ?? null);
            }
        }
        foreach ($store->all('wallettopups') as $row) $this->preserveProof($row['proofSha256'] ?? null);
        foreach ($store->all('walkincustomers') as $row) {
            foreach ($row['payments'] ?? [] as $payment) $this->preserveProof($payment['proofSha256'] ?? null);
        }
    }

    public function isPaymentProof(string $digest): bool { return isset($this->paymentProofs[$digest]); }

    private function preserveProof(mixed $digest): void {
        if (is_string($digest) && preg_match('/^[a-f0-9]{64}$/iD', $digest)) $this->paymentProofs[strtolower($digest)] = true;
    }

    public function holdReason(string $type, array $document, ?array $parentBill): ?string {
        $bill = $type === 'bill' ? $document : $parentBill;
        if (!$bill || ($bill['customer'] ?? null) !== ($document['customer'] ?? null) || empty($bill['_id'])) {
            return 'retained_protected_or_unmatched';
        }
        if ($this->flagged($document) || $this->flagged($bill)) return 'retained_protected_or_unmatched';
        $year = (string)($bill['year'] ?? '');
        $month = (string)($bill['month'] ?? '');
        $cycle = (string)($bill['cycle'] ?? '');
        if (!preg_match('/^[0-9]{4}$/D', $year) || !preg_match('/^(?:0?[1-9]|1[0-2])$/D', $month)
            || !in_array($cycle, ['1', '2'], true)) return 'retained_unknown_billing_cycle';
        $billCycle = (int)$year * 1000 + (int)$month * 10 + (int)$cycle;
        $current = (int)$this->cycleStart->format('Y') * 1000 + (int)$this->cycleStart->format('n') * 10 + $this->cycle;
        if ($billCycle >= $current) return 'retained_current_or_future_cycle';

        if ($type === 'receipt') {
            $paidAt = $this->receiptDate($document['paymentDate'] ?? null);
            if ($paidAt === null) return 'retained_unknown_billing_cycle';
            $issuedAt = $this->receiptDate($document['createdAt'] ?? null);
            if ($paidAt >= $this->cycleStart || ($issuedAt !== null && $issuedAt >= $this->cycleStart)) {
                return 'retained_current_or_future_cycle';
            }
            if (strtolower((string)($document['status'] ?? '')) !== 'success') return 'retained_payment_hold';
        }

        $pending = $bill['pendingAmount'] ?? null;
        if (!is_numeric($pending) || (float)$pending !== 0.0 || strtolower((string)($bill['status'] ?? '')) !== 'paid'
            || isset($this->paymentHolds[$bill['_id']])) return 'retained_payment_hold';
        return null;
    }

    private function flagged(array $record): bool {
        return !empty($record['legalHold']) || !empty($record['dispute'])
            || in_array(strtolower((string)($record['status'] ?? '')), ['cancelled', 'reversed', 'disputed', 'failed', 'refunded'], true);
    }

    private function holdBill(mixed $id): void {
        if (is_string($id) && preg_match('/^[a-f0-9]{24}$/D', $id)) $this->paymentHolds[$id] = true;
    }

    private function receiptDate(mixed $value): ?\DateTimeImmutable {
        if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(?:$|[T ])/', $value)) return null;
        try {
            $date = new \DateTimeImmutable($value, $this->cycleStart->getTimezone());
            return \DateTimeImmutable::getLastErrors() === false ? $date : null;
        } catch (\Exception) {
            return null;
        }
    }

    /** Called only after the archive and the approved backup have been verified under the business lock. */
    public static function removeVerifiedActiveCopy(\SplFileInfo $file, string $digest, int $cutoff): ?array {
        $path = $file->getPathname();
        if ($file->getFilename() !== $digest.'.pdf' || !preg_match('/^[a-f0-9]{64}$/D', $digest)) return null;
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before === false || ($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1
            || $before['mtime'] >= $cutoff || $before['size'] > 10 * 1024 * 1024
            || !hash_equals($digest, (string)@hash_file('sha256', $path))) return null;
        clearstatcache(true, $path);
        $after = @lstat($path);
        foreach (['dev','ino','mode','nlink','size','mtime','ctime'] as $field) {
            if (($after[$field] ?? null) !== $before[$field]) return null;
        }
        return @unlink($path) ? ['size'=>$before['size'],'blocks'=>$before['blocks']] : null;
    }
}
