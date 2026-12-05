# Signed maintenance production deployment — 2026-12-04

Status: **COMPLETE** for the production scope recorded below. The signed
customer-center update, backup verification, media observation, browser review,
synthetic-fixture cleanup, and final checks passed. Closure was verified on
December 5, 2026.

## Provenance and delivery boundary

- Accepted executable source: `f6ed81d44bcf915c64150774eb6e356abc6f7356`.
- Source validation: [CI run 47339798576](https://github.com/mena50056/xcvm-independent/actions/runs/47339798576).
- Production release sequence: `1`.
- Production release ID: `87b06e83d0398f2a5fb65122aa234ed05bb92585c9caacdffb9dfb0bb5df9d3f`.
- Production public signing-key fingerprint: `c7abcb03d9648b3f3f4f71da9a5eeffd07533dcb8234283c09cdb03dcd2147d3`.
- GUI artifact SHA-256: `2732870f54de8f79dc31f2a62e6bb3e66077b75b15059b43d2af382486525800`.

The accepted payload was independently signed for production. The production
key is distinct from the isolated QA key. The private signing key stayed in
local operator signing storage and was not uploaded to either server or Git.
The production catalog was explicitly activated after enrollment checks. No
public GitHub release, tag, or public installer pointer was changed.

The separate [isolated QA acceptance record](MAINTENANCE_ACCEPTANCE.md) covers
update, software restoration, rollback, fault injection, and GUI outage tests.
Those tests must not be represented as production executions.

## Production scope and backups

| Component | Scope | Recorded result |
| --- | --- | --- |
| MAIN | `64.177.61.120` | Effective source v14 to v15 through the signed customer job. |
| GUI | `45.32.215.115`, AZIPTV | Operator source moved to the accepted v15 source; physical tenant updated from v14 to v15 through the signed job. |
| Load balancers | No registered LBs in the production topology | Signed future-installation artifact selected and published locally on MAIN; installer and helper hashes verified. No existing LB upgrade is claimed. |
| MAIN backup | Before deployment mutations | Verified, checksum-sealed SQL backup of 131,210 bytes, plus source, private state, and service configuration retained on MAIN. |
| GUI backup | Before deployment mutations | Source, configuration, registry, and consistent management SQLite snapshots retained on GUI. |

Customer business SQL was backed up on MAIN and was not copied to GUI. Private
receipts retain the backup locations and verification details; credentials,
backup contents, and private identity hashes are excluded from this report.

At the initial inventory, the customer database contained no streams, viewer
lines, bouquets, or registered load balancers. A bounded synthetic media fixture
was subsequently added solely for this deployment test. After ownership and
external-reference checks, only its exact stream, viewer line, bouquet, category
(IDs `4`), and owned references were removed. The source service was not
restarted; its failed state was reset and its files removed.

All 21 selected nonfixture business-data fingerprints were preserved through
cleanup and exactly matched the original predeployment baseline. Six protected
native process identities and the protected system identity also matched. A
fresh Redis sample was one second old and showed zero users and connections.
A new clean MAIN SQL backup of 131,246 bytes was checksum-sealed and verified;
the original predeployment backup was retained.

## Enrollment and GUI transition

Production public trust and signed catalog artifacts were verified on both
servers. GUI verified all seven fixed artifacts; headless MAIN verified its
required four-artifact role subset plus the signed envelope. Unused GUI and
native-LB payloads were not copied to MAIN.

Maintenance enrollment preserved existing identities, bindings, accounts,
passwords, worker keys, and service configuration. The machine SSH key on GUI
was restricted on MAIN to the GUI source address, with the MAIN host key pinned
through the previously trusted connection. Existing authorized keys were kept.

AZIPTV was moved from the shared operator application to a dedicated physical
tenant root. Only the existing MAIN grant's `ui_root` changed; its key, access
code, origin, peer, and identity were preserved. The v14 tenant was activated
before replacing the operator application with the accepted v15 source. The
native tenant was then updated through the signed customer-center transaction.

The existing PHP 8.3.37 native and lifecycle runtimes were preserved. The root
lifecycle service was restarted once with the existing protected INI and an
empty queue. Enrollment did not rerun lifecycle setup, regenerate credentials,
or create an additional one-shot worker. During the operator source switch,
only the supervised GUI/manager/lifecycle services and dedicated tenant FPM were
restarted; nginx and Ollama process identities were preserved at that step.

## Actual customer-center update

The real AZIPTV maintenance page was reviewed in the browser with the existing
administrator account. It showed MAIN v14, interface v14, the verified production
signature, the production release ID, and no registered load balancers. The
administrator password was confirmed in the normal form, and the update was
submitted once through the customer-center UI.

| Evidence | Recorded value |
| --- | --- |
| Job | `f7ef4d4177cc427176ebb3ce1af608e5` |
| Durable terminal status | `succeeded`, phase `completed` |
| Completed components | `main`, `gui`; progress `2/2` |
| Release | Production sequence 1 / release ID recorded above |
| Backup | Verified; location MAIN |
| Error / rollback | No error; rollback not used |

The root SQLite job record and coordinator journal agreed on the terminal
result. The installed/runtime metadata from the original MAIN installation is
not used as the effective source-version marker for this code-only update.

The production customer center was reopened on December 5 over native TLS. It
showed MAIN v15 and interface v15 ready, the verified production signature and
release ID, the completed `2/2` job, the verified MAIN backup, and the verified
v14 recovery checkpoint. The recovery review dialog selected the v14
software/configuration checkpoint and stated that live data would be preserved.
It was cancelled using **Cancel plan**, without a password submission or restore
request; no production restoration was executed.

Desktop and 390 × 844 mobile screenshots were visually reviewed. The mobile
document width was 375 pixels within the 390-pixel viewport, no recovery dialog
remained after cancellation, and the browser viewport was reset.

## Live media observations

The test used a clearly marked synthetic channel and viewer rather than an
existing customer stream. Its loopback-only source ran unprivileged under a
bounded service lifetime. It did not require restarting MySQL, Redis, or the
media services during preparation.

| Observation | Window and result | Limit |
| --- | --- | --- |
| First watch: `ef4afeef3d2ee8cd11d0df7741938df9` | Terminal 900-second observation; 238,900 valid TS packets, 75 fresh TS checks, 75 HLS checks; no recorded errors; persistent continuity passed. | Covers the first migration window, not the later signed update. |
| Second watch: `7324f9ebf7267df47cc6f764154cf25b` | Terminal 900.25356-second observation; 239,050 valid TS packets, 75 fresh TS checks, 75 HLS checks; no recorded errors; persistent continuity passed. | Covers the entire actual signed customer-center update. |

The second watch ran from Unix time `1796395109.0966635` to
`1796396009.3502247`. The actual signed job was created at `1796395356` and its
terminal successful update was recorded at `1796395365`, both inside that
window. The persistent stream and all fresh TS/HLS checks passed throughout the
observation, covering the complete signed update. The producer had a bounded
lifetime; its earlier PID does not establish current continuity after the
interruption. The synthetic source and records were subsequently removed as
recorded above.

## Final production closure

| Check | Verified result |
| --- | --- |
| MAIN source | All 5,563 source-file hashes matched the accepted release. |
| GUI source | All 6,540 operator files and all 6,540 physical-tenant files matched the accepted release. |
| Release state | MAIN gate/high-water mark, GUI high-water mark, and selected catalog all agreed on production sequence 1 and the production release ID. |
| Future LB package | Correct signed installer selected and published locally on MAIN; installer and helper hashes passed. |
| Backups | All three SQL seals passed: original predeployment, maintenance checkpoint, and clean post-test backup. |
| Business data and identity | All 21 selected business-data fingerprints matched the original baseline; protected identity and six native process identities were unchanged. |
| GUI management state | Accounts, session versions, registry bindings, and five existing configuration keys matched the immutable backup. |
| Machine trust | SSH route key and host pins matched those used by the executed job. |
| Workers and queues | One supervised lifecycle worker; all queues clear; zero active maintenance jobs and no active lease. |
| Service health | All eight checked GUI, nginx, and Ollama units were active. |
| GUI data separation | No customer SQL dump was present in GUI maintenance state. |

The completed browser transaction, verified MAIN backup, and v14 recovery point
were also read back successfully as recorded above. The final service-health
check establishes active units; nginx/Ollama PID preservation is asserted only
for the earlier operator source-switch observation, not for the elapsed period
through this final closure.

No production SQL restore, forced rollback, reboot, deliberate GUI outage, or
fault injection was performed as part of this rollout. Those disruptive cases
remain covered by the separate isolated QA record. No actual existing LB update
or end-to-end future LB installation is claimed.
