# Client workspace — isolated acceptance

The client center provides Overview, MAIN server, Tasks and Your account, in
English by default plus Arabic RTL, French and Spanish. The guided setup keeps
SSH identity approval, execution-plan approval, current-MAIN reinstall validation,
encrypted SSH credentials and MAIN-local backups. Request receipts distinguish
queued from processed commands. Recent history contains at most 20 panel-scoped
tasks and excludes installer secrets and native administrator credentials.

Setup-password changes require the current password, session, CSRF and origin.
The root worker persists a hashed-password request in the existing lifecycle
SQLite database and applies it through an idempotent registry receipt. Export
failure is recoverable; a later owner reset cannot be overwritten. Old setup
sessions are revoked; MAIN accounts, subscriptions and streaming are unchanged.
Active provisioning blocks password changes. Native-credential acknowledgement
remains available to the same account after password rotation.

The client sees its own bounded monitor projection. A configured address, stale
sample or previous MAIN observation cannot become verified current health.
Current binding is taken from the canonical exported account, independently of
older setup-task history. Owner notes, incidents, grants and SQL contents do not
enter the customer projection.

Passed with the full PHP GUI runtime:

- New account tests: stale authorization, active-task conflict, password rotation,
  idempotency/conflicts, cross-panel rejection, interrupted export recovery,
  owner reset supersession, secret filtering and unchanged subscriptions/MAIN.
- New client-health tests: per-tenant isolation, private files, no grants/owner
  data, rebinding invalidation and stale observations.
- HTTPS gateway tests: authenticated access, CSRF/origin, password confirmation,
  sealed queue, session-scoped completion, old-session revocation, new-password
  login, rate limits and no MAIN call during a password change.
- Existing manager/security/HTTP/deployment/recovery, lifecycle/remote/registry,
  consistent-registry-backup and all UI-runtime regression suites.

Real browser QA used the isolated tenant FPM and a clearly labelled PORTALQA
client. A root-only fake lifecycle driver exercised the real encrypted queue,
registry and state machine without SSH or production network calls. Install,
two-step approval, wrong phrase rejection, reload/resume, masked/copyable receipt,
password change/restore, stale session, post-rotation acknowledgement, replacement,
reinstall cancellation/failure/success and backup-result display passed. This
acceptance does not claim a new physical-VM installation: the SSH installer itself
is unchanged and its existing remote regression suite passed.

All four pages passed 1440/390/320 px checks in all four languages, without
horizontal overflow, JavaScript errors or HTTP 5xx responses. Stale observations
and needs-attention states were also checked. No credential was persisted to web
storage. The QA password and prior service states were restored, all pre-existing
QA panels retained, and PORTALQA left with a loopback TLS backend. A consistent QA
source/configuration/registry/worker backup was taken before changes. Production
was not contacted or published by this feature task.
