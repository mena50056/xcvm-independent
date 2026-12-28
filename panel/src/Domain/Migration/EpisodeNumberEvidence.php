<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Pure explicit-number evidence only. Callers own policies, collisions and persistence. */
final class EpisodeNumberEvidence {
    private const PAIR='~(*UCP)(?<![A-Za-z0-9])S[ ._-]*(\d{1,3})[ ._-]*E[ ._-]*(\d{1,6})(?!\d)~iu';
    private const LABEL='~(*UCP)(?<![A-Za-z])(?:episode|ep\.?|الحلقة|الحلقه|حلقة|حلقه)\s*[:#._-]?\s*(\d{1,6})(?!\d)~iu';
    private const SEASON='~(*UCP)(?<![A-Za-z])(?:season|الموسم)\s*[:#._-]?\s*(\d{1,6})(?!\d)~iu';
    private const COMPOUND='~(*UCP)^\s*(?:[-+/&]\s*E?\s*|E\s*)(\d{1,6})(?![0-9pPiI])~iu';
    private const FRACTION='~(*UCP)^(?:[.,٫]\d{1,6}(?![\dpPiI])|[¼½¾⅐⅑⅒⅓⅔⅕⅖⅗⅘⅙⅚⅛⅜⅝⅞])~iu';
    private const RANGE_WORDS='~(*UCP)^\s*(?:to|through|thru|until|till|up\s+to|and|إلى|الى|الي|حتى|لغاية|لحد|و)\s*(?:(?:episode|ep\.?|الحلقة|الحلقه|حلقة|حلقه|E)\s*[:#._-]?\s*)?\d{1,6}(?![\dpPiI])~iu';
    private const EP_PATHS=['episode_num','episode','episode_number','episodeNumber','episode_no','episodeNo','info.episode_num','info.episode','info.episode_number','info.episode_no','episode.number','episode.episode_number','episode_info.episode_number','metadata.episode_number'];
    private const SEASON_PATHS=['season_num','season','season_number','seasonNumber','info.season_num','info.season','info.season_number','episode.season','episode.season_number','metadata.season_number'];

    public static function evaluate(?string $title,mixed $metadata,mixed $sourceSeason): array {
        [$titleEp,$titleSeason,$titleKind,$titleProblem]=self::title($title);
        [$metaEp,$metaSeason,$metaProblem]=self::metadata($metadata);
        $season=self::number($sourceSeason,true);$reasons=[];
        if($season===null)$reasons[]='source_season_not_nonnegative_integer';
        if($titleProblem!=='')$reasons[]=$titleProblem;
        if($metaProblem!=='')$reasons[]=$metaProblem;
        if($season!==null){
            if($titleSeason!==null&&$titleSeason!==$season)$reasons[]='title_season_conflicts_source';
            if($metaSeason!==null&&$metaSeason!==$season)$reasons[]='metadata_season_conflicts_source';
        }
        if($titleEp!==null&&$metaEp!==null&&$titleEp!==$metaEp)$reasons[]='title_episode_conflicts_metadata';
        if($reasons){$reasons=array_values(array_unique($reasons));sort($reasons,SORT_STRING);return self::result(null,'unresolved',implode(';',$reasons));}
        if($metaEp!==null)return self::result($metaEp,'explicit_metadata_source_season','');
        if($titleEp!==null)return self::result($titleEp,$titleKind==='structured_title'?'structured_title_source_season':'episode_label_source_season','');
        return self::result(null,'unresolved','no_authoritative_episode_marker');
    }
    private static function result(?int $number,string $kind,string $reason): array {
        return ['number'=>$number,'evidence_kind'=>$kind,'needs_review'=>$number===null,'reason'=>$reason];
    }
    private static function number(mixed $value,bool $season=false): ?int {
        if(is_bool($value))return null;
        if(is_float($value)&&is_finite($value)&&floor($value)===$value&&$value>=0&&$value<=2147483647)$value=(int)$value;
        if(!is_int($value)&&!is_string($value)||!preg_match('/^[0-9]{1,10}$/D',(string)$value))return null;
        $n=(int)$value;return $n>=($season?0:1)&&$n<=($season?2147483647:999999)?$n:null;
    }
    private static function digits(string $value): int {
        if(preg_match('/^[0-9]+$/D',$value))return (int)$value;
        // Python's explicit-marker \d also accepts Unicode decimal digits.
        $zeros=[0x30,0x660,0x6f0,0x7c0,0x966,0x9e6,0xa66,0xae6,0xb66,0xbe6,0xc66,0xce6,0xd66,0xde6,0xe50,0xed0,0xf20,0x1040,0x1090,0x17e0,0x1810,0x1946,0x19d0,0x1a80,0x1a90,0x1b50,0x1bb0,0x1c40,0x1c50,0xa620,0xa8d0,0xa900,0xa9d0,0xa9f0,0xaa50,0xabf0,0xff10,0x104a0,0x10d30,0x10d40,0x11066,0x110f0,0x11136,0x111d0,0x112f0,0x11450,0x114d0,0x11650,0x116c0,0x11730,0x118e0,0x11950,0x11c50,0x11d50,0x11da0,0x11f50,0x16a60,0x16ac0,0x16b50,0x1d7ce,0x1d7d8,0x1d7e2,0x1d7ec,0x1d7f6,0x1e140,0x1e2f0,0x1e4f0,0x1e950,0x1fbf0];
        $ascii='';preg_match_all('/./us',$value,$characters);
        foreach($characters[0] as $character){$bytes=array_values(unpack('C*',$character));$point=$bytes[0];
            if($point>=0xf0)$point=(($point&7)<<18)|(($bytes[1]&63)<<12)|(($bytes[2]&63)<<6)|($bytes[3]&63);
            elseif($point>=0xe0)$point=(($point&15)<<12)|(($bytes[1]&63)<<6)|($bytes[2]&63);
            elseif($point>=0xc0)$point=(($point&31)<<6)|($bytes[1]&63);
            $found=false;foreach($zeros as $zero)if($point>=$zero&&$point<$zero+10){$ascii.=(string)($point-$zero);$found=true;break;}
            if(!$found)return 0;
        }return (int)$ascii;
    }
    private static function title(?string $title): array {
        if($title===null)return [null,null,'none','title_not_text'];
        if(preg_match('/^.{0,8192}\z/us',$title)!==1)return [null,null,'none','title_scan_over_bound'];
        $title=strtr($title,['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
        preg_match_all(self::PAIR,$title,$pairs,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        preg_match_all(self::LABEL,$title,$labels,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        preg_match_all(self::SEASON,$title,$seasons,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        $episodes=[];$seasonValues=[];
        foreach($pairs as $m){$seasonValues[self::digits($m[1][0])]=true;$episodes[self::digits($m[2][0])]=true;}
        foreach($labels as $m)$episodes[self::digits($m[1][0])]=true;
        foreach($seasons as $m)$seasonValues[self::digits($m[1][0])]=true;
        foreach(array_merge($pairs,$labels,$seasons) as $m){
            $tail=substr($title,$m[0][1]+strlen($m[0][0]));
            if(preg_match(self::FRACTION,$tail))return [null,null,'none','fractional_explicit_numbering'];
            if(preg_match(self::COMPOUND,$tail)||preg_match(self::RANGE_WORDS,$tail))return [null,null,'none','compound_explicit_numbering'];
        }
        foreach(array_keys($episodes) as $episode)if($episode<1||$episode>999999)return [null,null,'none','invalid_explicit_episode_marker'];
        if(count($episodes)>1||count($seasonValues)>1)return [null,null,'none','conflicting_explicit_title_markers'];
        return [$episodes?array_key_first($episodes):null,$seasonValues?array_key_first($seasonValues):null,$pairs?'structured_title':($labels?'episode_label':'none'),''];
    }
    private static function path(\stdClass $data,string $path): array {
        $current=$data;foreach(explode('.',$path) as $key){if(!$current instanceof \stdClass||!property_exists($current,$key))return [false,null];$current=$current->{$key};}return [true,$current];
    }
    private static function metadata(mixed $raw): array {
        if($raw===null)return [null,null,''];
        if(!is_string($raw))return [null,null,'metadata_not_json_text'];
        try{$data=json_decode($raw,false,512,JSON_THROW_ON_ERROR);}catch(\JsonException){return [null,null,'metadata_invalid_json'];}
        if(!$data instanceof \stdClass)return [null,null,''];
        $episodes=[];$seasons=[];$invalid=false;
        foreach([[self::EP_PATHS,false],[self::SEASON_PATHS,true]] as [$paths,$isSeason])foreach($paths as $path){
            [$present,$value]=self::path($data,$path);if(!$present||$value===null||$value===''||$value instanceof \stdClass)continue;
            $n=self::number($value,$isSeason);if($n===null)$invalid=true;elseif($isSeason)$seasons[$n]=true;else $episodes[$n]=true;
        }
        if($invalid)return [null,null,'invalid_explicit_metadata_marker'];
        if(count($episodes)>1||count($seasons)>1)return [null,null,'conflicting_explicit_metadata_markers'];
        return [$episodes?array_key_first($episodes):null,$seasons?array_key_first($seasons):null,''];
    }
}
