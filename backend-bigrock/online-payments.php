<?php
declare(strict_types=1);
namespace OMT;

final class OnlinePayments {
    public const PAYMENTS = 'razorpayonlinepayments';
    public const PILOT_PAYMENTS = 'razorpaypilotproviderpayments';
    public const SETTLEMENTS = 'razorpaysettlemententries';
    private const SYNC = 'razorpayonlinesync';
    private const BILL_LINKS = 'razorpaybilllinks';

    public function __construct(private readonly Store $store, private readonly array $settings) {}

    public static function observe(Store $store, array $config, array $identity, array $payment,
        ?string $allocation = null, ?array $exception = null, ?array $verifiedRefunds = null): void {
        $paymentId = $payment['id'] ?? '';
        $status = $payment['status'] ?? '';
        if (!self::providerId($paymentId, 'pay') || ($payment['currency'] ?? null) !== 'INR'
            || !is_int($payment['amount'] ?? null) || $payment['amount'] < 1
            || !in_array($status, ['created', 'authorized', 'captured', 'refunded', 'failed'], true)
            || !in_array($config['environment'] ?? null, ['live', 'test'], true)) return;
        $account = $config['accountId'];
        $environment = $config['environment'];
        $id = self::identity($account, $environment, $paymentId);
        $collection = empty($identity['isolatedBill']) ? self::PAYMENTS : self::PILOT_PAYMENTS;
        $current = $store->get($collection, $id);
        if ($current && ($current['purpose'] !== $identity['purpose'] || $current['reference'] !== $identity['reference']
            || $current['customer'] !== $identity['customer'] || $current['paymentId'] !== $paymentId
            || $current['amountPaise'] !== $payment['amount']
            || (isset($current['orderId'], $payment['order_id']) && $current['orderId'] !== $payment['order_id']))) {
            throw new HttpError(409, 'Online payment identity requires reconciliation.');
        }
        $captured = ($current['captured'] ?? false) || (($payment['captured'] ?? false) === true
            && in_array($status, ['captured', 'refunded'], true));
        $refunded = max($current['refundedPaise'] ?? 0, self::money($payment['amount_refunded'] ?? null, $payment['amount']) ?? 0);
        $fee = $captured ? self::money($payment['fee'] ?? null, $payment['amount']) : null;
        $tax = $fee !== null ? self::money($payment['tax'] ?? null, $fee) : null;
        if ($fee !== null && ($current['feePaise'] ?? null) === $fee && $tax === null) $tax = $current['taxPaise'] ?? null;
        if ($fee === null && isset($current['feePaise'])) {
            $fee = $current['feePaise'];
            $tax = $current['taxPaise'];
        }
        $eventTime = is_int($exception['createdAt'] ?? null) ? $exception['createdAt'] : 0;
        $exceptions = $current['exceptions'] ?? [];
        if ($exception && (!isset($exceptions[$exception['id']]) || $eventTime >= $exceptions[$exception['id']]['createdAt'])) {
            $exceptions[$exception['id']] = $exception;
            if (count($exceptions) > 50) {
                uasort($exceptions, fn($a, $b) => $b['createdAt'] <=> $a['createdAt']);
                $exceptions = array_slice($exceptions, 0, 50, true);
            }
        }
        $method = $payment['method'] ?? null;
        $refunds = $verifiedRefunds ?? ($current['verifiedRefunds'] ?? []);
        $refundsCheckedAt = $verifiedRefunds !== null ? time() : ($current['refundsCheckedAt'] ?? null);
        $refundsNeedVerification = $verifiedRefunds === null && (($current['refundsNeedVerification'] ?? false)
            || $refunded > ($current['refundedPaise'] ?? 0) || ($exception['type'] ?? null) === 'refund');
        $record = [
            '_id' => $id, 'account' => $account, 'environment' => $environment,
            'purpose' => $identity['purpose'], 'reference' => $identity['reference'], 'customer' => $identity['customer'],
            'bill' => $identity['bill'] ?? null, 'linkId' => $identity['linkId'] ?? null,
            'paymentId' => $paymentId, 'orderId' => self::providerId($payment['order_id'] ?? '', 'order')
                ? $payment['order_id'] : ($current['orderId'] ?? null),
            'createdAtProvider' => $current['createdAtProvider'] ?? self::providerTime($payment['created_at'] ?? null),
            'capturedAtObserved' => $current['capturedAtObserved'] ?? ($captured ? time() : null),
            'currency' => 'INR', 'amountPaise' => $payment['amount'], 'captured' => $captured,
            'status' => $captured ? ($refunded === $payment['amount'] ? 'refunded' : 'captured')
                : self::uncapturedStatus($current['status'] ?? 'created', $status),
            'method' => is_string($method) && preg_match('/^[a-z_]{1,24}$/D', $method) ? $method : ($current['method'] ?? null),
            'referenceMasked' => self::maskReference($payment['acquirer_data'] ?? []) ?? ($current['referenceMasked'] ?? null),
            'allocation' => $allocation ?? $current['allocation'] ?? 'unallocated',
            'refundedPaise' => $refunded, 'feePaise' => $fee, 'taxPaise' => $tax,
            'exceptions' => $exceptions, 'lastVerifiedAt' => time(), 'verifiedRefunds' => $refunds,
            'refundsCheckedAt' => $refundsCheckedAt, 'refundsNeedVerification' => $refundsNeedVerification,
        ];
        foreach (['error_code','error_source','error_step','error_reason'] as $field) {
            $value = $payment[$field] ?? null;
            if (is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $value)) $record[$field] = $value;
            elseif (isset($current[$field])) $record[$field] = $current[$field];
        }
        if (isset($current['createdAt'])) $record['createdAt'] = $current['createdAt'];
        if (!$current) $store->prepareCollections([$collection]);
        $store->put($collection, $record, !$current);
    }

    public static function providerException(array $event): ?array {
        $name = $event['event'] ?? '';
        $kind = str_starts_with($name, 'refund.') ? 'refund' : (str_starts_with($name, 'payment.dispute.') ? 'dispute' : '');
        if ($kind === '') return null;
        $entity = $event['payload'][$kind]['entity'] ?? [];
        $id = $entity['id'] ?? '';
        if (!self::providerId($id, $kind === 'refund' ? 'rfnd' : 'disp')) return null;
        return ['id' => $id, 'type' => $kind, 'event' => $name,
            'status' => preg_replace('/[^a-z_]/', '', substr((string)($entity['status'] ?? ''), 0, 32)),
            'createdAt' => self::providerTime($event['created_at'] ?? null) ?? time(),
            'amountPaise' => self::money($entity['amount'] ?? null)];
    }

    public function report(array $query, bool $all = false): array {
        [$from, $to, $range] = self::range($query);
        $basis = ($query['basis'] ?? '') === 'settlement' ? 'settlement' : 'payment';
        $records = $this->liveRows(self::PAYMENTS);
        $settled = [];
        $settlements = [];
        foreach ($this->liveRows(self::SETTLEMENTS) as $entry) {
            $settled[$entry['paymentId']][] = $entry;
            if ($basis === 'payment' || ($entry['settledAt'] >= $from && $entry['settledAt'] < $to)) {
                $settlements[$entry['settlementId']][] = $entry;
            }
        }
        $search = trim(substr((string)($query['search'] ?? ''), 0, 120));
        $profiles = [];
        $bills = [];
        $rows = [];
        foreach ($records as $record) {
            if (($query['purpose'] ?? '') !== '' && $query['purpose'] !== $record['purpose']) continue;
            if (($query['method'] ?? '') !== '' && $query['method'] !== $record['method']) continue;
            $entries = $settled[$record['paymentId']] ?? [];
            $date = $record['createdAtProvider'] ?? strtotime($record['createdAt'] ?? '');
            if ($basis === 'payment' && ($date < $from || $date >= $to)) continue;
            if ($basis === 'settlement') {
                $entries = array_values(array_filter($entries, fn($entry) => $entry['settledAt'] >= $from && $entry['settledAt'] < $to));
                if (!$entries) continue;
            }
            $row = $this->present($record, $entries, $profiles, $bills);
            if (!self::matchesStatus($row, (string)($query['status'] ?? ''))) continue;
            $refundFilter = $query['refundStatus'] ?? '';
            if ($refundFilter !== '' && $row['refundStatus'] !== $refundFilter
                && !in_array($refundFilter, $row['refundStates'], true)) continue;
            if ($search !== '') {
                $profile = $profiles[$record['customer']];
                $fields = [$row['customerName'], $row['customer'], (string)($profile['phone'] ?? ''), $row['billNumber'],
                    $row['reference'], $row['paymentId'], $row['orderId'], ...array_column($row['refunds'], 'id'), ...array_column($entries, 'settlementId'), ...array_column($entries, 'utr')];
                if (!str_contains(strtolower(implode(' ', $fields)), strtolower($search))) continue;
            }
            $rows[] = $row;
        }
        usort($rows, fn($a, $b) => [$b['paymentDate'], $b['id']] <=> [$a['paymentDate'], $a['id']]);
        $matchingPayments = array_fill_keys(array_column($rows, 'paymentId'), true);
        $summary = self::totals($rows);
        $groups = [];
        foreach ($settlements as $settlementId => $entries) {
            $matched = array_values(array_filter($entries, fn($entry) => isset($matchingPayments[$entry['paymentId']])));
            if (!$matched) continue;
            $group = $this->settlementSummary($settlementId, $matched);
            $groups[] = $group;
            $summary['providerSettlementPaise'] += $group['contributionPaise'];
        }
        usort($groups, fn($a, $b) => [$b['settledAt'], $b['id']] <=> [$a['settledAt'], $a['id']]);
        $page = max(1, min(100000, (int)($query['page'] ?? 1)));
        $limit = 25;
        if ($all && (count($rows) > 5000 || array_sum(array_map(fn($row) => count($row['refunds']), $rows)) > 5000)) {
            throw new HttpError(422, 'Select a shorter date range to export up to 5,000 transactions and 5,000 refund records.');
        }
        $sync = $this->store->get(self::SYNC, $this->syncIdentity()) ?? [];
        $transactions = $all ? $rows : array_map(static function(array $row):array {
            unset($row['events'],$row['settlements'],$row['refunds']);
            return $row;
        },array_slice($rows, ($page - 1) * $limit, $limit));
        return ['basis' => $basis, 'range' => $range, 'from' => $from, 'to' => $to, 'summary' => $summary,
            'transactions' => $transactions,
            'settlements' => $all ? $groups : array_slice($groups, ($page - 1) * $limit, $limit),
            'total' => count($rows), 'settlementTotal' => count($groups), 'page' => $page, 'pageSize' => $limit,
            'lastSync' => $sync['lastSuccess'] ?? (empty($sync['result']['providerErrors']) && empty($sync['result']['refundErrors']) ? ($sync['completedAt'] ?? null) : null), 'syncStatus' => $sync['result'] ?? null];
    }

    public function detail(string $id, bool $settlement): array {
        $profiles = $bills = [];
        if ($settlement) {
            $entries = array_values(array_filter($this->liveRows(self::SETTLEMENTS), fn($row) => $row['settlementId'] === $id));
            if (!$entries) throw new HttpError(404, 'Settlement not found.');
            return success($this->settlementSummary($id, $entries) + ['entries' => $entries]);
        }
        $row = $this->store->get(self::PAYMENTS, $id);
        if (!$row || !$this->inScope($row)) throw new HttpError(404, 'Online payment not found.');
        $entries = array_values(array_filter($this->liveRows(self::SETTLEMENTS), fn($entry) => $entry['paymentId'] === $row['paymentId']));
        $detail=$this->present($row, $entries, $profiles, $bills);
        if ($row['purpose']==='wallet') {
            $notice=$this->store->get('walletfailurenotices',$row['reference']);
            if ($notice && ($notice['customer']??null)===$row['customer']) {
                $detail['failureNotification']=only($notice,['reference','templateName','status','createdAt','sentAt','deliveredAt','readAt','failedAt','failureReason']);
            }
        }
        return success($detail);
    }

    public function pdf(array $query): array {
        $report = $this->report($query, true);
        $view = $query['view'] ?? 'transactions';
        if (!in_array($view, ['transactions', 'settlements'], true)) throw new HttpError(400, 'Invalid report view.');
        $rows = $report[$view];
        $refundCount = $view === 'transactions' ? array_sum(array_map(fn($row) => count($row['refunds']), $rows)) : 0;
        if (count($rows) + $refundCount > 1000) throw new HttpError(422, 'Select a shorter date range for a PDF report of up to 1,000 rows.');
        $data = ['view' => $view, 'basis' => $report['basis'], 'from' => $report['from'], 'to' => $report['to'],
            'filters' => array_intersect_key($query, array_flip(['purpose', 'method', 'status', 'refundStatus', 'search'])),
            'summary' => $report['summary'], 'generatedAt' => time(), 'lastSync' => $report['lastSync'], 'rows' => $rows];
        return [200, new PdfResponse((new PdfRenderer())->run(['type' => 'online-payments', 'data' => $data]),
            'OM-Tiffin-Razorpay-'.ucfirst($view).'.pdf')];
    }

    public function sync(RazorpayWallet $gateway, string $actor): array {
        $config = $gateway->credentials();
        if ($config['environment'] !== 'live' || $config['accountId'] !== $this->liveAccount()) {
            throw new HttpError(503, 'Live Razorpay synchronization is unavailable.');
        }
        $id = $this->syncIdentity();
        $token = bin2hex(random_bytes(12));
        $state = $this->store->transaction(function () use ($id, $token, $actor) {
            $current = $this->store->get(self::SYNC, $id);
            if (($current['busyUntil'] ?? 0) > time() || ($current['nextAllowedAt'] ?? 0) > time()) {
                throw new HttpError(429, 'A Razorpay sync is running or recently completed.');
            }
            if (!$current) $this->store->prepareCollections([self::SYNC]);
            return $this->store->put(self::SYNC, [...($current ?? []), '_id' => $id, 'lease' => $token,
                'busyUntil' => time() + 600, 'nextAllowedAt' => time() + 60, 'actor' => $actor], !$current);
        });
        $result = ['paymentsChecked' => 0, 'refundsChecked' => 0, 'refundErrors' => 0, 'matchedEntries' => 0, 'providerErrors' => 0, 'settlementsAvailable' => null];
        $complete = false;
        $cursor = $state['cursor'] ?? null;
        try {
            $rows = $this->liveRows(self::PAYMENTS);
            $lastAttempt = $state['lastRead'] ?? [];
            $targets = $this->syncTargets($rows, $config);
            usort($targets, static fn($a, $b) => [$lastAttempt[$a['paymentId']] ?? 0, $a['paymentId']]
                <=> [$lastAttempt[$b['paymentId']] ?? 0, $b['paymentId']]);
            foreach (array_slice($targets, 0, 2) as $row) {
                $lastAttempt[$row['paymentId']] = time();
                try {
                    $payment = $gateway->api($config, '/payments/'.$row['paymentId']);
                    if (($payment['id'] ?? null) !== $row['paymentId'] || ($payment['order_id'] ?? null) !== $row['orderId']
                        || ($payment['amount'] ?? null) !== $row['amountPaise'] || ($payment['currency'] ?? null) !== 'INR') {
                        $result['providerErrors']++;
                        continue;
                    }
                    if ($row['purpose']==='website'&&(($payment['captured']??false)!==true||!in_array($payment['status']??'', ['captured','refunded'],true))) {
                        $result['providerErrors']++;
                        continue;
                    }
                    $refunds = null;
                    if (($payment['captured'] ?? false) === true || ($payment['amount_refunded'] ?? 0) > 0
                        || ($row['refundsNeedVerification'] ?? false) || !empty($row['verifiedRefunds'])) {
                        try {
                            $refunds = self::fetchRefunds($gateway, $config, $payment);
                            $result['refundsChecked'] += count($refunds);
                        } catch (HttpError) { $result['refundErrors']++; }
                    }
                    $this->store->transaction(fn() => self::observe($this->store, $config, $row, $payment,
                        $row['allocation'] ?? null, verifiedRefunds: $refunds));
                    $result['paymentsChecked']++;
                } catch (HttpError) { $result['providerErrors']++; }
            }
            if ($result['paymentsChecked'] > 0) $rows = $this->liveRows(self::PAYMENTS);
            $cursor ??= $this->firstSettlementMonth($rows);
            if ($rows) {
                try {
                    $result['matchedEntries'] = $this->syncSettlements($gateway, $config, $rows, $cursor);
                    $result['settlementsAvailable'] = true;
                } catch (HttpError) { $result['settlementsAvailable'] = false; $result['providerErrors']++; }
            }
            $complete = true;
        } finally {
            if (!$complete) $result['providerErrors']++;
            $this->store->transaction(function () use ($id, $token, $result, $cursor, &$lastAttempt) {
                $current = $this->store->get(self::SYNC, $id);
                if (($current['lease'] ?? null) !== $token) return;
                unset($current['lease']);
                if (!$result['providerErrors'] && !$result['refundErrors']) $current['lastSuccess'] = time();
                elseif (empty($current['result']['providerErrors']) && empty($current['result']['refundErrors']))
                    $current['lastSuccess'] ??= $current['completedAt'] ?? null;
                $this->store->put(self::SYNC, [...$current, 'busyUntil' => 0, 'nextAllowedAt' => time() + 60,
                    'completedAt' => time(), 'result' => $result, 'cursor' => $cursor, 'lastRead' => $lastAttempt ?? []]);
            });
        }
        return success($result);
    }

    private static function normalizeRefund(array $refund, array $payment): array {
        $amount = self::money($refund['amount'] ?? null, $payment['amount']);
        $status = $refund['status'] ?? null;
        if (!self::providerId($refund['id'] ?? null, 'rfnd') || ($refund['payment_id'] ?? null) !== $payment['id']
            || ($refund['currency'] ?? null) !== 'INR' || $amount === null || $amount === 0
            || !in_array($status, ['pending', 'processed', 'failed'], true)) {
            throw new HttpError(502, 'Razorpay returned a refund that could not be verified.');
        }
        return ['id' => $refund['id'], 'paymentId' => $payment['id'], 'status' => $status,
            'amountPaise' => $amount, 'createdAt' => self::providerTime($refund['created_at'] ?? null),
            'bankReferenceMasked' => self::maskReference($refund['acquirer_data'] ?? [])
                ?? self::mask(self::safeReference($refund['acquirer_data']['arn'] ?? null))];
    }

    private static function fetchRefunds(RazorpayWallet $gateway, array $config, array $payment): array {
        $refunds = [];
        for ($page = 0; $page < 3; $page++) {
            $items = $gateway->api($config, '/payments/'.$payment['id'].'/refunds?count=100&skip='.($page * 100))['items'] ?? null;
            if (!is_array($items) || count($items) > 100) break;
            foreach ($items as $item) {
                if (!is_array($item)) throw new HttpError(502, 'Invalid refund response.');
                $refund = self::normalizeRefund($item, $payment);
                if (isset($refunds[$refund['id']])) throw new HttpError(502, 'Refund list changed during synchronization.');
                $refunds[$refund['id']] = $refund;
            }
            if (count($items) < 100) {
                $active = array_filter($refunds, fn($r) => $r['status'] !== 'failed');
                if (array_sum(array_column($active, 'amountPaise')) > $payment['amount']
                    || (!$refunds && ($payment['amount_refunded'] ?? 0) > 0)) break;
                return array_values($refunds);
            }
        }
        throw new HttpError(502, 'Razorpay refund history could not be verified completely.');
    }

    public function reconcileRefund(RazorpayWallet $gateway, array $query): array {
        $paymentId = RazorpayWallet::identifier($query['paymentId'] ?? null, 'pay');
        $refundId = RazorpayWallet::identifier($query['refundId'] ?? null, 'rfnd');
        $config = $gateway->credentials();
        if ($config['environment'] !== 'live' || $config['accountId'] !== $this->liveAccount()) {
            throw new HttpError(503, 'Live Razorpay reconciliation is unavailable.');
        }
        $payment = $gateway->api($config, '/payments/'.$paymentId);
        if (($payment['id'] ?? null) !== $paymentId || ($payment['currency'] ?? null) !== 'INR'
            || !is_int($payment['amount'] ?? null) || $payment['amount'] < 1) throw new HttpError(502, 'Payment identity could not be verified.');
        $refund = self::normalizeRefund($gateway->api($config, '/payments/'.$paymentId.'/refunds/'.$refundId), $payment);
        if ($refund['id'] !== $refundId) throw new HttpError(502, 'Refund identity could not be verified.');
        $row = $this->store->get(self::PAYMENTS, self::identity($config['accountId'], 'live', $paymentId));
        $matched = $row && $this->inScope($row) && self::providerId($row['orderId'] ?? null, 'order')
            && ($payment['order_id'] ?? null) === $row['orderId'] && $payment['amount'] === $row['amountPaise'];
        return success($refund + ['scope' => $matched ? 'verified_order' : 'unmatched_merchant',
            'paymentStatus' => $payment['status'] ?? null, 'captured' => ($payment['captured'] ?? false) === true]);
    }

    private static function webIdentity(array $o):?array {
        $p=$o['capture']??[];
        if (($o['channel']??'')!=='web-prepaid'||($o['paymentStatus']??'')!=='Paid'
            || !self::providerId($p['id']??'','pay')||!self::providerId($o['gatewayOrder']??'','order')
            || ($p['order_id']??'')!==$o['gatewayOrder']||($p['amount']??0)!==($o['quote']['totalPaise']??null)) return null;
        return ['paymentId'=>$p['id'],'orderId'=>$o['gatewayOrder'],'purpose'=>'website','reference'=>$o['_id'],
            'customer'=>$o['_id'],'amountPaise'=>$p['amount'],'allocation'=>'allocated'];
    }

    public static function website(Store $store,array $settings,array $o,array $payment):void {
        $config=$settings['razorpayWallet']??[];
        $identity=self::webIdentity($o);
        if (!$identity||empty($config['accountId'])||($config['environment']??'')!=='live'
            ||($settings['websiteCheckout']['accountId']??'')!==$config['accountId']) return;
        self::observe($store,$config,$identity,$payment,'allocated');
    }

    private function syncTargets(array $rows, array $config): array {
        $targets = array_column($rows, null, 'paymentId');
        foreach ($this->store->all('wallettopups') as $row) {
            $id = $row['gatewayPaymentId'] ?? '';
            $order = $row['gatewayOrderId'] ?? '';
            if (!isset($targets[$id]) && self::providerId($id, 'pay') && self::providerId($order, 'order')
                && ($row['gateway'] ?? null) === 'razorpay' && ($row['gatewayAccountId'] ?? null) === $config['accountId']
                && ($row['gatewayEnvironment'] ?? null) === 'live' && ($row['status'] ?? null) === 'approved'
                && ($row['gatewayStatus'] ?? null) === 'captured' && isset($row['amountPaise'], $row['customer'])) {
                $targets[$id] = ['paymentId' => $id, 'orderId' => $order, 'purpose' => 'wallet', 'reference' => $row['_id'],
                    'customer' => $row['customer'], 'amountPaise' => $row['amountPaise'], 'allocation' => 'allocated'];
            }
        }
        $links = array_column(array_values(array_filter($this->store->all(self::BILL_LINKS),
            fn($link) => $this->inScope($link) && self::providerId($link['linkId'] ?? '', 'plink'))), null, 'linkId');
        foreach ($this->store->all('payments') as $row) {
            $id = $row['gatewayPaymentId'] ?? '';
            $link = $links[$row['gatewayLinkId'] ?? ''] ?? [];
            if (!isset($targets[$id]) && self::providerId($id, 'pay') && self::providerId($link['orderId'] ?? '', 'order')
                && ($row['gateway'] ?? null) === 'Razorpay' && ($row['status'] ?? null) === 'Success'
                && $row['customer'] === $link['customer'] && $row['bill'] === $link['bill']) {
                $targets[$id] = ['paymentId' => $id, 'orderId' => $link['orderId'], 'purpose' => 'bill', 'reference' => $link['_id'],
                    'customer' => $row['customer'], 'bill' => $row['bill'], 'linkId' => $link['linkId'],
                    'amountPaise' => Wallet::paise($row['amount']), 'allocation' => 'allocated'];
            }
        }
        if (($this->settings['websiteCheckout']['accountId']??'')===$config['accountId']) {
            foreach ($this->store->all('websiteorders') as $order) {
                $id=self::webIdentity($order);
                if ($id && ($order['capture']['environment']??'live')==='live'
                    && ($order['capture']['account']??$config['accountId'])===$config['accountId'])
                    $targets[$id['paymentId']]??=$id;
            }
        }
        return array_values($targets);
    }

    private function syncSettlements(RazorpayWallet $gateway, array $config, array $rows, array &$cursor): int {
        $known = array_column($rows, null, 'paymentId');
        $query = http_build_query(['year' => $cursor['year'], 'month' => $cursor['month'], 'count' => 100, 'skip' => $cursor['skip']]);
        $page = $gateway->api($config, '/settlements/recon/combined?'.$query);
        if (!is_array($page['items'] ?? null)) throw new HttpError(502, 'Settlement reconciliation data is unavailable.');
        $count = $this->store->transaction(function () use ($config, $known, $page) {
            $count = 0;
            foreach ($page['items'] as $item) {
                if (!is_array($item)) continue;
                $kind = $item['type'] ?? '';
                $entity = $item['entity_id'] ?? '';
                $paymentId = $kind === 'payment' ? $entity : ($item['payment_id'] ?? '');
                if (!isset($known[$paymentId]) || !$known[$paymentId]['captured'] || ($item['currency'] ?? null) !== 'INR'
                    || ($item['settled'] ?? null) !== true || !self::providerId($item['settlement_id'] ?? '', 'setl')
                    || !in_array($kind, ['payment', 'refund', 'adjustment'], true)
                    || !is_string($entity) || !preg_match('/^[A-Za-z0-9_]{5,80}$/D', $entity)) continue;
                $credit = self::money($item['credit'] ?? null);
                $debit = self::money($item['debit'] ?? null);
                $at = self::providerTime($item['settled_at'] ?? null);
                $amount = self::money($item['amount'] ?? null);
                if ($at === null || $credit === null || $debit === null || $amount === null
                    || ($kind === 'payment' && $amount !== $known[$paymentId]['amountPaise'])) continue;
                $entry = $item['settlement_id'];
                $id = self::identity($config['accountId'], 'live', 'settlement:'.$kind.':'.$entity);
                $old = $this->store->get(self::SETTLEMENTS, $id);
                if ($old && ($old['paymentId'] !== $paymentId || $old['settledAt'] > $at)) continue;
                if (!$old) $this->store->prepareCollections([self::SETTLEMENTS]);
                $fee = $kind === 'payment' ? $known[$paymentId]['feePaise'] : null;
                $this->store->put(self::SETTLEMENTS, [...($old ?? []), '_id' => $id, 'account' => $config['accountId'],
                    'environment' => 'live', 'settlementId' => $entry, 'entityId' => $entity, 'paymentId' => $paymentId,
                    'kind' => $kind, 'amountPaise' => $amount, 'creditPaise' => $credit, 'debitPaise' => $debit, 'settledAt' => $at,
                    'feePaise' => $fee, 'taxPaise' => $kind === 'payment' ? $known[$paymentId]['taxPaise'] : null,
                    'requiresReview' => ($kind === 'payment' && $fee !== null && $amount - $fee !== $credit - $debit)
                        || ($old && $old['settlementId'] !== $entry) || ($old['requiresReview'] ?? false),
                    'utr' => self::safeReference($item['settlement_utr'] ?? null)], !$old);
                $count++;
            }
            return $count;
        });
        if (count($page['items']) === 100) $cursor['skip'] += 100;
        else {
            $until = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->modify('first day of this month')->format('Y-m');
            $current = sprintf('%04d-%02d', $cursor['year'], $cursor['month']);
            if ($current < $until) {
                $next = new \DateTimeImmutable($current.'-01 +1 month');
                $cursor = ['year' => (int)$next->format('Y'), 'month' => (int)$next->format('n'), 'skip' => 0];
            } else $cursor = $this->firstSettlementMonth($rows);
        }
        return $count;
    }

    private function firstSettlementMonth(array $rows): array {
        $dates = array_filter(array_column($rows, 'createdAtProvider'));
        $date = $dates ? (new \DateTimeImmutable('@'.min($dates)))->setTimezone(new \DateTimeZone('Asia/Kolkata'))
            : new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata'));
        return ['year' => (int)$date->format('Y'), 'month' => (int)$date->format('n'), 'skip' => 0];
    }

    private function present(array $row, array $entries, array &$profiles, array &$bills): array {
        $customer = $row['customer'];
        if ($row['purpose']==='website') {
            $web=$this->store->get('websiteorders',$row['reference']);
            $profiles[$customer]=['customerName'=>$web['customerName']??null,'phone'=>$web['mobileNumber']??null];
        } else $profiles[$customer] ??= $this->store->get('tiffins', $customer) ?? [];
        $bill = $row['bill'];
        if ($bill !== null) $bills[$bill] ??= $this->store->get('bills', $bill) ?? [];
        $profile = $profiles[$customer];
        $invoice = $bills[$bill] ?? [];
        $fee = $row['feePaise'];
        $tax = $row['taxPaise'];
        $disputes = array_values(array_filter($row['exceptions'], fn($event) => $event['type'] === 'dispute'));
        $paymentSettlement = array_filter($entries, fn($entry) => $entry['kind'] === 'payment');
        $refunds = $row['verifiedRefunds'] ?? [];
        $refundStates = array_values(array_unique(array_column($refunds, 'status')));
        $needsVerification = ($row['refundsNeedVerification'] ?? false)
            || (!$refunds && ($row['refundedPaise'] > 0 || array_filter($row['exceptions'], fn($event) => $event['type'] === 'refund')));
        $refundStatus = $needsVerification ? 'verification_pending' : match (count($refundStates)) {
            0 => 'none', 1 => $refundStates[0], default => 'mixed',
        };
        return [
            'websiteSale'=>isset($web)?only($web['quote'],['subtotalPaise','feePaise','promotion']):null,
            'id' => $row['_id'], 'paymentId' => $row['paymentId'], 'orderId' => $row['orderId'],
            'linkId' => $row['linkId'], 'purpose' => $row['purpose'], 'reference' => $row['reference'],
            'customer' => $customer, 'customerName' => $profile['customerName'] ?? null,
            'mobileMasked' => self::mask($profile['phone'] ?? null), 'billId' => $bill, 'billNumber' => $invoice['invoiceNo'] ?? null,
            'billMonth' => $invoice['month'] ?? null, 'billCycle' => $invoice['cycle'] ?? null,
            'paymentDate' => $row['createdAtProvider'] ?? (strtotime($row['createdAt'] ?? '') ?: null),
            'captureVerifiedAt' => $row['capturedAtObserved'], 'verifiedAt' => $row['lastVerifiedAt'],
            'method' => $row['method'], 'status' => $row['status'], 'captured' => $row['captured'],
            'paymentStatus' => $row['captured'] ? 'captured' : $row['status'],
            'refundStatus' => $refundStatus, 'refundStates' => $refundStates, 'refunds' => $refunds,
            'refundsCheckedAt' => $row['refundsCheckedAt'] ?? null,
            'processedRefundPaise' => $refunds ? array_sum(array_column(array_filter($refunds, fn($r) => $r['status'] === 'processed'), 'amountPaise'))
                : ($needsVerification ? null : 0),
            'allocation' => $row['allocation'], 'currency' => $row['currency'], 'amountPaise' => $row['amountPaise'],
            'capturedPaise' => $row['captured'] ? $row['amountPaise'] : 0,
            'providerErrorCode' => $row['error_code'] ?? null, 'providerErrorSource' => $row['error_source'] ?? null,
            'providerErrorStep' => $row['error_step'] ?? null, 'providerErrorReason' => $row['error_reason'] ?? null,
            'referenceMasked' => $row['referenceMasked'], 'feePaise' => $fee, 'taxPaise' => $tax,
            'feeExcludingTaxPaise' => $tax !== null ? $fee - $tax : null,
            'refundedPaise' => $row['refundedPaise'],
            'expectedNetPaise' => $row['captured'] && $fee !== null ? $row['amountPaise'] - $fee - $row['refundedPaise'] : null,
            'settlementStatus' => $paymentSettlement ? 'provider_settled' : ($row['captured'] ? 'pending' : 'unavailable'),
            'disputes' => count($disputes), 'events' => array_values($row['exceptions']), 'settlements' => $entries,
        ];
    }

    private static function matchesStatus(array $row, string $status): bool {
        return match ($status) {
            '' => true, 'pending' => in_array($row['status'], ['created', 'authorized'], true),
            'partially_refunded' => $row['refundedPaise'] > 0 && $row['refundedPaise'] < $row['amountPaise'],
            'disputed' => $row['disputes'] > 0, 'settled' => $row['settlementStatus'] === 'provider_settled',
            'pending_settlement' => $row['settlementStatus'] === 'pending',
            'review_required' => $row['captured'] && $row['allocation'] !== 'allocated',
            'captured' => $row['paymentStatus'] === 'captured',
            default => $row['status'] === $status,
        };
    }

    private static function uncapturedStatus(string $current, string $observed): string {
        if ($current === 'failed' || $observed === 'failed') return 'failed';
        return $current === 'authorized' || $observed === 'authorized' ? 'authorized' : 'created';
    }

    private static function totals(array $rows): array {
        $totals = ['grossPaise' => 0, 'walletPaise' => 0, 'billPaise' => 0, 'websitePaise'=>0, 'successful' => 0, 'pending' => 0,
            'failed' => 0, 'feeExcludingTaxPaise' => 0, 'taxPaise' => 0, 'feePaise' => 0, 'feeUnknown' => 0,
            'taxUnknown' => 0, 'refundedPaise' => 0, 'expectedNetPaise' => 0, 'pendingSettlementPaise' => 0,
            'pendingSettlementUnknown' => 0, 'providerSettlementPaise' => 0, 'bankVerifiedPaise' => null,
            'reviewRequired' => 0, 'disputed' => 0];
        foreach ($rows as $row) {
            if ($row['disputes'] > 0) $totals['disputed']++;
            if (!$row['captured']) {
                $totals[$row['status'] === 'failed' ? 'failed' : 'pending']++;
                continue;
            }
            $totals['successful']++;
            $totals['grossPaise'] += $row['amountPaise'];
            $totals[$row['purpose'].'Paise'] += $row['amountPaise'];
            $totals['feePaise'] += $row['feePaise'] ?? 0;
            $totals['feeExcludingTaxPaise'] += $row['feeExcludingTaxPaise'] ?? 0;
            $totals['taxPaise'] += $row['taxPaise'] ?? 0;
            if ($row['feePaise'] === null) $totals['feeUnknown']++;
            if ($row['taxPaise'] === null) $totals['taxUnknown']++;
            $totals['refundedPaise'] += $row['refundedPaise'];
            $totals['expectedNetPaise'] += $row['expectedNetPaise'] ?? 0;
            if ($row['settlementStatus'] === 'pending') {
                if ($row['expectedNetPaise'] === null) $totals['pendingSettlementUnknown']++;
                else $totals['pendingSettlementPaise'] += $row['expectedNetPaise'];
            }
            if ($row['allocation'] !== 'allocated') $totals['reviewRequired']++;
        }
        return $totals;
    }

    private function settlementSummary(string $id, array $entries): array {
        $payments = array_values(array_filter($entries, fn($entry) => $entry['kind'] === 'payment'));
        $refunds = array_filter($entries, fn($entry) => $entry['kind'] === 'refund');
        $adjustments = array_filter($entries, fn($entry) => $entry['kind'] === 'adjustment');
        $utrs = array_values(array_unique(array_filter(array_column($entries, 'utr'))));
        $requiresReview = count($utrs) !== 1 || in_array(true, array_column($entries, 'requiresReview'), true);
        return ['id' => $id, 'settledAt' => max(array_column($entries, 'settledAt')),
            'utr' => count($utrs) === 1 ? $utrs[0] : null, 'status' => 'provider_settled',
            'reconciliationStatus' => $requiresReview ? 'review_required' : 'bank_confirmation_unavailable',
            'transactionCount' => count(array_unique(array_column($payments, 'paymentId'))),
            'paymentIds' => array_values(array_unique(array_column($entries, 'paymentId'))),
            'grossPaise' => array_sum(array_column($payments, 'amountPaise')),
            'feesPaise' => array_sum(array_column($payments, 'feePaise')),
            'taxPaise' => array_sum(array_column($payments, 'taxPaise')),
            'missingFees' => count(array_filter($payments, fn($entry) => ($entry['feePaise'] ?? null) === null)),
            'missingTax' => count(array_filter($payments, fn($entry) => ($entry['taxPaise'] ?? null) === null)),
            'refundPaise' => array_sum(array_column($refunds, 'debitPaise')) - array_sum(array_column($refunds, 'creditPaise')),
            'adjustmentsPaise' => array_sum(array_column($adjustments, 'creditPaise')) - array_sum(array_column($adjustments, 'debitPaise')),
            'contributionPaise' => array_sum(array_column($entries, 'creditPaise')) - array_sum(array_column($entries, 'debitPaise')),
            'bankVerifiedPaise' => null];
    }

    private function liveRows(string $collection): array {
        return array_values(array_filter($this->store->all($collection), fn($row) => $this->inScope($row)));
    }

    private function liveAccount(): string {
        return (string)($this->settings['razorpayWallet']['accountId'] ?? '');
    }

    private function inScope(array $row): bool {
        return $this->liveAccount() !== '' && ($row['environment'] ?? null) === 'live' && ($row['account'] ?? null) === $this->liveAccount();
    }

    private function syncIdentity(): string {
        return self::identity($this->liveAccount(), 'live', 'sync');
    }

    private static function identity(string $account, string $environment, string $id): string {
        return substr(hash('sha256', 'omt-online|'.$account.'|'.$environment.'|'.$id), 0, 24);
    }

    private static function providerId(mixed $id, string $prefix): bool {
        return is_string($id) && preg_match('/^'.$prefix.'_[A-Za-z0-9]{1,60}$/D', $id) === 1;
    }

    private static function money(mixed $value, int $maximum = PHP_INT_MAX): ?int {
        return is_int($value) && $value >= 0 && $value <= $maximum ? $value : null;
    }

    private static function providerTime(mixed $value): ?int {
        return is_int($value) && $value > 0 && $value <= time() + 300 ? $value : null;
    }

    private static function safeReference(mixed $value): ?string {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{4,64}$/D', $value) ? $value : null;
    }

    private static function mask(mixed $value): ?string {
        return is_string($value) && strlen($value) >= 4 ? '••••'.substr($value, -4) : null;
    }

    private static function maskReference(mixed $data): ?string {
        if (!is_array($data)) return null;
        return self::mask(self::safeReference($data['rrn'] ?? $data['bank_transaction_id'] ?? $data['upi_transaction_id'] ?? null));
    }

    private static function range(array $query): array {
        $tz = new \DateTimeZone('Asia/Kolkata');
        $today = new \DateTimeImmutable('today', $tz);
        $month = $today->modify('first day of this month');
        $range = (string)($query['range'] ?? 'month');
        [$start, $end] = match ($range) {
            'today' => [$today, $today->modify('+1 day')], 'yesterday' => [$today->modify('-1 day'), $today],
            'week' => [$today->modify('monday this week'), $today->modify('monday next week')],
            'month' => [$month, $month->modify('+1 month')], 'previous_month' => [$month->modify('-1 month'), $month],
            'year' => [$today->setDate((int)$today->format('Y'), 1, 1), $today->setDate((int)$today->format('Y') + 1, 1, 1)],
            'all' => [new \DateTimeImmutable('@0'), $today->modify('+1 day')],
            'custom' => [self::localDate($query['from'] ?? '', $tz), self::localDate($query['to'] ?? '', $tz)->modify('+1 day')],
            default => throw new HttpError(400, 'Invalid online payments date range.'),
        };
        if ($end <= $start) throw new HttpError(400, 'The end date must be on or after the start date.');
        return [$start->getTimestamp(), $end->getTimestamp(), $range];
    }

    private static function localDate(mixed $input, \DateTimeZone $tz): \DateTimeImmutable {
        $date = is_string($input) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $input, $tz) : false;
        if (!$date || $date->format('Y-m-d') !== $input) throw new HttpError(400, 'Enter a valid date.');
        return $date;
    }
}
