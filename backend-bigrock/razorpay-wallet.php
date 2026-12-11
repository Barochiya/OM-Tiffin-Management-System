<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/online-payments.php';
require_once __DIR__.'/wallet-failure-notices.php';

final class RazorpayWallet {
    private const PURPOSE = 'WALLET_RECHARGE';
    private const CLOSED_OUTCOMES = ['failed', 'refunded', 'cancelled', 'expired'];

    public function __construct(
        private readonly Store $store,
        private readonly Wallet $wallet,
        private readonly WalletTopUps $topUps,
        private readonly array $settings,
        private readonly ?\Closure $transport = null,
    ) {}

    public static function mode(array $settings, string $customer): string {
        $config = $settings['razorpayWallet'] ?? [];
        if (($config['mode'] ?? '') === 'gateway' && ($config['environment'] ?? '') === 'live'
            && ($config['liveVerified'] ?? false) === true) return 'gateway';
        if (($config['mode'] ?? '') === 'pilot' && in_array($customer, $config['pilotCustomers'] ?? [], true)) {
            if (($config['environment'] ?? null) === 'test' || self::livePilot($config, $customer) !== null) return 'pilot';
        }
        return 'manual';
    }

    public static function isCurrentPendingOrder(array $settings, string $customer, array $row): bool {
        $config = $settings['razorpayWallet'] ?? [];
        return self::mode($settings, $customer) === 'gateway'
            && ($row['customer'] ?? null) === $customer
            && ($row['gateway'] ?? null) === 'razorpay'
            && ($row['gatewayEnvironment'] ?? null) === $config['environment']
            && ($row['gatewayAccountId'] ?? null) === ($config['accountId'] ?? '')
            && ($row['status'] ?? null) === 'gateway_pending'
            && !in_array($row['gatewayOutcome'] ?? null, self::CLOSED_OUTCOMES, true);
    }

    public static function canResumeCheckout(array $settings, string $customer, array $row): bool {
        return self::isCurrentPendingOrder($settings, $customer, $row)
            && ($row['gatewayOutcome'] ?? 'awaiting') === 'awaiting'
            && !isset($row['pilotAuthorizationId']) && !isset($row['gatewayLatestAttemptId'])
            && !empty($row['gatewayOrderId']);
    }

    public function resumeCheckout(string $customer, string $id): array {
        $row = $this->store->get('wallettopups', $id);
        if (!$row || ($row['customer'] ?? null) !== $customer) throw new HttpError(404, 'Recharge order not found.');
        if (!self::canResumeCheckout($this->settings, $customer, $row) || !$this->wallet->account($customer)) {
            throw new HttpError(409, 'Check Payment Status for this recharge.');
        }
        $config = $this->credentials();
        $orderId = self::identifier($row['gatewayOrderId'], 'order');
        $order = $this->api($config, '/orders/'.$orderId);
        $this->verifyOrder($row, $config, $orderId, $order);
        if (($order['status'] ?? null) !== 'created' || ($order['attempts'] ?? null) !== 0
            || ($order['amount_paid'] ?? null) !== 0 || ($order['amount_due'] ?? null) !== $row['amountPaise']) {
            throw new HttpError(409, 'Check Payment Status for this recharge.');
        }
        return success([
            'requestId' => $id, 'status' => 'pending', 'orderId' => $orderId,
            'keyId' => $config['keyId'], 'amount' => $row['amountPaise'], 'currency' => 'INR',
        ]);
    }

    private static function livePilot(array $config, string $customer): ?array {
        $pilot = $config['livePilot'] ?? null;
        if (($config['environment'] ?? null) !== 'live' || ($config['pilotCustomers'] ?? null) !== [$customer]
            || !is_array($pilot) || ($pilot['customer'] ?? null) !== $customer
            || !is_string($pilot['authorizationId'] ?? null) || !preg_match('/^[a-f0-9]{24}$/D', $pilot['authorizationId'])
            || !is_int($pilot['amountPaise'] ?? null) || $pilot['amountPaise'] < 100 || $pilot['amountPaise'] > 5000000
            || !is_string($pilot['confirmationRecipient'] ?? null) || !preg_match('/^91[6-9]\d{9}$/D', $pilot['confirmationRecipient'])) return null;
        return $pilot;
    }

    public function availability(string $customer): array {
        $mode = self::mode($this->settings, $customer);
        $pilot = $mode === 'pilot' ? self::livePilot($this->settings['razorpayWallet'], $customer) : null;
        if ($pilot === null) return success(['mode' => $mode, 'pilotAmountPaise' => null]);
        $account = $this->settings['razorpayWallet']['accountId'] ?? null;
        $order = $this->store->first('wallettopups', fn($row) => ($row['customer'] ?? null) === $customer
            && ($row['gateway'] ?? null) === 'razorpay' && ($row['status'] ?? null) === 'gateway_pending'
            && ($row['gatewayEnvironment'] ?? null) === 'live' && ($row['gatewayAccountId'] ?? null) === $account
            && ($row['pilotAuthorizationId'] ?? null) === $pilot['authorizationId']);
        return success(['mode' => $mode, 'pilotAmountPaise' => $pilot['amountPaise'], 'pilotRequestId' => $order['_id'] ?? null]);
    }

    public function credentials(): array {
        $config = $this->settings['razorpayWallet'] ?? [];
        $mode = $config['environment'] ?? '';
        $isolated = ($config['isolatedTestEnvironment'] ?? false) === true
            && !empty($this->settings['database']['name'])
            && $this->settings['database']['name'] !== 'maapn1f6_omtiffin'
            && empty($this->settings['migration']['externalMessagesEnabled']);
        if (!in_array($mode, ['live', 'test'], true) || ($mode === 'test' && !$isolated)
            || !preg_match('/^rzp_'.$mode.'_[A-Za-z0-9]+$/D', $config['keyId'] ?? '')
            || empty($config['keySecret']) || strlen($config['webhookSecret'] ?? '') < 32
            || !preg_match('/^acc_[A-Za-z0-9]+$/D', $config['accountId'] ?? '')) {
            throw new HttpError(503, 'Razorpay wallet payments are unavailable.');
        }
        return $config;
    }

    public function connection(): array {
        $config = $this->credentials();
        if ($config['environment'] !== 'live') throw new HttpError(409, 'Live Razorpay keys are required for the production connectivity check.');
        $curl = curl_init('https://api.ipify.org');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        try {
            $ip = curl_exec($curl);
            $ok = curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200;
        } finally {
            curl_close($curl);
        }
        if (!$ok || !is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new HttpError(502, 'Unable to identify the BigRock PHP outbound IPv4.');
        }
        $expected = $config['expectedOutboundIPv4'] ?? '66.116.209.31';
        if ($ip !== $expected) return success(['outboundIPv4' => $ip, 'allowlistMatches' => false, 'authenticated' => false]);
        $this->api($config, '/orders?count=1');
        return success(['outboundIPv4' => $ip, 'allowlistMatches' => true, 'authenticated' => true]);
    }

    public function create(string $customer, array $body): array {
        $mode = self::mode($this->settings, $customer);
        if ($mode === 'manual') throw new HttpError(409, 'Razorpay wallet recharge is disabled.');
        $config = $this->credentials();
        [$amount, $requestId] = WalletTopUps::request($body);
        $pilot = $mode === 'pilot' ? self::livePilot($config, $customer) : null;
        if ($pilot !== null && $amount !== $pilot['amountPaise']) throw new HttpError(409, 'Enter the approved pilot amount.');
        [$row, $create] = $this->store->transaction(function () use ($customer, $amount, $requestId, $config, $pilot, $mode) {
            $rows = $this->store->find('wallettopups', fn($row) => $row['customer'] === $customer
                && ($row['gateway'] ?? null) === 'razorpay' && ($row['gatewayEnvironment'] ?? null) === $config['environment']
                && ($row['gatewayAccountId'] ?? null) === $config['accountId']);
            $person = null;
            if ($pilot !== null) {
                $person = $this->store->get('tiffins', $customer);
                if (!$person || !$this->wallet->account($customer)) throw new HttpError(409, 'Wallet is awaiting activation.');
                if (WalletTopUps::phone((string)($person['phone'] ?? '')) !== $pilot['confirmationRecipient']) {
                    throw new HttpError(409, 'The pilot confirmation recipient requires verification.');
                }
                $matching = array_values(array_filter($rows, fn($row) => ($row['pilotAuthorizationId'] ?? null) === $pilot['authorizationId']));
                if (count($matching) > 1) throw new HttpError(409, 'Pilot order identity requires reconciliation.');
                if ($matching) {
                    $existing = $matching[0];
                    if ($existing['amountPaise'] !== $amount || ($existing['pilotConfirmationRecipient'] ?? null) !== $pilot['confirmationRecipient']
                        || !in_array($existing['status'], ['gateway_pending', 'approved'], true)) throw new HttpError(409, 'Pilot order requires reconciliation.');
                    if ($existing['status'] === 'gateway_pending'
                        && in_array($existing['gatewayOutcome'] ?? null, ['failed', 'refund_pending', 'refunded', 'cancelled', 'expired'], true)) {
                        throw new HttpError(409, 'This pilot payment attempt is closed. Check its payment status.');
                    }
                    return [$existing, false];
                }
            }
            $regular = $pilot === null ? $rows : [];
            foreach ($regular as $existing) {
                if (!in_array($requestId, $existing['gatewayRequestIds'] ?? [], true)) continue;
                if ($amount !== $existing['amountPaise']) throw new HttpError(409, 'Request already exists with another amount.');
                if ($existing['status'] === 'gateway_pending' && in_array($existing['gatewayOutcome'] ?? null, self::CLOSED_OUTCOMES, true)) {
                    throw new HttpError(409, 'This recharge attempt is closed. Start a new recharge.');
                }
                return [$existing, false];
            }
            if ($pilot === null) {
                $person = $this->store->get('tiffins', $customer);
                if (!$person || !$this->wallet->account($customer)) throw new HttpError(409, 'Wallet is awaiting activation.');
            }
            foreach ($regular as $existing) {
                if ($existing['status'] !== 'gateway_pending' || in_array($existing['gatewayOutcome'] ?? null, self::CLOSED_OUTCOMES, true)) continue;
                if ($existing['amountPaise'] !== $amount) {
                    if ($mode === 'gateway') continue;
                    throw new HttpError(409, 'Check the existing recharge before starting another.');
                }
                if (count($existing['gatewayRequestIds'] ?? []) >= 50) throw new HttpError(409, 'An existing recharge is awaiting payment.');
                $existing['gatewayRequestIds'][] = $requestId;
                return [$this->store->put('wallettopups', $existing), false];
            }
            $this->store->prepareWalletCollections();
            return [$this->store->put('wallettopups', [
                'customer' => $customer, 'name' => $person['customerName'] ?? '', 'userId' => $person['barcode'] ?? '',
                'amountPaise' => $amount, 'status' => 'gateway_pending', 'gateway' => 'razorpay',
                'gatewayEnvironment' => $config['environment'], 'gatewayAccountId' => $config['accountId'],
                'gatewayRequestIds' => [$requestId],
                ...($pilot === null ? [] : ['pilotAuthorizationId' => $pilot['authorizationId'],
                    'pilotConfirmationRecipient' => $pilot['confirmationRecipient']]),
            ], true), true];
        });
        if ($row['status'] === 'approved') return success(['requestId' => $row['_id'], 'status' => 'credited']);
        if (!$create && isset($row['gatewayOrderId'])) {
            return success(['requestId' => $row['_id'], 'status' => 'pending', 'orderId' => $row['gatewayOrderId']], null, 202);
        }
        if (!isset($row['gatewayOrderId'])) {
            // Never repeat a create request after an ambiguous response. Recover by the saved receipt.
            if ($create) {
                $order = $this->api($config, '/orders', [
                    'amount' => $amount, 'currency' => 'INR', 'partial_payment' => false,
                    'receipt' => $row['_id'], 'notes' => ['purpose' => self::PURPOSE],
                ]);
            } else {
                $orders = $this->api($config, '/orders?count=2&receipt='.$row['_id'])['items'] ?? [];
                if (count($orders) !== 1) throw new HttpError(503, 'The recharge order is awaiting reconciliation.');
                $order = $orders[0];
            }
            $orderId = self::identifier($order['id'] ?? null, 'order');
            $this->verifyOrder($row, $config, $orderId, $order);
            $row = $this->store->transaction(function () use ($row, $orderId) {
                $current = $this->store->get('wallettopups', $row['_id']);
                if (($current['gatewayOrderId'] ?? $orderId) !== $orderId) throw new HttpError(409, 'Recharge order requires reconciliation.');
                if (isset($current['gatewayOrderId'])) return $current;
                $current['gatewayOrderId'] = $orderId;
                return $this->store->put('wallettopups', $current);
            });
        }
        if (!$create) return success(['requestId' => $row['_id'], 'status' => 'pending', 'orderId' => $row['gatewayOrderId']], null, 202);
        return success([
            'requestId' => $row['_id'], 'status' => $row['status'] === 'approved' ? 'credited' : 'pending',
            'orderId' => $row['gatewayOrderId'], 'keyId' => $config['keyId'], 'amount' => $amount, 'currency' => 'INR',
        ]);
    }

    public function checkPayment(string $customer, string $id): array {
        $config = $this->credentials();
        $row = $this->store->transaction(function () use ($customer, $id, $config) {
            $row = $this->store->get('wallettopups', $id);
            if (!$row || ($row['customer'] ?? null) !== $customer || ($row['gateway'] ?? null) !== 'razorpay'
                || ($row['gatewayEnvironment'] ?? null) !== $config['environment'] || ($row['gatewayAccountId'] ?? null) !== $config['accountId']) {
                throw new HttpError(404, 'Recharge order not found.');
            }
            $now = time();
            if ($row['status'] === 'approved' || (int)($row['gatewayCheckedAt'] ?? 0) + 15 > $now
                || (int)($row['gatewayCheckLeaseUntil'] ?? 0) > $now) return $row;
            $row['gatewayCheckedAt'] = $now;
            $row['gatewayCheckLeaseUntil'] = $now + 60;
            return [...$this->store->put('wallettopups', $row), 'checkClaimed' => true];
        });
        if ($row['status'] === 'approved') return $this->paymentStatus($row, 'credited');
        if (empty($row['checkClaimed'])) return $this->paymentStatus($row, $row['gatewayOutcome'] ?? 'verifying');

        $orderId = $row['gatewayOrderId'] ?? null;
        if ($orderId === null) {
            $orders = $this->api($config, '/orders?count=2&receipt='.$id)['items'] ?? [];
            if (!is_array($orders) || count($orders) !== 1) return $this->paymentStatus($row, 'verifying');
            $order = $orders[0];
            $orderId = self::identifier($order['id'] ?? null, 'order');
        } else {
            $orderId = self::identifier($orderId, 'order');
            $order = $this->api($config, '/orders/'.$orderId);
        }
        $this->verifyOrder($row, $config, $orderId, $order);
        $items = $this->api($config, '/orders/'.$orderId.'/payments')['items'] ?? null;
        if (!is_array($items)) throw new HttpError(502, 'Razorpay attempts are awaiting verification.');
        $attempts = $this->walletAttempts($items, $row, $orderId);
        $captured = array_values(array_filter($attempts, fn($a) => $a['status'] === 'captured' && ($a['captured'] ?? null) === true));
        $outcome = $this->orderOutcome($order, $attempts);
        if ($outcome === 'refund_pending' && count($attempts) === 1) {
            $payment = reset($attempts);
            $refunds = $this->api($config, '/payments/'.$payment['id'].'/refunds')['items'] ?? [];
            $processed = [];
            foreach ($refunds as $refund) {
                if (($refund['payment_id'] ?? null) === $payment['id'] && ($refund['status'] ?? null) === 'processed'
                    && ($refund['currency'] ?? 'INR') === 'INR' && is_int($refund['amount'] ?? null) && $refund['amount'] > 0) {
                    $processed[self::identifier($refund['id'] ?? null, 'rfnd')] = $refund['amount'];
                }
            }
            if (array_sum($processed) === $row['amountPaise']) $outcome = 'refunded';
        }
        if (count($captured) === 1 && ($order['status'] ?? null) === 'paid'
            && ($order['amount_paid'] ?? null) === $row['amountPaise']) {
            $credited = $this->reconcile($config, $captured[0]['id'], $orderId, $row, order: $order);
            if ($credited[0] === 200) $outcome = 'credited';
        }
        return $this->store->transaction(function () use ($config, $id, $orderId, $order, $items, $attempts, $outcome) {
            $current = $this->store->get('wallettopups', $id);
            $this->verifyOrder($current, $config, $orderId, $order);
            foreach ($attempts as $attempt) {
                // An inconsistent capture must never enter successful collection totals.
                if (($attempt['captured'] ?? false) === true && ($current['gatewayPaymentId'] ?? null) !== $attempt['id']) continue;
                OnlinePayments::observe($this->store, $config, $this->onlineIdentity($current), $attempt);
            }
            if ($current['status'] === 'approved') return $this->paymentStatus($current, 'credited');
            $current['gatewayOrderId'] = $orderId;
            $current['gatewayOutcome'] = $outcome;
            if ($attempts) {
                $recent = array_values($attempts);
                usort($recent, fn($a, $b) => (int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0));
                $current['gatewayLatestAttemptId'] = $recent[0]['id'];
            }
            unset($current['gatewayCheckLeaseUntil']);
            $this->store->put('wallettopups', $current);
            if ($outcome === 'failed') (new WalletFailureNotices($this->store,$this->settings))->queue($current,$order,$items);
            return $this->paymentStatus($current, $outcome);
        });
    }

    public function verifiedFailedAttempt(array $row): ?array {
        $config = $this->credentials();
        $id = self::identifier($row['gatewayOrderId'] ?? null,'order');
        $order = $this->api($config, '/orders/'.$id);
        $this->verifyOrder($row,$config,$id,$order);
        $items = $this->api($config, '/orders/'.$id.'/payments')['items'] ?? null;
        if (!is_array($items)) throw new HttpError(502,'Razorpay attempts could not be verified.');
        return WalletFailureNotices::failedAttempt($order,$items,$row,time());
    }

    private function walletAttempts(array $items, array $row, string $orderId): array {
        $attempts = [];
        foreach (array_slice($items, 0, 100) as $a) {
            if (!is_array($a) || ($a['order_id'] ?? null) !== $orderId || ($a['amount'] ?? null) !== $row['amountPaise']
                || ($a['currency'] ?? null) !== 'INR' || !in_array($a['status'] ?? null, ['created','authorized','captured','failed','refunded'], true)) continue;
            $attempts[self::identifier($a['id'] ?? null, 'pay')] = $a;
        }
        return $attempts;
    }

    private function orderOutcome(array $order, array $attempts): string {
        if (array_filter($attempts, fn($a) => $a['status'] === 'refunded' || ($a['amount_refunded'] ?? 0) > 0)) return 'refund_pending';
        if (($order['status'] ?? '') === 'paid' || array_intersect(array_column($attempts, 'status'), ['authorized','captured'])) return 'verifying';
        if ($attempts && count(array_filter($attempts, fn($a) => $a['status']==='failed'))===count($attempts)) return 'failed';
        if (in_array($order['status'] ?? '', ['cancelled','expired'], true)) return $order['status'];
        return $attempts || ($order['status'] ?? '') !== 'created' ? 'verifying' : 'awaiting';
    }

    private function paymentStatus(array $row, string $status): array {
        return success(['requestId' => $row['_id'], 'status' => $status,
            'paymentId' => $row['gatewayPaymentId'] ?? $row['gatewayLatestAttemptId'] ?? null, 'retryAfter' => 15]);
    }

    public function checkPendingPayments(int $limit = 2): array {
        $config = $this->credentials();
        $rows = $this->store->find('wallettopups', fn($row) => ($row['status'] ?? null) === 'gateway_pending'
            && ($row['gatewayEnvironment'] ?? null) === $config['environment'] && ($row['gatewayAccountId'] ?? null) === $config['accountId']);
        usort($rows, fn($a,$b) => ($a['gatewayCheckedAt'] ?? 0) <=> ($b['gatewayCheckedAt'] ?? 0));
        $outcomes = [];
        foreach (array_slice($rows, 0, min(5, max(1, $limit))) as $row) {
            try { $status = $this->checkPayment($row['customer'], $row['_id'])[1]['data']['status']; }
            catch (HttpError) { $status = 'verification_error'; }
            $outcomes[$status] = ($outcomes[$status] ?? 0) + 1;
        }
        return $outcomes;
    }

    public function checkout(string $customer, string $id, array $body): array {
        $row = $this->store->get('wallettopups', $id);
        if (!$row || $row['customer'] !== $customer || ($row['gateway'] ?? null) !== 'razorpay') throw new HttpError(404, 'Recharge order not found.');
        $config = $this->credentials();
        $orderId = self::identifier($body['razorpay_order_id'] ?? null, 'order');
        $paymentId = self::identifier($body['razorpay_payment_id'] ?? null, 'pay');
        if (($row['gatewayOrderId'] ?? null) !== $orderId || !self::signed($orderId.'|'.$paymentId, $body['razorpay_signature'] ?? null, $config['keySecret'])) {
            throw new HttpError(401, 'Razorpay Checkout signature is invalid.');
        }
        return $this->reconcile($config, $paymentId, $orderId, $row);
    }

    public function webhook(string $raw, array $body, array $headers): array {
        $config = $this->credentials();
        if (!self::signed($raw, $headers['x-razorpay-signature'] ?? null, $config['webhookSecret'])
            || ($body['account_id'] ?? null) !== $config['accountId']) throw new HttpError(401, 'Razorpay webhook authentication failed.');
        $eventId = $headers['x-razorpay-event-id'] ?? '';
        if (!preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $eventId)) throw new HttpError(400, 'Invalid Razorpay event identity.');
        $type = $body['event'] ?? '';
        $payload = $body['payload'] ?? [];
        $success = in_array($type, ['payment.captured', 'order.paid'], true);
        $exception = in_array($type, [
            'payment.authorized', 'payment.failed', 'refund.created', 'refund.processed', 'refund.failed',
            'payment.dispute.created', 'payment.dispute.won', 'payment.dispute.lost', 'payment.dispute.closed',
            'payment.dispute.under_review', 'payment.dispute.action_required',
        ], true);
        if (!$success && !$exception) return [204, []];
        $paymentId = self::identifier($payload['payment']['entity']['id'] ?? $payload['refund']['entity']['payment_id'] ?? $payload['dispute']['entity']['payment_id'] ?? null, 'pay');
        $payment = $this->api($config, '/payments/'.$paymentId);
        if (($payment['id'] ?? null) !== $paymentId) throw new HttpError(502, 'Razorpay payment response was invalid.');
        if (empty($payment['order_id'])) return [204, []];
        $orderId = self::identifier($payment['order_id'], 'order');
        $order = $this->api($config, '/orders/'.$orderId);
        if (($order['notes']['purpose'] ?? null) !== self::PURPOSE || !preg_match('/^[a-f0-9]{24}$/D', $order['receipt'] ?? '')) return [204, []];
        $row = $this->store->get('wallettopups', $order['receipt']);
        if (!$row || ($row['gateway'] ?? null) !== 'razorpay') return [204, []];
        $this->verifyOrder($row, $config, $orderId, $order);
        $key = hash('sha256', 'razorpay-wallet-event:'.$config['accountId'].':'.$config['environment'].':'.$eventId);
        if ($success && ($payment['status'] ?? null) === 'authorized') throw new HttpError(503, 'Payment capture verification is pending.');
        $exceptionId = $payload['refund']['entity']['id'] ?? $payload['dispute']['entity']['id'] ?? null;
        $result = $this->store->operation($key, hash('sha256', $raw), function () use ($success, $config, $paymentId, $orderId, $row, $payment, $order, $type, $eventId, $exceptionId, $body) {
            if ($success) {
                $result = $this->reconcile($config, $paymentId, $orderId, $row, $payment, $order);
                if ($result[0] === 202) throw new HttpError(503, 'Payment capture verification is pending.');
                if (isset($row['pilotAuthorizationId'])) {
                    $this->store->prepareCollections(['razorpaywalletaudits']);
                    $this->store->put('razorpaywalletaudits', [
                        'requestId' => $row['_id'], 'pilotAuthorizationId' => $row['pilotAuthorizationId'],
                        'event' => $type, 'eventId' => $eventId, 'paymentId' => $paymentId,
                        'orderId' => $orderId, 'providerStatus' => $payment['status'], 'captureVerified' => true,
                    ], true);
                }
                return $result;
            }
            if (($payment['amount'] ?? null) !== $row['amountPaise']) throw new HttpError(409, 'Razorpay payment amount requires review.');
            if (($payment['captured'] ?? false) !== true || $row['status'] === 'approved'
                || (($order['status'] ?? null) === 'paid' && ($order['amount_paid'] ?? null) === $row['amountPaise'])) {
                OnlinePayments::observe($this->store, $config, $this->onlineIdentity($row), $payment,
                    exception: OnlinePayments::providerException($body));
            }
            if ($type === 'payment.authorized') return [204, []];
            $this->store->prepareCollections(['razorpaywalletaudits']);
            $this->store->put('razorpaywalletaudits', [
                'requestId' => $row['_id'], 'event' => $type, 'eventId' => $eventId, 'paymentId' => $paymentId,
                'orderId' => $orderId, 'providerStatus' => $payment['status'] ?? null, 'exceptionId' => $exceptionId,
            ], true);
            return [204, []];
        });
        if ($type === 'payment.failed' && ($payment['status'] ?? null) === 'failed'
            && (new WalletFailureNotices($this->store,$this->settings))->eligibleOrder($row)) {
            try { $this->checkPayment($row['customer'],$row['_id']); }
            catch (\Throwable) { error_log('OM_TIFFIN_WALLET_FAILURE_RECHECK_DEFERRED'); }
        }
        return $result;
    }

    private function reconcile(array $config, string $paymentId, string $orderId, array $row, ?array $payment = null, ?array $order = null): array {
        $payment ??= $this->api($config, '/payments/'.$paymentId);
        $order ??= $this->api($config, '/orders/'.$orderId);
        $this->verifyOrder($row, $config, $orderId, $order);
        if (($payment['id'] ?? null) !== $paymentId || ($payment['order_id'] ?? null) !== $orderId
            || ($payment['amount'] ?? null) !== $row['amountPaise'] || ($payment['currency'] ?? null) !== 'INR') {
            throw new HttpError(409, 'Razorpay payment does not match this recharge.');
        }
        if (($payment['status'] ?? null) !== 'captured' || ($payment['captured'] ?? false) !== true
            || ($order['status'] ?? null) !== 'paid' || ($order['amount_paid'] ?? null) !== $row['amountPaise']) {
            if (($payment['captured'] ?? false) !== true) {
                $this->store->transaction(fn() => OnlinePayments::observe($this->store, $config, $this->onlineIdentity($row), $payment));
            }
            return success(['requestId' => $row['_id'], 'status' => 'pending'], null, 202);
        }
        $key = hash('sha256', 'razorpay-wallet-payment:'.$config['accountId'].':'.$config['environment'].':'.$paymentId);
        return $this->store->operation($key, hash('sha256', $orderId.'|'.$row['_id']), function () use ($row, $config, $orderId, $paymentId, $order, $payment) {
            $current = $this->store->get('wallettopups', $row['_id']);
            $this->verifyOrder($current, $config, $orderId, $order);
            if ($current['status'] !== 'gateway_pending') throw new HttpError(409, 'Recharge already processed.');
            $current['status'] = 'approved';
            $current['gatewayOrderId'] = $orderId;
            $current['gatewayPaymentId'] = $paymentId;
            $current['gatewayStatus'] = 'captured';
            $current['gatewayVerifiedAt'] = gmdate(DATE_ATOM);
            $current['reference'] = $paymentId;
            $this->wallet->creditTopUp($current, 'gateway:razorpay');
            $this->wallet->settleBills($current['customer'], 'gateway:razorpay');
            $this->topUps->queueCreditConfirmation($current);
            $this->store->put('wallettopups', $current);
            OnlinePayments::observe($this->store, $config, $this->onlineIdentity($current), $payment, 'allocated');
            return success(['requestId' => $row['_id'], 'status' => 'credited']);
        });
    }

    private function onlineIdentity(array $row): array {
        return ['purpose' => 'wallet', 'reference' => $row['_id'], 'customer' => $row['customer']];
    }

    private function verifyOrder(array $row, array $config, string $orderId, array $order): void {
        if ($row['gatewayAccountId'] !== $config['accountId'] || $row['gatewayEnvironment'] !== $config['environment']
            || ($row['gatewayOrderId'] ?? $orderId) !== $orderId || ($order['id'] ?? null) !== $orderId
            || ($order['receipt'] ?? null) !== $row['_id'] || ($order['notes']['purpose'] ?? null) !== self::PURPOSE
            || ($order['amount'] ?? null) !== $row['amountPaise'] || ($order['currency'] ?? null) !== 'INR') {
            throw new HttpError(409, 'Razorpay order does not match this recharge.');
        }
    }

    public static function identifier(mixed $value, string $prefix): string {
        if (!is_string($value) || !preg_match('/^'.$prefix.'_[A-Za-z0-9]{1,60}$/D', $value)) throw new HttpError(400, 'Invalid Razorpay identity.');
        return $value;
    }

    public static function signed(string $bytes, mixed $signature, string $secret): bool {
        return is_string($signature) && hash_equals(hash_hmac('sha256', $bytes, $secret), $signature);
    }

    public function api(array $config, string $path, ?array $body = null): array {
        if ($this->transport !== null) return ($this->transport)($path, $body);
        $curl = curl_init('https://api.razorpay.com/v1'.$path);
        curl_setopt_array($curl, [
            CURLOPT_USERPWD => $config['keyId'].':'.$config['keySecret'], CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ]);
        if ($body !== null) curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        try {
            $response = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($curl);
        }
        $data = is_string($response) ? json_decode($response, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) throw new HttpError(502, 'Razorpay could not verify this request.');
        return $data;
    }
}
