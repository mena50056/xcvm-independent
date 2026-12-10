import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const assetRoot = new URL('../../src/Public/assets/admin/xcvm/', import.meta.url);
const source = fs.readFileSync(new URL('catalog-mirror.js', assetRoot), 'utf8');
const context = {window: {}, document: {addEventListener() {}}, TextEncoder};
vm.runInNewContext(source, context);
const {ActionGate, counts, active, progress, planFor, awaitingReview, CategoryReview, reviewKey, normalizeNameRules, contentTypes, categoryFilter, hasEffectiveContent, syncSchedule} = context.window.CatalogMirrorUI;
const plain = value => JSON.parse(JSON.stringify(value));

assert.deepEqual(plain(syncSchedule()), {automatic: false, minutes: 60}, 'New sources require an explicit opt-in to scheduled synchronization');
assert.deepEqual(plain(syncSchedule(0)), {automatic: false, minutes: 60}, 'A saved manual source remains manual when edited');
for (const minutes of [15, 60, 360, 1440]) assert.deepEqual(plain(syncSchedule(minutes)), {automatic: true, minutes}, 'Editing preserves each supported automatic interval');
assert.equal(syncSchedule(30).automatic, false, 'An unsupported interval never silently enables automatic synchronization');

assert.deepEqual(plain(normalizeNameRules()), [], 'A new source starts without any replacement preset');
const literalRules = [{find: '[SOURCE]  ', replace: '', scope: 'all'}, {find: 'École', replace: '$1\\literal', scope: 'movie'}, {find: 'أخبار', replace: 'عربية', scope: 'live'}];
assert.deepEqual(plain(normalizeNameRules(literalRules)), literalRules, 'Rule serialization preserves literal punctuation, spaces, Unicode, empty replacement and order');
for (const invalid of [[{find: '', replace: '', scope: 'all'}], [{find: 'A', replace: 'B', scope: 'category'}], [{find: 'A\n', replace: 'B', scope: 'live'}], [{find: 'A', replace: '\uD800', scope: 'all'}], [{find: 'ح'.repeat(129), replace: '', scope: 'all'}], Array.from({length: 26}, () => ({find: 'A', replace: 'B', scope: 'all'}))]) assert.equal(normalizeNameRules(invalid), null, 'Invalid title-rule inputs cannot be submitted');
assert(normalizeNameRules([{find: '😀'.repeat(128), replace: 'ع'.repeat(128), scope: 'episode'}]), 'Rule limits count Unicode characters rather than UTF-16 code units');
assert.deepEqual(plain(contentTypes()), ['live', 'movie', 'series'], 'Missing legacy selection defaults to every content type');
assert.deepEqual(plain(contentTypes(['series', 'live'])), ['live', 'series'], 'Type selection has canonical order');
assert.deepEqual(plain(contentTypes([])), [], 'An explicitly empty type selection never expands to all');
assert.deepEqual(plain(categoryFilter()), {live: null, movie: null, series: null}, 'Missing legacy category filters default to all');
const filter = {live: ['9', '0'], movie: [], series: null};
assert.deepEqual(plain(categoryFilter(filter)), filter, 'Category scope keeps exact selected IDs, explicit none and all distinct');
assert(hasEffectiveContent(['live'], filter));
assert(!hasEffectiveContent(['movie'], filter), 'Unselected all-category types cannot make an empty selected type effective');
assert(!hasEffectiveContent([], categoryFilter()), 'Category all does not silently enable an unselected content type');
for (const invalid of [{live: [9]}, {live: ['1 OR 1=1']}, {unknown: null}, {series: ['9', '9']}, {movie: Array.from({length: 501}, (_, i) => String(i + 1))}]) assert.equal(categoryFilter(invalid), null, 'Malformed category scope cannot reach the backend');
assert.deepEqual(plain(filter), {live: ['9', '0'], movie: [], series: null}, 'Normalizing a filter never mutates its source configuration');

let calls = 0, release;
const gate = new ActionGate();
const first = gate.run(async () => { calls++; await new Promise(resolve => { release = resolve; }); return 'source-saved-once'; });
const duplicate = gate.run(() => { calls++; throw new Error('Duplicate save must not run'); });
assert.equal(first, duplicate, 'A double submit shares the pending action');
await Promise.resolve();
assert.equal(calls, 1);
release();
assert.equal(await first, 'source-saved-once');
assert.equal(await gate.run(() => 'next-action'), 'next-action', 'The next deliberate action remains available');
await assert.rejects(gate.run(() => { throw new Error('network'); }), /network/);
assert.equal(await gate.run(() => 'recovered'), 'recovered', 'An error does not leave the workspace locked');

assert(active({state: 'queued'}));
assert(active({state: 'running'}));
assert(active({state: 'awaiting_approval'}), 'A paused review blocks duplicate synchronization and connection edits');
assert(awaitingReview({state: 'awaiting_approval'}));
assert(!awaitingReview({state: 'running'}));
assert(!active({state: 'failed'}));
assert(!active({state: 'succeeded'}));
assert(!active(null));
assert.equal(counts({live: -12}).live, 0);
assert.equal(counts({movie: '37', episodes: '122.9'}).movie, 37);
assert.equal(counts({movie: '37', episodes: '122.9'}).episode, 122);
assert.equal(counts(null).live, 0);
assert.equal(counts({live: Infinity}).live, 0);
assert.equal(progress({progress: {done: 19, total: 10}}).done, 10);
assert(!progress({progress: {done: 2}}).known);
assert(progress({progress: {done: 0, total: 10}}).known);

const stored = {token: 'preview-for-10', categories: [{name: 'Z', position: 1}, {name: 'A', position: 2}]};
const library = {id: 10, plan: stored};
assert.equal(planFor(library, {source_id: 11, state: 'succeeded', plan: {token: 'other-source'}}), stored, 'A late response cannot replace another source preview');
assert.equal(planFor(library, {source_id: 10, state: 'failed', plan: {token: 'failed-preview'}}), stored, 'Failed tasks cannot create a new importable preview');
const fresh = {token: 'fresh-preview'};
assert.equal(planFor(library, {source_id: 10, state: 'succeeded', plan: fresh}), fresh);
assert.equal(stored.categories[0].name, 'Z', 'Category source order remains untouched');

const review = new CategoryReview('private-job');
const originalPage = {job_id: 'private-job', token: 'immutable-snapshot', offset: 0, limit: 10, total: 13, pending: 12, items: [
 {kind: 'live', id: '0', source_name: 'Z <Sports>', name: 'Z <Sports>', status: 'pending', position: 3},
 {kind: 'movie', id: '7', source_name: 'A Films', name: 'My approved films', status: 'approved', position: 1},
 {kind: 'series', id: '9', source_name: 'M Series', name: 'M Series', status: 'pending', position: 2}
]};
assert(review.accept(originalPage));
assert(!review.dirty());
review.edit(originalPage.items[0], 'رياضة العميل');
assert(review.dirty(), 'Edited category names must be approved before paging');
const approveAll = review.payload(true);
assert.equal(approveAll.id, 'private-job');
assert.equal(approveAll.token, 'immutable-snapshot');
assert.equal(approveAll.all, true);
assert.equal(approveAll.decisions.length, 2, 'Approved aliases are never resubmitted or overwritten');
assert.equal(approveAll.decisions[0].id, '0', 'Synthesized category zero remains a valid source ID');
assert.equal(approveAll.decisions[0].name, 'رياضة العميل', 'Approve-all includes visible edited names before remaining originals');
assert.equal(approveAll.decisions[1].name, 'M Series');
assert.equal(originalPage.items[0].source_name, 'Z <Sports>', 'Source labels and order remain unchanged');
assert.equal(review.payload(false, reviewKey(originalPage.items[2])).decisions.length, 1, 'A row action approves only that row');
assert.equal(review.payload(false, reviewKey(originalPage.items[2])).decisions[0].id, '9');
assert(review.accept({...originalPage, pending: 11}));
assert.equal(review.name(originalPage.items[0]), 'رياضة العميل', 'Another administrator/poll cannot discard an unsaved visible edit');
assert(!review.accept({...originalPage, job_id: 'another-source'}), 'Late review replies are isolated by immutable job ID');
assert.equal(review.page.job_id, 'private-job');
review.edit(originalPage.items[0], ' ');
assert.equal(review.payload(true), null, 'Empty proposed names cannot reach the approval endpoint');
review.edit(originalPage.items[0], 'x'.repeat(256));
assert.equal(review.payload(true), null, 'Names are bounded by Unicode characters');
review.edit(originalPage.items[0], '\uD800');
assert.equal(review.payload(true), null, 'Unpaired Unicode surrogates are rejected before encoding');
const unicodePage = {...originalPage, items: Array.from({length: 10}, (_, i) => ({kind: 'live', id: String(i), source_name: '😀'.repeat(255), name: '😀'.repeat(255), status: 'pending', position: i + 1}))};
assert(review.accept(unicodePage)); review.names.clear();
assert(review.payload(true), 'Ten maximal four-byte Unicode names fit the decoded 16KB JSON contract');
assert(new TextEncoder().encode(JSON.stringify(review.payload(true))).length <= 16384);
assert(!review.accept({...unicodePage, items: [...unicodePage.items, unicodePage.items[0]]}), 'A response cannot exceed the ten-row review contract');
assert.equal(new CategoryReview('legacy').payload(true), null, 'Legacy tasks without review data have no approval action');
assert(review.accept({...unicodePage, items: [{...unicodePage.items[0], status: 'approved', name: 'Admin-approved alias'}]}));
assert.equal(review.name(review.page.items[0]), 'Admin-approved alias', 'A name approved by another administrator becomes read-only authoritative data');

let approvalCalls = 0, finishApproval;
const approvalGate = new ActionGate();
const approval = approvalGate.run(async () => { approvalCalls++; await new Promise(resolve => { finishApproval = resolve; }); return 'same-job-queued'; });
const repeatedApproval = approvalGate.run(() => { approvalCalls++; });
await Promise.resolve(); assert.equal(approvalCalls, 1); assert.equal(approval, repeatedApproval);
finishApproval(); assert.equal(await approval, 'same-job-queued', 'Repeated approval clicks cannot enqueue duplicate actions');

const languages = ['en', 'ar', 'fr', 'es'];
const catalogs = Object.fromEntries(languages.map(language => [language, JSON.parse(fs.readFileSync(new URL('catalog-mirror-i18n/' + language + '.json', assetRoot), 'utf8'))]));
for (const language of languages) {
 assert.deepEqual(Object.keys(catalogs[language]).sort(), Object.keys(catalogs.en).sort(), language + ' has every customer label');
 assert(!Object.values(catalogs[language]).some(value => /\bhorus\b|حورس/iu.test(value)), language + ' contains no platform identity');
 assert(catalogs[language].connectCopy && catalogs[language].artHelp && catalogs[language].redirectHelp && catalogs[language].reviewApproveAllHelp && catalogs[language].state_awaiting_approval);
}
console.log('PASS: literal title rules, type/category scopes, no empty expansion, single-flight actions, paused review, Unicode/body bounds, stale-review isolation, original ordering and four complete tenant languages');
