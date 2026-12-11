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
    if ($path === '/orders/order_Fixture/payments') return ['items' => $payment ? [$payment] : []];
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
$reopened = $gateway->create($customer, $second);
check($reopened[0] === 202 && $reopened[1]['data']['requestId'] === $id && !isset($reopened[1]['data']['keyId']) && $creates === 1,
    'Concurrent tabs can only check the initial order');
denied(fn() => $gateway->create($customer, [...$input, 'amount' => '99']), 409);
denied(fn() => $manual->decide($id, ['action' => 'approved'], 'admin'), 409);
$callback = ['razorpay_order_id' => 'order_Fixture', 'razorpay_payment_id' => 'pay_Fixture',
    'razorpay_signature' => hash_hmac('sha256', 'order_Fixture|pay_Fixture', 'checkoutfixture')];
denied(fn() => $gateway->checkout(str_repeat('b', 24), $id, $callback), 404);
denied(fn() => $gateway->checkout($customer, $id, [...$callback, 'razorpay_signature' => 'invalid']), 401);
$payment = ['id' => 'pay_Fixture', 'order_id' => 'order_Fixture', 'amount' => 100001, 'currency' => 'INR', 'status' => 'authorized', 'captured' => false];
check($gateway->checkout($customer, $id, $callback)[0] === 202, 'Uncaptured payment stays pending');
check($wallet->account($customer)['balancePaise'] === $before, 'Pending wallet unchanged');
$payment['status'] = 'failed';
$payment['error_reason'] = 'payment_risk_check_failed';
$order['status'] = 'attempted';
denied(fn() => $gateway->checkPayment(str_repeat('b', 24), $id), 404);
check($gateway->checkPayment($customer, $id)[1]['data']['status'] === 'failed', 'A failed attempt can be read without a callback');
check($wallet->account($customer)['balancePaise'] === $before && count($store->events) === 0, 'Failed attempt leaves credit and confirmation untouched');
$failed = $store->all(OMT\OnlinePayments::PAYMENTS);
check(count($failed) === 1 && $failed[0]['status'] === 'failed' && $failed[0]['error_reason'] === 'payment_risk_check_failed',
    'Failed payment and provider reason are retained separately from successful collections');
$payment = [...$payment, 'status' => 'captured', 'captured' => true, 'amount' => 100000];
$order = [...$order, 'status' => 'paid', 'amount_paid' => 100001];
denied(fn() => $gateway->checkout($customer, $id, $callback), 409);
$payment['amount'] = 100001;
unset($payment['error_reason']);
$row = $store->get('wallettopups', $id);
$row['gatewayCheckedAt'] = time() - 16;
$store->put('wallettopups', $row);
check($gateway->checkPayment($customer, $id)[1]['data']['status'] === 'credited', 'A late verified capture is reconciled without waiting for the browser callback or webhook');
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

$regular = $settings;
$regular['razorpayWallet'] = [...$settings['razorpayWallet'], 'mode'=>'gateway', 'environment'=>'live',
    'keyId'=>'rzp_live_Synthetic', 'liveVerified'=>true];
$older = $store->put('wallettopups', ['customer'=>$customer,'status'=>'gateway_pending','gateway'=>'razorpay',
    'gatewayEnvironment'=>'live','gatewayAccountId'=>'acc_Fixture','gatewayOrderId'=>'order_Older',
    'gatewayOutcome'=>'failed','pilotAuthorizationId'=>str_repeat('e',24),'amountPaise'=>100,
    'gatewayRequestIds'=>['33333333-3333-4333-8333-333333333333']], true);
$regularOrders = [];
$regularPayments = [];
$regularCreates = 0;
$regularTransport = function (string $path, ?array $body) use (&$regularOrders, &$regularPayments, &$regularCreates): array {
    if (preg_match('~^/orders/(order_Regular\d+)$~D', $path, $match)) return $regularOrders[$match[1]];
    if (preg_match('~^/payments/(pay_Regular\d+)$~D', $path, $match)) return $regularPayments[$match[1]];
    if ($path !== '/orders' || $body === null) throw new RuntimeException('Unexpected regular wallet fixture request');
    $orderId = 'order_Regular'.++$regularCreates;
    return $regularOrders[$orderId] = [...$body, 'id'=>$orderId, 'status'=>'created',
        'amount_paid'=>0, 'amount_due'=>$body['amount'], 'attempts'=>0];
};
$alwaysOn = new OMT\RazorpayWallet($store, $wallet, $cutover, $regular, $regularTransport);
denied(fn() => $alwaysOn->create($customer, ['amount'=>'1','requestId'=>$older['gatewayRequestIds'][0]]), 409);
$fresh = $alwaysOn->create($customer, ['amount'=>'100','requestId'=>'44444444-4444-4444-8444-444444444444'])[1]['data'];
check($fresh['requestId'] !== $older['_id'] && isset($fresh['keyId']), 'Closed pilot does not prevent a new regular recharge');
check($store->get('wallettopups',$older['_id']) === $older, 'Closed pilot remains available for historical reconciliation');
$freshRow = $store->get('wallettopups',$fresh['requestId']);
$regularList = array_column((new OMT\WalletTopUps($store, $wallet, $regular))->listing($customer)[1]['data'], null, '_id');
check($regularList[$fresh['requestId']]['canResumeCheckout'] === true,
    'The regular wallet exposes a resume action for its unused order');
denied(fn() => $alwaysOn->resumeCheckout(str_repeat('b',24), $fresh['requestId']), 404);
denied(fn() => $alwaysOn->resumeCheckout($customer, $older['_id']), 409);
denied(fn() => $gateway->resumeCheckout($customer, $fresh['requestId']), 409);
$resumed = $alwaysOn->resumeCheckout($customer, $fresh['requestId'])[1]['data'];
check($resumed === $fresh && $regularCreates === 1 && $store->get('wallettopups', $fresh['requestId']) === $freshRow,
    'Resume returns the same checkout and leaves the order and payment records untouched');
$regularOrder = &$regularOrders[$fresh['orderId']];
$regularOrder['attempts'] = 1;
denied(fn() => $alwaysOn->resumeCheckout($customer, $fresh['requestId']), 409);
$regularOrder['attempts'] = 0;
$regularOrder['amount_paid'] = 10000;
denied(fn() => $alwaysOn->resumeCheckout($customer, $fresh['requestId']), 409);
$store->put('wallettopups',[...$freshRow,'gatewayOutcome'=>'refund_pending']);
denied(fn() => $alwaysOn->resumeCheckout($customer, $fresh['requestId']), 409);
$secondInput = ['amount'=>'500.25', 'requestId'=>'55555555-5555-4555-8555-555555555555'];
$newCheckout = $alwaysOn->create($customer, $secondInput)[1]['data'];
check($newCheckout['amount'] === 50025 && $newCheckout['orderId'] !== $fresh['orderId'] && $regularCreates === 2,
    'A different amount opens its own exact checkout while the old amount is pending');
foreach ([$secondInput, [...$secondInput, 'requestId'=>'66666666-6666-4666-8666-666666666666']] as $retry) {
    $duplicate = $alwaysOn->create($customer, $retry);
    check($duplicate[0] === 202 && $duplicate[1]['data']['requestId'] === $newCheckout['requestId'] && $regularCreates === 2,
        'A repeat or other tab reuses the pending order for the same amount');
}
denied(fn() => $alwaysOn->create($customer, [...$secondInput, 'amount'=>'500']), 409);
check($store->get('wallettopups', $fresh['requestId'])['gatewayOutcome'] === 'refund_pending',
    'Creating a different recharge does not change the old outcome');
check($alwaysOn->resumeCheckout($customer, $newCheckout['requestId'])[1]['data'] === $newCheckout,
    'Checkout resumption uses the matching order and amount');

$regularBefore = $wallet->account($customer)['balancePaise'];
foreach ([$newCheckout, $fresh] as $checkoutIndex => $paidCheckout) {
    $paidOrder = $paidCheckout['orderId'];
    $paidAmount = $paidCheckout['amount'];
    $paymentId = 'pay_Regular'.($checkoutIndex + 1);
    $regularOrders[$paidOrder] = [...$regularOrders[$paidOrder], 'status'=>'paid', 'amount_paid'=>$paidAmount];
    $regularPayments[$paymentId] = ['id'=>$paymentId, 'order_id'=>$paidOrder, 'amount'=>$paidAmount,
        'currency'=>'INR', 'status'=>'captured', 'captured'=>true];
    $paidEvent = ['account_id'=>'acc_Fixture', 'event'=>'payment.captured', 'payload'=>['payment'=>['entity'=>['id'=>$paymentId]]]];
    $paidRaw = json_encode($paidEvent, JSON_THROW_ON_ERROR);
    $paidHeaders = ['x-razorpay-event-id'=>'evt_regular_'.$checkoutIndex,
        'x-razorpay-signature'=>hash_hmac('sha256', $paidRaw, $regular['razorpayWallet']['webhookSecret'])];
    $alwaysOn->webhook($paidRaw, $paidEvent, $paidHeaders);
    $alwaysOn->webhook($paidRaw, $paidEvent, $paidHeaders);
}
check($wallet->account($customer)['balancePaise'] === $regularBefore + 60025,
    'The later capture of an older order credits each distinct payment exactly once');

$pilotStore = new WalletStore();
$pilotWallet = new OMT\Wallet($pilotStore);
$pilotStore->put('tiffins', ['_id'=>$customer,'customerName'=>'Synthetic pilot','phone'=>'9999999999']);
$pilotWallet->activate($customer, $pilotWallet->preview($customer)['fingerprint'], 'synthetic');
$pilotSettings = $settings;
$pilotSettings['razorpayWallet']['environment'] = 'live';
$pilotSettings['razorpayWallet']['keyId'] = 'rzp_live_Synthetic';
$topups = new OMT\WalletTopUps($pilotStore, $pilotWallet, $pilotSettings);
$factory = fn(array $config) => new OMT\RazorpayWallet($pilotStore, $pilotWallet, $topups, $config, $transport);
check(OMT\RazorpayWallet::mode($pilotSettings,$customer)==='manual', 'Unbounded live pilot cannot activate');
$pilotSettings['razorpayWallet']['livePilot'] = ['customer'=>$customer,'authorizationId'=>str_repeat('c',24),
    'amountPaise'=>500,'confirmationRecipient'=>'919999999999'];
$pilotGateway = $factory($pilotSettings);
$pilotInput = ['amount'=>'5.00','requestId'=>'33333333-3333-4333-8333-333333333333'];
$historicPilot = $pilotStore->put('wallettopups', ['customer'=>$customer, 'gateway'=>'razorpay', 'gatewayEnvironment'=>'live',
    'gatewayAccountId'=>$pilotSettings['razorpayWallet']['accountId'], 'status'=>'gateway_pending', 'amountPaise'=>500,
    'pilotAuthorizationId'=>str_repeat('d',24), 'gatewayOutcome'=>'failed'], true);
check($pilotGateway->availability($customer)[1]['data']['pilotRequestId'] === null,
    'A historical failed order cannot block a new bounded authorization');
denied(fn() => $pilotGateway->create($customer, [...$pilotInput,'amount'=>'6.00']), 409);
denied(fn() => $pilotGateway->create(str_repeat('b',24), $pilotInput), 409);
$pilotStore->data['tiffins'][$customer]['phone'] = '8888888888';
denied(fn() => $pilotGateway->create($customer, $pilotInput), 409);
$pilotStore->data['tiffins'][$customer]['phone'] = '9999999999';
$pilotCheckout = $pilotGateway->create($customer, $pilotInput)[1]['data'];
check($pilotGateway->availability($customer)[1]['data']['pilotRequestId'] === $pilotCheckout['requestId'],
    'Only the current authorization order is returned for checkout recovery');
$freshRequest = [...$pilotInput,'requestId'=>'44444444-4444-4444-8444-444444444444'];
check($pilotGateway->create($customer,$freshRequest)[1]['data']['orderId']===$pilotCheckout['orderId'] && $creates===2,
    'Alternate request IDs reopen one bounded order');
$savedPilot = $pilotStore->get('wallettopups', $pilotCheckout['requestId']);
$pilotStore->put('wallettopups', [...$savedPilot, 'gatewayOutcome'=>'failed']);
denied(fn() => $pilotGateway->create($customer, $freshRequest), 409);
check($creates === 2 && $pilotStore->get('wallettopups', $historicPilot['_id']) === $historicPilot,
    'A failed current pilot cannot be retried and the historic pilot is unchanged');
$pilotStore->put('wallettopups', $savedPilot);
$order = [...$order, 'status'=>'paid','amount_paid'=>500];
$payment = ['id'=>'pay_Fixture','order_id'=>'order_Fixture','amount'=>500,'currency'=>'INR','status'=>'captured','captured'=>true];
$pilotGateway->checkout($customer,$pilotCheckout['requestId'],$callback);
$pilotGateway->webhook($raw,$event,$headers);
$pilotGateway->webhook($raw,$event,$headers);
check($pilotGateway->create($customer,$freshRequest)[1]['data']['status']==='credited' && $creates===2,
    'Credited pilot cannot create another provider order');
check($pilotWallet->account($customer)['balancePaise']===500
    && $pilotStore->events['wallet-credit:'.$pilotCheckout['requestId']]['to']==='919999999999', 'Exact ₹5 credit and one authorized confirmation intent');
$pilotAudits = $pilotStore->all('razorpaywalletaudits');
check(count($pilotAudits)===1 && $pilotAudits[0]['captureVerified'] && $pilotAudits[0]['paymentId']==='pay_Fixture',
    'A signed capture webhook is recorded once even when Checkout credited first');
echo "PASS isolated Razorpay wallet fixture: pilot access, raw signatures, captured amount, concurrent callbacks and retry deduplication, cutover and test isolation.\n";
