<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/config.php';
require_once __DIR__.'/router.php';

$action = $argv[1] ?? '';
if ($argc !== 2 || !in_array($action, ['--prepare-omt-000069-december-cycle-1', '--status'], true)) {
    fwrite(STDERR, "Use --prepare-omt-000069-december-cycle-1 or --status.\n");
    exit(2);
}
try {
    $store = new OMT\Store(OMT\db());
    if ($action === '--prepare-omt-000069-december-cycle-1') {
        OMT\RazorpayPilotBill::prepare($store);
    }
    $status = $store->readSnapshot(function () use ($store) {
        $result = [];
        foreach ($store->all(OMT\RazorpayPilotBill::BILLS) as $bill) {
            $id = $bill['_id'];
            $receipt = $store->get(OMT\RazorpayPilotBill::RECEIPTS, $id);
            $links = $store->find('razorpaybilllinks', fn($link) => !empty($link['isolatedBill']) && $link['bill'] === $id);
            $payments = $store->find(OMT\OnlinePayments::PILOT_PAYMENTS, fn($row) => $row['bill'] === $id);
            $result[] = [
                'billId' => $id, 'invoice' => $bill['invoiceNo'], 'status' => $bill['status'],
                'pendingPaise' => OMT\Wallet::paise($bill['pendingAmount']),
                'receiptDelivery' => $receipt['whatsappDelivery']['status'] ?? null,
                'links' => array_map(fn($link) => array_intersect_key($link, array_flip(['linkId', 'status', 'captureWebhookEvent'])), $links),
                'payments' => array_map(fn($row) => array_intersect_key($row, array_flip([
                    'paymentId', 'captured', 'status', 'feePaise', 'taxPaise', 'refundedPaise', 'allocation',
                ])), $payments),
            ];
        }
        return $result;
    });
    echo json_encode($status, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "The isolated bill operation could not be verified. Check the BigRock configuration and exact bill state before retrying.\n");
    exit(1);
}
