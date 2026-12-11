<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/razorpay-pilot-bill.php';

final class RazorpayBills {
    private const STANDARD_LINK_TTL = 30 * 24 * 60 * 60;
    private const LINKS = 'razorpaybilllinks';
    private const SETTINGS = 'razorpaybillsettings';
    private const SETTING_ID = '000000000000000000000001';
    private const PURPOSE = 'REGULAR_BILL_PAYMENT';

    public function __construct(
        private readonly Store $store,
        private readonly Billing $billing,
        private readonly RazorpayWallet $gateway,
        private readonly array $settings,
    ) {}

    public function enabled(): bool {
        return $this->ready() && ($this->store->get(self::SETTINGS, self::SETTING_ID)['enabled'] ?? false) === true;
    }

    public static function notificationModeEnabled(Store $store, array $settings): bool {
        return ($store->get(self::SETTINGS, self::SETTING_ID)['enabled'] ?? false) === true
            && ($settings['razorpayBills']['templateApproved'] ?? false) === true
            && ($settings['razorpayBills']['deliveryVerified'] ?? false) === true;
    }

    private function ready(): bool {
        $config = $this->settings['razorpayBills'] ?? [];
        if (($config['paymentLinksVerified'] ?? false) !== true || ($config['webhookVerified'] ?? false) !== true
            || ($config['templateApproved'] ?? false) !== true || ($config['deliveryVerified'] ?? false) !== true
            || ($config['templateName'] ?? null) !== 'om_tiffin_bill_pay_online'
            || empty($this->settings['migration']['workersEnabled'])) return false;
        try { $gateway = $this->gateway->credentials(); } catch (HttpError) { return false; }
        $secret = $config['webhookSecret'] ?? '';
        return is_string($secret) && strlen($secret) >= 32 && !hash_equals($gateway['webhookSecret'], $secret);
    }

    private function livePilot(string $customer, ?string $billId = null, bool $allowPaid = false): ?array {
        $pilot = $this->settings['razorpayBills']['livePilot'] ?? null;
        $secret = $this->settings['razorpayBills']['webhookSecret'] ?? '';
        $wallet = $this->settings['razorpayWallet'] ?? [];
        $now = time();
        if (!is_array($pilot) || ($wallet['environment'] ?? null) !== 'live'
            || empty($this->settings['migration']['workersEnabled']) || empty($this->settings['migration']['externalMessagesEnabled'])
            || !is_string($secret) || strlen($secret) < 32 || $secret === ($wallet['webhookSecret'] ?? null)
            || ($pilot['accountId'] ?? null) !== ($wallet['accountId'] ?? null)
            || ($pilot['customer'] ?? null) !== $customer
            || !preg_match('/^[a-f0-9]{24}$/D', $customer)
            || !is_string($pilot['bill'] ?? null) || !preg_match('/^[a-f0-9]{24}$/D', $pilot['bill'])
            || ($billId !== null && $pilot['bill'] !== $billId)
            || !is_string($pilot['authorizationId'] ?? null) || !preg_match('/^[a-f0-9]{24}$/D', $pilot['authorizationId'])
            || ($pilot['clearanceVerified'] ?? false) !== true || ($pilot['amountPaise'] ?? null) !== 100
            || !is_int($pilot['expiresAt'] ?? null) || $pilot['expiresAt'] <= $now || $pilot['expiresAt'] > $now + 3600
            || !is_string($pilot['confirmationRecipient'] ?? null) || !preg_match('/^91[6-9]\d{9}$/D', $pilot['confirmationRecipient'])) return null;
        $person = $this->store->get('tiffins', $customer);
        $bill = $this->store->get(RazorpayPilotBill::BILLS, $pilot['bill']);
        if (($person['barcode'] ?? null) !== RazorpayPilotBill::CUSTOMER_CODE
            || WalletTopUps::phone((string)($person['phone'] ?? '')) !== $pilot['confirmationRecipient']
            || ($bill['customer'] ?? null) !== $customer || Wallet::paise($bill['totalAmount'] ?? 0) !== RazorpayPilotBill::AMOUNT
            || ($this->outstanding($bill) !== RazorpayPilotBill::AMOUNT && !($allowPaid && $bill['status'] === 'Paid'))) return null;
        try { $this->gateway->credentials(); } catch (HttpError) { return null; }
        return $pilot;
    }

    public function status(bool $admin = false, ?string $customer = null): array {
        if (!$admin) {
            $enabled = $this->enabled();
            $pilot = !$enabled && $customer !== null ? $this->livePilot($customer, allowPaid: true) : null;
            if (!$pilot) return success(['enabled' => $enabled, 'pilotBillId' => null]);
            $bill = $this->store->get(RazorpayPilotBill::BILLS, $pilot['bill']);
            return success(['enabled' => $enabled, 'pilotBillId' => $pilot['bill'], 'pilotBill' => array_intersect_key($bill, array_flip([
                '_id', 'description', 'serviceStart', 'serviceEnd', 'totalAmount', 'pendingAmount', 'status',
            ]))]);
        }
        $setting = $this->store->get(self::SETTINGS, self::SETTING_ID);
        return success([
            'enabled' => $this->enabled(), 'ready' => $this->ready(), 'requestedEnabled' => $setting['enabled'] ?? false,
            'changedAt' => $setting['changedAt'] ?? null, 'changedBy' => $setting['changedBy'] ?? null,
            'providerVerified' => ($this->settings['razorpayBills']['paymentLinksVerified'] ?? false) === true,
            'webhookVerified' => ($this->settings['razorpayBills']['webhookVerified'] ?? false) === true,
            'templateApproved' => ($this->settings['razorpayBills']['templateApproved'] ?? false) === true,
            'deliveryVerified' => ($this->settings['razorpayBills']['deliveryVerified'] ?? false) === true,
            'history' => sorted($this->store->all('razorpaybillsettingchanges'), ['changedAt' => -1]),
            'exceptions' => sorted($this->store->all('razorpaybillexceptions'), ['createdAt' => -1]),
        ]);
    }

    public function update(array $body, array $admin): array {
        $enabled = $body['enabled'] ?? null;
        if (!is_bool($enabled)) throw new HttpError(400, 'Select a valid bill payment mode.');
        if ($enabled && !$this->ready()) throw new HttpError(409, 'Razorpay and WhatsApp readiness checks are incomplete.');
        $result = $this->store->transaction(function () use ($enabled, $admin) {
            $previous = $this->store->get(self::SETTINGS, self::SETTING_ID);
            if ($enabled !== ($previous['enabled'] ?? false)) {
                $this->store->prepareCollections([self::SETTINGS, 'razorpaybillsettingchanges']);
                $change = ['enabled' => $enabled, 'changedAt' => gmdate(DATE_ATOM), 'changedBy' => $admin['username'] ?? $admin['_id']];
                $this->store->put(self::SETTINGS, ['_id' => self::SETTING_ID, ...$change], $previous === null);
                $this->store->put('razorpaybillsettingchanges', $change, true);
            }
            return $this->status(true);
        });
        if (!$enabled) $result[1]['data']['unusedLinks'] = $this->cancelUnusedLinks(2);
        return $result;
    }

    public function cancelUnusedLinks(int $limit = 2): array {
        $summary = ['cancelled' => 0, 'needsRetry' => 0];
        if ($this->enabled()) return $summary;
        $candidates = $this->store->find(self::LINKS, fn($row) => ($row['status'] ?? null) === 'created' && isset($row['linkId'])
            && (!isset($row['pilotAuthorizationId']) || ($this->livePilot($row['customer'], $row['bill'])['authorizationId'] ?? null) !== $row['pilotAuthorizationId']));
        if ($candidates === []) return $summary;
        try { $config = $this->gateway->credentials(); } catch (HttpError) {
            return ['cancelled' => 0, 'needsRetry' => count($candidates)];
        }
        $candidates = array_values(array_filter($candidates, fn($row) => $row['account'] === $config['accountId'] && $row['environment'] === $config['environment']));
        $summary['needsRetry'] = max(0, count($candidates) - $limit);
        foreach (array_slice($candidates, 0, $limit) as $record) {
            if ($this->enabled()) break;
            $id = $record['linkId'];
            try {
                $link = $this->gateway->api($config, '/payment_links/'.$id);
                $this->validateLink($record, $config, $link, $id);
                if ($link['status'] === 'created' && ($link['amount_paid'] ?? null) === 0 && empty($link['payments'])) {
                    if ($this->enabled()) break;
                    $link = $this->gateway->api($config, '/payment_links/'.$id.'/cancel', []);
                    $this->validateLink($record, $config, $link, $id);
                    if ($link['status'] === 'cancelled') $summary['cancelled']++;
                    if ($link['status'] === 'created') $summary['needsRetry']++;
                }
                $this->reconcileLink($record, $config, $link);
            } catch (HttpError) {
                // A concurrent capture can make cancellation fail. Allow the provider webhook or next readback to reconcile it.
                $summary['needsRetry']++;
            }
        }
        return $summary;
    }

    private static function outstanding(?array $bill): int {
        if (!$bill || in_array($bill['status'] ?? null, ['Cancelled', 'Paid'], true) || !empty($bill['carriedForward'])) return 0;
        return Wallet::paise($bill['pendingAmount'] ?? 0);
    }

    public static function changesPayableBalance(?array $before, ?array $after): bool {
        if (!$before || self::outstanding($before) < 100) return false;
        return self::outstanding($before) !== self::outstanding($after)
            || ($before['customer'] ?? null) !== ($after['customer'] ?? null);
    }

    public function closeLinksBeforeBalanceChange(string $billId, ?string $allocatingRecord): void {
        $links = $this->store->find(self::LINKS, fn($row) => ($row['bill'] ?? null) === $billId
            && $row['_id'] !== $allocatingRecord && !isset($row['pilotAuthorizationId'])
            && !in_array($row['status'] ?? null, ['cancelled', 'expired', 'paid'], true));
        if ($links === []) return;
        $config = $this->gateway->credentials();
        foreach ($links as $record) {
            if ($record['account'] !== $config['accountId'] || $record['environment'] !== $config['environment']) {
                throw new HttpError(409, 'The existing Pay online link requires reconciliation before the bill balance can change.');
            }
            if (isset($record['linkId'])) {
                $linkId = $record['linkId'];
                $link = $this->gateway->api($config, '/payment_links/'.$linkId);
            } else {
                $items = $this->gateway->api($config, '/payment_links?count=2&reference_id='.$record['_id'])['payment_links'] ?? null;
                if (!is_array($items)) throw new HttpError(503, 'The Pay online link could not be verified.');
                if ($items === [] && $record['expiresAt'] <= time()) {
                    $this->store->put(self::LINKS, [...$record, 'status' => 'expired']);
                    continue;
                }
                if (count($items) !== 1) throw new HttpError(409, 'The Pay online link is awaiting reconciliation.');
                $link = $items[0];
                $linkId = RazorpayWallet::identifier($link['id'] ?? null, 'plink');
            }
            $this->validateLink($record, $config, $link, $linkId);
            if ($link['status'] === 'created' && ($link['amount_paid'] ?? null) === 0 && empty($link['payments'])) {
                try { $link = $this->gateway->api($config, '/payment_links/'.$linkId.'/cancel', []); }
                catch (HttpError) { $link = $this->gateway->api($config, '/payment_links/'.$linkId); }
                $this->validateLink($record, $config, $link, $linkId);
            }
            if (!in_array($link['status'], ['cancelled', 'expired', 'paid'], true) || !$this->capturesAlreadyAccounted($link, $record)) {
                throw new HttpError(409, 'The existing Pay online link may still receive a payment. Reconcile it before changing the bill balance.');
            }
            $this->store->put(self::LINKS, [...$record, 'linkId' => $linkId, 'status' => $link['status']]);
        }
    }

    private function capturesAlreadyAccounted(array $link, array $record): bool {
        $captured = $link['payments'] ?? [];
        if ($captured === []) return ($link['amount_paid'] ?? null) === 0;
        $entries = $this->store->find('payments', fn($payment) => ($payment['bill'] ?? null) === $record['bill']
            && ($payment['gatewayLinkId'] ?? null) === $link['id']);
        $accounted = 0;
        foreach ($captured as $payment) {
            $id = $payment['payment_id'] ?? null;
            $amount = $payment['amount'] ?? null;
            if (!is_string($id) || !is_int($amount) || $amount <= 0 || ($payment['status'] ?? null) !== 'captured') return false;
            $matches = array_filter($entries, fn($entry) => ($entry['gatewayPaymentId'] ?? null) === $id
                && Wallet::paise($entry['amount'] ?? 0) === $amount);
            if (count($matches) !== 1) return false;
            $accounted += $amount;
        }
        return $accounted === ($link['amount_paid'] ?? null);
    }

    public function link(string $billId, string $customer): array {
        return $this->openLink($billId, $customer, true);
    }

    private function openLink(string $billId, string $customer, bool $replaceClosed): array {
        if (!$this->enabled() && $this->livePilot($customer, $billId) === null) throw new HttpError(409, 'Automatic Bill Payment is disabled.');
        $config = $this->gateway->credentials();
        [$record, $create] = $this->store->transaction(function () use ($billId, $customer, $config) {
            $pilot = $this->enabled() ? null : $this->livePilot($customer, $billId);
            if ($pilot === null && !$this->enabled()) throw new HttpError(409, 'Automatic Bill Payment is disabled.');
            $bill = $this->store->get($pilot === null ? 'bills' : RazorpayPilotBill::BILLS, $billId);
            if (!$bill || $bill['customer'] !== $customer) throw new HttpError(404, 'Bill not found.');
            $amount = $this->outstanding($bill);
            if ($amount < 100) throw new HttpError(409, 'This bill has no payable online balance.');
            if ($pilot !== null) {
                $existing = $this->store->find(self::LINKS, fn($row) => ($row['pilotAuthorizationId'] ?? null) === $pilot['authorizationId']);
                if (count($existing) > 1) throw new HttpError(409, 'Pilot link requires reconciliation.');
                if ($existing !== []) {
                    $row = $existing[0];
                    if ($row['bill'] !== $billId || $row['customer'] !== $customer || $row['account'] !== $config['accountId']
                        || $row['environment'] !== 'live' || empty($row['isolatedBill']) || $row['amount'] !== $amount || $row['expiresAt'] !== $pilot['expiresAt']
                        || ($row['pilotConfirmationRecipient'] ?? null) !== $pilot['confirmationRecipient']
                        || !in_array($row['status'], ['reserved', 'created'], true)) throw new HttpError(409, 'Pilot link requires reconciliation.');
                    return [$row, false];
                }
            }
            $active = $this->store->first(self::LINKS, fn($row) => $row['bill'] === $billId
                && $row['environment'] === $config['environment'] && $row['account'] === $config['accountId']
                && !in_array($row['status'], ['cancelled', 'expired', 'paid'], true));
            if ($active && ($pilot !== null || isset($active['pilotAuthorizationId']))) throw new HttpError(409, 'An existing bill link requires reconciliation.');
            if ($active) return [$active, false];
            if ($pilot !== null && $pilot['expiresAt'] < time() + 900) throw new HttpError(409, 'Pilot link creation window has closed.');
            $this->store->prepareCollections([self::LINKS]);
            return [$this->store->put(self::LINKS, [
                'bill' => $billId, 'customer' => $customer, 'invoice' => $bill['invoiceNo'] ?? $billId,
                'amount' => $amount, 'expiresAt' => $pilot['expiresAt'] ?? time() + self::STANDARD_LINK_TTL, 'status' => 'reserved',
                'environment' => $config['environment'], 'account' => $config['accountId'],
                ...($pilot === null ? [] : ['isolatedBill' => true, 'pilotAuthorizationId' => $pilot['authorizationId'],
                    'pilotConfirmationRecipient' => $pilot['confirmationRecipient']]),
            ], true), true];
        });

        if ($create) {
            $link = $this->gateway->api($config, '/payment_links', [
                'amount' => $record['amount'], 'currency' => 'INR', 'expire_by' => $record['expiresAt'],
                'reference_id' => $record['_id'], 'description' => 'OM Tiffin Service '.$record['invoice'],
                'accept_partial' => !isset($record['pilotAuthorizationId']),
                ...(isset($record['pilotAuthorizationId']) ? [] : ['first_min_partial_amount' => 100]),
                'reminder_enable' => false,
                'notes' => ['purpose' => self::PURPOSE],
            ]);
        } elseif (isset($record['linkId'])) {
            $link = $this->gateway->api($config, '/payment_links/'.$record['linkId']);
        } else {
            // Resolve ambiguous provider responses by reference. Never repeat a POST for this reservation.
            $results = $this->gateway->api($config, '/payment_links?count=2&reference_id='.$record['_id'])['payment_links'] ?? [];
            if (count($results) !== 1) throw new HttpError(503, 'The bill link is awaiting reconciliation.');
            $link = $results[0];
        }
        $linkId = RazorpayWallet::identifier($link['id'] ?? null, 'plink');
        $this->validateLink($record, $config, $link, $linkId);
        $this->reconcileLink($record, $config, $link);
        if ($replaceClosed && !isset($record['pilotAuthorizationId'])
            && in_array($link['status'], ['expired', 'cancelled'], true)) {
            return $this->openLink($billId, $customer, false);
        }
        if (!in_array($link['status'], ['created', 'partially_paid'], true) || $record['expiresAt'] <= time()) {
            throw new HttpError(409, 'This payment link is closed. Refresh the bill to see the remaining amount.');
        }
        $current = $this->outstanding($this->store->get($this->billCollection($record), $billId));
        $remaining = $record['amount'] - ($link['amount_paid'] ?? 0);
        $authorized = isset($record['pilotAuthorizationId'])
            ? ($this->livePilot($customer, $billId)['authorizationId'] ?? null) === $record['pilotAuthorizationId']
            : $this->enabled();
        if (!$authorized || $remaining !== $current) {
            $cancelled = $this->gateway->api($config, '/payment_links/'.$linkId.'/cancel', []);
            $this->validateLink($record, $config, $cancelled, $linkId);
            $this->reconcileLink($record, $config, $cancelled);
            throw new HttpError(409, 'The bill or payment mode changed. Refresh before paying.');
        }
        $url = $link['short_url'] ?? '';
        if (!preg_match('~^https://rzp\.io/(?:rzp|i)/[A-Za-z0-9_-]+$~D', $url)) throw new HttpError(502, 'The hosted payment link is invalid.');
        return success(['url' => $url, 'linkId' => $linkId, 'amountPaise' => $remaining, 'expiresAt' => $record['expiresAt']]);
    }

    public function webhook(string $raw, array $event, array $headers): array {
        $config = $this->gateway->credentials();
        $secret = $this->settings['razorpayBills']['webhookSecret'] ?? '';
        if (!is_string($secret) || strlen($secret) < 32 || hash_equals($config['webhookSecret'], $secret)
            || !RazorpayWallet::signed($raw, $headers['x-razorpay-signature'] ?? null, $secret)
            || ($event['account_id'] ?? null) !== $config['accountId']) throw new HttpError(401, 'Razorpay webhook authentication failed.');
        $eventId = $headers['x-razorpay-event-id'] ?? '';
        if (!is_string($eventId) || !preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $eventId)) throw new HttpError(400, 'Invalid Razorpay event identity.');
        if (!in_array($event['event'] ?? '', ['payment_link.paid', 'payment_link.partially_paid', 'payment_link.cancelled', 'payment_link.expired'], true)) {
            return $this->monitorException($config, $event, $eventId, $raw);
        }
        $entity = $event['payload']['payment_link']['entity'] ?? [];
        $reference = $entity['reference_id'] ?? '';
        if (!preg_match('/^[a-f0-9]{24}$/D', $reference) || !($record = $this->store->get(self::LINKS, $reference))) return [204, []];
        $linkId = RazorpayWallet::identifier($entity['id'] ?? null, 'plink');
        $link = $this->gateway->api($config, '/payment_links/'.$linkId);
        $this->validateLink($record, $config, $link, $linkId);
        $paymentId = $event['payload']['payment']['entity']['id'] ?? null;
        if (in_array($event['event'], ['payment_link.paid', 'payment_link.partially_paid'], true)
            && !in_array($paymentId, array_column($link['payments'] ?? [], 'payment_id'), true)) {
            throw new HttpError(503, 'The captured bill payment is awaiting provider readback.');
        }
        $this->reconcileLink($record, $config, $link, $event['event'] === 'payment_link.paid' ? $eventId : null);
        return [204, []];
    }

    private function monitorException(array $config, array $event, string $eventId, string $raw): array {
        $type = $event['event'] ?? '';
        if (!in_array($type, ['payment.authorized', 'payment.failed', 'refund.created', 'refund.processed', 'refund.failed', 'payment.dispute.created',
            'payment.dispute.under_review', 'payment.dispute.action_required', 'payment.dispute.won', 'payment.dispute.lost', 'payment.dispute.closed'], true)) return [204, []];
        $payload = $event['payload'] ?? [];
        $paymentId = RazorpayWallet::identifier($payload['payment']['entity']['id'] ?? $payload['refund']['entity']['payment_id']
            ?? $payload['dispute']['entity']['payment_id'] ?? null, 'pay');
        $matches = fn($row) => ($row['gatewayPaymentId'] ?? null) === $paymentId;
        $existing = $this->store->first('payments', $matches) ?? $this->store->first(RazorpayPilotBill::RECEIPTS, $matches);
        $orderId = $payload['payment']['entity']['order_id'] ?? null;
        $knownLinkId = $existing['gatewayLinkId'] ?? null;
        if ($knownLinkId === null && !is_string($orderId)) return [204, []];
        $link = $this->store->first(self::LINKS, fn($row) => $row['account'] === $config['accountId']
            && $row['environment'] === $config['environment'] && ($knownLinkId !== null
                ? ($row['linkId'] ?? null) === $knownLinkId : ($row['orderId'] ?? null) === $orderId));
        if (!$link) return [204, []];
        $payment = $this->gateway->api($config, '/payments/'.$paymentId);
        if (($payment['id'] ?? null) !== $paymentId || ($payment['currency'] ?? null) !== 'INR'
            || (!$existing && ($payment['order_id'] ?? null) !== $orderId)) throw new HttpError(502, 'Razorpay bill event requires verification.');
        return $this->store->operation(hash('sha256', 'razorpay-bill-event:'.$config['accountId'].':'.$config['environment'].':'.$eventId), hash('sha256', $raw), function () use ($type, $paymentId, $payment, $link, $config, $event) {
            OnlinePayments::observe($this->store, $config, $this->onlineIdentity($link, $link['linkId']), $payment,
                exception: OnlinePayments::providerException($event));
            if ($type === 'payment.authorized') return [204, []];
            $this->store->prepareCollections(['razorpaybillexceptions']);
            $this->store->put('razorpaybillexceptions', [
                'linkId' => $link['linkId'], 'paymentId' => $paymentId, 'bill' => $link['bill'],
                'amountPaise' => $payment['amount'] ?? 0, 'event' => $type,
                'status' => $type === 'payment.failed' ? 'failed' : 'review_required',
            ], true);
            return [204, []];
        });
    }

    private function validateLink(array $record, array $config, array $link, string $linkId): void {
        if ($record['environment'] !== $config['environment'] || $record['account'] !== $config['accountId']
            || ($record['linkId'] ?? $linkId) !== $linkId || ($link['id'] ?? null) !== $linkId
            || ($link['reference_id'] ?? null) !== $record['_id'] || ($link['notes']['purpose'] ?? null) !== self::PURPOSE
            || ($link['amount'] ?? null) !== $record['amount'] || ($link['currency'] ?? null) !== 'INR'
            || (isset($record['pilotAuthorizationId']) && ($link['accept_partial'] ?? null) !== false)
            || !in_array($link['status'] ?? null, ['created', 'partially_paid', 'paid', 'cancelled', 'expired'], true)) {
            throw new HttpError(409, 'Razorpay Payment Link does not match the bill.');
        }
    }

    private function reconcileLink(array $record, array $config, array $link, ?string $captureEvent = null): void {
        foreach ($link['payments'] ?? [] as $summary) {
            $paymentId = RazorpayWallet::identifier($summary['payment_id'] ?? null, 'pay');
            $payment = $this->gateway->api($config, '/payments/'.$paymentId);
            $amount = $payment['amount'] ?? null;
            if (($summary['plink_id'] ?? $link['id']) !== $link['id'] || ($summary['status'] ?? null) !== 'captured'
                || ($payment['id'] ?? null) !== $paymentId || ($payment['currency'] ?? null) !== 'INR'
                || ($payment['captured'] ?? false) !== true || !in_array($payment['status'] ?? null, ['captured', 'refunded'], true)
                || !is_int($amount) || $amount < 100 || $amount !== ($summary['amount'] ?? null)) {
                throw new HttpError(503, 'The bill payment is awaiting capture verification.');
            }
            $this->recordPayment($record, $config, $link, $payment, $paymentId, $amount);
        }
        $this->store->transaction(function () use ($record, $link, $captureEvent) {
            $current = $this->store->get(self::LINKS, $record['_id']);
            if (isset($current['linkId']) && $current['linkId'] !== $link['id']) throw new HttpError(409, 'Bill link requires manual reconciliation.');
            if (!empty($current['isolatedBill']) && $captureEvent !== null && !isset($current['captureWebhookEvent'])) {
                $current = $this->store->put(self::LINKS, [...$current, 'captureWebhookEvent' => $captureEvent]);
            }
            if (in_array($current['status'], ['expired', 'cancelled', 'paid'], true)) return;
            if ($current['status'] === 'partially_paid' && $link['status'] === 'created') return;
            $this->store->put(self::LINKS, [...$current, 'linkId' => $link['id'], 'status' => $link['status'], 'orderId' => $link['order_id'] ?? null]);
        });
    }

    private function recordPayment(array $record, array $config, array $link, array $payment, string $paymentId, int $amount): void {
        $key = hash('sha256', 'razorpay-bill-payment:'.$record['account'].':'.$record['environment'].':'.$paymentId);
        $this->store->operation($key, hash('sha256', $record['_id'].'|'.$amount), function () use ($record, $config, $link, $payment, $paymentId, $amount) {
            $bill = $this->store->get($this->billCollection($record), $record['bill']);
            $identity = $this->onlineIdentity($record, $link['id']);
            if ($this->outstanding($bill) < $amount || ($bill['customer'] ?? null) !== $record['customer']
                || ($payment['amount_refunded'] ?? 0) > 0
                || (isset($record['pilotAuthorizationId']) && $amount !== $record['amount'])) {
                $this->store->prepareCollections(['razorpaybillexceptions']);
                $this->store->put('razorpaybillexceptions', [
                    'linkId' => $link['id'], 'paymentId' => $paymentId, 'bill' => $record['bill'],
                    'customer' => $record['customer'], 'amountPaise' => $amount, 'status' => 'review_required',
                ], true);
                OnlinePayments::observe($this->store, $config, $identity, $payment, 'review_required');
                return [204, []];
            }
            if (!empty($record['isolatedBill'])) {
                RazorpayPilotBill::capture($this->store, $bill, [...$record, 'linkId' => $link['id']], $payment);
                OnlinePayments::observe($this->store, $config, $identity, $payment, 'allocated');
                return [204, []];
            }
            $method = match ($payment['method'] ?? '') { 'upi' => 'UPI', default => 'Bank' };
            $this->store->withVerifiedBillLink($record['_id'], fn() => $this->billing->addPayment([
                'customer' => $record['customer'], 'bill' => $record['bill'], 'amount' => $amount / 100,
                'paymentMethod' => $method, 'reference' => str_replace('_', '-', $paymentId),
            ], 'gateway:razorpay', ['linkId' => $link['id'], 'paymentId' => $paymentId,
                'capturedAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int)($payment['created_at'] ?? time())),
                'receiptRecipient' => $record['pilotConfirmationRecipient'] ?? null,
            ]));
            OnlinePayments::observe($this->store, $config, $identity, $payment, 'allocated');
            return [204, []];
        });
    }

    private function onlineIdentity(array $record, string $linkId): array {
        return ['purpose' => 'bill', 'reference' => $record['_id'], 'customer' => $record['customer'],
            'bill' => $record['bill'], 'linkId' => $linkId, 'isolatedBill' => !empty($record['isolatedBill'])];
    }

    private function billCollection(array $record): string {
        return empty($record['isolatedBill']) ? 'bills' : RazorpayPilotBill::BILLS;
    }
}
