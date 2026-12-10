<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function probe(string $url, ?string $credential = null): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
    ]);
    if ($credential !== null) curl_setopt_array($curl, [CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERPWD => $credential]);
    try {
        $body = curl_exec($curl);
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
    } finally {
        curl_close($curl);
    }
}

try {
    $root = '/home1/maapn1f6/omtiffin-private/private';
    if (realpath($root) !== $root || !function_exists('curl_init')) throw new RuntimeException();
    [$status, $body] = probe('https://api.ipify.org?format=json');
    $ip = json_decode($body, true)['ip'] ?? '';
    if ($status !== 200 || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) throw new RuntimeException();
    echo 'PHP CLI outbound IPv4: '.$ip.PHP_EOL;
    echo 'Matches configured Razorpay allowlist: '.($ip === '66.116.209.31' ? 'yes' : 'no').PHP_EOL;

    $file = $root.'/config.local.json';
    if (is_link($file) || !is_file($file)) throw new RuntimeException();
    $config = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['razorpayWallet'] ?? [];
    if (($config['environment'] ?? null) !== 'live' || !preg_match('/^rzp_live_[A-Za-z0-9]+$/D', $config['keyId'] ?? '')
        || !is_string($config['keySecret'] ?? null) || $config['keySecret'] === '') {
        echo 'Razorpay live credentials are absent from private configuration.'.PHP_EOL;
        exit(2);
    }
    if ($ip !== '66.116.209.31') exit(3);
    [$status] = probe('https://api.razorpay.com/v1/orders?count=1', $config['keyId'].':'.$config['keySecret']);
    echo 'Razorpay read-only API status: '.$status.PHP_EOL;
    exit($status === 200 ? 0 : 4);
} catch (Throwable) {
    fwrite(STDERR, 'Readiness probe could not complete. Configuration and provider response withheld.'.PHP_EOL);
    exit(1);
}
