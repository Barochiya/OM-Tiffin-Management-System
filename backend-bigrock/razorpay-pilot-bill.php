<?php
declare(strict_types=1);
namespace OMT;

final class RazorpayPilotBill {
    public const BILLS = 'razorpaypilotbills';
    public const RECEIPTS = 'razorpaypilotreceipts';
    public const CUSTOMER_CODE = 'OMT-000069';
    public const AMOUNT = 100;
    public const LABEL = 'Live payment test service charge';

    public static function prepare(Store $store): array {
        return $store->transaction(function () use ($store) {
            $customers = $store->find('tiffins', fn($customer) => ($customer['barcode'] ?? null) === self::CUSTOMER_CODE);
            if (count($customers) !== 1) throw new HttpError(409, 'The designated test customer must be unique.');
            $customer = $customers[0]['_id'];
            $id = substr(hash('sha256', 'razorpay-pilot-bill:2026-12-1:'.$customer), 0, 24);
            $existing = $store->get(self::BILLS, $id);
            if ($existing !== null) return $existing;
            $store->prepareCollections([self::BILLS]);
            return $store->put(self::BILLS, [
                '_id' => $id, 'customer' => $customer, 'invoiceNo' => 'TEST-OMT-000069-202612-C1',
                'year' => 2026, 'month' => 12, 'cycle' => '1', 'serviceStart' => '2026-12-01', 'serviceEnd' => '2026-12-15',
                'description' => self::LABEL, 'totalAmount' => 1, 'paidAmount' => 0, 'pendingAmount' => 1, 'status' => 'Pending',
            ], true);
        });
    }

    // Called inside the existing provider-payment idempotency transaction.
    public static function capture(Store $store, array $bill, array $link, array $payment): void {
        $store->prepareCollections([self::RECEIPTS]);
        $id = $bill['_id'];
        $eventKey = 'receipt-auto:pilot:'.$id;
        $store->put(self::RECEIPTS, [
            '_id' => $id, 'bill' => $id, 'customer' => $bill['customer'], 'amount' => 1,
            'receiptNo' => $bill['invoiceNo'], 'status' => 'Success',
            'paymentMethod' => ($payment['method'] ?? null) === 'upi' ? 'UPI' : 'Bank',
            'paymentDate' => gmdate(DATE_ATOM, (int)($payment['created_at'] ?? time())),
            'transactionId' => $payment['id'], 'gatewayPaymentId' => $payment['id'], 'gatewayLinkId' => $link['linkId'],
            'approvedRecipient' => $link['pilotConfirmationRecipient'],
            'whatsappDelivery' => ['status' => 'pending', 'eventKey' => $eventKey],
        ], true);
        $store->put(self::BILLS, [...$bill, 'paidAmount' => 1, 'pendingAmount' => 0, 'status' => 'Paid']);
        $store->queue($eventKey, ['kind' => 'receipt-auto', 'documentType' => 'receipt', 'documentId' => $id,
            'pilotBillReceipt' => true, 'approvedRecipient' => $link['pilotConfirmationRecipient']]);
    }
}
