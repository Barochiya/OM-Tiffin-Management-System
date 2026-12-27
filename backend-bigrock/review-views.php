<?php
declare(strict_types=1);
namespace OMT;
require_once __DIR__.'/review-snapshot.php';

trait ReviewViews {
    private function freshness(): array {
        $snapshot=$this->snapshot;
        return ['updated'=>$snapshot['updated']??null,'cutoff'=>$snapshot['cutoff']??null,
            'state'=>!$snapshot?'unavailable':(ReviewSnapshot::day($snapshot['cutoff'])===ReviewSnapshot::day(time())?'current':'stale')];
    }

    public function reviews(bool $public,array $query=[]):array {
        $meal=$query['meal']??'';
        $rating=$query['rating']??'';
        $sort=$query['sort']??'latest';
        $page=filter_var($query['page']??1,FILTER_VALIDATE_INT);
        if (!in_array($meal,['',...ReviewSnapshot::MEALS],true) || !in_array($rating,['','1','2','3','4','5'],true)
            || !in_array($sort,['latest','highest'],true) || !$page || $page<1 || $page>10000) throw new HttpError(400,'Invalid review filter.');
        $rows=$verified=$products=[];
        $distribution=array_fill(1,5,0);
        $sum=$total=0;
        $source=$public?$this->store->publishedReviews($sort==='highest'):$this->store->all('websitereviews');
        foreach ($source as $row) {
            if ($public && ($row['status']??'')!=='Approved') continue;
            $product=$row['meal']??'';
            $stars=$row['rating']??null;
            if (($meal && $meal!==$product) || ($rating && $rating!==(string)$stars)) continue;
            $id=$row['customer']??'';
            $counts=$this->snapshot['counts'][$id]??[];
            $eligible=$counts && (!$product || isset($counts[$product]));
            if ($eligible) $verified[$id]=true;
            if ($product) $products[$product]=($products[$product]??0)+1;
            if (isset($distribution[$stars])) { $distribution[$stars]++; $sum+=$stars; }
            $total++;
            if ($public && ($total<=($page-1)*12 || $total>$page*12)) continue;
            $item=only($row,['customerName','rating','reviewText','createdAt','meal','reply']);
            $item['verified']=(bool)$eligible;
            if (!$public) $item+=['updatedAt'=>$row['updatedAt']??null,'status'=>$row['status'],'customer'=>$id,'counts'=>$counts,'history'=>$row['history']??[]];
            if ($eligible && (!$public || ($row['shareTotal']??false)===true)) $item['total']=array_sum($counts);
            $rows[]=$item;
        }
        $rated=array_sum($distribution);
        if (!$public) $rows=sorted($rows,['createdAt'=>-1,'_id'=>1]);
        return [200,['success'=>true,'data'=>$rows,'summary'=>['total'=>$total,'verified'=>count($verified),
            'average'=>$rated?round($sum/$rated,2):null,'distribution'=>$distribution,'products'=>$products,
            'pages'=>(int)ceil($total/12),'refresh'=>$this->freshness()]]];
    }

    public function ownReviews(string $id):array {
        $rows=$this->store->find('websitereviews',fn($row)=>($row['customer']??null)===$id);
        return success(['counts'=>$this->snapshot['counts'][$id]??[],'refresh'=>$this->freshness(),
            'reviews'=>array_map(fn($row)=>only($row,['meal','customerName','rating','reviewText','status','shareTotal','reply']),$rows)]);
    }

    public function customerReview(string $id,array $body):array {
        return $this->store->transaction(function() use ($id,$body) {
            $customer=$this->store->get('tiffins',$id);
            if (!$customer || $id==='') throw new HttpError(403,'Customer unavailable.');
            $reviewId=$body['reviewId']??null;
            $doc=$reviewId && is_string($reviewId)?$this->store->get('websitereviews',$reviewId):null;
            if ($reviewId!==null && (!$doc || ($doc['customer']??null)!==$id)) throw new HttpError(404,'Review unavailable.');
            if (!is_bool($body['shareTotal']??null)) throw new HttpError(400,'Choose count visibility.');
            if ($doc && count($body)===2) {
                $doc['shareTotal']=$body['shareTotal'];
                $this->store->put('websitereviews',$doc);
                return success(['saved'=>true]);
            }
            $meal=$doc['meal']??($doc?'':($body['meal']??''));
            if ($doc && $meal && empty($this->snapshot['counts'][$id][$meal])) throw new HttpError(403,'Meal eligibility unavailable. You can still update visibility.');
            if (!$doc) {
                if (!in_array($meal,ReviewSnapshot::MEALS,true) || empty($this->snapshot['counts'][$id][$meal])
                    || $this->freshness()['state']!=='current') throw new HttpError(403,'No current record for this meal.');
                if ($this->store->first('websitereviews',fn($row)=>($row['customer']??null)===$id && ($row['meal']??null)===$meal))
                    throw new HttpError(409,'You already reviewed this meal. Edit the existing review.');
            }
            $stars=$body['rating']??null;
            $text=$body['reviewText']??null;
            if (!is_int($stars) || $stars<1 || $stars>5 || !is_string($text) || trim($text)==='' || mb_strlen($text)>1000)
                throw new HttpError(400,'Choose 1 to 5 stars and write up to 1,000 characters.');
            $insert=!$doc;
            if ($insert) {
                $name=$body['customerName']??null;
                if (!is_string($name) || !trim($name) || mb_strlen($name)>100) throw new HttpError(400,'Enter a public name.');
                $doc=['customer'=>$id,'meal'=>$meal,'customerName'=>trim($name)];
            } else {
                $doc['history'][]=['at'=>gmdate('c'),'action'=>'customer edit','previous'=>only($doc,['rating','reviewText','status','reply'])];
                unset($doc['reply']);
            }
            $doc['rating']=$stars;
            $doc['reviewText']=trim($text);
            $doc['shareTotal']=$body['shareTotal'];
            $doc['status']='Pending';
            $this->store->put('websitereviews',$doc,$insert);
            return success(['saved'=>true]);
        });
    }

    public function moderate(string $id,array $body,string $admin):array {
        $version=$body['updatedAt']??null;
        unset($body['updatedAt']);
        if (!$body || array_diff(array_keys($body),['status','reply'])) throw new HttpError(400,'Only status and reply can be changed.');
        if (array_key_exists('reply',$body) && (!is_string($body['reply']) || mb_strlen($body['reply'])>600))
            throw new HttpError(400,'Reply must be at most 600 characters.');
        if (array_key_exists('status',$body) && !in_array($body['status'],['Approved','Pending','Rejected','Hidden'],true))
            throw new HttpError(400,'Invalid review status.');
        return $this->store->transaction(function() use ($id,$body,$admin,$version) {
            $doc=$this->store->get('websitereviews',$id)??throw new HttpError(404,'Review not found.');
            if ($version!==null && $version!==($doc['updatedAt']??null)) throw new HttpError(409,'Review changed. Refresh before moderating.');
            $next=array_replace($doc,$body);
            if ($next!==$doc) {
                $next['history'][]=['at'=>gmdate('c'),'admin'=>$admin,'previous'=>only($doc,['status','reply']),'change'=>$body];
                $this->store->put('websitereviews',$next);
                if (($body['status']??'')==='Approved' && isset($doc['invitation'])) {
                    require_once __DIR__.'/review-invitations.php';
                    (new ReviewInvitations($this->store,[]))->thankYou($next);
                }
            }
            return success(['saved'=>true]);
        });
    }
}
