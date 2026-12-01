# Owner operations center — predeployment acceptance

Date: 2026-12-02 (Africa/Cairo). This change was developed and exercised on isolated
QA. Production remains on its previously published owner-security version.

## Delivered

- Operations overview with separate interface/MAIN/subscription states, compact
  status filters, search, paging and shareable per-client pages.
- Client contact/private notes, existing management actions, setup-center links,
  provisioning phase display, observed local backups and incident history.
- A separate root monitor with bounded child processes and concurrency. A slow
  customer does not block other checks or owner HTTP requests.
- Verified TLS and signed runtime connections using existing full MAIN calls.
  The probe issues a GUI HEAD and three fixed read-only MAIN calls. SQL, backup
  contents, SSH secrets and integration grants never enter the owner projection.
- Backup metadata is extracted from the native service-call `result`/`out`
  envelope. A valid null backup, a failed backup and unavailable metadata remain
  distinct; an invalid service envelope cannot become a successful backup check.
- Configurable internal alerts for expiry reminders, expired subscriptions,
  repeated MAIN/interface failures, backup problems, disk space and setup failure.
  Acknowledgement, incident deduplication, closure/reopening, escalation and settings
  history are durable. Policy edits reject stale revisions and replay safely.
- Rebinding invalidates old observations; stopped services, stale projections,
  resumed checks and unavailable metadata do not become falsely verified health.
- English default plus complete Arabic/RTL, French and Spanish text.

## Verification

Passed on the full GUI PHP 8.3 profile:

- Manager creation/renewal/suspension/recovery, authentication/MFA/session and
  deployment regression suites. A failed optional operations projection does not
  stop core provisioning or publication of completed job results.
- `tests/manager-monitor.php`: independent GUI/MAIN/access states, secret filtering,
  incident thresholds/deduplication/acknowledgement, reopened outages, binding
  changes, reminder escalation, stale data, paused/resumed checks, policy revision
  conflicts/idempotency and 1,000-client projection size.
- `tests/manager-monitor-probe.py`: real signed TLS/framed protocol fixture;
  untrusted certificate refusal, denied connection, wrong backend role, redacted
  database failure, oversized frame rejection and healthy-client progress during
  another client's timeout. No production host or system service is used by this
  disposable suite.
- Six HTTP boundary scenarios, including authenticated-only bounded operations
  reads, traversal/unknown-client rejection, owner reauthentication/CSRF and denial
  while a second factor is pending.
- Existing UI runtime access/database/files/jobs/playlists/recovery/Redis/registry/
  streams/uploads/wire and deployment checks, plus lifecycle and registry checks.
- PHP lint, JavaScript syntax and four-language completeness checks.

## Browser QA

The real isolated owner FPM service and monitor were used with a loopback signed
TLS backend representing healthy, refused and failed-backup MAIN responses. Four
clearly labelled QA panels were added; all six existing QA panels were retained.
No customer database was imported or copied. The fixture is not a production IPTV
server or a restore-verification test.

Operations, client pages and settings were checked in all four languages at
1440/390/320 px. No horizontal overflow, JavaScript errors or HTTP 5xx responses
were observed. Existing malicious client text remained plain text. Search and
filters worked beyond cached row state. Browser actions verified expiry with a
healthy MAIN, setup awaiting approval, incident acknowledgement, closure after
recovery, a new unacknowledged outage, backup failure, policy changes/audit,
conflicting edits from two tabs, paused/resumed checks and a deliberately stale
projection. The original monitoring policy and owner password were restored;
the QA owner factor was left disabled after the full MFA regression flow.

## Performance evidence

On the same local fixture, initial publication of 1,000 client projections improved
from approximately 8.6 seconds to 0.07–0.08 seconds by keeping reconstructible cache
writes atomic without per-file fsync. Durable account/credential/queue writes and
SQLite synchronous FULL remain in place. The overview remains below 128 KiB for
the 1,000-client case; details are fetched in bounded batches. Twenty serial cached
status requests measured approximately 4.8 ms at p95 in local browser QA. These
are isolated measurements, not a production capacity claim.

## Publication boundary

The existing source package builder includes the monitor and its safe installer.
An existing deployment needs the updated GUI source and new monitor unit, plus
an owner FPM/worker restart. Customer FPM, nginx, MAIN, media, SQL data and Ollama
do not need modification. Back up registry/manager/owner state and source before
publication; include `monitor.sqlite` using a consistent SQLite backup. Source
push and production deployment are separate actions. No public release was made.
