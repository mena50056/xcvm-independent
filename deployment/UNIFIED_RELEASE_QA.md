# Unified suite acceptance — 2026-12-03

Candidate: `v0.1.0-lab.14`. Executable source tested:
`77f7caa3d83fb5193a3a408c17852be6ec79b724`.
Baseline: `v0.1.0-lab.13`, source
`979a6ac7bf3c8433efe015bb05190b6db51efb38`.
This is a private QA candidate, not a published release or an activated customer
catalog. No production server or customer dataset was changed.

## Environment and scope

Five dedicated KVM guests ran Ubuntu 22.04 amd64 on a private bridge: two MAINs,
an existing native LB, a fresh native LB and another LB installed after updating
the older MAIN. Each guest had 2 vCPUs and 1 GiB RAM. The original full GUI ran
in a separate, dedicated PHP-FPM/nginx environment with two isolated tenants.
SSH host keys were pinned. HTTPS clients validated the private test certificates;
the service tests did not disable certificate verification. All media and account
fixtures were synthetic. VM state, credentials, SQL, private receipts and binaries
remain outside Git and were retained for inspection.

The suite builder used one clean committed source checkout for MAIN, LB, hosted
MAIN, GUI and both update payloads. Its verifier checked shared source identity,
checksums, embedded LB identity and the absence of GUI controllers/views on the
headless MAIN. It rejected independently checksummed but mixed source fixtures.

## Customer setup and native installation

| Check | Observed result |
| --- | --- |
| Customer setup flow | Actual HTTPS client-center login, prepare, pinned host identity approval, plan approval, install and connect completed. These lifecycle actions used the real API, not browser clicks. |
| Fresh MAIN | Candidate installed with a new administrator and identity, Redis handler/cache enabled and local hosted readiness available. The full original PHP GUI executed on the GUI host. |
| MAIN change | A tenant connected to either owned MAIN through the customer workflow without reinstalling the previous MAIN. |
| Tenant ownership | A second tenant was refused with `SERVER_ALREADY_ASSIGNED`; MAIN identity remained unchanged. |
| Native LB install | The real PHP button adapter ran as the application account, verified SSH/TLS and enrolled both baseline and candidate LBs. No PHP or MAIN database credentials were installed on the native LB. |
| LB after MAIN upgrade | A fresh LB installed from the updated MAIN received candidate 14 through the verified installer selection, although that MAIN's original image was baseline 13. |
| Playback and controls | Real native start, stop and start-after-stop passed. Generated M3U links delivered valid MPEG-TS packets and HLS manifests/segments from the assigned LBs. |

The initial baseline installation exposed automatic package restarts terminating
the transient installer. Candidate 14 reports required restarts using
`NEEDRESTART_MODE=l`; its actual fresh install completed. An unrelated official
Ubuntu download timeout during a baseline LB attempt left no enrolled service;
that partial QA directory was retained separately and the retry completed.
The first command against a newly enrolled LB preceded initial replica sync and
was refused with `REPLICA_UNAVAILABLE`; the repeated control test after sync
passed. This report does not claim immediate playback before replica readiness.

## Update and rollback

The actual MAIN updater applied 13 → 14 using the built private assets. Only
artifact transport was redirected to the fixed private files: extraction,
checksums, PHP lint, privilege boundaries, service handling, writes and HTTPS
health were real. A public GitHub release download was not exercised.

The update preserved hashes of selected business fields across ten tables plus
the MAIN master key. Fanout, signal, MariaDB and Redis service PIDs were unchanged.
The hosted web worker and management broker were quiesced for changed code and
reopened against consistent source. Headless MAIN retained no admin/reseller MVC.
The matching LB installer selection advanced only after MAIN health succeeded.

A private candidate made the actual local readiness route return HTTP 503.
Automatic rollback restored the previous router bytes, effective version and
installer selection in about 21 seconds. The same business/identity hashes and
non-web PIDs remained unchanged. The failed version was not committed.

The native LB updater also applied 13 → 14. These candidates use the same pinned
native executables: their checksums, node identity, agent/fanout PIDs and running
FFmpeg PIDs stayed unchanged. This does not qualify an untested replacement native
binary. Root integration tests separately covered protected paths, unchanged-file
handling, malformed archives, corrupt installer selection and rollback after a
final version-publication failure; their small inert ELF fixtures were never run.

An older deployed root updater still needs the reviewed worker installed through
an operator-controlled bootstrap. Code-only updates do not upgrade that worker,
change database schemas, replace MAIN binaries or execute downloaded hooks. See
[the suite deployment boundaries](UNIFIED_RELEASE.md).

## Backup, recovery and clean reinstall

The native backup service produced SQL and its SHA256 seal on MAIN. Its restore
verifier accepted 87 tables in a separate migration database, preserved a test
subscription expiry and left the imported test stream unassigned. A corrupted
copy was refused. Current business rows did not change; no copy of that SQL was
stored on the GUI host. The separate recovery database was retained until the
explicit QA reinstall, which included it in the MAIN-local recovery snapshot.

A private fault was injected at the installer entry point after the real
customer reinstall had backed up and cleared the owned MAIN. The lifecycle
worker automatically restored its SQL, original master identity, business row
counts, tagged content and services. The client center reported `rollback=true`.
An earlier fault at module import was rejected before mutation; it was not counted
as a rollback test. The proper QA catalog was restored after fault injection.

A subsequent clean reinstall from source 77f7caa completed through the same
customer workflow. MAIN had a new identity/admin, zero streams and zero viewer
lines. The pre-reinstall SQL, tagged prior data, size/SHA256 seal and private file
permissions were verified on MAIN, and its services were active. Old roots,
recovery SQL and diagnostic logs were retained on MAIN, not on the GUI host.

## GUI outage and reboot recovery

With actual TS playback open, the dedicated GUI PHP-FPM group was suspended and
the MAIN private management service stopped. GUI unavailability was confirmed.
The existing viewer read 15,040 bytes and a newly authorized viewer read 3,760
bytes while both management components were down. Producer PIDs stayed unchanged.
Both components were resumed and the original GUI returned successfully.

The upgraded MAIN and both of its LBs were rebooted. Boot IDs changed while MAIN
master identity and stable LB key/identity fields remained unchanged. Both LBs
resumed the synthetic stream automatically; TS, HLS and start/stop tests passed
after reboot. The first baseline reboot attempt exposed a QA source script kept
under the application's temporary directory. It was moved to a dedicated
persistent fixture directory before the successful repeat. This was a test-fixture
correction, not a customer media migration. Final checks confirmed active services,
verified TLS and MAIN MySQL/Redis/cache readiness.

## Browser review and follow-up — 2026-12-03

The manual private-certificate step was completed by the user. Interactive
review used the isolated HTTPS GUI through the browser control tool at desktop
1440 × 1000 and mobile viewports 390 × 844 and 320 × 740. These are browser
viewport checks, not tests on physical phones or an exhaustive review of every
role/page.

The client center was reviewed in English, Arabic RTL, French and Spanish,
including login, overview, MAIN setup, task history, migration upload and account
forms. Its mobile navigation now shows all five sections in a grid. Account
labels/values stack on narrow screens instead of squeezing French dates and
identifiers into a few pixels. No document-level horizontal overflow remained
on the checked narrow views; the normal desktop layout was retained.

The original GUI review covered login, dashboard, live-stream table and server
filter, expanded mobile row details, sidebar search/open/close, server/cluster
tables, add/edit stream forms and backup status/table. Wide infrastructure tables
retain their own horizontal scrolling. A clearly tagged, unassigned test channel
was created and edited through the actual browser form; its stored notes and zero
server assignments were checked on MAIN. No test channel was started by that save.

Two browser-triggered backup runs completed and displayed verified checksums.
The newest-local-backup card now updates from the refreshed table response after
creation, without reloading the page or discarding unsaved settings.
Only local `backup_` runs qualify; restore safety copies and remote-only entries
do not replace the summary. The navigation toggle now has an accessible label.
A closed theme-color picker retained desktop coordinates after resizing and
extended the mobile document. Closed-picker positioning was fixed; the populated
dashboard was rechecked at both mobile widths, with no page-level overflow.

The apparent missing stream assignments were a private fixture error: root
sources had been seeded with parent `0`, whereas the native grouped table expects
`NULL`. Only the tagged synthetic rows and their private seed helpers were
corrected. Native table rendering and server filtering then showed the actual
running nodes. No production assignment or table query was changed for this.

The browser review also exposed stale connection counters after reboot. The
monitor could start before MariaDB, exit successfully during database bootstrap,
and remain stopped under `Restart=on-failure`. The fresh service generator now
orders monitor and fanout sync after MariaDB/Redis and uses `Restart=always` for
these persistent daemons. Effective equivalent drop-ins were applied only to the
two QA MAINs, retaining their original units. Both were rebooted: monitor, sync
and signal services recovered and Redis samples were fresh (about one second).
With MariaDB deliberately stopped on the empty QA MAIN, the real monitor retried
its clean bootstrap exit and resumed sampling when MariaDB returned. The GUI's
counter warning subsequently disappeared while its statistics timestamp advanced.
The earlier reboot acceptance did not cover this daemon startup race; these
follow-up results supersede that part of the earlier service-readiness claim.

Follow-up executable/UI source: `785d380` (plus the documentation-only receipt
that follows it). Relevant syntax, backup-integrity, static HTTP validator,
installer-manifest and service-generator checks passed. The earlier complete
source workflow also passed all jobs:
[GitHub Actions run](https://github.com/mena50056/xcvm-independent/actions/runs/47185302415).
Final-source build verification and CI are recorded separately at delivery.

The original update/rollback and native media binaries did not change in this
follow-up. Existing installed MAINs require an operator-reviewed service-unit
bootstrap; code-only updates intentionally do not rewrite root-owned units. The
new `configure.py` also changes trusted installer helper identity, so an older
MAIN must receive compatible reviewed helpers before accepting its matching node
installer. See [the deployment boundaries](UNIFIED_RELEASE.md). No release,
installer tag or production catalog was published by this QA work.

## Production activation — 2026-12-04

The owner separately authorized deployment of the verified private suite built
from `eae9a96e896893f3b23059c72de03834226d0a15`. Its source workflow passed all
four jobs in [GitHub Actions](https://github.com/mena50056/xcvm-independent/actions/runs/47203454359).
This section records production checks; the preceding rollback, destructive
reinstall, reboot, outage and browser tests remain isolated QA results.

Before deployment, the existing MAIN's source/private state and service
configuration were archived. Its SQL backup was sealed and checksum-verified on
MAIN. The GUI host retained its original source, configuration, registry backup
and consistent SQLite snapshots for manager/lifecycle recovery. Customer SQL was
not copied to the GUI host. Deployed source was checked for conflicting local
edits before replacement. All 15 suite artifacts were verified after transfer.

The existing hosted MAIN received the code-only update with its reviewed
root-owned updater/installer-helper bootstrap and monitor/sync service drop-ins.
All 5,563 MAIN business payload files matched their checksums afterwards. The
effective update version is `v0.1.0-lab.14`; the original installation/runtime
metadata stays at its baseline because MAIN binaries were not replaced. MySQL,
Redis, fanout, signals, monitor and fanout-sync PIDs stayed unchanged. The update
timer was restored and both persistent sampling daemons report `Restart=always`.

The native LB image was published to MAIN's identity-bound installer selection.
The actual application-account `releasePlan()` selected version 14 and its
verified package. There was no registered production LB: this publishes the
installer for future LBs and does not claim an existing LB was upgraded.

The GUI's verified 6,527-file source was switched while its dedicated FPM and
management workers were stopped. Its original source was retained. The private
customer catalog now selects the matching verified headless MAIN image. Catalog
validation uses the lifecycle service's own PHP configuration; HTTP readiness
allows for the dedicated FPM socket to become ready after start. HTTPS login,
client center, manager session API and all four language resources returned
success. Ollama and nginx PIDs were preserved.

Authenticated checks covered the original GUI dashboard, streams, servers,
cluster and backups pages, the live statistics API, MAIN-specific uptime and
the MAIN-local backup table. Client-center login, its existing MAIN binding and
migration feature discovery also passed. No new installation, SQL restore,
MAIN reboot or deliberate production outage was performed for these checks.

The existing MAIN contained no customer streams or viewer lines. A clearly
tagged temporary synthetic source/channel/subscription exercised actual start,
TS media, HLS playlist and segment delivery, stop and restart playback. Redis
and the monitor observed the connected viewer with a fresh sample. The temporary
records were removed, their source service stopped, and caches refreshed.
After cleanup and GUI login checks, all 21 protected business-table fingerprints
matched the pre-deployment snapshot. MAIN identity/management keys and GUI
customer/owner accounts, subscription and binding files also matched their
pre-deployment hashes. The sealed SQL backup remained valid on MAIN.

Private receipts and recovery archives stay outside Git. The public installer
tag and GitHub Releases were not changed by this deployment. Documentation
commits after `eae9a96` do not change the deployed suite's recorded source identity.
