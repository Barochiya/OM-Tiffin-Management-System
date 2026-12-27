<?php
declare(strict_types=1);
namespace OMT;

final class ReviewSnapshot {
    const MEALS = ['breakfast','lunch','dinner'];
    const FILE = '/home1/maapn1f6/omtiffin-private/private/review-counts.json';
    const LIMIT = 4194304;

    public static function day(int $time): string {
        return (new \DateTimeImmutable('@'.$time))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
    }

    // Mirror Expenses::addTiffinActivity. Input is ordered oldest first, including ties.
    public static function aggregate(iterable $entries, string $day): array {
        $totals = $seen = [];
        $zone = new \DateTimeZone('Asia/Kolkata');
        $n = 0;
        foreach ($entries as $entry) {
            if (++$n > 250000) throw new \RuntimeException('Capacity review required');
            if (in_array(strtolower($entry['status']??''), ['cancelled','canceled','skipped','invalid','reversed','void','deleted','test'],true)
                || !empty($entry['isTest']) || !empty($entry['deletedAt']) || !empty($entry['reversedAt'])) continue;
            $id = $entry['customer']??'';
            $date = substr($entry['date']??'',0,10);
            if (!preg_match('/^[a-f0-9]{24}$/iD',$id) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$date,$m)
                || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) throw new \RuntimeException('Invalid entry');
            $date = (new \DateTimeImmutable($entry['date'],$zone))->setTimezone($zone)->format('Y-m-d');
            if ($date > $day || isset($seen[$id][$date])) continue;
            $seen[$id][$date] = true;
            foreach (self::MEALS as $meal) {
                $qty = $entry[$meal.'Qty']??0;
                if (!is_numeric($qty) || !is_finite((float)$qty) || $qty < 0) throw new \RuntimeException('Invalid quantity');
                if ($qty > 0) $totals[$id][$meal] = ($totals[$id][$meal]??0) + $qty;
            }
        }
        if (!$n) throw new \RuntimeException('Empty source');
        return $totals;
    }

    public static function calculate(\PDO $pdo):array {
        $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        return (new Store($pdo))->readSnapshot(static function() use ($pdo) {
            $fields = ['customer','date','status','breakfastQty','lunchQty','dinnerQty','isTest','deletedAt','reversedAt'];
            $columns = implode(',',array_map(fn($key)=>"'$key',JSON_EXTRACT(document,'$.$key')",$fields));
            $cutoff = time();
            $query = $pdo->query("SELECT JSON_OBJECT($columns) FROM omt_documents WHERE collection_name='dailyentries'
                ORDER BY JSON_UNQUOTE(JSON_EXTRACT(document,'$.createdAt')),id LIMIT 250001");
            $rows = (static function() use ($query){
                while (($row=$query->fetchColumn())!==false) yield json_decode($row,true,12,JSON_THROW_ON_ERROR);
            })();
            try { return [$cutoff,ReviewSnapshot::aggregate($rows,ReviewSnapshot::day($cutoff))]; }
            finally { $query->closeCursor(); }
        });
    }

    private static function decode(string $json): array {
        $data = json_decode($json,true,10,JSON_THROW_ON_ERROR);
        if (($data['version']??null)!==1 || !is_int($data['cutoff']??null) || !is_int($data['updated']??null)
            || $data['updated'] < $data['cutoff'] || !is_array($data['counts']??null)) throw new \RuntimeException();
        foreach ($data['counts'] as $id=>$products) {
            if (!preg_match('/^[a-f0-9]{24}$/iD',$id) || !is_array($products) || !$products) throw new \RuntimeException();
            foreach ($products as $meal=>$qty) {
                if (!in_array($meal,self::MEALS,true) || !is_numeric($qty) || !is_finite((float)$qty) || $qty<=0) throw new \RuntimeException();
            }
        }
        return $data;
    }

    public static function read(string $file=self::FILE): ?array {
        try {
            $json = @file_get_contents($file,false,null,0,self::LIMIT+1);
            return $json && strlen($json)<=self::LIMIT ? self::decode($json) : null;
        } catch (\Throwable) { return null; }
    }

    public static function publish(string $file, callable $source, int $now): string {
        $lock = fopen($file.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('Busy');
        try {
            $previous = self::read($file);
            if ($previous && self::day($previous['cutoff']) >= self::day($now)) return 'already published';
            [$cutoff,$counts] = $source();
            if (self::day($cutoff)!==self::day($now) || !$counts) throw new \RuntimeException('Check source');
            $json = json_encode(['version'=>1,'cutoff'=>$cutoff,'updated'=>time(),'counts'=>$counts],JSON_THROW_ON_ERROR);
            if (strlen($json)>self::LIMIT) throw new \RuntimeException('Capacity review required');
            self::decode($json);
            $temp = tempnam(dirname($file),'.reviews-');
            if (!$temp || dirname($temp)!==dirname($file) || !chmod($temp,0600)
                || file_put_contents($temp,$json)!==strlen($json) || file_get_contents($temp)!==$json
                || !rename($temp,$file)) throw new \RuntimeException('Publication failed');
            return 'published';
        } finally {
            if (!empty($temp) && is_file($temp)) unlink($temp);
            fclose($lock);
        }
    }
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    umask(0077);
    ini_set('display_errors','0');
    $start = microtime(true);
    try {
        $base = dirname(ReviewSnapshot::FILE,2);
        $release = trim((string)file_get_contents($base.'/current-release.txt'));
        if (!preg_match('/^[a-f0-9]{40}$/D',$release) || __DIR__!==$base.'/releases/'.$release.'/php') throw new \RuntimeException();
        putenv('OMTIFFIN_CONFIG='.dirname(ReviewSnapshot::FILE).'/config.local.json');
        require_once __DIR__.'/config.php';
        require_once __DIR__.'/store.php';
        $result = ReviewSnapshot::publish(ReviewSnapshot::FILE,static function(){
            $pdo = db();
            return ReviewSnapshot::calculate($pdo);
        },time());
    } catch (\Throwable) { $result='failed'; }
    printf("%s review snapshot %s %d ms\n",gmdate('c'),$result,(microtime(true)-$start)*1000);
    exit($result==='failed'?1:0);
}
