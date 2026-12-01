<?php
declare(strict_types=1);
require __DIR__.'/../panel/src/vendor/autoload.php';require __DIR__.'/../runtime/ui-main/Files.php';require __DIR__.'/../runtime/ui-main/Services.php';require __DIR__.'/../hosted-ui/full/Runtime.php';
$text="#EXTM3U\n#EXTINF:-1 tvg-id=\"qa\" group-title=\"عربي\" tvg-logo=\"https://example.invalid/logo.png\",قناة تجريبية\nhttps://example.invalid/play.ts?value=1&key=2\n";
$entries=XcVm\Domain\Stream\StreamService::parseM3U($text,false);$backend=new Horus\Ui\Main\Services(new Horus\Ui\Main\Files([]),'','');
foreach($entries as $entry){$reference=$backend->object($entry);$decoded=Horus\Ui\Frontend\Runtime::decode($reference);if(!$decoded instanceof M3uParser\M3uEntry||$decoded->getPath()!==$entry->getPath()||(string)$decoded!==(string)$entry)throw new RuntimeException('Native playlist model changed');$tag=$decoded->getExtTags()[0];if(!$tag instanceof M3uParser\Tag\ExtInf||$tag->getAttribute('group-title')!=='عربي')throw new RuntimeException('Playlist tag lost its original type/attributes');}
echo "PASS Native M3U review models preserve paths, Arabic names and tag classes without PHP serialization\n";
