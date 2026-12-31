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

// A bill with a payment link can be sent again on a new confirmation, with the same link.
$before = [$store->data, $store->events];
$folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'omt-link-'.bin2hex(random_bytes(6));
mkdir($folder);
file_put_contents($folder.'/render.php', '<?php stream_get_contents(STDIN);echo "%PDF-synthetic";');
$sender = new OMT\DocumentNotifications($store, new OMT\Documents($store, new OMT\PdfRenderer(PHP_BINARY, $folder.'/render.php')), $folder, $links);
$first = $sender->resend($invoiceId, ['sendKey' => ''])[1]['data']['eventKey'];
denied(fn() => $sender->resend($invoiceId, ['sendKey' => '']), 409);
denied(fn() => $sender->resend($invoiceId, ['sendKey' => $first]), 409);
$sentBill = $store->get('bills', $invoiceId);
$sentBill['whatsappDelivery']['status'] = 'delivered';
$store->put('bills', $sentBill);
$second = $sender->resend($invoiceId, ['sendKey' => $first])[1]['data']['eventKey'];
check($second !== $first && str_starts_with($second, 'bill-pay-online:plink_Fixture:') && $created === 1, 'Payment link bill sent again');
foreach (glob($folder.'/*') as $file) unlink($file);
rmdir($folder);
[$store->data, $store->events] = $before;
check(abs($remote['expire_by']-time()-30*86400)<=5, 'Regular links remain valid for 30 days');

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

$before = $store->get('bills', $invoiceId);
$after = [...$before, 'pendingAmount' => 0, 'status' => 'Paid'];
check(OMT\RazorpayBills::changesPayableBalance($before, $after), 'Settling a bill must close its old hosted link');
check(!OMT\RazorpayBills::changesPayableBalance($before, [...$before, 'whatsappDelivery' => ['status' => 'read']]), 'Delivery status does not close the link');
$store->put('razorpaybilllinks', $unused);
$unusedRemote['status'] = 'created';
$reconciliation->closeLinksBeforeBalanceChange($invoiceId, $unusedId);
check($unusedRemote['status'] === 'created', 'The link allocating its verified payment is exempt');
$unusedRemote['status'] = 'partially_paid';
$unusedRemote['amount_paid'] = 100;
$unusedRemote['payments'] = [['payment_id' => 'pay_InFlight', 'amount' => 100, 'status' => 'captured']];
denied(fn() => $reconciliation->closeLinksBeforeBalanceChange($invoiceId, null), 409);
check($store->get('razorpaybilllinks', $unusedId)['status'] === 'created', 'An in-flight capture is preserved for the webhook');
$unusedRemote = [...$unusedRemote, 'status' => 'created', 'amount_paid' => 0, 'payments' => []];
$reconciliation->closeLinksBeforeBalanceChange($invoiceId, null);
check($unusedRemote['status'] === 'cancelled' && $store->get('razorpaybilllinks', $unusedId)['status'] === 'cancelled',
    'An unused hosted link is cancelled before a manual balance change');

$renewStore = new WalletStore();
$renewStore->put('bills', ['_id'=>$invoiceId,'customer'=>$customer,'invoiceNo'=>'RENEW-001','pendingAmount'=>3.50]);
$renewed=[];
$renewTransport=function(string $path,?array $body)use(&$renewed):array{
    if($path==='/payment_links'&&$body!==null){
        $id='plink_Renew'.(count($renewed)+1);
        return $renewed[$id]=[...$body,'id'=>$id,'status'=>'created','amount_paid'=>0,'payments'=>[],'short_url'=>'https://rzp.io/rzp/'.basename($id)];
    }
    return $renewed[basename($path)];
};
$renewWallet=new OMT\Wallet($renewStore);
$renewGateway=new OMT\RazorpayWallet($renewStore,$renewWallet,new OMT\WalletTopUps($renewStore,$renewWallet,$settings),$settings,$renewTransport);
$renewService=new OMT\RazorpayBills($renewStore,new OMT\Billing($renewStore),$renewGateway,$settings);
$renewService->update(['enabled'=>true],['_id'=>'Admin']);
$originalId=$renewService->link($invoiceId,$customer)[1]['data']['linkId'];
$renewed[$originalId]['status']='expired';
$replacement=$renewService->link($invoiceId,$customer)[1]['data'];
check($replacement['linkId']!==$originalId&&$replacement['amountPaise']===350,'An expired link is replaced for the current outstanding amount');
check($renewService->link($invoiceId,$customer)[1]['data']['linkId']===$replacement['linkId']&&count($renewed)===2,'A valid replacement is reused');

$pilotStore = new WalletStore();
$pilotCustomer = str_repeat('f', 24);
$recipient = '919000000000';
$pilotStore->put('tiffins', ['_id'=>$pilotCustomer, 'barcode'=>'OMT-000069', 'customerName'=>'Pilot fixture', 'phone'=>$recipient]);
$invoice = OMT\RazorpayPilotBill::prepare($pilotStore);
$pilotBill = $invoice['_id'];
check(OMT\RazorpayPilotBill::prepare($pilotStore) === $invoice && count($pilotStore->all(OMT\RazorpayPilotBill::BILLS)) === 1,
    'Preparing the exact approved cycle twice preserves one isolated bill');
$otherBill = str_repeat('1', 24);
$regularBill = [...$invoice, '_id'=>$otherBill, 'invoiceNo'=>'OMTS-202612-0001'];
$pilotStore->put('bills', $regularBill);
$accounting = array_map(fn($collection) => $pilotStore->all($collection), ['bills', 'payments', 'walletaccounts', 'wallettransactions', 'tiffins']);
$pilotSettings = [
    'migration'=>['workersEnabled'=>true, 'externalMessagesEnabled'=>true],
    'razorpayWallet'=>[...$settings['razorpayWallet'], 'environment'=>'live', 'keyId'=>'rzp_live_Fixture'],
    'razorpayBills'=>['webhookSecret'=>$secret, 'livePilot'=>[
        'accountId'=>'acc_Fixture', 'customer'=>$pilotCustomer, 'bill'=>$pilotBill, 'amountPaise'=>100, 'clearanceVerified'=>true,
        'authorizationId'=>str_repeat('8', 24), 'expiresAt'=>time()+1800, 'confirmationRecipient'=>$recipient,
    ]],
];
$pilotWallet = new OMT\Wallet($pilotStore);
$pilotManual = new OMT\WalletTopUps($pilotStore, $pilotWallet, $pilotSettings);
$pilotProviderCalls = 0;
$pilotRemote = [];
$pilotPayment = ['id'=>'pay_Pilot', 'amount'=>100, 'currency'=>'INR', 'status'=>'captured', 'captured'=>true, 'method'=>'upi'];
$pilotTransport = function (string $path, ?array $body) use (&$pilotProviderCalls, &$pilotRemote, $pilotPayment): array {
    if ($path === '/payment_links' && $body !== null) {
        $pilotProviderCalls++;
        check($body['amount'] === 100 && $body['accept_partial'] === false && $body['reminder_enable'] === false,
            'Pilot issues an exact INR amount with no provider reminders');
        return $pilotRemote = [...$body, 'id'=>'plink_Pilot', 'status'=>'created', 'amount_paid'=>0,
            'short_url'=>'https://rzp.io/rzp/Pilot', 'payments'=>[]];
    }
    if ($path === '/payment_links/plink_Pilot') return $pilotRemote;
    if ($path === '/payments/pay_Pilot' && $body === null) return $pilotPayment;
    throw new RuntimeException('Unexpected pilot fixture request');
};
$pilotGateway = new OMT\RazorpayWallet($pilotStore, $pilotWallet, $pilotManual, $pilotSettings, $pilotTransport);
$pilotLinks = new OMT\RazorpayBills($pilotStore, new OMT\Billing($pilotStore), $pilotGateway, $pilotSettings);
$unclearedSettings = $pilotSettings;
unset($unclearedSettings['razorpayBills']['livePilot']['clearanceVerified']);
$unclearedLinks = new OMT\RazorpayBills($pilotStore, new OMT\Billing($pilotStore), $pilotGateway, $unclearedSettings);
denied(fn() => $unclearedLinks->link($pilotBill, $pilotCustomer), 409);
check($pilotLinks->enabled() === false && $pilotLinks->status(customer:$pilotCustomer)[1]['data']['pilotBillId'] === $pilotBill,
    'Pilot presents only the approved bill and keeps global payments OFF');
check($pilotLinks->status(customer:$customer)[1]['data']['pilotBillId'] === null, 'Pilot identity stays private');
denied(fn() => $pilotLinks->link($otherBill, $pilotCustomer), 409);
denied(fn() => $pilotLinks->link($pilotBill, $customer), 409);
$pilotStore->put(OMT\RazorpayPilotBill::BILLS, [...$invoice, 'pendingAmount'=>2]);
denied(fn() => $pilotLinks->link($pilotBill, $pilotCustomer), 409);
$wrongAmountSettings = $pilotSettings;
$wrongAmountSettings['razorpayBills']['livePilot']['amountPaise'] = 200;
$wrongAmountLinks = new OMT\RazorpayBills($pilotStore, new OMT\Billing($pilotStore), $pilotGateway, $wrongAmountSettings);
denied(fn() => $wrongAmountLinks->link($pilotBill, $pilotCustomer), 409);
check($pilotProviderCalls === 0, 'Rejected scope and changed amounts never reach the provider');
$pilotStore->put(OMT\RazorpayPilotBill::BILLS, $invoice);
check($pilotLinks->link($pilotBill, $pilotCustomer)[1]['data']['amountPaise'] === 100, 'Pilot exposes the authorized amount');
$pilotLinks->link($pilotBill, $pilotCustomer);
check($pilotProviderCalls === 1 && $pilotLinks->cancelUnusedLinks() === ['cancelled'=>0,'needsRetry'=>0], 'Pilot link is reused and kept while authorized');
$pilotRemote['payments'][] = ['payment_id'=>'pay_Pilot', 'status'=>'captured', 'amount'=>100];
$pilotRemote['status'] = 'paid';
$pilotRemote['amount_paid'] = 100;
$body = ['account_id'=>'acc_Fixture', 'event'=>'payment_link.paid', 'payload'=>[
    'payment_link'=>['entity'=>['id'=>'plink_Pilot', 'reference_id'=>$pilotRemote['reference_id']]],
    'payment'=>['entity'=>['id'=>'pay_Pilot']],
]];
$raw = json_encode($body, JSON_THROW_ON_ERROR);
$headers = ['x-razorpay-signature'=>hash_hmac('sha256',$raw,$secret), 'x-razorpay-event-id'=>'evt_Pilot'];
$pilotLinks->webhook($raw, $body, $headers);
$pilotLinks->webhook($raw, $body, $headers);
check(count($pilotStore->all(OMT\RazorpayPilotBill::RECEIPTS)) === 1
    && $pilotStore->get(OMT\RazorpayPilotBill::BILLS,$pilotBill)['status'] === 'Paid',
    'Signed capture allocates exactly once to the approved isolated bill');
check(array_map(fn($collection) => $pilotStore->all($collection), ['bills', 'payments', 'walletaccounts', 'wallettransactions', 'tiffins']) === $accounting,
    'Capture preserves ordinary accounting and customer records exactly');
check($pilotStore->all(OMT\OnlinePayments::PAYMENTS) === [] && count($pilotStore->all(OMT\OnlinePayments::PILOT_PAYMENTS)) === 1,
    'Pilot capture enters the isolated provider history only');
check($pilotStore->all('razorpaybilllinks')[0]['captureWebhookEvent'] === 'evt_Pilot', 'Signed delivery evidence persists');
check(count($pilotStore->events) === 1 && array_values($pilotStore->events)[0]['approvedRecipient'] === $recipient,
    'Captured bill queues one receipt, restricted to the approved destination');
check(array_values($pilotStore->events)[0]['pilotBillReceipt'] === true, 'Receipt queue uses the isolated payment record');
denied(fn() => $pilotLinks->link($pilotBill, $pilotCustomer), 409);
echo "PASS isolated bill payments: global activation guard, partial allocation, capture after OFF, safe cancellation and one exact-amount Live pilot with a mocked provider.\n";
