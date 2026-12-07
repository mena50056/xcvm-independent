<?php
declare(strict_types=1);

require dirname(__DIR__) . '/panel/src/Domain/External/Mirror/NameRules.php';
require dirname(__DIR__) . '/panel/src/Domain/External/Mirror/Selection.php';
require dirname(__DIR__) . '/panel/src/Domain/External/Mirror/Normalizer.php';
require dirname(__DIR__) . '/panel/src/Domain/External/Mirror/Client.php';
use XcVm\Domain\External\Mirror\NameRules;
use XcVm\Domain\External\Mirror\Selection;

$checks = 0;
function ruleCheck(bool $condition, string $label): void {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
    echo 'PASS ' . $label . PHP_EOL;
}
function ruleReject(callable $operation, string $code, string $label): void {
    try { $operation(); }
    catch (RuntimeException $error) { ruleCheck($error->getMessage() === $code, $label); return; }
    throw new RuntimeException('Expected rejection: ' . $label);
}
function rewrite(string $name, string $kind, array $rules): string {
    return NameRules::apply($name, $kind, NameRules::normalize($rules));
}

ruleCheck(NameRules::normalize([]) === [], 'No rules is an explicit no-op');
ruleCheck(rewrite('Original title', 'movie', []) === 'Original title', 'A title remains byte-for-byte intact without rules');
ruleCheck(rewrite('', 'live', []) === '', 'Legacy empty source names remain compatible when no rule changes them');
ruleCheck(rewrite('News [UK] a.*(b)', 'live', [['find' => '[UK]', 'replace' => 'AZ', 'scope' => 'all'], ['find' => 'a.*(b)', 'replace' => 'literal', 'scope' => 'live']]) === 'News AZ literal', 'Regex metacharacters are matched literally');
ruleCheck(rewrite('Provider News', 'live', [['find' => 'Provider', 'replace' => '$1\\raw', 'scope' => 'all']]) === '$1\\raw News', 'Dollar signs and backslashes in replacements remain literal');
ruleCheck(rewrite('PrOvIdEr News', 'live', [['find' => 'provider', 'replace' => 'AZIPTV', 'scope' => 'all']]) === 'AZIPTV News', 'Matching ignores ASCII case without lowercasing unmatched text');
ruleCheck(rewrite('ÉCOLE HD', 'movie', [['find' => 'école', 'replace' => 'School', 'scope' => 'all']]) === 'School HD', 'Matching handles Unicode case rather than only ASCII bytes');
ruleCheck(rewrite('قناة الأخبار HD', 'live', [['find' => 'الأخبار', 'replace' => 'العربية', 'scope' => 'all']]) === 'قناة العربية HD', 'Arabic text is replaced without changing its other characters');
ruleCheck(rewrite('أخبار', 'live', [['find' => 'اخبار', 'replace' => 'News', 'scope' => 'all']]) === 'أخبار', 'Literal matching does not silently remove Arabic hamza or transliterate names');
foreach (['live', 'movie', 'series', 'episode'] as $kind) {
    ruleCheck(rewrite('Source title', $kind, [['find' => 'Source', 'replace' => 'Client', 'scope' => $kind]]) === 'Client title', 'The ' . $kind . ' scope applies to its own content kind');
    $other = $kind === 'live' ? 'movie' : 'live';
    ruleCheck(rewrite('Source title', $other, [['find' => 'Source', 'replace' => 'Client', 'scope' => $kind]]) === 'Source title', 'The ' . $kind . ' scope leaves other content kinds unchanged');
}
ruleCheck(rewrite('AA', 'live', [['find' => 'A', 'replace' => 'AA', 'scope' => 'all']]) === 'AAAA', 'A rule replaces original occurrences once and does not recurse into its own output');
ruleCheck(rewrite('A', 'live', [['find' => 'A', 'replace' => 'B', 'scope' => 'all'], ['find' => 'B', 'replace' => 'C', 'scope' => 'all']]) === 'C', 'Later rules see the output of earlier rules in source configuration order');
ruleCheck(rewrite('A', 'live', [['find' => 'A', 'replace' => 'B', 'scope' => 'all'], ['find' => 'B', 'replace' => 'A', 'scope' => 'all']]) === 'A', 'A cyclic rule list still executes only one ordered pass');
ruleCheck(rewrite('PREFIX | News HD', 'live', [['find' => 'PREFIX | ', 'replace' => '', 'scope' => 'all']]) === 'News HD', 'An empty replacement can remove a prefix while keeping the remaining title');
$spaces = [['find' => '  |  ', 'replace' => ' ', 'scope' => 'all']];
ruleCheck(NameRules::normalize($spaces) === $spaces, 'Normalization preserves intentional spaces inside literal rules');
ruleCheck(count(NameRules::normalize(array_fill(0, 25, ['find' => 'A', 'replace' => 'B', 'scope' => 'all']))) === 25, 'Twenty-five ordered rules are accepted');
ruleCheck(mb_strlen(NameRules::normalize([['find' => str_repeat('ح', 128), 'replace' => str_repeat('ع', 128), 'scope' => 'all']])[0]['find'], 'UTF-8') === 128, 'The rule length limit counts Unicode characters');

foreach ([
    [['find' => '', 'replace' => 'A', 'scope' => 'all']],
    [['find' => 'A', 'replace' => 'B', 'scope' => 'category']],
    [['find' => 'A', 'replace' => 'B', 'scope' => 'all', 'regex' => true]],
    [['find' => 'A', 'scope' => 'all']],
    [['find' => ['A'], 'replace' => 'B', 'scope' => 'all']],
    [['find' => 'A', 'replace' => false, 'scope' => 'all']],
    [['find' => "\xff", 'replace' => 'B', 'scope' => 'all']],
    [['find' => 'A', 'replace' => "\xff", 'scope' => 'all']],
    [['find' => "A\n", 'replace' => 'B', 'scope' => 'all']],
    [['find' => 'A', 'replace' => "B\0", 'scope' => 'all']],
    [['find' => str_repeat('ح', 129), 'replace' => 'B', 'scope' => 'all']],
    [['find' => 'A', 'replace' => str_repeat('ع', 129), 'scope' => 'all']],
    array_fill(0, 26, ['find' => 'A', 'replace' => 'B', 'scope' => 'all']),
    ['named' => ['find' => 'A', 'replace' => 'B', 'scope' => 'all']],
] as $index => $invalid) ruleReject(static fn() => NameRules::normalize($invalid), 'MIRROR_NAME_RULES', 'Invalid rule shape, text or bound is rejected atomically (' . $index . ')');
ruleReject(static fn() => rewrite('AA', 'live', [['find' => 'A', 'replace' => str_repeat('B', 128), 'scope' => 'all']]), 'MIRROR_NAME_RESULT_TOO_LONG', 'Expansion beyond the target display-name limit is rejected before SQL');
ruleReject(static fn() => rewrite('PREFIX', 'live', [['find' => 'PREFIX', 'replace' => '', 'scope' => 'all']]), 'MIRROR_NAME_RESULT_EMPTY', 'A rule cannot publish a formerly nonempty title as an empty name');
$sample=['rules'=>[['find'=>'Source ','replace'=>'Client ','scope'=>'all']],'items'=>[['kind'=>'live','name'=>'Source News'],['kind'=>'movie','name'=>'Source Movie']]];
ruleCheck(NameRules::preview($sample)===['items'=>[['kind'=>'live','original'=>'Source News','name'=>'Client News'],['kind'=>'movie','original'=>'Source Movie','name'=>'Client Movie']]], 'A pure preview returns original and rewritten sample titles without a source connection');
foreach ([[], ['items'=>[['kind'=>'category','name'=>'Sample']]], ['items'=>[['kind'=>'live','name'=>str_repeat('A',256)]]], ['items'=>[['kind'=>'live','name'=>"\xff"]]], ['items'=>[['kind'=>'live','name'=>'Sample','id'=>7]]], ['items'=>array_fill(0,21,['kind'=>'live','name'=>'Sample'])]] as $input) ruleReject(static fn()=>NameRules::preview($input),'MIRROR_NAME_PREVIEW','Malformed or over-limit sample previews are rejected without network access');
ruleCheck(Selection::normalizeTypes(['series', 'live']) === ['live', 'series'], 'Content types have canonical ordering without changing their selected set');
foreach ([[], ['episode'], ['unknown'], ['live', 'movie', 'unselected']] as $types) ruleReject(static fn() => Selection::normalizeTypes($types), 'MIRROR_CONTENT_TYPES', 'Invalid or empty selected content types are rejected');
ruleCheck(Selection::normalizeFilter(['live' => ['9', '0'], 'movie' => [], 'series' => null]) === ['live' => ['9', '0'], 'movie' => [], 'series' => null], 'Category filters distinguish exact IDs, none and all without expanding an empty selection');
foreach ([['unknown' => null], ['live' => [9]], ['live' => ['9', '9']], ['live' => ['-1']], ['live' => ['1 OR 1=1']], ['movie' => array_map('strval', range(1, 501))]] as $filter) ruleReject(static fn() => Selection::normalizeFilter($filter), 'MIRROR_CATEGORY_FILTER', 'Malformed, duplicate or over-limit category filters are rejected');
ruleCheck(Selection::matches('live',['categories'=>['9','2']],['live'=>['2']]),'A source item is selected when any of its original categories matches');
ruleCheck(Selection::matches('live',['categories'=>[]],['live'=>['0']]),'Uncategorized source items match only an explicit zero-category selection');
ruleCheck(!Selection::matches('live',['categories'=>['9']],['live'=>[]]),'An explicitly empty category selection never expands to all');
ruleCheck(Selection::matches('live',['categories'=>['9']],['live'=>null]),'A null category selection means all source categories');

echo json_encode(['name_rule_checks' => $checks, 'pure_fixture' => true, 'network_used' => false, 'production_touched' => false]) . PHP_EOL;
