<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Ordered, literal display-name changes. Originals remain the catalog identity. */
final class NameRules {
    public const KINDS=['live','movie','series','episode'];
    public static function normalize(mixed $rules): array {
        if(!is_array($rules)||!array_is_list($rules)||count($rules)>25)throw new \RuntimeException('MIRROR_NAME_RULES');
        $out=[];
        foreach($rules as $rule){
            if(!is_array($rule)||count($rule)!==3||!is_string($rule['find']??null)||!is_string($rule['replace']??null)||!in_array($rule['scope']??null,['all',...self::KINDS],true))throw new \RuntimeException('MIRROR_NAME_RULES');
            foreach(['find','replace'] as $field)if(!preg_match('//u',$rule[$field])||preg_match('/[\x00-\x1f\x7f]/',$rule[$field])||mb_strlen($rule[$field],'UTF-8')>128)throw new \RuntimeException('MIRROR_NAME_RULES');
            if($rule['find']==='')throw new \RuntimeException('MIRROR_NAME_RULES');
            $out[]=['find'=>$rule['find'],'replace'=>$rule['replace'],'scope'=>$rule['scope']];
        }return $out;
    }
    public static function apply(string $name,string $kind,array $rules): string {
        $rules=self::normalize($rules);
        if(!in_array($kind,self::KINDS,true)||!$rules)return $name;
        $original=$name;
        foreach($rules as $rule){
            if($rule['scope']!=='all'&&$rule['scope']!==$kind)continue;
            // Quote every metacharacter and use a callback: neither the search
            // nor $/backslashes in a replacement can become an expression.
            $pattern='~'.preg_quote($rule['find'],'~').'~iu';
            $count=preg_match_all($pattern,$name);
            if($count===false)throw new \RuntimeException('MIRROR_NAME_RULES');
            if(!$count)continue;
            $size=mb_strlen($name,'UTF-8')+$count*(mb_strlen($rule['replace'],'UTF-8')-mb_strlen($rule['find'],'UTF-8'));
            if($size>8192)throw new \RuntimeException('MIRROR_NAME_RESULT_TOO_LONG');
            $result=preg_replace_callback($pattern,static fn()=> $rule['replace'],$name);
            if(!is_string($result))throw new \RuntimeException('MIRROR_NAME_RULES');$name=$result;
        }
        if($name!==$original&&!preg_match('/[^\p{Z}\s]/u',$name))throw new \RuntimeException('MIRROR_NAME_RESULT_EMPTY');
        if(mb_strlen($name,'UTF-8')>255)throw new \RuntimeException('MIRROR_NAME_RESULT_TOO_LONG');
        return $name;
    }
    public static function preview(array $input): array {
        $rules=self::normalize($input['rules']??[]);$items=$input['items']??null;
        if(!is_array($items)||!array_is_list($items)||count($items)>20)throw new \RuntimeException('MIRROR_NAME_PREVIEW');$out=[];
        foreach($items as $item){if(!is_array($item)||count($item)!==2||!in_array($item['kind']??null,self::KINDS,true)||!is_string($item['name']??null))throw new \RuntimeException('MIRROR_NAME_PREVIEW');
            try{$name=Normalizer::text($item['name']);}catch(\Throwable){throw new \RuntimeException('MIRROR_NAME_PREVIEW');}
            $out[]=['kind'=>$item['kind'],'original'=>$name,'name'=>self::apply($name,$item['kind'],$rules)];
        }return ['items'=>$out];
    }
}
