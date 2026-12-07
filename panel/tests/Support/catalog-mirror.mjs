import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const assetRoot = new URL('../../src/Public/assets/admin/xcvm/', import.meta.url);
const source = fs.readFileSync(new URL('catalog-mirror.js', assetRoot), 'utf8');
const context = {window: {}, document: {addEventListener() {}}};
vm.runInNewContext(source, context);
const {ActionGate, counts, active, progress, planFor} = context.window.CatalogMirrorUI;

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

const languages = ['en', 'ar', 'fr', 'es'];
const catalogs = Object.fromEntries(languages.map(language => [language, JSON.parse(fs.readFileSync(new URL('catalog-mirror-i18n/' + language + '.json', assetRoot), 'utf8'))]));
for (const language of languages) {
 assert.deepEqual(Object.keys(catalogs[language]).sort(), Object.keys(catalogs.en).sort(), language + ' has every customer label');
 assert(!Object.values(catalogs[language]).some(value => /\bhorus\b|حورس/iu.test(value)), language + ' contains no platform identity');
 assert(catalogs[language].connectCopy && catalogs[language].artHelp && catalogs[language].redirectHelp);
}
console.log('PASS: single-flight actions, retry recovery, job states, clamped progress, source isolation, original ordering and four complete tenant languages');
