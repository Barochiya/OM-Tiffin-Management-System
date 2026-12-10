<?php
declare(strict_types=1);
namespace OMT;

final class OperationalStatus {
    public function __construct(private readonly array $settings) {}

    public function security(): array {
        $length = fn(string $name) => strlen((string)($this->settings[$name] ?? ''));
        $metaSecret = $this->settings['META_APP_SECRET'] ?? null;
        return success([
            'sessionExpiryRequired'=>true,
            'adminSessionSigningConfigured'=>$length('JWT_SECRET') >= 16,
            'customerSessionSigningConfigured'=>$length('CUSTOMER_JWT_SECRET') >= 16,
            'walletWebhookSecretConfigured'=>strlen((string)($this->settings['razorpayWallet']['webhookSecret'] ?? '')) >= 32,
            'billWebhookSecretConfigured'=>strlen((string)($this->settings['razorpayBills']['webhookSecret'] ?? '')) >= 32,
            'metaWebhookSecretConfigured'=>is_string($metaSecret) && strlen($metaSecret) >= 16 && !str_starts_with($metaSecret, 'ENTER_'),
            'requestUsesHttps'=>in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on','1'], true),
        ]);
    }

    public function storage(): array {
        $private='/home1/maapn1f6/omtiffin-private/private';
        $folders=[];
        foreach (['active'=>'uploads','archive'=>'document-originals','cache'=>'document-cache'] as $key=>$name) {
            $path=$private.'/'.$name;
            if (realpath($path)!==$path || !is_dir($path) || is_link($path) || !is_readable($path)) {
                $folders[$key]=null;
                continue;
            }
            $usage=['files'=>0,'bytes'=>0,'pdfs'=>0];
            foreach (new \FilesystemIterator($path,\FilesystemIterator::SKIP_DOTS) as $file) {
                if ($file->isLink() || !$file->isFile()) continue;
                $usage['files']++;
                $usage['bytes']+=$file->getSize();
                $usage['pdfs']+=(int)(strtolower($file->getExtension())==='pdf');
            }
            $folders[$key]=$usage;
        }
        return success(['folders'=>$folders,'retentionDays'=>30,'automaticCleanupAvailable'=>false,'quotaPercent'=>null]);
    }
}
