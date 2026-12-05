<?php
declare(strict_types=1);
namespace OMT;

final class HistoricalExpenseClassification {
    private static function fingerprint(array $row): string {
        return hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }
    private static function protectedFingerprint(array $row): string {
        unset($row['category'],$row['subcategory']);
        ksort($row);
        return self::fingerprint($row);
    }
    private const TERMS = [
        'groceries/oil'=>['oil','cooking oil','તેલ','तेल'],
        'groceries/atta'=>['atta','wheat flour','લોટ','आटा'],
        'groceries/rice'=>['rice','ચોખા','चावल'],
        'groceries/general-grocery'=>['grocery','groceries','general grocery','kirana','કરિયાણું','किराना'],
        'dairy/milk'=>['milk','દૂધ','दूध'],
        'vegetables/general-vegetables-all-vegetables'=>['vegetables','general vegetables','sabji','sabzi','શાકભાજી','सब्जी','सब्ज़ी'],
        'vegetables/potato'=>['potato','potatoes','બટાકા','आलू'],
        'vegetables/onion'=>['onion','onions','ડુંગળી','प्याज'],
        'vegetables/tomato'=>['tomato','tomatoes','ટામેટા','टमाटर'],
        'gas/gas-cylinder'=>['gas cylinder','lpg cylinder','ગેસ સિલિન્ડર','गैस सिलेंडर'],
        'gas/gas-bill'=>['gas bill','ગેસ બિલ','गैस बिल'],
        'electricity/electricity-bill'=>['electricity bill','light bill','વીજળી બિલ','લાઈટ બિલ','बिजली बिल'],
        'rent/kitchen-rent'=>['kitchen rent','રસોડાનું ભાડું','रसोई का किराया'],
        'rent/storage-rent'=>['storage rent'],
    ];
    private const COMPATIBLE = [
        'groceries'=>['groceries','vegetables','dairy'],
        'food & groceries'=>['groceries','vegetables','dairy'],
        'utilities'=>['electricity','gas','water'],
        'rent'=>['rent'],
        'other'=>null,
        'other expenses'=>null,
        ''=>null,
    ];

    public static function classify(array $row): ?array {
        if (isset($row['subcategory'])) return null;
        $original=strtolower(trim((string)($row['category']??'')));
        $candidates=[];$explicitGeneric=false;
        foreach (['category','title','description','note','notes'] as $field) {
            $value=$row[$field]??'';
            if (!is_string($value)) continue;
            $value=mb_strtolower(trim(preg_replace('/\s+/u',' ',$value)??''),'UTF-8');
            foreach (self::TERMS as $id=>$terms) if (in_array($value,$terms,true)) {
                $candidates[$id]=true;
                if ($field!=='category'&&$id==='groceries/general-grocery') $explicitGeneric=true;
            }
        }
        // An old grocery category also covered vegetables and dairy.
        if (count($candidates)===2&&isset($candidates['groceries/general-grocery'])&&!$explicitGeneric) {
            unset($candidates['groceries/general-grocery']);
        }
        if (count($candidates)!==1) return null;
        $subcategory=array_key_first($candidates);
        [$category]=explode('/',$subcategory,2);
        if (!array_key_exists($original,self::COMPATIBLE)&&!in_array($original,self::TERMS[$subcategory],true)) return null;
        $allowed=self::COMPATIBLE[$original]??null;
        if ($allowed!==null&&!in_array($category,$allowed,true)) return null;
        return compact('category','subcategory');
    }

    public static function preview(Store $store): array {
        return $store->readSnapshot(function () use ($store) {
            $proposed=[];$activeTotalPaise=0;$inspected=0;$uncertain=0;$alreadyStructured=0;
            $items=array_column((new ExpenseCategories($store))->catalog()['items'],null,'id');
            foreach ($store->all('businessexpenses') as $row) {
                $inspected++;
                if (($row['status']??'active')==='active') $activeTotalPaise+=(int)$row['amountPaise'];
                if (isset($row['subcategory'])) {
                    $alreadyStructured++;
                    continue;
                }
                $after=self::classify($row);
                if (!$after||!isset($items[$after['subcategory']])) {
                    $uncertain++;
                    continue;
                }
                $proposed[]=['id'=>$row['_id'],'before'=>array_intersect_key($row,array_flip(['category','subcategory'])),'after'=>$after,'fingerprint'=>self::fingerprint($row),'rollbackFingerprint'=>self::protectedFingerprint($row)];
            }
            return ['inspected'=>$inspected,'activeTotalPaise'=>$activeTotalPaise,'alreadyStructured'=>$alreadyStructured,'uncertain'=>$uncertain,'proposed'=>$proposed];
        });
    }

    public static function change(Store $store,\PDO $pdo,array $plan,bool $rollback): array {
        return $store->transaction(function () use ($store,$pdo,$plan,$rollback) {
            $protectedSql="JSON_REMOVE(document,'$.category','$.subcategory')";
            $read=$pdo->prepare("SELECT document, $protectedSql AS protected, revision, updated_at FROM omt_documents WHERE collection_name='businessexpenses' AND id=? FOR UPDATE");
            $set=$pdo->prepare("UPDATE omt_documents SET document=JSON_SET(document,'$.category',?,'$.subcategory',?) WHERE collection_name='businessexpenses' AND id=?");
            $restore=$pdo->prepare("UPDATE omt_documents SET document=JSON_MERGE_PRESERVE($protectedSql, ?) WHERE collection_name='businessexpenses' AND id=?");
            $items=array_column((new ExpenseCategories($store))->catalog()['items'],null,'id');
            $changed=0;$unchanged=0;
            $totals=$pdo->query("SELECT COUNT(*) AS entries, COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(document,'$.amountPaise')) AS SIGNED)),0) AS paise FROM omt_documents WHERE collection_name='businessexpenses'");
            $start=$totals->fetch(\PDO::FETCH_ASSOC);
            foreach ($plan['proposed'] as $entry) {
                $id=$entry['id'];
                $before=$entry['before'];
                $after=$entry['after'];
                if (($items[$after['subcategory']]['parent']??null)!==$after['category']) throw new \RuntimeException('Classification target does not exist');
                $read->execute([$id]);
                $original=$read->fetch(\PDO::FETCH_ASSOC);
                if (!$original) throw new \RuntimeException('A planned expense no longer exists');
                $row=json_decode($original['document'],true,512,JSON_THROW_ON_ERROR);
                $classification=array_intersect_key($row,array_flip(['category','subcategory']));
                $desired=$rollback?$before:$after;
                if ($classification==$desired) {
                    $unchanged++;
                    continue;
                }
                if ($rollback) {
                    if ($classification!=$after||self::protectedFingerprint($row)!==$entry['rollbackFingerprint']) {
                        throw new \RuntimeException('Classification or protected expense data changed after the operation');
                    }
                    $restore->execute([json_encode((object)$before,JSON_THROW_ON_ERROR),$id]);
                } else {
                    if ($classification!=$before||self::fingerprint($row)!==$entry['fingerprint']||self::classify($row)!==$after) {
                        throw new \RuntimeException('Expense changed after the read-only preview');
                    }
                    $set->execute([$after['category'],$after['subcategory'],$id]);
                }
                $read->execute([$id]);
                $result=$read->fetch(\PDO::FETCH_ASSOC);
                $updated=json_decode($result['document'],true,512,JSON_THROW_ON_ERROR);
                unset($original['document'],$result['document']);
                if ($original!==$result||array_intersect_key($updated,array_flip(['category','subcategory']))!=$desired) {
                    throw new \RuntimeException('Unexpected change to protected expense data or metadata');
                }
                $changed++;
            }
            $totals->execute();
            if ($start!==$totals->fetch(\PDO::FETCH_ASSOC)) throw new \RuntimeException('Expense count or total changed during classification');
            return ['changed'=>$changed,'unchanged'=>$unchanged]+$start;
        });
    }
}
