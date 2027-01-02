<?php
declare(strict_types=1);

require dirname(__DIR__).'/panel/src/Domain/Line/TrendLegacyCatalogPager.php';
use XcVm\Domain\Line\TrendLegacyCatalogPager;

$checks = 0;
function check(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException('TREND_PAGER: '.$label);
    $checks++;
    echo 'PASS '.$label."\n";
}
final class PagerFixtureDB {
    public array $queries = [];
    public bool $fail = false;
    public bool $invalidRows = false;
    public bool $injectUnauthorized = false;
    private array $rows = [];
    public function __construct(private readonly array $streams, private readonly array $series = []) {}
    public function query(string $sql, mixed ...$ids): bool {
        if (!preg_match('~^SELECT `id`,`category_id` FROM `(streams|streams_series)` WHERE `id` IN \((\?(?:,\?)*)\)$~D', $sql, $match)) {
            throw new RuntimeException('UNBOUNDED_OR_NON_METADATA_QUERY');
        }
        if (count($ids) < 1 || count($ids) > 512 || substr_count($sql, '?') !== count($ids)) throw new RuntimeException('INVALID_QUERY_BOUND');
        $this->queries[] = ['table'=>$match[1], 'ids'=>$ids, 'sql'=>$sql];
        if ($this->fail) return false;
        $data = $match[1] === 'streams' ? $this->streams : $this->series;
        $this->rows = [];
        // Deliberately return reversed SQL order. The pager must restore the
        // admitted display order rather than rely on IN's unspecified order.
        foreach (array_reverse($ids) as $id) if (array_key_exists($id, $data)) {
            $this->rows[] = ['id'=>(string) $id, 'category_id'=>$data[$id]];
        }
        if ($this->injectUnauthorized) $this->rows[] = ['id'=>2000000000, 'category_id'=>'[9]'];
        return true;
    }
    public function get_rows(): array|false { return $this->invalidRows ? false : $this->rows; }
}

$streams = [];
for ($id = 1; $id <= 11000; $id++) $streams[$id] = $id <= 6000 ? '[1]' : '[9]';
$db = new PagerFixtureDB($streams);
$page = TrendLegacyCatalogPager::page($db, range(1, 11000), 9, 0, 5000);
check($page === range(6001, 11000), 'A sparse category after the first 6000 other rows still returns its full first 5000');
check(count($db->queries) === 22, 'Sparse category work is split into bounded metadata queries, never a full row fetch');
check(max(array_map(fn($q)=>count($q['ids']), $db->queries)) === 512, 'Every SQL IN batch is at most 512 admitted IDs');

$db = new PagerFixtureDB($streams);
check(TrendLegacyCatalogPager::page($db, range(1, 11000), 9, 4998, 5) === [10999, 11000], 'Offset is applied to matching category rows, not the global catalogue');
$db = new PagerFixtureDB($streams);
check(TrendLegacyCatalogPager::page($db, range(1, 11000), 9, 5000, 1) === [], 'Offset beyond the category returns an empty page');
$db = new PagerFixtureDB($streams);
check(TrendLegacyCatalogPager::page($db, range(1, 11000), 9, 1000001, 5000) === [] && $db->queries === [], 'Huge offsets stay empty without wrapping or scanning');

$db = new PagerFixtureDB([1=>'[9]',2=>'[9]',3=>'[9]',4=>'[1]',5=>'[9]']);
check(TrendLegacyCatalogPager::page($db, [3,'1',3,4,2,5,'1'], 9, 1, 2) === [1,2], 'First-occurrence order and SQL IN duplicate semantics survive offset');
check(array_column($db->queries, 'ids') === [[3,1,4,2,5]], 'Only admitted IDs are queried, each once despite duplicate grants');
$db = new PagerFixtureDB([1=>'[9]',3=>'[9]',5=>'[9]']);
check(TrendLegacyCatalogPager::page($db, [2,3,4,1,5], 9, 1, 2) === [1,5], 'Missing database records cannot consume visible page slots');

$db = new PagerFixtureDB([1=>'[9]',2=>'["9",10]',3=>'[90]',4=>'["09"]',5=>'[9.0]',6=>'[true]',7=>'null',8=>'{"category":9}',9=>'not-json',10=>'["9 OR 1=1"]',11=>'[9]']);
check(TrendLegacyCatalogPager::page($db, range(1,11), 9, 0, 10) === [1,2,11], 'Multi-category numeric strings match exactly while malformed and coercible category values do not');
$db = new PagerFixtureDB([1=>'[9]',2=>'[1]']);$db->injectUnauthorized = true;
check(TrendLegacyCatalogPager::page($db, [1,2], 9, 0, 5) === [1], 'Unexpected rows from an adapter never widen ownership');

$db = new PagerFixtureDB([1=>'[9]'],[1=>'[2]',2=>'[9]',3=>'[2,9]']);
check(TrendLegacyCatalogPager::page($db, [3,2,1], 9, 0, 2, 'series') === [3,2]
    && $db->queries[0]['table'] === 'streams_series', 'Series paging uses the dedicated series metadata table and preserves its display order');
$db = new PagerFixtureDB([1=>'[9]',2=>'[1]']);
check(TrendLegacyCatalogPager::page($db, [2,3,1], null, 0, 2) === [2,1], 'Unfiltered paging still excludes missing admitted IDs');
$db = new PagerFixtureDB($streams);
check(TrendLegacyCatalogPager::page($db, range(1,11000), 1, 0, 3) === [1,2,3]
    && count($db->queries) === 1, 'The pager stops after enough matching rows instead of traversing the whole library');
$db = new PagerFixtureDB($streams);
check(TrendLegacyCatalogPager::page($db, [], 9, 0, 3) === [] && $db->queries === [], 'An empty rights list performs no database query');

$rows = [];
for ($id=1; $id<=1030; $id++) $rows[$id] = $id % 2 ? '[9]' : '[1]';
$db = new PagerFixtureDB($rows);
check(TrendLegacyCatalogPager::page($db, range(1,1030), 9, 255, 3) === [511,513,515], 'Matching offsets and row order remain correct across the 512-ID chunk boundary');

foreach ([[[],9,-1,1,'stream'],[[],0,0,1,'stream'],[[],9,0,0,'stream'],[[],9,0,5001,'stream'],[[],9,0,1,'streams JOIN users'],[['1 OR 1=1'],9,0,1,'stream'],[[true],9,0,1,'stream']] as $args) {
    $db = new PagerFixtureDB([]);$denied = false;
    try { TrendLegacyCatalogPager::page($db, ...$args); } catch (InvalidArgumentException) { $denied = true; }
    check($denied && $db->queries === [], 'Invalid pager bounds, kinds and IDs fail before SQL');
}
foreach (['fail','invalidRows'] as $flag) {
    $db = new PagerFixtureDB([1=>'[9]']);$db->$flag=true;$denied=false;
    try { TrendLegacyCatalogPager::page($db, [1], 9, 0, 1); }
    catch (RuntimeException $e) { $denied=$e->getMessage()==='TREND_CATALOG_METADATA_UNAVAILABLE'; }
    check($denied, 'Metadata query failure cannot return a successful or widened page');
}
echo json_encode(['trend_legacy_pager_passed'=>true,'checks'=>$checks,'production_contacted'=>false])."\n";
