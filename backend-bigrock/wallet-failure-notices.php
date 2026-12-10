<?php
declare(strict_types=1);
namespace OMT;

final class WalletFailureNotices {
    public const TEMPLATE = 'om_tiffin_wallet_payment_failed';
    public const TEMPLATE_ID = '2282904582701514';
    public const LANGUAGE = 'en_GB';
    public const COLLECTION = 'walletfailurenotices';

    public function __construct(private readonly Store $store, private readonly array $settings) {}

    public function eligibleOrder(array $row): bool {
        $config = $this->settings['walletFailureNotifications'] ?? [];
        $startsAt = $config['startsAt'] ?? null;
        return ($config['enabled'] ?? false) === true && is_int($startsAt) && $startsAt > 0 && $startsAt <= time()
            && ($config['templateId'] ?? null) === self::TEMPLATE_ID
            && self::validBodyDigest($config['approvedBodySha256'] ?? null)
            && ($row['status'] ?? null) === 'gateway_pending' && ($row['gatewayEnvironment'] ?? null) === 'live'
            && ($row['gateway'] ?? null) === 'razorpay' && is_string($row['gatewayAccountId'] ?? null)
            && ($row['gatewayAccountId'] ?? null) === ($this->settings['razorpayWallet']['accountId'] ?? null)
            && empty($row['pilotAuthorizationId']) && (strtotime($row['createdAt'] ?? '') ?: 0) >= $startsAt;
    }

    public static function validBodyDigest(mixed $digest): bool {
        return is_string($digest) && preg_match('/^[a-f0-9]{64}$/D', $digest) === 1;
    }

    public static function matchesApprovedTemplate(array $template, string $bodyDigest): bool {
        if (($template['id'] ?? null) !== self::TEMPLATE_ID || ($template['name'] ?? null) !== self::TEMPLATE
            || ($template['language'] ?? null) !== self::LANGUAGE || ($template['status'] ?? null) !== 'APPROVED'
            || ($template['category'] ?? null) !== 'UTILITY' || ($template['parameter_format'] ?? null) !== 'POSITIONAL'
            || !is_array($template['components'] ?? null) || count($template['components']) !== 3) return false;

        $components = [];
        foreach ($template['components'] as $component) {
            $type = $component['type'] ?? null;
            if (!is_string($type) || isset($components[$type]) || !is_string($component['text'] ?? null)) return false;
            $components[$type] = $component;
        }
        $body = $components['BODY']['text'] ?? '';
        return ($components['HEADER']['format'] ?? null) === 'TEXT'
            && ($components['HEADER']['text'] ?? null) === 'Wallet Recharge Failed'
            && ($components['FOOTER']['text'] ?? null) === 'Automated payment status notification'
            && preg_match_all('/\{\{([^{}]+)\}\}/u', $body, $parameters) === 5
            && $parameters[1] === ['1', '2', '3', '4', '5']
            && hash_equals($bodyDigest, hash('sha256', $body));
    }

    public static function failedAttempt(array $order, array $items, array $row, int $now): ?array {
        if (!in_array($order['status'] ?? null, ['attempted','cancelled','expired'], true)
            || ($order['amount_paid'] ?? null) !== 0 || !$items || count($items) >= 100) return null;
        $latest = null;
        foreach ($items as $item) {
            // Razorpay can poll the bank for three days after payment timeouts.
            $wait = ($item['error_step'] ?? null)==='payment_initiation' ? 900 : 3*86400;
            if (!is_array($item) || ($item['order_id'] ?? null) !== $order['id'] || ($item['currency'] ?? null) !== 'INR'
                || ($item['amount'] ?? null) !== $row['amountPaise'] || ($item['status'] ?? null) !== 'failed'
                || ($item['captured'] ?? null) !== false || ($item['amount_refunded'] ?? 0) !== 0
                || !is_int($item['created_at'] ?? null) || $item['created_at'] <= 0 || $item['created_at'] > $now-$wait) return null;
            RazorpayWallet::identifier($item['id'] ?? null,'pay');
            if ($latest === null || [$item['created_at'],$item['id']] > [$latest['created_at'],$latest['id']]) $latest=$item;
        }
        return $latest;
    }

    public static function guidance(mixed $method, bool $domestic): string {
        if ($domestic && $method === 'upi') return 'If your account was debited and we did not receive confirmation for an eligible domestic UPI merchant payment, RBI rules provide for automatic reversal within 5 calendar days of the transaction date.';
        if ($domestic && $method === 'card') return 'If your account was debited and we did not receive confirmation for an eligible domestic online card payment, RBI rules provide for automatic reversal within 5 calendar days of the transaction date.';
        if ($method === 'netbanking') return 'For net banking, ask your bank to trace the debit and confirm the applicable reversal timeline.';
        return 'Ask your bank or payment app to trace the debit and confirm the applicable reversal timeline.';
    }

    private function recipient(array $row): ?array {
        $customer = $this->store->get('tiffins',$row['customer']);
        $phone = WalletTopUps::phone((string)($customer['phone'] ?? ''));
        if (!$customer || !preg_match('/^91[6-9][0-9]{9}$/D',$phone) || ($customer['whatsappOptOut'] ?? false) === true
            || ($customer['whatsappConsent'] ?? true) === false) return null;
        return [$customer, $phone];
    }

    public function queue(array $row,array $order,array $items): void {
        if (!$this->eligibleOrder($row) || $this->store->get(self::COLLECTION,$row['_id'])) return;
        $attempt = self::failedAttempt($order,$items,$row,time());
        $recipient = $this->recipient($row);
        if (!$attempt || !$recipient) return;
        [, $phone] = $recipient;
        $this->store->prepareCollections([self::COLLECTION]);
        $this->store->put(self::COLLECTION, ['_id'=>$row['_id'],'reference'=>$attempt['id'],'customer'=>$row['customer'],
            'templateName'=>self::TEMPLATE,'status'=>'pending'],true);
        $this->store->queue('wallet-failure:'.$row['_id'],['kind'=>'wallet-failure','documentId'=>$row['_id'],
            'templateName'=>self::TEMPLATE,'languageCode'=>self::LANGUAGE,'to'=>$phone]);
    }

    public function prepare(array $payload, RazorpayWallet $provider): ?array {
        $row = $this->store->get('wallettopups',$payload['documentId']);
        if (!$row || !$this->eligibleOrder($row)) return null;
        $recipient = $this->recipient($row);
        $notice = $this->store->get(self::COLLECTION,$row['_id']);
        if (!$recipient || $recipient[1] !== $payload['to'] || !$notice || $notice['customer'] !== $row['customer']) return null;
        $attempt = $provider->verifiedFailedAttempt($row);
        if (!$attempt || $attempt['id'] !== $notice['reference']
            || ($this->store->get('wallettopups',$row['_id'])['status'] ?? null) !== 'gateway_pending') return null;
        [$customer] = $recipient;
        $name = preg_replace('/\s+/u',' ',trim((string)($customer['customerName'] ?? ''))) ?: 'Customer';
        $paidAt=(new \DateTimeImmutable('@'.$attempt['created_at']))->setTimezone(new \DateTimeZone('Asia/Kolkata'));
        $values=[$name,number_format($row['amountPaise']/100,2,'.',''),$paidAt->format('d M Y, h:i A').' IST',
            $attempt['id'],self::guidance($attempt['method']??null,($attempt['international']??null)===false)];
        $payload['components']=[['type'=>'body','parameters'=>array_map(fn($value)=>['type'=>'text','text'=>$value],$values)]];
        return $payload;
    }
}
