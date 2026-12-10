<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';

$store = new WalletStore();
$billing = new OMT\Billing($store);
$wallet = new OMT\Wallet($store);
$customer = str_repeat('a', 24);
$invoiceId = str_repeat('b', 24);
$store->put('tiffins', ['_id' => $customer, 'customerName' => 'Bill Fixture', 'phone' => '9999999999']);
$store->put('bills', ['_id' => $invoiceId, 'customer' => $customer, 'invoiceNo' => 'TEST-001', 'month' => 12,
    'year' => 2026, 'cycle' => '1', 'totalAmount' => 2700, 'paidAmount' => 500, 'walletAppliedPaise' => 50000,
    'pendingAmount' => 2200, 'status' => 'Partial']);
$secret = str_repeat('s', 32);
$settings = ['database' => ['name' => 'isolated_test'], 'migration' => ['workersEnabled' => true],
    'razorpayWallet' => ['environment' => 'test', 'isolatedTestEnvironment' => true, 'keyId' => 'rzp_test_Fixture',
        'keySecret' => 'synthetic-key', 'webhookSecret' => str_repeat('w', 32), 'accountId' => 'acc_Fixture'],
    'razorpayBills' => ['paymentLinksVerified' => true, 'webhookVerified' => true, 'templateApproved' => true,
        'deliveryVerified' => true, 'templateName' => 'om_tiffin_bill_pay_online', 'webhookSecret' => $secret]];
$manual = new OMT\WalletTopUps($store, $wallet, $settings);
$created = 0;
$remote = [];
$payments = [];
$transport = function (string $path, ?array $body) use (&$created, &$remote, &$payments): array {
    if ($path === '/payment_links' && $body !== null) {
        $created++;
        return $remote = [...$body, 'id' => 'plink_Fixture', 'status' => 'created', 'amount_paid' => 0,
            'short_url' => 'https://rzp.io/rzp/Fixture', 'payments' => []];
    }
    if ($path === '/payment_links/plink_Fixture') return $remote;
    if (str_starts_with($path, '/payments/')) return $payments[basename($path)];
    throw new RuntimeException('Unexpected fixture request: '.$path);
};
$gateway = new OMT\RazorpayWallet($store, $wallet, $manual, $settings, $transport);
$links = new OMT\RazorpayBills($store, $billing, $gateway, $settings);
check($links->status()[1]['data']['enabled'] === false, 'Automatic bill payments default to OFF');
denied(fn() => $links->link($invoiceId, $customer), 409);
$blocked = new OMT\RazorpayBills($store, $billing, $gateway, [...$settings, 'razorpayBills' => []]);
denied(fn() => $blocked->update(['enabled' => true], ['_id' => 'Admin']), 409);
$links->update(['enabled' => true], ['_id' => 'Admin']);
denied(fn() => $links->link($invoiceId, str_repeat('c', 24)), 404);
check($links->link($invoiceId, $customer)[1]['data']['amountPaise'] === 220000, 'Payable amount accounts for existing adjustment');
$links->link($invoiceId, $customer);
check($created === 1, 'Existing link is reused');

$event = function (string $paymentId, string $type) use ($links, $secret, &$remote): void {
    $body = ['account_id' => 'acc_Fixture', 'event' => $type, 'payload' => [
        'payment_link' => ['entity' => ['id' => $remote['id'], 'reference_id' => $remote['reference_id']]],
        'payment' => ['entity' => ['id' => $paymentId]],
    ]];
    $raw = json_encode($body, JSON_THROW_ON_ERROR);
    $headers = ['x-razorpay-signature' => hash_hmac('sha256', $raw, $secret), 'x-razorpay-event-id' => 'evt_'.$paymentId];
    denied(fn() => $links->webhook($raw.' ', $body, $headers), 401);
    check($links->webhook($raw, $body, $headers)[0] === 204, 'Signed event succeeds');
};
$payments['pay_Partial'] = ['id' => 'pay_Partial', 'amount' => 100000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true, 'method' => 'upi'];
$remote['payments'][] = ['amount' => 100000, 'payment_id' => 'pay_Partial', 'status' => 'captured'];
$remote['amount_paid'] = 100000;
$remote['status'] = 'partially_paid';
$event('pay_Partial', 'payment_link.partially_paid');
$event('pay_Partial', 'payment_link.partially_paid');
check($store->get('bills', $invoiceId)['pendingAmount'] === 1200.0, 'Partial payment allocates once');
check(count($store->all('payments')) === 1 && count($store->events) === 1, 'One approved payment and one existing receipt intent');
check($store->all('payments')[0]['gatewayPaymentId'] === 'pay_Partial', 'Raw provider reference retained');
$online = $store->all(OMT\OnlinePayments::PAYMENTS);
check(count($online) === 1 && $online[0]['bill'] === $invoiceId && $online[0]['amountPaise'] === 100000
    && $online[0]['allocation'] === 'allocated', 'A replayed partial payment keeps one linked online payment record');
$links->update(['enabled' => false], ['_id' => 'Admin']);
denied(fn() => $links->link($invoiceId, $customer), 409);
$billing->addPayment(['customer' => $customer, 'bill' => $invoiceId, 'amount' => 100, 'paymentMethod' => 'Cash']);
$payments['pay_Late'] = ['id' => 'pay_Late', 'amount' => 120000, 'currency' => 'INR', 'status' => 'captured', 'captured' => true];
$remote['payments'][] = ['amount' => 120000, 'payment_id' => 'pay_Late', 'status' => 'captured'];
$remote['amount_paid'] = 220000;
$remote['status'] = 'paid';
$event('pay_Late', 'payment_link.paid');
check(count($store->all('razorpaybillexceptions')) === 1, 'Captured overpayment remains visible for review while OFF');
check(count($store->all('payments')) === 2 && $store->get('bills', $invoiceId)['pendingAmount'] === 1100.0, 'Overpayment does not affect ledger or bill');

$unusedId = str_repeat('d', 24);
$unused = $store->put('razorpaybilllinks', ['_id' => $unusedId, 'bill' => $invoiceId, 'customer' => $customer,
    'amount' => 110000, 'expiresAt' => time() + 3600, 'status' => 'created', 'environment' => 'test',
    'account' => 'acc_Fixture', 'linkId' => 'plink_Unused']);
$unusedRemote = ['id' => 'plink_Unused', 'status' => 'created', 'amount_paid' => 0, 'amount' => 110000,
    'currency' => 'INR', 'reference_id' => $unusedId, 'notes' => ['purpose' => 'REGULAR_BILL_PAYMENT'], 'payments' => []];
$cancellationTransport = function (string $path, ?array $body) use (&$unusedRemote): array {
    if ($path === '/payment_links/plink_Unused') return $unusedRemote;
    if ($path === '/payment_links/plink_Unused/cancel' && $body === []) return $unusedRemote = [...$unusedRemote, 'status' => 'cancelled'];
    throw new RuntimeException('Unexpected unused link request');
};
$cancellationGateway = new OMT\RazorpayWallet($store, $wallet, $manual, $settings, $cancellationTransport);
$reconciliation = new OMT\RazorpayBills($store, $billing, $cancellationGateway, $settings);
check($reconciliation->cancelUnusedLinks() === ['cancelled' => 1, 'needsRetry' => 0], 'OFF retires a confirmed unused link');
check($store->get('razorpaybilllinks', $unused['_id'])['status'] === 'cancelled', 'Provider cancellation saved locally');
check($reconciliation->cancelUnusedLinks() === ['cancelled' => 0, 'needsRetry' => 0], 'Cancelled link is not cancelled again');
echo "PASS isolated bill payments: default OFF, activation guard, ownership, link reuse, partial allocation, receipt deduplication, capture after OFF and safe unused-link cancellation.\n";
