<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';

$store = new WalletStore();
$customer = str_repeat('a', 24);
$bill = str_repeat('b', 24);
$store->put('tiffins', ['_id' => $customer, 'customerName' => 'Synthetic', 'phone' => '9999999999']);
$store->put('bills', ['_id' => $bill, 'customer' => $customer, 'invoiceNo' => 'B-001', 'totalAmount' => 2700.00, 'pendingAmount' => 1700.00]);
$live = ['environment' => 'live', 'accountId' => 'acc_Fixture', 'keyId' => 'rzp_live_fixture',
    'keySecret' => 'synthetic-key', 'webhookSecret' => str_repeat('x', 32)];
$settings = ['razorpayWallet' => $live, 'JWT_SECRET' => 'fixture-admin-secret', 'CUSTOMER_JWT_SECRET' => 'fixture-customer-secret',
    'migration' => ['writesEnabled' => true]];
$fixturePayments = [
    'pay_Wallet' => ['id' => 'pay_Wallet', 'amount' => 100000, 'order_id' => 'order_Wallet', 'fee' => 2360, 'tax' => 360],
    'pay_Bill' => ['id' => 'pay_Bill', 'amount' => 100000, 'order_id' => 'order_Bill', 'fee' => 1180, 'tax' => 180, 'amount_refunded' => 1000],
    'pay_Unmatched' => ['id' => 'pay_Unmatched', 'amount' => 500, 'order_id' => null, 'status' => 'refunded', 'captured' => false],
];
foreach ($fixturePayments as &$payment) {
    $payment += ['currency' => 'INR', 'status' => 'captured', 'captured' => true, 'created_at' => time() - 3600, 'method' => 'upi'];
}
unset($payment);
$walletIdentity = ['purpose' => 'wallet', 'reference' => 'local-wallet', 'customer' => $customer];
$billIdentity = ['purpose' => 'bill', 'reference' => 'local-bill-link', 'customer' => $customer, 'bill' => $bill, 'linkId' => 'plink_Bill'];
OMT\OnlinePayments::observe($store, $live, $walletIdentity, $fixturePayments['pay_Wallet'], 'allocated');
OMT\OnlinePayments::observe($store, $live, $walletIdentity, [...$fixturePayments['pay_Wallet'], 'status' => 'authorized', 'captured' => false]);
OMT\OnlinePayments::observe($store, $live, $billIdentity, $fixturePayments['pay_Bill'], 'allocated',
    ['id' => 'rfnd_Partial', 'createdAt' => time(), 'type' => 'refund', 'status' => 'processed']);
OMT\OnlinePayments::observe($store, [...$live, 'environment' => 'test'], $walletIdentity, $fixturePayments['pay_Wallet'], 'allocated');
OMT\OnlinePayments::observe($store, $live, [...$walletIdentity, 'reference' => 'pending'], [...$fixturePayments['pay_Wallet'],
    'id' => 'pay_Failed', 'status' => 'failed', 'captured' => false, 'amount' => 10000, 'order_id' => 'order_Failed']);
$fixtures = [
    ['entity_id' => 'pay_Wallet', 'type' => 'payment', 'credit' => 97640, 'debit' => 0, 'amount' => 100000],
    ['entity_id' => 'pay_Bill', 'type' => 'payment', 'credit' => 98820, 'debit' => 0, 'amount' => 100000],
    ['entity_id' => 'rfnd_Partial', 'type' => 'refund', 'payment_id' => 'pay_Bill', 'credit' => 0, 'debit' => 1000, 'amount' => 1000],
    ['entity_id' => 'pay_Unrelated', 'type' => 'payment', 'credit' => 250000, 'debit' => 0, 'amount' => 250000],
];
foreach ($fixtures as &$entry) {
    $entry += ['currency' => 'INR', 'settled' => true, 'settled_at' => time(), 'settlement_id' => 'setl_Shared', 'settlement_utr' => 'SyntheticUTR'];
}
unset($entry);
$refund = ['id' => 'rfnd_Partial', 'payment_id' => 'pay_Bill', 'currency' => 'INR', 'amount' => 1000, 'status' => 'processed', 'acquirer_data' => ['rrn' => '123456789012']];
$unmatched = ['id' => 'rfnd_Unmatched', 'payment_id' => 'pay_Unmatched', 'currency' => 'INR', 'amount' => 500, 'status' => 'pending'];
$transport = function ($path, $body) use ($fixturePayments, $fixtures, $refund, $unmatched) {
    check($body === null, 'Synchronization never writes to Razorpay');
    if (str_starts_with($path, '/settlements/recon/combined?')) return ['items' => $fixtures];
    if (str_starts_with($path, '/payments/pay_Bill/refunds?')) return ['items' => [$refund]];
    if (str_starts_with($path, '/payments/pay_Wallet/refunds?')) return ['items' => []];
    if ($path === '/payments/pay_Unmatched/refunds/rfnd_Unmatched') return $unmatched;
    if ($path === '/payments/pay_Unmatched/refunds/rfnd_Wrong') return $unmatched;
    $key = basename($path);
    if (isset($fixturePayments[$key])) return $fixturePayments[$key];
    throw new OMT\HttpError(502, 'Simulated provider failure');
};
$wallet = new OMT\Wallet($store);
$gateway = new OMT\RazorpayWallet($store, $wallet, new OMT\WalletTopUps($store, $wallet, $settings), $settings, $transport);
$online = new OMT\OnlinePayments($store, $settings);
$before = $store->all('bills');
check($online->sync($gateway, 'fixture')[1]['data']['matchedEntries'] === 3, 'Only known payments and their refunds contribute to the shared batch');
denied(fn() => $online->sync($gateway, 'fixture'), 429);
$sync = $store->all('razorpayonlinesync')[0];
$store->put('razorpayonlinesync', [...$sync, 'nextAllowedAt' => 0]);
check($online->sync($gateway, 'fixture')[1]['data']['matchedEntries'] === 3
    && count($store->all(OMT\OnlinePayments::SETTLEMENTS)) === 3, 'Replaying the provider page preserves one entry for each contribution');
$report = $online->report(['range' => 'all'], true);
$totals = $report['summary'];
check($totals['grossPaise'] === 200000 && $totals['successful'] === 2 && $totals['failed'] === 1, 'Test, failed and uncaptured amounts never count as collection');
check($totals['feePaise'] === 3540 && $totals['feeExcludingTaxPaise'] === 3000 && $totals['taxPaise'] === 540, 'Inclusive fees decompose exactly once');
check($totals['expectedNetPaise'] === 195460 && $totals['refundedPaise'] === 1000, 'Expected net uses actual verified fees and refunds');
check(count($report['settlements']) === 1 && $report['settlements'][0]['transactionCount'] === 2
    && $totals['providerSettlementPaise'] === 195460 && $totals['bankVerifiedPaise'] === null, 'One batch, verified contribution and no unsupported bank verification');
check($online->report(['range' => 'all', 'search' => 'B-001'])['total'] === 1, 'Filtered lookup resolves the original bill');
check($online->report(['range' => 'all', 'status' => 'partially_refunded'])['total'] === 1, 'Refund status filter matches the right payment');
check($online->report(['range' => 'all', 'refundStatus' => 'processed', 'status' => 'captured'])['total'] === 1, 'Payment and refund filters are independent');
$refunded = $online->report(['range'=>'all','search'=>'rfnd_Partial'], true)['transactions'][0];
check($refunded['paymentStatus'] === 'captured' && $refunded['refundStatus'] === 'processed' && $refunded['processedRefundPaise'] === 1000
    && $refunded['refunds'][0]['bankReferenceMasked'] !== '123456789012', 'Export includes verified refund details with masked bank reference');
$unbound = $online->reconcileRefund($gateway, ['paymentId'=>'pay_Unmatched','refundId'=>'rfnd_Unmatched'])[1]['data'];
check($unbound['scope'] === 'unmatched_merchant' && $unbound['status'] === 'pending' && !$unbound['captured']
    && !isset($unbound['customer']) && $online->report(['range'=>'all','search'=>'rfnd_Unmatched'])['total'] === 0,
    'Unbound refunds stay separate and their provider status is not bank credit');
denied(fn() => $online->reconcileRefund($gateway, ['paymentId'=>'pay_Unmatched','refundId'=>'rfnd_Wrong']), 502);
check($store->all('bills') === $before && !$store->all('payments') && !$store->events, 'Synchronization does not touch invoices, receipts, or notifications');
$router = new OMT\Router($store, $settings);
$customerToken = OMT\signToken(['id' => $customer, 'type' => 'customer'], $settings['CUSTOMER_JWT_SECRET'], 300);
$employeeToken = OMT\signToken(['id' => $customer, 'type' => 'employee'], OMT\employeeSecret($settings), 300);
foreach (['/online-payments', '/online-payments/export', '/online-payments/pdf', '/online-payments/refund-reconciliation',
    '/online-payments/transactions/fixture', '/online-payments/settlements/setl_Shared'] as $route) {
    denied(fn() => $router->dispatch('GET', $route), 401);
    denied(fn() => $router->dispatch('GET', $route, token: $customerToken), 401);
    denied(fn() => $router->dispatch('GET', $route, token: $employeeToken), 401);
}
denied(fn() => $router->dispatch('POST', '/online-payments/sync'), 401);
$admin = str_repeat('d', 24);
$store->put('admins', ['_id' => $admin]);
$adminToken = OMT\signToken(['id' => $admin, 'type' => 'admin'], $settings['JWT_SECRET'], 300);
check($router->dispatch('GET', '/online-payments/export', ['range' => 'all'], token: $adminToken)[1]['data']['summary'] === $totals,
    'Admin export uses exactly the dashboard totals');
$failedStore = new WalletStore();
for ($index=0;$index<7;$index++) {
    OMT\OnlinePayments::observe($failedStore,['environment'=>'live','accountId'=>$settings['razorpayWallet']['accountId']],
        ['purpose'=>'wallet','reference'=>'synthetic-order','customer'=>$customer],
        ['id'=>'pay_RiskFixture'.$index,'amount'=>500,'currency'=>'INR','status'=>'failed','captured'=>false]);
}
$risk = (new OMT\OnlinePayments($failedStore,$settings))->report(['range'=>'all']);
check($risk['summary']['failed']===7 && $risk['summary']['successful']===0 && $risk['summary']['grossPaise']===0
    && array_sum(array_column($risk['transactions'],'capturedPaise'))===0
    && array_sum(array_column($risk['transactions'],'amountPaise'))===3500,
    'Seven failed INR 5 attempts show INR 35 attempted and INR 0 captured');
echo "PASS Online Payments: isolated provider state, GST, refunds, settlement attribution, reporting filters, write isolation, admin gates and sync throttling.\n";

for ($index=7;$index<28;$index++) {
    OMT\OnlinePayments::observe($failedStore,['environment'=>'live','accountId'=>$settings['razorpayWallet']['accountId']],
        ['purpose'=>'wallet','reference'=>'synthetic-order','customer'=>$customer],
        ['id'=>'pay_RiskFixture'.$index,'amount'=>500,'currency'=>'INR','status'=>'failed','captured'=>false]);
}
$pages=new OMT\OnlinePayments($failedStore,$settings);
$query=['range'=>'all','purpose'=>'wallet','page'=>2];
$second=$pages->report($query);
$export=$pages->report($query,true);
check(count($second['transactions'])===3&&count($export['transactions'])===28&&$second['summary']===$export['summary']
    &&$export['summary']['failed']===28,'Paged results keep full totals and export every matching transaction');
