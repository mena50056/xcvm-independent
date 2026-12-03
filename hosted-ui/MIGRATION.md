# Customer backup conversion

`/PANEL/control/#migration` supports English by default, Arabic RTL, French and
Spanish. The flow is upload/resume, inspect, choose profile/mapping, preview,
confirm, then background import. Nothing is imported by opening a page.

Automatic profiles cover compatible literal SQL dumps from Xtream, XUI, XC_VM
and Horus. Version-specific or unknown layouts can map source tables/fields to
the fixed business schema; unavailable or incompatible fields must be resolved
in preview. This does not promise every proprietary vendor archive/version.

## Storage and formats

- Plain SQL, SQL.gz, ZIP containing exactly one SQL file (optional text/JSON
  companion files), or authenticated encrypted Horus SQL (`HORUSBKP1`). Full
  filesystem/recovery bundles, media files, SQLite backups and opaque proprietary
  formats are not accepted. Obtain a compatible SQL database export for them.
- Maximum upload 2 GiB, expanded SQL 8 GiB, compression ratio 500 with a 1 MiB
  small-file allowance. Actual disk space can reduce the expanded allowance.
  There are 512 tables, 1024 columns/table, 5 million staged rows, 16 MiB/row
  and 32 MiB/statement limits. Twenty retained transfers per client scope.
- Uploads use 512 KiB JSON/base64 chunks, exact offsets and SHA256. Replayed
  prefixes must match byte-for-byte before resuming. Final MAIN checksum is shown.
- Upload, SQL, private SQLite staging, conversion, job manifests and the safety
  dump are on MAIN. GUI forwards individual chunks, stores only a small apply
  barrier, and never persists the complete SQL backup or source rows. The updated
  Nginx tenant template uses `client_body_buffer_size 1m`; apply this directive
  to existing tenant locations before deployment to avoid temporary chunk spooling.
- MAIN passphrases are encrypted in private job metadata and cleared after
  inspection. There is no backup/credential storage in browser local/session
  storage. Transfer removal requires current setup password and `DELETE JOB_ID`;
  it removes staging files, preserving imported records and pre-import SQL dumps.

## Conversion and preservation

Incoming SQL is never executed. The bounded reader reads literal INSERT tuples,
uses CREATE only for column names and ignores ordinary dump headers. It refuses
expressions, subqueries, routines, LOAD DATA and ambiguous repeated table
definitions. Binary values can remain staged in excluded infrastructure tables;
mapped binary business fields require explicit conversion and are rejected.

Targets are users/groups, categories, EPG sources, profiles, channels/movies,
series/episodes, bouquets, packages, viewers, MAG/Enigma, activation codes and
tickets/replies. All other tables are excluded and reported. No server, cluster,
proxy, Redis, access-code/key, runtime/activity or vendor registry data is imported.
Xtream aliases, scalar categories, container lists, combined bouquet lists,
output joins, typo fields and base64 MACs have explicit adapters.

New rows use generated target IDs. Scalar and JSON references are remapped in
two passes. Missing references block import; explicit links must identify actual
existing target IDs. Current administrators matching username and viewers matching
username plus exact password retain their existing attributes. New identity
collisions follow native collation rules; device/activation conflicts block import.
Preview exposes table/field/count/error metadata, never row samples/passwords.

Imported streams receive no server assignments and cannot auto-start. Direct
source/proxy flags, recording, automatic restart and custom command attributes
are cleared/excluded. Infrastructure and current stream processes are untouched.
Review imported records and assign their servers before enabling them.

## Applying safely

### Xtream Master

The `xtream_master` profile recognizes the legacy Xtream account tables together
with the Master code and pool signature. The customer can select it explicitly.
Its tables form one conversion unit; partial manual mappings use another profile
instead of silently dropping the code dependencies. `features.profiles` advertises
the capability; deploying the GUI alone does not add it to an older MAIN.

Master preparation creates separate private SQLite normalization/index files on
MAIN. It never edits the uploaded SQL, original staging, source database, or the
target during preview. Large content and duplicate-code groups are streamed with
disk indexes. The normal conversion validates every result and reference after
normalization and retains the existing backup, transaction and receipt protocol.

The preview includes unique/duplicate code counts, frozen/recovered subscriptions,
recovery entities, excluded types, aggregate issues and at most 60 source row IDs.
It never contains activation-code values, stream URLs, hashes or passwords.
Unsupported tables and source field names are listed explicitly. Sensitive vendor
keys, live state and custom infrastructure remain excluded.

Resolution policies default to stopping for review:

- `code_conflicts`: `block`, `code_active`, or `code_grand`. Identical records
  unify. An explicitly preferred table wins conflicting records; within that
  priority the latest update, then highest legacy row ID, wins. Differences in
  batch duration, output formats and connection limits also count as conflicts.
- `missing_categories` and `missing_series`: `block` or `recover`. Recovery makes
  labelled placeholders, without guessing titles or fetching third-party data.
  Category recovery separates live/movie/series namespaces. Extra category joins
  and episode grouping retain their relationships.
- `missing_subscribers`: `block` or `recover`. Activated-code recovery requires
  credentials and an exact positive expiration. Existing source subscriptions
  retain their expiry; conflicting code/subscription credentials or expiration
  block the plan. Native identities retain existing target attributes as usual.
- `unsupported_content`: `block` or `skip`. Excluded records remain in the
  uploaded backup. Missing actual episode streams cannot be reconstructed.
- `episode_numbers`: `metadata` or `sort`. A verified episode field takes priority;
  legacy ordering becomes an episode number only with the explicit `sort` choice.
- `device_bindings`: `block` or `reset`. Master hardware identifiers are not
  silently treated as Horus device identifiers. Their reset must be selected;
  clients then enroll using the native Horus flow. Proprietary Master player
  protocols, tokens, device sessions and their API implementations are not migrated.

Regular and Master packages use separate identifier namespaces. Batch-specific
duration, unit, bouquets and connection limits become dedicated packages. Unused
codes receive fresh companion credentials, a NULL expiry, a disabled line and an
unstarted code. Activated markers prevent restarting the countdown; missing
historical activation times use a reported nonzero marker without extending the
subscription. Unknown purchase cost remains zero so imports cannot fabricate a
credit refund. Source permissions are restricted to known Horus permission keys.

Every resolution and issue count is bound into the plan hash. Changing a policy
hides the confirmation form until the customer generates another preview.
Default blocking decisions cannot be bypassed using an apply request.

This profile accepts the existing SQL/archive upload flow; it is not an arbitrary
remote-MySQL execution endpoint. For a live-source extraction, use a read-only
account, TLS or a private SSH tunnel, and a consistent UTF-8 dump with quick reads,
no table locks, routines, triggers, views or events. Export the selected business,
Master code/pool/package and output/category-join tables to private MAIN storage.
Do not put connection passwords on command lines or pull a customer dump onto GUI.
All supported tables must be taken in one consistent snapshot.

Validation uses anonymized compatible fixtures in a disposable MariaDB listening
only on a private UNIX socket. It covers conflicts, package namespaces, activated
and unused codes, date preservation, orphan recovery, privacy, idempotency,
rollback, larger staged inputs and real HTTPS/browser flows in four languages.
It does not claim live-source migration or unchanged compatibility with Master
applications. Real source decisions and a full staging preview precede production.

Apply requires an authenticated subscribed setup session, same origin, CSRF,
current setup password, displayed `IMPORT JOB_ID` phrase and matching plan hash.
The gateway derives ownership from its binding; MAIN further binds it to the
signed runtime grant. Setup/reinstall and imports cannot be queued concurrently
through the customer center. An unavailable MAIN does not silently clear an
unresolved apply barrier.

The MAIN worker checks schema/target fingerprint, validates allowed InnoDB tables
without triggers/foreign keys, obtains the common backup/restore lock, creates a
native SQL safety dump and verifies its checksum **before** DML. Prepared inserts
and reference updates run in one MySQL transaction. Failure rolls back all DML.
A receipt committed with the rows prevents duplicate retry after a lost response
or worker crash. No existing business row is updated. Fingerprints and preserved
identities are checked again at apply; a changed target can require a new preview.

A detached low-priority fixed CLI coordinator drains the MAIN queue without
browser polling. It serializes conversions, uses job locks, retains safe error
codes and resumes interrupted work. A crashed apply is reconciled using the DB
receipt. Backup/restore operations share the existing native lock. The service
exports only `MigrationService::request`; factories/CLI workers are inaccessible
over RPC. No arbitrary shell commands, upload paths or SQL execution endpoint exist.

## Deployment and validation

Deploy matching GUI source, MAIN migration classes/CLI command, updated
`BackupArchive.php`, and both runtime service policy files. Regenerate GUI service
proxies with the normal package builder. MAIN PHP requires PDO MySQL, PDO SQLite,
Sodium, zlib, iconv and ZipArchive for ZIP. An old MAIN returns update-required;
the portal never upgrades or reinstalls it automatically.

Back up GUI source/registry/key/lifecycle state before a production deployment.
Preserve MAIN data and existing backup/import directories. Validate Nginx before
reloading its configuration; do not restart media, MySQL or Redis to add the UI.
An open runtime session retains its old policy until reconnecting. Publish source
to GitHub after QA; production publication is a separate step.

Automated acceptance:

```
php -d memory_limit=512M tests/migration-reader.php
php tests/migration-contract.php
python3 tests/migration-mysql.py
```

The last command starts a disposable MariaDB with private datadir/UNIX socket and
`--skip-networking`; it never uses the system/customer database. It covers all
four profiles, remapping/preservation, 1001-row rollback/retry, coordinator jobs,
and an HTTPS signed-runtime gateway with real background workers and SQL safety
dumps. The adapter is test-only and is never a native route. Browser acceptance
is separately documented in the delivery report. Do not put SQL dumps, private
fixtures, credentials, runtime state or compiled binaries in Git.

GitHub CI also runs `tests/migration-browser.cjs` with pinned Playwright Core and
the same disposable HTTP fixture. It verifies an initially empty manual mapping,
source names such as `constructor`/`__proto__`, explicit links added to an empty
reference map, actual imports and 60 language/viewport/page layouts. Empty PHP
arrays are normalized to dictionaries before editing; named mappings must survive
JSON serialization. The browser driver accepts only a loopback fixture origin.
