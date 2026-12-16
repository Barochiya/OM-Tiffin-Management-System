<?php
declare(strict_types=1);
namespace OMT;

final class AnnouncementParts {
    public static function length(string $text):int {
        return strlen(preg_replace('/[\x80-\xbf]/','',$text));
    }
    public static function parameter(string $value):string {
        return trim(preg_replace('/[\r\n\t]+| {5,}/u',' ',$value));
    }
    public static function split(string $text,int $limit):array {
        if ($limit<1) throw new HttpError(422,'No room in the approved template for this audience.');
        if (self::length($text)<=$limit) return [self::parameter($text)];
        $parts=[];
        $start=$offset=0;
        $bytes=strlen($text);
        while ($offset<$bytes) {
            $size=0;
            $cuts=[];
            while ($offset<$bytes && preg_match('/\G\X/u',$text,$m,0,$offset)) {
                $size+=self::length($m[0]);
                if ($size>$limit) break;
                $offset+=strlen($m[0]);
                if (preg_match('/\s/u',$m[0])) {
                    $cuts[2]=$offset;
                    if (strpbrk($m[0],"\r\n")!==false) $cuts[0]=$offset;
                    elseif (preg_match('/[.!?।॥]$/u',$last??'')) $cuts[1]=$offset;
                }
                $last=$m[0];
            }
            if ($offset===$start) throw new HttpError(422,'One text cluster exceeds the WhatsApp template limit.');
            if ($offset<$bytes) $offset=($cuts[0]??0)>=$start+($offset-$start)/2?$cuts[0]:(($cuts[1]??0)>=$start+($offset-$start)/2?$cuts[1]:($cuts[2]??$offset));
            $part=self::parameter(substr($text,$start,$offset-$start));
            if ($part!=='') $parts[]=$part;
            $start=$offset;
        }
        if (!$parts) throw new HttpError(422,'Enter a message.');
        return $parts;
    }
    public static function consolidate(array $records):array {
        $result=[];
        foreach ($records as $row) {
            if (($row['partCount']??1)===1) {
                $result[$row['_id']]=$row;
                continue;
            }
            $key=$row['announcementBatch'].':'.$row['customer'];
            $groups[$key][$row['partNumber']]=$row;
        }
        foreach ($groups??[] as $key=>$group) {
            ksort($group);
            $row=reset($group);
            $states=array_column($group,'status');
            foreach (['failed','unknown','pending','accepted','sent','delivered','read'] as $state) {
                if (in_array($state,$states,true)) { $row['status']=$state; break; }
            }
            if (count($group)!==$row['partCount']) $row['status']='pending';
            $row['parts']=array_values(array_map(fn($r)=>array_intersect_key($r,array_flip(['partNumber','status','failureReason','whatsappMessageId','partText'])),$group));
            $row['failureReason']=implode(' ',array_unique(array_filter(array_column($group,'failureReason'))));
            $result[$key]=$row;
        }
        return array_values($result);
    }
    public static function plan(array $template,array $definition,array $groups,string $text,bool $free):array {
        $components=$definition['components']??[];
        $body='';
        foreach ($components as $component) {
            if ($component['type']==='BODY') $body=$component['text']??'';
            elseif (!in_array($component['type'],['FOOTER','HEADER'],true)
                || ($component['format']??'TEXT')!=='TEXT'||str_contains($component['text']??'','{{')) $body=null;
            if ($body===null) break;
        }
        $params=$template['components'][0]['parameters'];
        preg_match_all('/\{\{(\d+)\}\}/',$body??'',$matches);
        if (($definition['status']??'')!=='APPROVED'||($definition['name']??'')!==$template['templateName']
            ||($definition['language']??'')!=='en_GB'||array_map('intval',$matches[1])!==range(1,count($params))) {
            throw new HttpError(503,'Approved WhatsApp template unavailable or changed. No messages sent.');
        }
        if ($free && count($params)!==2) throw new HttpError(503,'Announcement template variables changed.');
        $limit=count($components)===1?32768:1024;
        $room=$limit-self::length(preg_replace('/\{\{\d+\}\}/','',$body));
        $longest=0;
        foreach ($groups as $group) $longest=max($longest,self::length(self::parameter(reset($group)['customerName']??'Customer')));
        $room-=$longest;
        if ($free) return self::split($text,$room);
        foreach (array_slice($params,1) as $param) $room-=self::length($param['text']);
        if ($room<0) throw new HttpError(422,'This structured WhatsApp template cannot be split. Use Service Update for a longer service notice.');
        return [$text];
    }
}
