# Customer backup conversion — QA delivery

Added **Move to Horus** to the customer workspace. Compatible Xtream, XUI,
XC_VM and Horus SQL backups have automatic mapping profiles; other compatible
schemas can map tables/fields manually and explicitly link missing references.
English remains default, with Arabic RTL, French and Spanish.

The upload, staging, conversion and pre-import SQL backup stay on MAIN. Uploads
resume with verified chunk replays. Incoming SQL is parsed as literal data and is
never executed. New business rows use generated/remapped IDs; matching current
administrators/viewers retain their original attributes. Server configuration,
keys, active connections, current processes and vendor registry are excluded.
Imported content has no server assignments or automatic start. Preview lists
exclusions, missing dependencies and conflicts without exposing row samples.

Apply requires setup password, CSRF/origin and a job-specific confirmation phrase.
A native checksum-verified safety backup precedes one MySQL transaction. A durable
DB receipt makes retries idempotent. Background work remains on MAIN if the GUI
disconnects. A queue coordinator serializes conversion and drains accepted jobs
without an open browser. Customer provisioning and migration have an explicit
conflict barrier; the existing native backup/restore lock protects apply.

Acceptance on isolated QA:

- Literal parsing, Unicode/quotes/buffer boundaries, unsafe expression/routine
  rejection, private staging, binary excluded tables, bounded gzip/ZIP paths,
  authenticated encrypted Horus SQL, wrong passphrase and decryption size limits.
- Four compatible source profiles against the actual trusted Horus schema in a
  disposable MariaDB using a private UNIX socket and no network listener.
  Verified new IDs/JSON relationships, current admin/viewer preservation, unchanged
  settings/servers/access/cluster tables, no stream assignments/custom commands,
  stale-plan rejection, missing/explicit references and native-collation conflicts.
- Injected failure after 1000 of 1001 inserts: every DML change rolled back, no
  success receipt remained, and retry inserted the full set once.
- MAIN job/chunk scope isolation, prefix mismatch/incomplete rejection, background
  parsing/planning/apply, checksum, phrase, retry, cleanup/cancel and queue draining.
- HTTPS gateway using the real signed runtime Transport and a test-only native
  protocol adapter invoking the actual migration engine/background workers.
  Verified CSRF/origin/password rejection before writes, server-derived ownership,
  native result/out decoding, old-MAIN update-required, real SQL safety dump,
  no uploaded SQL in GUI state, cleanup preservation and setup/import conflicts.
  A real full-schema SQL dump (including excluded infrastructure) parsed successfully.
- Headless Chrome completed upload/reload/history, inspect, automatic preview,
  manual field controls, wrong phrase, real import and confirmed cleanup. All
  five views passed 1440/390/320 px in all four languages (60 layouts), with no
  page JavaScript errors, missing translation keys or horizontal overflow.
  Desktop and Arabic mobile screenshots were visually inspected. No password or
  source rows entered local/session storage; logout cleared form secrets.
- A subsequent unknown-table acceptance case exposed empty PHP arrays being
  treated as JavaScript arrays in manual mapping. Dictionary normalization now
  preserves the selected tables and explicit reference links during JSON encoding.
  The public browser regression tests initially empty maps, prototype-named source
  tables and real linked imports. It runs inside the GitHub migration suite.
- Existing client/lifecycle/gateway, runtime/deployment and encrypted backup
  recovery regressions were checked. Normal GUI packaging regenerates the service
  proxies and includes the new code/documentation.

This is **source/QA delivery, not production publication**. No production MAIN,
load balancer, proxy, media service, database, Redis, Ollama or customer record was
contacted/changed. Existing persistent QA remains preserved; temporary database
and HTTP fixtures shut down after tests. Acceptance uses compatible synthetic
legacy fixtures and actual native schema/dumps; vendor-specific undocumented
formats and every third-party version are not claimed. A matching MAIN update
and PHP capabilities are required before production rollout, as documented in
[MIGRATION.md](../hosted-ui/MIGRATION.md).
