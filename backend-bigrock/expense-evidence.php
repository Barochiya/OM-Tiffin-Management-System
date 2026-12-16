<?php
declare(strict_types=1);
namespace OMT;

trait ExpenseEvidence {
    public function budget(array $body,string $actor):array {
        $month=$this->expenseText($body,'month',7);
        dayKey($month.'-01');
        $category=$this->expenseText($body,'category',100);
        $amount=$this->expenseText($body,'amount',10);
        if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$amount)) throw new HttpError(400,'Choose a non-negative monthly budget.');
        $id=substr(hash('sha256',$month.'|'.$category),0,24);
        return $this->store->transaction(function()use($category,$month,$amount,$id,$actor,$body){
            $categories=array_column((new ExpenseCategories($this->store))->catalog()['items'],null,'id');
            $item=$categories[$category]??null;
            if (!$item||$item['parent']!==null||!$item['active']) throw new HttpError(400,'Choose an active category.');
            $old=$this->store->get('expensebudgets',$id);
            if (($body['revision']??null)!==($old['revision']??0)) throw new HttpError(409,'Refresh the current budget.');
            $this->store->prepareCollections(['expensebudgets','expensebudgetversions']);
            $row=['_id'=>$id,'category'=>$category,'month'=>$month,'name'=>$item['name'],'amountPaise'=>Wallet::paise($amount),
                'actor'=>$actor,'revision'=>($old['revision']??0)+1];
            $this->store->put('expensebudgetversions',['budget'=>$row],true);
            return success($this->store->put('expensebudgets',$row,!$old));
        });
    }

    public function supplierPayment(string $id,array $body,string $actor):array {
        $key=$this->requestKey($body);
        return $this->store->transaction(function()use($body,$id,$actor,$key){
            $row=$this->store->get('businessexpenses',$id)??throw new HttpError(404,'Expense unavailable.');
            $hash=hash('sha256',serialize([$body,$actor]));
            if (isset($row['supplierRequests'][$key])) {
                if ($row['supplierRequests'][$key]!==$hash) throw new HttpError(409,'Payment request reused.');
                return success(['revision'=>$row['revision']]);
            }
            if (($row['status']??null)!=='active'||empty($row['supplier'])||($row['paymentStatus']??null)!=='unpaid'
                ||!empty($row['provisional'])||($body['revision']??null)!==$row['revision']) throw new HttpError(409,'Refresh the unpaid supplier bill.');
            $payments=$row['supplierPayments']??[];
            if (isset($body['reverse'])) {
                $reason=$this->expenseText($body,'reason',500);
                $index=array_search($body['reverse'],array_column($payments,'id'),true);
                if ($index===false||isset($payments[$index]['reversedAt'])||strlen($reason)<5) throw new HttpError(400,'Provide an active payment and correction reason.');
                $payments[$index]+=['reversedAt'=>gmdate(DATE_ATOM),'reversedBy'=>$actor,'reason'=>$reason];
            } else {
                $date=dayKey($this->expenseText($body,'date',10));
                $amount=$this->expenseText($body,'amount',10);
                $method=$body['method']??'';
                $ref=$this->expenseText($body,'reference',100);
                if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$amount)||Wallet::paise($amount)<=0||$ref===''
                    ||!in_array($method,['Cash','Bank','UPI'],true)||$date<$row['date']
                    ||$date>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d'))
                    throw new HttpError(400,'Enter actual payment date, positive amount, method and reference.');
                foreach ($payments as $p) if (!isset($p['reversedAt'])&&$p['reference']===$ref) throw new HttpError(409,'Reference already recorded.');
                $payments[]=['id'=>bin2hex(random_bytes(12)),'amountPaise'=>Wallet::paise($amount),'date'=>$date,
                    'method'=>$method,'reference'=>$ref,'actor'=>$actor,'recordedAt'=>gmdate(DATE_ATOM)];
            }
            if (self::supplierPaid($payments)>$row['amountPaise']) throw new HttpError(409,'Payment exceeds outstanding amount.');
            $row['supplierPayments']=$payments;
            $row['supplierRequests'][$key]=$hash;
            $row['revision']++;
            $this->store->put('businessexpenses',$row);
            return success(['revision'=>$row['revision']]);
        });
    }
    private static function supplierPaid(array $payments):int {
        return array_sum(array_column(array_filter($payments,fn($p)=>!isset($p['reversedAt'])),'amountPaise'));
    }

    private function evidence(array &$data,array $days,array $query):void {
        $data['budgets']=[];
        $from=array_key_first($days);
        $month=substr($from,0,7);
        $whole=$from===$month.'-01'&&array_key_last($days)===(new \DateTimeImmutable($from))->format('Y-m-t');
        foreach (['category','subcategory','status','source','paymentMethod'] as $key)
            if (!in_array($query[$key]??'',['','all'],true)) $whole=false;
        if (!$whole) return;
        $spend=$estimates=[];
        foreach ($data['expenses'] as $row) {
            $id=$row['category'];
            $spend[$id]=($spend[$id]??0)+$row['amountPaise'];
            if (!empty($row['provisional'])) $estimates[$id]=($estimates[$id]??0)+$row['amountPaise'];
        }
        $total=array_sum($spend);
        $plans=array_column($this->store->all('expensebudgets'),null,'_id');
        foreach ($data['expenseCatalog']['items'] as $item) {
            if ($item['parent']!==null) continue;
            $id=$item['id'];
            $plan=$plans[substr(hash('sha256',$month.'|'.$id),0,24)]??null;
            $actual=$spend[$id]??0;
            if (!$item['active']&&!$plan&&!$actual) continue;
            $target=$plan['amountPaise']??null;
            $data['budgets'][]=['category'=>$id,'name'=>$item['name'],'month'=>$month,'revision'=>$plan['revision']??0,
                'actualPaise'=>$actual,'estimatePaise'=>$estimates[$id]??0,'budgetPaise'=>$target,'active'=>$item['active'],
                'share'=>$total?round(100*$actual/$total,2):null,'remainingPaise'=>$target===null?null:$target-$actual,
                'utilization'=>$target?round(100*$actual/$target,2):null];
        }
    }

    private function gatewayCosts(array &$data,array &$days,array $query):void {
        $data['gatewayCosts']=[];
        if ($this->merchant==='') return;
        $settled=[];
        foreach ($this->store->all('razorpaysettlemententries') as $entry) {
            if (($entry['account']??null)===$this->merchant&&($entry['environment']??null)==='live'&&($entry['kind']??null)==='payment'
                &&empty($entry['requiresReview'])) $settled[$entry['paymentId']][]=$entry;
        }
        $billPayments=[];
        foreach ($this->store->all('payments') as $paymentRow) {
            if (($paymentRow['status']??null)==='Success'&&($paymentRow['gateway']??null)==='Razorpay')
                $billPayments[$paymentRow['gatewayPaymentId']??''][]=$paymentRow;
        }
        foreach ($this->store->all('razorpayonlinepayments') as $p) {
            $payment=$p['paymentId']??'';
            if (($p['environment']??null)!=='live'||($p['account']??null)!==$this->merchant||empty($p['captured'])
                ||($p['allocation']??null)!=='allocated'||($p['currency']??null)!=='INR'||!is_int($p['createdAtProvider']??null)
                ||!in_array($p['purpose']??null,['wallet','bill'],true)||!preg_match('/^pay_[A-Za-z0-9]+$/D',$payment)
                ||$p['_id']!==substr(hash('sha256','omt-online|'.$this->merchant.'|live|'.$payment),0,24)) continue;
            $source=$this->store->get($p['purpose']==='wallet'?'wallettopups':'razorpaybilllinks',$p['reference']);
            if (!$source||($source['customer']??null)!==$p['customer']||!$this->store->get('tiffins',$p['customer'])) continue;
            if ($p['purpose']==='wallet') {
                if (($source['gatewayAccountId']??null)!==$this->merchant || ($source['gatewayEnvironment']??null)!=='live'
                    || ($source['gatewayPaymentId']??null)!==$payment || ($source['gatewayStatus']??null)!=='captured'
                    || ($source['gateway']??null)!=='razorpay' || ($source['status']??null)!=='approved'
                    || ($source['amountPaise']??null)!==$p['amountPaise']) continue;
            } else {
                if (count($billPayments[$payment]??[])!==1) continue;
                $original=$billPayments[$payment][0];
                if (($source['account']??null)!==$this->merchant || ($source['environment']??null)!=='live'
                    || ($original['gatewayLinkId']??null)!==($source['linkId']??'') || $original['customer']!==$p['customer']
                    || $original['bill']!==$source['bill'] || Wallet::paise($original['amount'])!==$p['amountPaise']) continue;
            }
            $day=$this->receiptDay('@'.$p['createdAtProvider']);
            $row=['_id'=>'gateway-'.$p['_id'],'category'=>'gateway','categoryName'=>'Razorpay fees','subcategory'=>'gateway/fees',
                'subcategoryName'=>'Gross fee including tax','date'=>$day,'recognizedOn'=>$day,'title'=>$payment,'source'=>'gateway','status'=>'active'];
            if (!isset($days[$day])||!$this->expenseMatches($row,$query)) continue;
            $fee=$p['feePaise']??null;
            if (!is_int($fee)||$fee<0||$fee>$p['amountPaise']) $fee=null;
            $tax=$p['taxPaise']??null;
            if (!is_int($tax)||$tax<0||$tax>$fee||$fee===null) $tax=null;
            $settlement=count($settled[$payment]??[])===1?$settled[$payment][0]:null;
            $data['gatewayCosts'][]=['date'=>$day,'payment'=>$payment,'grossPaise'=>$p['amountPaise'],'feePaise'=>$fee,
                'basePaise'=>$tax===null?null:$fee-$tax,'gstPaise'=>$tax,'settlement'=>$settlement['settlementId']??null,
                'utr'=>$settlement['utr']??null,'netPaise'=>$settlement?$settlement['creditPaise']-$settlement['debitPaise']:null];
            if ($fee===null) continue;
            $row['amountPaise']=$fee;
            $days[$day]['expensePaise']+=$fee;
            $data['expenses'][]=$row;
            $data['expenseEntries'][]=$row;
        }
    }
}
