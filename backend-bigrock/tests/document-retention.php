<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';
require_once dirname(__DIR__).'/document-retention.php';

$store = new WalletStore();
$customer = str_repeat('a', 24);
$historical = ['_id'=>str_repeat('b', 24), 'customer'=>$customer, 'year'=>2026, 'month'=>12, 'cycle'=>'1', 'pendingAmount'=>0, 'status'=>'Paid'];
$current = [...$historical, 'cycle'=>2];
$receipt = ['_id'=>str_repeat('c', 24), 'customer'=>$customer, 'status'=>'Success', 'paymentDate'=>'2026-12-15T18:29:59Z'];
$afterBoundary = new DateTimeImmutable('2026-12-15T18:30:00Z');
$policy = new OMT\DocumentRetention($store, $afterBoundary);
check(OMT\DocumentRetention::ACTIVE_COPY_DAYS === 30, 'The minimum age is shared with storage status');
check($policy->holdReason('bill', $current, null) === 'retained_current_or_future_cycle', 'Current-cycle invoice survives irrespective of file age');
check($policy->holdReason('receipt', [...$receipt,'paymentDate'=>'2026-12-15T18:30:00Z'], $historical) === 'retained_current_or_future_cycle', 'Receipt date uses the IST billing cycle boundary');
check($policy->holdReason('receipt', $receipt, $current) === 'retained_current_or_future_cycle', 'Receipt inherits the current-cycle invoice hold');
check($policy->holdReason('receipt', [...$receipt,'createdAt'=>'2026-12-16T06:00:00Z'], $historical) === 'retained_current_or_future_cycle', 'Newly issued receipt is held even for an old payment');
check($policy->holdReason('receipt', [...$receipt,'paymentDate'=>'2026-11-31'], $historical) === 'retained_unknown_billing_cycle', 'Invalid historical dates cannot qualify');
check($policy->holdReason('bill', [...$historical,'cycle'=>null], null) === 'retained_unknown_billing_cycle', 'Ambiguous legacy cycle stays protected');
check($policy->holdReason('bill', [...$historical,'pendingAmount'=>1], null) === 'retained_payment_hold', 'Outstanding amount holds even when the status says paid');
check($policy->holdReason('receipt', [...$receipt,'status'=>'Pending'], $historical) === 'retained_payment_hold', 'Pending receipt is retained');
check($policy->holdReason('bill', [...$historical,'legalHold'=>true], null) !== null, 'Legal holds survive');
check($policy->holdReason('receipt', $receipt, [...$historical,'customer'=>str_repeat('d',24)]) !== null, 'A mismatched receipt owner is held');
check($policy->holdReason('receipt', $receipt, $historical) === null, 'A historical paid receipt passes just the retention rules');
$screenshotHash = str_repeat('a', 64);
$store->put('whatsappmessages', ['_id'=>str_repeat('f',24),'proofSha256'=>strtoupper($screenshotHash)]);
check((new OMT\DocumentRetention($store, $afterBoundary))->isPaymentProof($screenshotHash), 'An upload matching a payment screenshot stays protected');

$bill = $historical['_id'];
foreach ([
    ['payments', ['bill'=>$bill, 'status'=>'pending']],
    [OMT\OnlinePayments::PAYMENTS, ['bill'=>$bill, 'environment'=>'live', 'status'=>'authorized']],
    [OMT\OnlinePayments::PAYMENTS, ['bill'=>$bill, 'environment'=>'live', 'status'=>'captured', 'exceptions'=>[['type'=>'dispute']]]],
    ['razorpaybilllinks', ['bill'=>$bill, 'environment'=>'live', 'status'=>'partially_paid']],
    ['whatsappmessages', ['linkedBill'=>$bill, 'paymentStatus'=>'pending_review']],
] as [$collection, $row]) {
    $source = new WalletStore();
    $source->put($collection, ['_id'=>str_repeat('e',24), ...$row]);
    $policy = new OMT\DocumentRetention($source, $afterBoundary);
    check($policy->holdReason('bill', $historical, null) === 'retained_payment_hold', 'Related payment holds its bill');
    check($policy->holdReason('receipt', $receipt, $historical) === 'retained_payment_hold', 'Related payment also holds receipts for the bill');
}
echo "PASS PDF retention: IST billing-cycle boundary, active-copy age constant, payment and dispute holds, owner, invalid records and historical paid fixture. No files deleted.\n";
