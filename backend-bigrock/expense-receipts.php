<?php
declare(strict_types=1);
namespace OMT;

final class ExpenseReceipts {
    public function __construct(private Store $store) {}

    private static function verify(string $encoded):array {
        $bytes=base64_decode($encoded,true);
        if (!$bytes || strlen($bytes)>2097152 || base64_encode($bytes)!==$encoded || stripos($bytes,'<?php')!==false)
            throw new HttpError(400,'Choose a valid receipt up to 2 MiB.');
        if (!class_exists(\finfo::class)) throw new HttpError(503,'Receipt validation unavailable.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime==='application/pdf') {
            if (!str_starts_with($bytes,'%PDF-') || !str_ends_with(rtrim($bytes),'%%EOF') ||
                !str_contains($bytes,'startxref') || preg_match('~/(?:JS|JavaScript|OpenAction|AA|Launch|EmbeddedFile|RichMedia|XFA|Encrypt)\b~i',$bytes))
                throw new HttpError(400,'Use a plain, unencrypted receipt PDF.');
            $extension='pdf';
        } else {
            $size=@getimagesizefromstring($bytes);
            if (!$size||!in_array($mime,['image/jpeg','image/png'],true)||$size['mime']!==$mime||$size[0]*$size[1]>24000000
                ||($mime==='image/jpeg'&&!str_ends_with($bytes,"\xff\xd9"))
                ||($mime==='image/png'&&!str_ends_with($bytes,"IEND\xae\x42\x60\x82")))
                throw new HttpError(400,'Choose a JPEG, PNG or PDF receipt.');
            $extension=$mime==='image/png'?'png':'jpg';
        }
        return ['sha256'=>hash('sha256',$bytes),'mime'=>$mime,'extension'=>$extension,'size'=>strlen($bytes)];
    }

    public function attach(string $expense,array $body,string $actor):array {
        if (!is_string($body['content']??null)) throw new HttpError(400,'Missing attachment.');
        $meta=self::verify($body['content']);
        return $this->store->transaction(function()use($expense,$meta,$body,$actor){
            $row=$this->store->get('businessexpenses',$expense)??throw new HttpError(404,'Expense unavailable.');
            $versions=$row['receipts']??[];
            if (($row['status']??null)!=='active'||!isset($row['revision'])||$row['revision']!==($body['revision']??null))
                throw new HttpError(409,'Refresh the active expense before attaching.');
            if ($versions&&end($versions)['sha256']===$meta['sha256']) return success(end($versions));
            $id=bin2hex(random_bytes(12));
            $record=$meta+['id'=>$id,'version'=>count($versions)+1,'at'=>gmdate(DATE_ATOM),'actor'=>$actor];
            $this->store->prepareCollections(['expensereceipts']);
            $this->store->put('expensereceipts',['_id'=>$id,'expense'=>$expense,'content'=>$body['content']]+$record,true);
            $row['receipts'][]=$record;
            $row['revision']++;
            $row['history'][]=['action'=>'receipt attached','at'=>$record['at'],'actor'=>$actor,'version'=>$record['version']];
            $this->store->put('businessexpenses',$row);
            return success($record);
        });
    }

    public function read(string $expense,string $id):array {
        $row=$this->store->get('businessexpenses',$expense);
        $meta=array_column($row['receipts']??[],null,'id')[$id]??null;
        if (!$meta) throw new HttpError(404,'Receipt unavailable.');
        $file=$this->store->get('expensereceipts',$id);
        if (($file['expense']??null)!==$expense||self::verify($file['content'])['sha256']!==$meta['sha256'])
            throw new HttpError(409,'Receipt failed verification.');
        return success(only($file,['content','mime','extension','version']));
    }
}
