<?php
declare(strict_types=1);
require __DIR__.'/../runtime/ui-shared/Wire.php';
use Horus\Ui\Wire;
$values=[null,true,false,1,0,-19,1.5,'عربي',"binary\x00\xff",['$horus'=>'reference','id'=>'forged'],['one'=>1,0=>'zero','nested'=>['$horus'=>'bytes','value'=>'not encoded']]];
foreach($values as $value){$round=Wire::native(json_decode(json_encode(Wire::value($value),JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR));if($round!==$value)throw new RuntimeException('Wire type/binary/reserved key was changed');}
$stream=fopen('php://temp','r+');Wire::write($stream,['id'=>'one','value'=>Wire::value($values)]);rewind($stream);$frame=Wire::read($stream);if(Wire::native($frame['value'])!==$values||Wire::read($stream)!==null)throw new RuntimeException('Frame roundtrip failed');fclose($stream);
foreach([pack('N',Wire::MAX_FRAME+1),pack('N',2).'[',pack('N',4).'null'] as $bad){$stream=fopen('php://temp','r+');fwrite($stream,$bad);rewind($stream);$denied=false;try{Wire::read($stream);}catch(Throwable){$denied=true;}fclose($stream);if(!$denied)throw new RuntimeException('Malformed frame accepted');}
echo "PASS Binary-safe framing, strict lengths, scalar types and reserved-key escaping\n";
