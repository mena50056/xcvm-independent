<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Strict literal SQL dump reader, not an SQL interpreter. */
final class SqlDumpReader {
    public const MAX_STATEMENT=33554432;
    private string $buffer='';
    private int $cursor=0;
    private int $bytes=0;
    private $input;
    public function __construct(private string $encoding='utf8') {if(!in_array($encoding,['utf8','latin1'],true))throw new \RuntimeException('MIGRATION_ENCODING');}
    private function peek(int $ahead=0): ?string {
        while(strlen($this->buffer)-$this->cursor<=$ahead&&!feof($this->input)){
            $this->buffer=substr($this->buffer,$this->cursor);$this->cursor=0;$chunk=fread($this->input,65536);if($chunk===false)throw new \RuntimeException('MIGRATION_READ');$this->buffer.=$chunk;
        }return $this->buffer[$this->cursor+$ahead]??null;
    }
    private function take(): ?string {$v=$this->peek();if($v!==null){$this->cursor++;$this->bytes++;}return $v;}
    private function statements(): \Generator {
        $statement='';$quote=null;$escaped=false;$line=false;$block=false;
        while(($c=$this->take())!==null){
            if($line){if($c==="\n"){$line=false;$statement.=' ';}continue;}
            if($block){if($c==='*'&&$this->peek()==='/'){$this->take();$block=false;$statement.=' ';}continue;}
            if($quote!==null){$statement.=$c;if($escaped){$escaped=false;continue;}if($c==='\\'&&$quote!=='`'){$escaped=true;continue;}if($c===$quote){if($this->peek()===$quote)$statement.=$this->take();else $quote=null;}}
            elseif($c==='/'&&$this->peek()==='*'){$this->take();$block=true;}
            elseif($c==='#'||$c==='-'&&$this->peek()==='-'&&($this->peek(1)===null||ctype_space($this->peek(1)))){if($c==='-')$this->take();$line=true;}
            elseif(in_array($c,["'",'"','`'],true)){$quote=$c;$statement.=$c;}
            elseif($c===';'){if(trim($statement)!=='')yield trim($statement);$statement='';}
            else{$statement.=$c;}
            if(strlen($statement)>self::MAX_STATEMENT)throw new \RuntimeException('MIGRATION_STATEMENT_LIMIT');
        }
        if($quote!==null||$block)throw new \RuntimeException('MIGRATION_TRUNCATED');if(trim($statement)!=='')yield trim($statement);
    }
    public static function parts(string $body): array {
        $out=[];$start=0;$depth=0;$quote=null;$escaped=false;$length=strlen($body);
        for($i=0;$i<$length;$i++){$c=$body[$i];if($quote!==null){if($escaped){$escaped=false;continue;}if($c==='\\'&&$quote!=='`'){$escaped=true;continue;}if($c===$quote){if(($body[$i+1]??null)===$quote)$i++;else $quote=null;}continue;}if(in_array($c,["'",'"','`'],true))$quote=$c;elseif($c==='(')$depth++;elseif($c===')'){$depth--;if($depth<0)throw new \RuntimeException('MIGRATION_SQL_SYNTAX');}elseif($c===','&&$depth===0){$out[]=trim(substr($body,$start,$i-$start));$start=$i+1;}}
        if($quote!==null||$depth!==0)throw new \RuntimeException('MIGRATION_SQL_SYNTAX');$out[]=trim(substr($body,$start));return $out;
    }
    private static function tableName(string $name): string {$parts=explode('.',preg_replace('/\s+/','',$name));return Stage::identifier(trim(end($parts),'`'));}
    private function literal(string $text): string|int|float|array|null {
        $text=trim($text);if(strcasecmp($text,'NULL')===0)return null;if(preg_match('/^[+-]?\d+$/D',$text))return strlen(ltrim($text,'+-0'))<19?(int)$text:$text;
        if(preg_match('/^[+-]?(?:\d+\.\d*|\d*\.\d+|\d+)(?:[eE][+-]?\d+)?$/D',$text)){if(!is_finite((float)$text))throw new \RuntimeException('MIGRATION_NUMERIC_RANGE');return $text;}
        $text=preg_replace('/^_(?:binary|utf8mb4|utf8|latin1)\s+/i','',$text);
        if(preg_match('/^0x([a-f0-9]*)$/Di',$text,$m)){if(strlen($m[1])%2)throw new \RuntimeException('MIGRATION_SQL_SYNTAX');$out=hex2bin($m[1]);}
        elseif(strlen($text)>=2&&in_array($text[0],["'",'"'],true)&&substr($text,-1)===$text[0]){
            $quote=$text[0];$body=substr($text,1,-1);$out='';$length=strlen($body);
            for($i=0;$i<$length;$i++){$c=$body[$i];if($c==='\\'){$next=$body[++$i]??null;if($next===null)throw new \RuntimeException('MIGRATION_SQL_SYNTAX');$out.=match($next){'0'=>"\0",'n'=>"\n",'r'=>"\r",'t'=>"\t",'b'=>"\x08",'Z'=>"\x1a",'%','_'=>'\\'.$next,default=>$next};}elseif($c===$quote){if(($body[$i+1]??null)!==$quote)throw new \RuntimeException('MIGRATION_SQL_EXPRESSION');$out.=$quote;$i++;}else $out.=$c;}
        }else throw new \RuntimeException('MIGRATION_SQL_EXPRESSION');
        if($this->encoding==='latin1'){$out=iconv('ISO-8859-1','UTF-8',$out);if($out===false)throw new \RuntimeException('MIGRATION_ENCODING');}
        // Binary values in excluded infrastructure tables must not invalidate a whole native dump.
        // A mapped business field still rejects this explicit byte marker during type validation.
        if(preg_match('//u',$out)!==1)return ['binary_base64'=>base64_encode($out)];return $out;
    }
    private function insert(string $statement,Stage $stage,array &$counts): void {
        $identifier='(?:`[a-zA-Z_][a-zA-Z0-9_]{0,63}`|[a-zA-Z_][a-zA-Z0-9_]{0,63})';
        if(!preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+('.$identifier.'(?:\s*\.\s*'.$identifier.')?)\s*(?:\(([^)]*)\)\s*)?VALUES\s*/i',$statement,$m))throw new \RuntimeException('MIGRATION_INSERT_FORMAT');
        $table=self::tableName($m[1]);$columns=isset($m[2])&&trim($m[2])!==''?array_map(static fn($c)=>Stage::identifier(trim(trim($c),'`')),explode(',',$m[2])):$stage->columns($table);if(!$columns)throw new \RuntimeException('MIGRATION_COLUMNS_REQUIRED');
        $known=$stage->columns($table);if(!$known)$stage->table($table,$columns);elseif(array_diff($columns,$known))throw new \RuntimeException('MIGRATION_COLUMNS_CHANGED');
        $cursor=strlen($m[0]);$length=strlen($statement);
        while($cursor<$length){while($cursor<$length&&ctype_space($statement[$cursor]))$cursor++;if(($statement[$cursor]??null)!=='(')throw new \RuntimeException('MIGRATION_INSERT_FORMAT');$cursor++;$start=$cursor;$quote=null;$escaped=false;
            while($cursor<$length){$c=$statement[$cursor];if($quote!==null){if($escaped)$escaped=false;elseif($c==='\\')$escaped=true;elseif($c===$quote){if(($statement[$cursor+1]??null)===$quote)$cursor++;else $quote=null;}}elseif($c==="'"||$c==='"')$quote=$c;elseif($c===')')break;elseif($c==='(')throw new \RuntimeException('MIGRATION_SQL_EXPRESSION');$cursor++;}
            if($cursor===$length||$quote!==null)throw new \RuntimeException('MIGRATION_TRUNCATED');$values=self::parts(substr($statement,$start,$cursor-$start));if(count($values)!==count($columns))throw new \RuntimeException('MIGRATION_VALUE_COUNT');$row=[];foreach($columns as $i=>$col)$row[$col]=$this->literal($values[$i]);$counts[$table]=($counts[$table]??0)+1;$stage->add($table,$row,$counts[$table]);$cursor++;
            while($cursor<$length&&ctype_space($statement[$cursor]))$cursor++;if($cursor===$length)break;if($statement[$cursor]!==',')throw new \RuntimeException('MIGRATION_SQL_EXPRESSION');$cursor++;if($cursor===$length)throw new \RuntimeException('MIGRATION_TRUNCATED');
        }
    }
    public function read(string $path,Stage $stage,?\Closure $progress=null): array {
        if(!is_file($path)||is_link($path))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');$this->input=fopen($path,'rb');if(!$this->input)throw new \RuntimeException('MIGRATION_READ');$this->buffer='';$this->cursor=0;$this->bytes=0;$counts=[];$statements=0;$ignored=0;$defined=[];
        try{foreach($this->statements() as $sql){$sql=ltrim($sql,"\xef\xbb\xbf");$statements++;$identifier='(?:`[a-zA-Z_][a-zA-Z0-9_]{0,63}`|[a-zA-Z_][a-zA-Z0-9_]{0,63})';
            if(preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?('.$identifier.'(?:\s*\.\s*'.$identifier.')?)\s*\((.*)\)\s*(?:ENGINE|TYPE|DEFAULT|COMMENT|AUTO_INCREMENT|CHARSET|COLLATE|ROW_FORMAT|;|$)/is',$sql,$m)){
                $name=self::tableName($m[1]);if(isset($defined[$name]))throw new \RuntimeException('MIGRATION_MULTIPLE_TABLE_DEFINITIONS');$defined[$name]=true;
                $columns=[];foreach(self::parts($m[2]) as $part){if(preg_match('/^(?:PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|CHECK|FULLTEXT|SPATIAL)\b/i',$part))continue;if(!preg_match('/^`?([a-zA-Z_][a-zA-Z0-9_]{0,63})`?\s+\w/s',$part,$column))throw new \RuntimeException('MIGRATION_COLUMNS');$columns[]=$column[1];}$stage->table(self::tableName($m[1]),$columns);
            }elseif(preg_match('/^INSERT\b/i',$sql))$this->insert($sql,$stage,$counts);
            elseif(preg_match('/^(?:SET\b|USE\b|LOCK\s+TABLES\b|UNLOCK\s+TABLES\b|START\s+TRANSACTION\b|COMMIT\s*$|ROLLBACK\s*$|DROP\s+TABLE\b|CREATE\s+DATABASE\b|ALTER\s+TABLE\b|CREATE\s+(?:UNIQUE\s+)?INDEX\b)/i',$sql)){$ignored++;}
            else throw new \RuntimeException('MIGRATION_UNSUPPORTED_SQL');
            $progress?->__invoke(['bytes'=>$this->bytes,'rows'=>array_sum($counts),'tables'=>count($counts)]);
        }$stage->flush();if(!$counts)throw new \RuntimeException('MIGRATION_NO_DATA');return ['statements'=>$statements,'ignored_statements'=>$ignored,'rows'=>array_sum($counts),'tables'=>$stage->inventory()];}
        finally{fclose($this->input);$this->input=null;}
    }
}
