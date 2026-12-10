<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';

$store = new WalletStore();
$wallet = new OMT\Wallet($store);
$customer = str_repeat('a', 24);
$store->put('tiffins', ['_id' => $customer, 'customerName' => 'Wallet Test', 'phone' => '9999999999']);
$wallet->activate($customer, $wallet->preview($customer)['fingerprint'], 'synthetic');
$settings = [
    'database' => ['name' => 'isolated_test'],
    'migration' => ['writesEnabled' => true],
    'razorpayWallet' => [
        'mode' => 'pilot', 'pilotCustomers' => [$customer], 'environment' => 'test', 'isolatedTestEnvironment' => true,
        'keyId' => 'rzp_test_Synthetic', 'keySecret' => 'checkoutfixture',
        'webhookSecret' => str_repeat('t', 32), 'accountId' => 'acc_Fixture',
    ],
];
$manual = new OMT\WalletTopUps($store, $wallet, $settings);
$order = [];
$payment = [];
$creates = 0;
$transport = function (string $path, ?array $body) use (&$order, &$payment, &$creates): array {
    if ($path === '/orders' && $body !== null) {
        $creates++;
        return $order = [...$body, 'id' => 'order_Fixture', 'status' => 'created', 'amount_paid' => 0];
    }
    if ($path === '/orders/order_Fixture') return $order;
    if ($path === '/payments/pay_Fixture') return $payment;
    throw new RuntimeException('Unexpected fixture request');
};
$gateway = new OMT\RazorpayWallet($store, $wallet, $manual, $settings, $transport);
$input = ['amount' => '1000.01', 'requestId' => '11111111-1111-4111-8111-111111111111'];
$before = $wallet->account($customer)['balancePaise'];
denied(fn() => $gateway->create(str_repeat('b', 24), $input), 409);
$checkout = $gateway->create($customer, $input)[1]['data'];
$id = $checkout['requestId'];
$second = ['amount' => $input['amount'], 'requestId' => '22222222-2222-4222-8222-222222222222'];
check($gateway->create($customer, $second)[1]['data']['requestId'] === $id && $creates === 1, 'Concurrent tabs reuse the active order');
denied(fn() => $gateway->create($customer, [...$input, 'amount' => '99']), 409);
denied(fn() => $manual->decide($id, ['action' => 'approved'], 'admin'), 409);
$callback = ['razorpay_order_id' => 'order_Fixture', 'razorpay_payment_id' => 'pay_Fixture',
    'razorpay_signature' => hash_hmac('sha256', 'order_Fixture|pay_Fixture', 'checkoutfixture')];
denied(fn() => $gateway->checkout(str_repeat('b', 24), $id, $callback), 404);
denied(fn() => $gateway->checkout($customer, $id, [...$callback, 'razorpay_signature' => 'invalid']), 401);
$payment = ['id' => 'pay_Fixture', 'order_id' => 'order_Fixture', 'amount' => 100001, 'currency' => 'INR', 'status' => 'authorized', 'captured' => false];
check($gateway->checkout($customer, $id, $callback)[0] === 202, 'Uncaptured payment stays pending');
check($wallet->account($customer)['balancePaise'] === $before, 'Pending wallet unchanged');
$payment = [...$payment, 'status' => 'captured', 'captured' => true, 'amount' => 100000];
$order = [...$order, 'status' => 'paid', 'amount_paid' => 100001];
denied(fn() => $gateway->checkout($customer, $id, $callback), 409);
$payment['amount'] = 100001;
$event = ['account_id' => 'acc_Fixture', 'event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_Fixture']]]];
$raw = json_encode($event, JSON_THROW_ON_ERROR);
$headers = ['x-razorpay-event-id' => 'evt_fixture', 'x-razorpay-signature' => hash_hmac('sha256', $raw, str_repeat('t', 32))];
denied(fn() => $gateway->webhook($raw.' ', $event, $headers), 401);
$gateway->webhook($raw, $event, $headers);
$gateway->checkout($customer, $id, $callback);
$gateway->webhook($raw, $event, $headers);
check($wallet->account($customer)['balancePaise'] === $before + 100001, 'Webhook and callback together credit the gross amount once');
$online = $store->all(OMT\OnlinePayments::PAYMENTS);
check(count($online) === 1 && $online[0]['allocation'] === 'allocated' && $online[0]['amountPaise'] === 100001,
    'Webhook and callback produce one online payment record without reducing the credit');
check((new OMT\OnlinePayments($store, $settings))->report(['range' => 'all'])['total'] === 0,
    'The live reporting view excludes captured Test Mode transactions');
$refund = ['account_id' => 'acc_Fixture', 'event' => 'refund.processed', 'payload' => ['refund' => ['entity' => ['id' => 'rfnd_Fixture', 'payment_id' => 'pay_Fixture']]]];
$refundRaw = json_encode($refund, JSON_THROW_ON_ERROR);
$refundHeaders = ['x-razorpay-event-id' => 'evt_refund_fixture', 'x-razorpay-signature' => hash_hmac('sha256', $refundRaw, str_repeat('t', 32))];
$gateway->webhook($refundRaw, $refund, $refundHeaders);
$gateway->webhook($refundRaw, $refund, $refundHeaders);
check(count($store->all('razorpaywalletaudits')) === 1, 'Refund replay is audited once');
check($wallet->account($customer)['balancePaise'] === $before + 100001, 'Refund event leaves wallet reconciliation to the operator');
check($gateway->create($customer, $second)[1]['data']['status'] === 'credited', 'A retried tab does not open a new order');
check($store->events['wallet-credit:'.$id]['templateName'] === 'om_tiffin_wallet_credit_confirmed', 'Existing confirmation template reused');
check(count($store->events) === 1, 'Exactly one confirmation was queued');
check($manual->listing()[1]['data'][0]['gatewayPaymentId'] === 'pay_Fixture', 'Verified payments appear in history');
$production = [...$settings, 'database' => ['name' => 'maapn1f6_omtiffin']];
$wrongMode = new OMT\RazorpayWallet($store, $wallet, $manual, $production, $transport);
denied(fn() => $wrongMode->create($customer, $input), 503);
$cutover = new OMT\WalletTopUps($store, $wallet, [...$settings, 'razorpayWallet' => ['mode' => 'gateway', 'environment' => 'live', 'liveVerified' => true]]);
denied(fn() => $cutover->create($customer, $input), 409);
denied(fn() => $cutover->sendQr($customer, $id), 409);
echo "PASS isolated Razorpay wallet fixture: pilot access, raw signatures, captured amount, concurrent callbacks and retry deduplication, cutover and test isolation.\n";
