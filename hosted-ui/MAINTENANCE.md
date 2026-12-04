# Signed customer updates and software recovery

The customer center coordinates compatible MAIN, native LB and tenant GUI
updates. A customer selects a verified release or an available recovery point,
confirms the action with the account password, and follows a durable job.
Execution continues in root CLI workers after a browser tab closes. The HTTP
process never receives a signing key, machine SSH key, privileged path or hook.

English is the default; the same workflow is available in Arabic RTL, French
and Spanish. This feature extends the existing client center and installer.
It does not fresh-install or reset an existing MAIN.

## Root-verified customer confirmation

The tenant PHP pool owns its request MAC, worker public key and account snapshot.
Those files authenticate the tenant envelope; they cannot authorize root work by
themselves. Maintenance requests, MAIN plan confirmation and setup-password
changes include a separate ephemeral password proof sealed to the root worker.
The proof binds a protocol domain, request ID, panel, actor, canonical account
session version, operation, exact data SHA256 and timestamp. Reusing a proof
with a different request, target or operation is rejected.

The root worker verifies the current password against the private central
registry, independently of any pool-owned password hash. Failed proofs share a
root-private SQLite limit of ten attempts per panel/account in fifteen minutes.
Neither plaintext confirmation passwords nor proof ciphertext enter root job
documents, public results or logs. Existing matching durable receipts can be
replayed without repeating a mutation; account export recovery still works
after password rotation. Legacy pending password changes without root
confirmation cannot create a new registry password mutation.

## Trust and package boundaries

`deployment/build_signed_release.py` signs an already verified private suite
from one clean committed checkout. Source must be committed before the signed
build, so all artifacts have a reviewable common source identity. Building or
verifying a package does not publish it to GitHub Releases or activate a catalog.

The Ed25519 signature covers the exact canonical `horus-release.json` bytes.
`horus-release.sig` is a detached 64-byte signature. The manifest binds the fixed
repository, source commit/fingerprint, version, release sequence, issue/expiry
times, signing-key fingerprint, compatible starting versions and exact artifact
filenames, sizes and SHA256 values. The release ID is the SHA256 of that canonical
manifest; it is not a caller-supplied mutable tag.

Only these artifact roles are accepted:

| Role | File |
| --- | --- |
| MAIN manifest/payload | `xcvm-independent-update.json`, `xcvm-independent-update.tar.gz` |
| Native LB manifest/payload | `xcvm-independent-node-update.json`, `xcvm-independent-node-update.tar.gz` |
| Future LB installer | `xcvm-independent-node-linux-amd64.tar.gz` |
| Tenant GUI | `horus-full-ui.tar.gz` |
| Fixed privileged bootstrap | `horus-maintenance-bootstrap.tar.gz` |

Public trust is installed independently by the operator. A release cannot
supply or replace its own trusted key. The trust policy pins key fingerprints,
validity windows, revocation and a minimum sequence. Unknown/revoked keys,
expired manifests, modified artifacts, duplicate JSON keys and unexpected archive
members are refused before an application update begins. There is no arbitrary
post-install command, shell hook or database migration in this format.

The per-host sequence high-water mark is outside software checkpoints. New
release envelopes must advance it; restoring an older authorized software
checkpoint does not lower it. Retrying a terminal job returns its existing
result. An owner may start a new job for the same immutable, still-valid signed
release after a safe failure or software restore, when the installed version is
again one of its supported starting versions. Equal sequences naming a different
envelope, lower sequences, expired/revoked releases and already-installed versions
remain blocked. This allows self-service retry without trusting a replayed HTTP
request or reducing the protected high-water mark.

## One-time operator enrollment

Enrollment is an infrastructure operation, separate from customer actions:

1. Review the root worker code, choose the offline signing key and install its
   public trust policy independently on the GUI coordinator and component hosts.
   Keep the signing private key outside source checkouts, release directories,
   runtime hosts and Git.
2. Install dedicated machine SSH identities and an independently verified
   `known_hosts` file. Targets, ports and identity files belong to protected root
   configuration. SSH ignores ambient agents, alternate identities, proxy jumps,
   forwarding and connection multiplexing.
3. Give each customer a physical GUI application at
   `/opt/horus-ui/tenants/PANEL/app` and its dedicated
   `horus-ui-tenant-panel` FPM service. Use `deployment/tenant_ui.py` to prepare
   and review the tenant pool; separately review/re-pair MAIN's pinned GUI-root
   grant before activation. Account/registry data are retained. The shared GUI,
   manager, lifecycle worker and AI services are not customer update targets.
4. Prepare root-only per-host configuration, then review the default plan from
   `deployment/setup_maintenance.py --config PROPOSAL --out CONFIG`. Explicit
   `--apply` enrolls it after validation. Root/private path checks apply to
   configuration, trust, state, catalogs and their ancestors. The signing private
   key is not an enrollment input.
5. Enroll the GUI coordinator against the existing registry, lifecycle state
   and tenant snapshots. Pin MAIN's instance, all enrolled eligible native LBs,
   each node's identity and the correct tenant GUI configuration. An enrolled LB
   missing operator SSH configuration blocks the operation instead of being
   silently skipped.

Enrollment installs the permanent signature-enforcement kernel before creating
software checkpoints. Signed-mode markers also gate the legacy MAIN and LB
updaters; their old HTTP buttons cannot bypass signature verification through a
checksum-only GitHub release. Kernel code, independent public trust and sequence
state are not downgraded by application rollback. Installer helpers and installer
selection are restored consistently with the selected application checkpoint.

The private catalog uses root-owned release-ID directories. Each contains the
signed envelope and fixed artifacts. The coordinator's `current.json` selects a
release ID; changing that index does not itself execute an update. Do not put
these files under a public web root or an application-writable ancestor.

## Transaction and recovery

Before any component changes, MAIN creates a native, checksum-sealed SQL backup.
SQL remains in MAIN's backup directory and is visible through its normal backup
table. Native LBs and the GUI receive only the verified checkpoint receipt,
bound to the expected MAIN instance. They never receive the SQL bytes.

The coordinator updates MAIN, its configured native LBs, then the tenant GUI.
MAIN uses the existing code-only updater; native LBs use the existing two-binary
updater. The GUI validates its complete source manifest, stops only the tenant's
dedicated FPM service, switches its physical application directory and checks
its fixed HTTPS readiness endpoint. Customer credentials, MAIN identity,
subscription, pairing and business database are not update payloads.

Each component has a durable root journal and a software checkpoint before
mutation. A health failure restores the previous software and checks it again.
If a later component fails, completed components return to their own pre-job
checkpoints. A user-requested restore also makes a fresh MAIN SQL backup and a
pre-restore software checkpoint, so a failed restore can return to the state that
existed before it. GUI checkpoint sources remain available for subsequent recovery.

Software recovery does **not** import an old SQL dump or replace current customer
records. The SQL backup is retained for a separate, explicitly authorized data
recovery operation. Schema-changing upgrades require a future migration design;
they are refused by this updater.

Native executables with identical hashes are not rewritten or restarted. A
changed native executable is restarted by its existing updater, which can affect
viewers on that service. This implementation does not promise zero-downtime
replacement of arbitrary native binaries. GUI availability is outside normal
MAIN/LB playback paths; outage continuity is tested separately with actual media.

## Durable authorization and concurrency

The center checks the signed-in customer's active account and password before
queueing. Root workers recheck account version, subscription and MAIN binding
before stages. Changed transport pins, tenant routes or instance identities are
refused. Requests have immutable identity/target digests; reusing an ID for a
different operation or release is rejected.

An instance-bound MAIN lease spans the entire multi-host transaction, including
node and GUI stages. It prevents imports and incompatible maintenance from
changing the database while the operation is active. A lost SSH reply is an
unknown outcome, not a successful update: the coordinator resumes the same host
job and checks its durable journal. Already committed components are not applied
twice. Partially changed components recover their own checkpoint.

A host records whether software mutation has started before executing it. A
failed preparation can report the component as unchanged only with that explicit
root-owned proof and a matching request identity. An absent checkpoint or a
failed restore is never treated as successful recovery. Unchanged components
are recorded separately from components whose restore actually succeeded.

The public job states distinguish running, recovering, failed with a verified
rollback, and `needs_attention` when a safe result cannot be established. The
lease remains active while recovery or operator attention is required. Terminal
cleanup releases only that job's lease. Account revocation stops new stages;
root cleanup/rollback still completes its existing recovery duty.

## Client API

All routes are relative to the tenant prefix. They require the existing secure
client-center session; expired/revoked accounts cannot use them.

- `GET /control/api/maintenance/status` returns a safe status projection: current
  MAIN/LB/UI versions, verified release compatibility, available software
  checkpoints, current job and history.
- `POST /control/api/maintenance/request` requires JSON, same origin, the session
  CSRF token and `account_password`. Input selects `operation: "update"` with
  `release_id`, or `operation: "restore"` with `checkpoint_id`, plus a stable
  hexadecimal `idempotency_key`.

The server derives the actor, tenant, binding, target hosts and all privileged
paths. The response contains a request ID, not an SSH credential. Root worker
output is filtered before customer publication: SQL paths, connection secrets,
raw driver errors and private checkpoint content remain private.

The installed per-host CLI is an operator diagnostic interface:

```sh
python3 deployment/maintenance_runtime.py --config CONFIG inspect
python3 deployment/maintenance_runtime.py --config CONFIG status --job JOB_ID
```

It also supports `checkpoint`, `apply` and `restore`. The root coordinator owns
those mutation calls, pinned transport and verified MAIN receipt handoff. A
browser cannot select a config file or invoke the CLI directly.

## Validation and acceptance

Unit/state-machine checks use actual OpenSSL Ed25519 signatures, root-protected
temporary files, artifact checks, durable journals and authorization subprocesses.
Host services/network/database adapters are replaced only in focused transaction
tests. Those tests cover tampering, replay, locks, identity isolation, interrupted
outcomes, restore rollback, lease cleanup and preservation of existing records;
they are not evidence of live playback or real service restarts.

The acceptance record for this change is completed separately from disposable-VM
receipts: actual MAIN backup/seal, signed MAIN/LB/tenant GUI update, induced health
failure, recovery, existing/new viewers while the GUI is stopped, and desktop/
mobile interaction in all four languages. Compiled artifacts, QA signing keys,
customer data, SQL and private diagnostic receipts stay outside Git.

Production activation remains a separate authorized step after source checks,
GitHub push and acceptance review. This document does not assert that the new
maintenance system has been enrolled or deployed on production hosts.
