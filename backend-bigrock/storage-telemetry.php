<?php
declare(strict_types=1);
namespace OMT;

final class StorageTelemetry {
    public function __construct(private readonly string $private) {}

    public function read(int $now, string $revision): array {
        $snapshot = $this->privateJson('storage-telemetry.json');
        $observed = $snapshot['observedAt'] ?? null;
        if (!is_int($observed) || $observed > $now) return [];
        $last = $snapshot['lastSuccessfulAt'] ?? null;
        if ($observed<=0 || ($last!==null && (!is_int($last)||$last<=0||$last>$observed))) return [];
        $stale=$observed<$now-30*3600;
        foreach (['deletedFiles','reclaimedBytes','lastDeletedFiles'] as $key) {
            if (isset($snapshot[$key]) && (!is_int($snapshot[$key]) || $snapshot[$key]<0)) return [];
        }
        $schedule = $snapshot['schedule'] ?? null;
        if (isset($snapshot['quotaObservedAt']) && (!is_int($snapshot['quotaObservedAt']) || $snapshot['quotaObservedAt']<=0 || $snapshot['quotaObservedAt']>$observed)) return [];
        if (isset($snapshot['quota'])) {
            $q=$snapshot['quota'];
            if (!is_int($q['usedBytes']??null)||$q['usedBytes']<0||!is_int($q['limitBytes']??null)||$q['limitBytes']<=0
                || ($q['remainingBytes']??null)!==max(0,$q['limitBytes']-$q['usedBytes'])
                || !is_numeric($q['usedPercent']??null)||round(100*$q['usedBytes']/$q['limitBytes'],2)!==(float)$q['usedPercent']) return [];
        }
        $next = null;
        $state = ($snapshot['revision'] ?? null) === $revision ? ($snapshot['schedulerState'] ?? 'unknown') : 'unknown';
        if ($stale || !in_array($state,['active','held','inactive','unknown'],true)) $state='unknown';
        if ($state === 'active') {
            if (!is_int($schedule['hour']??null)||!is_int($schedule['minute']??null)
                || $schedule['hour']<0||$schedule['hour']>23||$schedule['minute']<0||$schedule['minute']>59) return [];
            $local = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Asia/Kolkata'));
            $today = $local->setTime($schedule['hour'], $schedule['minute']);
            $due = $today > $local ? $today->modify('-1 day') : $today;
            $next = $due->modify('+1 day')->getTimestamp();
            if ((!is_int($last) || $last < $due->getTimestamp()) && $due->getTimestamp() + 900 < $now) {
                $state = 'overdue';
            }
        }
        return [
            'stale'=>$stale,
            'observedAt'=>gmdate(DATE_ATOM, $observed),
            'schedulerState'=>$state,
            'lastSuccessfulAt'=>is_int($last) ? gmdate(DATE_ATOM, $last) : null,
            'nextScheduledAt'=>$next === null ? null : gmdate(DATE_ATOM, $next),
            'lastDeletedFiles'=>$snapshot['lastDeletedFiles'] ?? null,
            'deletedFiles'=>$snapshot['deletedFiles'] ?? null,
            'reclaimedBytes'=>$snapshot['reclaimedBytes'] ?? null,
            'quotaObservedAt'=>gmdate(DATE_ATOM,$snapshot['quotaObservedAt']??$observed),
            'quota'=>isset($snapshot['quota'])?array_intersect_key($snapshot['quota'],array_flip(['usedBytes','limitBytes','remainingBytes','usedPercent'])):null,
        ];
    }

    public function collect(string $revision, string $rollback, ?string $crontab, ?array $quota, int $now): array {
        $approval = $this->privateJson('pdf-cleanup-approval.json');
        $approved = ($approval['release'] ?? null) === $revision && ($approval['rollback'] ?? null) === $rollback;
        $schedule = $crontab === null ? null : self::schedule($crontab, $revision);
        $state = $crontab === null ? 'unknown' : ($schedule === null ? 'inactive' : ($approved ? 'active' : 'held'));
        $initial = $this->privateJson('pdf-cleanup-initial-f9cf82d.json');
        $base = self::counts($initial);
        $snapshot = ['observedAt'=>$now, 'revision'=>$revision, 'schedulerState'=>$state, 'schedule'=>$schedule,
            'lastSuccessfulAt'=>null, 'lastDeletedFiles'=>null, 'deletedFiles'=>$base['deletedFiles'] ?? null,
            'reclaimedBytes'=>$base['allocatedBytes'] ?? null, 'quota'=>self::quota($quota)];

        $previous=$this->privateJson('storage-telemetry.json');
        $history=$this->read($now,$revision);
        if ($history) {
            $snapshot['lastSuccessfulAt']=$previous['lastSuccessfulAt']??null;
            $snapshot['lastDeletedFiles']=$history['lastDeletedFiles'];
            if (!$snapshot['quota'] && $history['quota']) {
                $snapshot['quota']=$history['quota'];
                $snapshot['quotaObservedAt']=$previous['quotaObservedAt']??$previous['observedAt'];
            }
        }
        $log = $this->private.'/pdf-cleanup-cron.log';
        $size = !is_link($log) && is_file($log) && (fileperms($log) & 0077) === 0 ? filesize($log) : false;
        if ($size === false || $size > 4 * 1024 * 1024) return self::preserveTotals($snapshot,$history);
        $text = file_get_contents($log);
        $mtime = filemtime($log);
        if (!is_string($text) || $mtime === false || !preg_match_all('/^\{(?=\r?$).*?^\}(?=\r?$)/ms', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return self::preserveTotals($snapshot,$history);
        }
        foreach ($matches[0] as [$json, $offset]) {
            $entry = json_decode($json, true);
            $counts = self::counts(is_array($entry) ? $entry : null);
            if ($counts === null) continue;
            if ($base !== null) {
                $snapshot['deletedFiles'] += $counts['deletedFiles'];
                $snapshot['reclaimedBytes'] += $counts['allocatedBytes'];
            }
            $recorded = $entry['completedAt'] ?? null;
            $finished = is_string($recorded) ? strtotime($recorded) : false;
            // Older runs have no embedded timestamp. Use the log timestamp only for the last, complete entry.
            if ($finished === false && trim(substr($text, $offset + strlen($json))) === '') $finished = $mtime;
            if ($finished !== false && $finished <= $now && $finished>=($snapshot['lastSuccessfulAt']??0)) {
                $snapshot['lastSuccessfulAt'] = $finished;
                $snapshot['lastDeletedFiles'] = $counts['deletedFiles'];
            }
        }
        return self::preserveTotals($snapshot,$history);
    }

    private static function preserveTotals(array $snapshot,array $history):array {
        foreach (['deletedFiles','reclaimedBytes'] as $key) {
            if (isset($history[$key]) && ($snapshot[$key]??-1)<$history[$key]) $snapshot[$key]=$history[$key];
        }
        return $snapshot;
    }

    private function privateJson(string $name): ?array {
        $file = $this->private.'/'.$name;
        if (is_link($file) || !is_file($file) || fileowner($file)!==fileowner($this->private) || (fileperms($file) & 0077) !== 0 || filesize($file) > 1024 * 1024) return null;
        $text = file_get_contents($file);
        $value = is_string($text) ? json_decode($text, true) : null;
        return is_array($value) ? $value : null;
    }

    private static function counts(?array $entry): ?array {
        $files = $entry['deletedFiles'] ?? null;
        $bytes = $entry['deletedFileAllocatedBytes'] ?? null;
        if (!is_int($files) || $files < 0 || !is_int($bytes) || $bytes < 0
            || !is_int($entry['retainedFiles'] ?? null) || !is_array($entry['categories'] ?? null)) return null;
        return ['deletedFiles'=>$files, 'allocatedBytes'=>$bytes];
    }

    private static function schedule(string $crontab, string $revision): ?array {
        if (preg_match('/^\s*(?:CRON_TZ|TZ)\s*=/m', $crontab)) return null;
        $stable='~^([0-9]{1,2}) +([0-9]{1,2}) +\* +\* +\* +umask 077; /bin/sh /home1/maapn1f6/omtiffin-private/private/omt-pdf-daily.sh # omtiffin-pdf-daily-cleanup$~m';
        if (preg_match_all('~^[^#\r\n]*(?:pdf-cleanup-runner\.php|omt-pdf-daily\.sh)|^[^\r\n]*# omtiffin-pdf-daily-cleanup\s*$~m',$crontab)!==1) return null;
        if (preg_match($stable,$crontab,$match) && (int)$match[1]<60 && (int)$match[2]<24)
            return ['minute'=>(int)$match[1],'hour'=>(int)$match[2]];
        $path = preg_quote('/home1/maapn1f6/omtiffin-private/releases/'.$revision.'/php/', '~');
        $pattern = '~^([0-9]{1,2})\s+([0-9]{1,2})\s+\*\s+\*\s+\*\s+umask 077; /usr/local/bin/php '
            .$path.'pdf-cleanup-runner\.php >> /home1/maapn1f6/omtiffin-private/private/pdf-cleanup-cron\.log 2>&1; /usr/local/bin/php '
            .$path.'storage-telemetry\.php # omtiffin-pdf-daily-cleanup$~m';
        if (preg_match_all('/# omtiffin-pdf-daily-cleanup\s*$/m', $crontab) !== 1
            || preg_match($pattern, $crontab, $match) !== 1 || (int)$match[1] > 59 || (int)$match[2] > 23) return null;
        return ['minute'=>(int)$match[1], 'hour'=>(int)$match[2]];
    }

    private static function quota(?array $quota): ?array {
        $result = $quota['result'] ?? [];
        $data = $result['data'] ?? [];
        $limit = $data['megabyte_limit'] ?? null;
        $used = $data['megabytes_used'] ?? null;
        if ((int)($result['status'] ?? 0) !== 1 || !is_numeric($limit) || !is_numeric($used)
            || (float)$limit <= 0 || (float)$used < 0 || !is_finite((float)$limit) || !is_finite((float)$used)
            || max((float)$limit, (float)$used) >= PHP_INT_MAX / 1048576) return null;
        $limit = (int)round((float)$limit * 1048576);
        $used = (int)round((float)$used * 1048576);
        if ($limit === 0) return null;
        return ['limitBytes'=>$limit, 'usedBytes'=>$used, 'remainingBytes'=>max(0, $limit - $used),
            'usedPercent'=>round(100 * $used / $limit, 2)];
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    umask(0077);
    $base = '/home1/maapn1f6/omtiffin-private';
    $private = $base.'/private';
    $revision = trim((string)@file_get_contents($base.'/current-release.txt'));
    $rollback = trim((string)@file_get_contents($base.'/previous-release.txt'));
    if (!preg_match('/^[a-f0-9]{40}$/D', $revision) || __DIR__ !== $base.'/releases/'.$revision.'/php'
        || realpath($private) !== $private) exit(1);
    $lockPath=$private.'/storage-telemetry.lock';
    if (is_link($lockPath) || !($lock=fopen($lockPath,'c')) || !flock($lock,LOCK_EX|LOCK_NB)) exit(1);
    $zone = trim((string)shell_exec('/bin/date +%z'));
    $cron = null;
    // BigRock's cPanel wrapper can read the account crontab from its jailed shell.
    if ($zone === '+0530' && is_executable('/usr/local/bin/crontab')) {
        exec('/usr/bin/timeout 10 /usr/local/bin/crontab -l 2>/dev/null', $entries, $exitCode);
        if ($exitCode === 0) $cron = implode("\n", $entries);
    }
    $quota = is_executable('/usr/local/cpanel/bin/uapi') ? shell_exec(
        '/usr/bin/timeout 10 /usr/local/cpanel/bin/uapi --output=json Quota get_quota_info 2>/dev/null') : null;
    $quota = is_string($quota) ? json_decode($quota, true) : null;
    $status = (new StorageTelemetry($private))->collect($revision, $rollback, is_string($cron) ? $cron : null,
        is_array($quota) ? $quota : null, time());
    $file = tempnam($private, '.storage-telemetry-');
    if ($file === false) exit(1);
    try {
        $json = json_encode($status, JSON_THROW_ON_ERROR).PHP_EOL;
        if (!chmod($file, 0600) || file_put_contents($file, $json) !== strlen($json)
            || !rename($file, $private.'/storage-telemetry.json')) throw new \RuntimeException();
    } finally {
        if (is_file($file)) unlink($file);
    }
}
