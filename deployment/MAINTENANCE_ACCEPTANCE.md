# Signed maintenance acceptance — 2026-12-04

**Status: complete for the isolated QA scope recorded below. Production activation was not performed.**

This record covers the private `v0.1.0-lab.15` maintenance candidate from latest
executable source `f6ed81d44bcf915c64150774eb6e356abc6f7356`, for release sequence
`21`. Its verified signed release ID is
`99b6143c50b1586052784b3f703c69faf368e60277b16d5580dc442481e27d8d`.
The tenant GUI artifact SHA256 is
`2732870f54de8f79dc31f2a62e6bb3e66077b75b15059b43d2af382486525800`.
The existing software baseline is
`v0.1.0-lab.14`.

Completed sequence-20 cases below used executable source
`c2706515c0653b77cb9c6726b5ce18f74b78d988`, signed release ID
`7cab1ebb6ccd3389f8798ac564bbd42987f1fc5e9ab484b89ae007eb5059260a`
and GUI SHA256
`B3A7477C241B22BD7B654A4954E21AA75D344BF88259011A5FFB00476B156AC8`.

Completed sequence-19 cases below used executable source
`a4772aa03ab93102d9088c8aa9c9394d141ebf00`, signed release ID
`9795d68647cbcb4cc8dbc4dd039b82b7967a9ceac14e295a29ebaf9e2062bb78`
and GUI SHA256
`59ec9bf6e86e023d55470b4eb811182f24f1a2f473220cd420fcbf603c4d627c`.
The only source differences from sequence 19 to sequence 20 are
`maintenance.js`, its JavaScript regression test and this report. Backend,
root-driver, cryptographic and PHP sources were byte-identical between those
two revisions. Executable changes from sequence 20 to 21 are limited to the
coordinator's exact transient-BUSY reply handling, with corresponding test
changes; this report also changed. Per-host runtime, cryptographic and PHP
sources, and browser JavaScript/CSS/templates are unchanged. The GUI archive
does change because it includes the deployment coordinator and source/release
metadata. The tables below keep actual results for the signed artifacts separate.

This is isolated QA with synthetic accounts and media. No production SSH,
production deployment, public release publication or public customer-catalog
activation was performed for this task. The private QA catalog is separate from
production. Source delivery and acceptance do not authorize production activation.

## Source, package and automated checks

| Check | Observed result |
| --- | --- |
| Executable source | The private candidate identifies the exact source commit above. This acceptance document is not part of that executable package. |
| Exact-source CI | Current sequence-21 [run 47339798576](https://github.com/mena50056/xcvm-independent/actions/runs/47339798576) passed all four jobs: `horus-ui`, `full-gui-runtime`, `verify` and `native-controls`. The earlier sequence-20 [run 47335071992](https://github.com/mena50056/xcvm-independent/actions/runs/47335071992) and sequence-19 [run 47328872345](https://github.com/mena50056/xcvm-independent/actions/runs/47328872345) also passed all four. |
| Signed artifacts | Read-only verification passed the signature and all seven fixed artifact hashes for sequence 21 and for the earlier sequence-19/20 releases identified above. |
| GUI archive | Actual archive/tree verification passed all 6,540 source files for sequence 21 during operator refresh; U5 subsequently applied and verified the sequence-21 tenant GUI. Earlier sequence-19/20 strict parsing also passed 6,540 source files each, including the complete long vendor filename without PAX headers. |
| QA operator refresh | Sequence-21 operator code refresh passed. The old operator kernel was retained; protected accounts, configuration and keys were unchanged. Both tenant applications remained on baseline 14 unchanged. Actual HTTPS session and login checks returned 200. |
| Recovery regressions | The current focused root suites passed 50 coordinator, 11 transport and 44 runtime tests: 105 total. These exercise recovery and BUSY handling; they do not substitute for actual host and playback acceptance below. |
| GUI source permissions | The mode helper covers fresh and resumed apply/restore paths. It sets public code directories/files to `0755`/`0644` while retaining private journal directories/files at `0700`/`0600`. Regression checks included access by UID `65534`. |
| UI retry identity | Fix `73a3344`, retained in current source, retires the request key after authoritative acknowledgement so a subsequent deliberate attempt can create a new job. An unknown network outcome preserves the same key for safe replay. Its focused JavaScript regression and actual sequence-20 same-checkpoint retry R3 passed. U4 also created a distinct job and request key, but its backend update failed safely and is not counted as a pass. |
| Exact transient BUSY response | A controlled six-second held-lock test made the actual CLI emit exactly `state: failed` and `error: MAINTENANCE_BUSY`, without a job journal or software mutation. The new coordinator retains the same request, inflight target and lease for recovery/retry of this exact top-level response; full failed-job receipts retain conservative handling. This reproduces that response class, not the unproven cause of historical U4. |

Signatures and checksums establish which bytes were tested. Unit tests exercise
authorization, journals and failure handling with focused host adapters. Actual
service restarts, backup seals, cross-host recovery and media continuity require
their own receipts.

## Baseline and restart boundary

Following the QA WSL host reboot, a new baseline comparison matched all 21
selected business-data and identity checks. This confirms the retained baseline
values after reboot; it does not assert producer or service PID continuity across
that reboot.

PID comparisons for the final maintenance transactions must use the new
post-reboot baseline. Before U1D, the PHP signal listener automatically restarted
after a Redis read error while idle, outside the controlled observation window.
Its PID changed from `472` to `31237`; Redis itself retained PID `259`. The new
listener PID remained stable during U1D and its controlled observation window.
This earlier listener restart is not attributed to the
maintenance transaction. The new baseline retained the same 21 selected
business/identity checks and the same native services and producer PIDs.

Final U1D and outage observations below use that controlled baseline. Earlier
runs are kept as separate diagnostic evidence.

## Browser interaction review

The observed client-center review covered English, Arabic RTL, French and
Spanish, with a 1,440-pixel desktop viewport and mobile viewports of 390 pixels
for Arabic and 320 pixels for French and Spanish.

Confirmation, Cancel and Escape behavior passed. A wrong confirmation password
was refused, and the password field cleared as expected. The reviewed layouts
had no horizontal overflow, and no JavaScript errors were observed during these
interactions.

These observations cover layout and interaction. Completion of a browser action
is not evidence that the corresponding root transaction or media check passed.

The final sequence-21 layout review, performed during U6, also passed:

| Viewport width | Language / direction | DOM client width = scroll width |
| --- | --- | --- |
| Desktop 1,440 | Arabic RTL | 1,425 = 1,425 |
| Mobile 390 | Arabic RTL | 375 = 375 |
| Mobile 390 | English LTR | 375 = 375 |
| Mobile 320 | French LTR | 305 = 305 |
| Mobile 320 | Spanish LTR | 305 = 305 |

Screenshots and DOM checks showed no horizontal overflow or clipping.
JavaScript error count was zero for these interactions before the intentional
whole-web outage. Expected network errors during that outage are outside this
layout/error-count observation. The language was returned to Arabic and the
viewport override was reset. U6 terminal verification is separate from this UI
layout review.

For sequence 21, root loaded the refreshed browser page once. U5, R4 and U6 were
submitted through that same document without reloading. U5 completed after BUSY
recovery; R4 completed restore of the exact U5 checkpoint to 14; U6 subsequently
completed update of the same immutable release back to 15.

After final HTTP recovery, automatic polling and Refresh showed all four
components ready on 15 and the update complete at 4/4, with the expected
sequence-21 release/source identity. An earlier global `Failed to fetch` outage
notification remained despite successful data refresh. A normal page reload
cleared that notice; the final page was clean, authenticated and healthy. That
reload occurred only after all U5/R4/U6 submissions and proofs, so the
same-document retry evidence remains intact. This is an observed notification
limitation: successful polling does not necessarily clear an earlier outage
notice automatically.

After U1D, the actual recovery-point dialog was reviewed for checkpoint
`a1d3f1e93d1acb93d4eb930ffc4ad71b`, targeting baseline 14. The dialog explained
the software-only scope, retention of current customer data and the new
MAIN-local SQL backup made before restore. Cancel passed. This UI review did not
execute R1; the separate actual R1 transaction was subsequently verified as
recorded below.

## Final actual-host acceptance

The earlier sequence-19/20 results below remain separately qualified evidence.
U4 failed safely; its original failure cause has not been proven, and it is not
converted into a backend-update pass by the controlled BUSY reproduction.
The actual sequence-21 U5 update, its BUSY-recovery subcheck, R4 restore, U6
same-release update, stronger final outage and final invariant checks all
passed. The earlier source-specific results and failed historical U4 run retain
their separate qualifications.

Earlier signed candidates:

| Case | Signed artifact / source | Version result | Actual evidence | Status |
| --- | --- | --- | --- | --- |
| U1D — signed update | 19 / `a4772aa` | 14 → 15, all four | Job `a1d3f1e93d1acb93d4eb930ffc4ad71b` completed MAIN, both native LBs and tenant GUI. A 150,370-byte SQL backup and seal were verified on MAIN, with no SQL backup files in GUI maintenance state. All 21 business/identity checks and native producer PIDs matched the controlled baseline; GUI application-root mode was `0755`. | PASS |
| GUI outage and playback | 19 / `a4772aa` | All four remain 15 | A real tenant FPM stop produced HTTP 502. Both existing viewer connections continued, each receiving another 310,200 bytes while the GUI was down. Each LB also delivered valid newly authorized TS and HLS media during the outage. FPM was restored in cleanup and GUI health passed. Detailed media counts are below. | PASS |
| R1 — requested software restore | 19 / `a4772aa` | 15 → 14, all four | Job `ab4d1f6f096e4373c048d8983cb42097` completed restore of all four components. A fresh 154,191-byte MAIN-local SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. All 21 selected business/identity checks and native service/producer PIDs matched the controlled baseline. All four protected high-water marks retained sequence 19 and its release ID. | PASS |
| U2 — late GUI health failure | 19 / `a4772aa` | Three remote components update; all four recover 14 | Job `89141ff083f52ba76b1018f1d8c147de` induced real GUI HTTP 503 after MAIN and both LBs updated. Recovery returned all four components to 14. A 154,180-byte SQL backup and seal were verified on MAIN only; all 21 checks and native producer PIDs matched. The protected high-water sequence remained 19 with the same release ID retained. | PASS |
| U3 — actual GUI update | 20 / `c270651` | 14 → 15, all four | Root submitted the Arabic confirmation button without a page reload. Job `9aed3bd38d7d714fcd1f48fb4adf5d8e` completed all four components. A 154,188-byte MAIN SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. All 21 business/identity checks and native/producer PIDs matched. All four protected high-water marks recorded sequence 20 and this release ID. | PASS |
| R2 — failed restore recovery | 20 / `c270651` | Expected failed restore; all four remain 15 | Actual GUI job `ea20bbd90008c5a7f21947485b6f736b` ended `failed` with `rollback=true` and `host_auto_rollback=true`. Real GUI health 503 triggered recovery to that GUI's own pre-restore candidate-15 state. Zero of four restore stages completed. MAIN made its checkpoint only; LB restores did not execute, and all native software remained on 15. A 154,192-byte MAIN SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. All 21 checks and native/producer PIDs matched; all four high-water marks retained sequence 20 and the same release ID. This passes the failure-recovery check, not the requested restore. | PASS |
| R3 — same-checkpoint retry | 20 / `c270651` | 15 → 14, all four | At 14:49 Cairo time, root submitted the same checkpoint `9aed3bd38d7d714fcd1f48fb4adf5d8e` once through the existing GUI page without reloading. A request key and job ID distinct from R2 created job `62ee63d8ecbfeee49e5106bbe7f360e0`, which completed all four restores. A 154,187-byte MAIN SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. All 21 checks and native/producer PIDs matched; all four high-water marks retained sequence 20 and the same release ID despite effective software 14. | PASS |
| U4 — same-release update again | 20 / `c270651` | Unexpected failure; all four verified 14 | The GUI created job `4f4f8473a90e1e08de21aca7afc0bdbe` with a request key distinct from U3, so UI retry identity passed. After about 11 seconds, the coordinator failed with `rollback=true` and zero of four stages completed. MAIN's checkpoint succeeded with `mutation_started=false`; no actual update journal was created. A strict MAIN restore to its own backup succeeded on 14. GUI/LB update jobs did not execute. All four components were ready on 14 with high-water 20 and the same release ID retained; the 158,029-byte MAIN SQL seal, no SQL backup files in GUI maintenance state and unchanged 21 checks/native/producer PIDs were verified. The original cause remains unconfirmed; no successful backend update is claimed. | FAIL (safe recovery verified) |
| Optional GUI outage and playback | 20 / `c270651` | No final candidate-15 outage result | The planned final sequence-20 outage check was not performed after the unexpected U4 failure. The earlier sequence-19 outage evidence remains separate. | NOT PERFORMED (optional) |

Latest signed candidate:

| Case | Signed artifact / source | Version / continuity result | Actual evidence | Status |
| --- | --- | --- | --- | --- |
| U5 — actual GUI update | 21 / `f6ed81d` | 14 → 15, all four | Browser job `dced55ea84c0d9c17976566ff46989e8` automatically resumed after the verified BUSY subcheck and completed all four components on 15, without another POST. A 158,204-byte MAIN SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. The immutable MAIN checkpoint receipt was identical through BUSY and terminal success. All 21 business/identity checks and native/producer PIDs matched; all four high-water marks recorded sequence 21 and its release ID. | PASS |
| U5 — controlled BUSY recovery subcheck | 21 / `f6ed81d` | Same job automatically resumed, no second POST | After the exact MAIN checkpoint succeeded with `mutation_started=false` and a valid same-job lease, the fixture held the primary MAIN lock for 20.008 seconds. The actual coordinator reported `MAINTENANCE_BUSY`, `updating_main`, a scheduled retry and `inflight=main`; the checkpoint receipt, checkpoint journal and lease remained unchanged. The lock was released in cleanup and the same job resumed automatically. The fixture made zero HTTP POSTs, zero apply calls and no software writes. This proves this controlled scenario, not the original U4 cause. | PASS |
| R4 — GUI software restore | 21 / `f6ed81d` | 15 → 14, all four | At 15:18 Cairo time, root submitted the exact U5 recovery point `dced55ea84c0d9c17976566ff46989e8` once through the same document. Job `208ff508223e29767332a13ea747d18f` completed all four restores. A fresh 158,232-byte MAIN SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. All 21 business/identity checks and native/producer PIDs matched; all four high-water marks retained sequence 21 and its release ID despite effective software 14. | PASS |
| U6 — same-release GUI update again | 21 / `f6ed81d` | 14 → 15, all four | Root selected the same immutable sequence-21 release again through the same GUI document. Browser job `f27907097ecdbb0243ad1f073974ba16` and its request key were distinct from U5; all four stages completed on 15. A 162,028-byte MAIN SQL backup and seal were verified, with no SQL backup files in GUI maintenance state. All 21 business/identity checks and native/producer PIDs matched; all four high-water marks retained sequence 21 and the same release ID. | PASS |
| Final GUI outage and playback | 21 / `f6ed81d` | Existing and fresh native media continue while HTTP is down | Only the isolated QA web service and dedicated SUITE1 FPM service were stopped. All four SUITE1/SUITE2 login/control HTTP probes returned `ConnectionRefused` during a 4.93056-second window. The same persistent media connections each gained 244,400 bytes; each LB also delivered 50 valid fresh TS packets and 1,788 HLS packets while HTTP was down. Both services were restored in cleanup with zero restoration errors. SUITE1 login/control returned 200/200; SUITE2 returned its baseline login 303 and control 200. SUITE2 FPM PID/source and transport pins were unchanged. Final watch and invariant closure passed. | PASS |

## Media observation windows

Each row is a separate observation window. Packet and request counts are not
combined, and no connection or PID continuity is claimed across the WSL reboot.

| Sequence / cases / watch | Duration (seconds) | Valid TS packets, first / second LB | Fresh TS / HLS checks per LB | Media errors |
| --- | --- | --- | --- | --- |
| 19 — U1D/outage — `433546b2f304b0fd5afbc0764a18a1cb` | 461.81 | 140,900 / 140,800 | 35 / 35 | 0 |
| 19 — U2, separate watch | 595.55 | 180,900 / 180,850 | 49 / 49 | 0 |
| 20 — U3/R2 — `f967726f2da289f46075d9edf2d24fba` | 435.73 | 133,100 / 133,050 | 36 / 36 | 0 |
| 20 — R3/U4 — `1570cfb1e4540104beddb7baa89cbb2b` | 334.01 | 102,300 / 102,900 | 28 / 28 | 0 |
| 21 — U5/R4 — `71342054dcf03039760bb3573439727b` | 632.33 | 191,700 / 191,650 | 52 / 52 | 0 |
| 21 — U6 — `c7fbff7bce85adb1ab2db53c94396c7d` | 900.339 | 271,500 / 271,500 | 72 / 72 | 0 |
| 21 — final outage — `73f671ab6a1eced2d69d0d712e0da8d1` | 70.989424 | 24,950 / 24,900 | 6 / 6 | 0 |

Persistent-connection continuity passed in the verified sequence-20/21 watches.
The historical R3/U4 window does not turn U4 into a successful update or claim
an unperformed sequence-20 GUI outage. In the sequence-19 GUI-only outage,
separate new-viewer samples validated 50 TS packets and 1,792 HLS packets per LB.

The final 70.989424-second watch included observations around the stronger
sequence-21 outage; confirmed HTTP unavailability lasted 4.93056 seconds. Its
existing connections and fresh TS/HLS samples passed during that actual outage,
as detailed in the case row. Two earlier QA pre-stop guard attempts aborted
before any outage or service change. The successful test used a serialized
15-second baseline guard; the aborted attempts are not counted as outages.

Signed package assets and private receipts are retained. The earlier capacity
blocker was resolved when the user freed 32 GB before R1. Documentation edits
do not change the executable source identified for each signed candidate.

Software restore does not import an older SQL dump. SQL remains on MAIN and is
retained for a separate, explicitly authorized data-recovery operation. Neither
SQL content nor private backup paths belong in this public source record.

The actual candidates use pinned native executables. A result showing unchanged
native hashes and producer PIDs qualifies those bytes and that observation
window; it does not qualify arbitrary future native binary replacements or
promise zero-downtime replacement of them.

## Earlier failures and fixes

These cases were caught during isolated QA and are retained separately from the
final source and release above:

| Earlier case | Finding and correction |
| --- | --- |
| Private updater staging under `umask 077` | Unprivileged PHP could not read the root-private staged file for lint. The earlier update failed and safely rolled back. Verified PHP bytes are now supplied to the unprivileged lint process over stdin, preserving private staging permissions. |
| Busy status response | A legitimate runtime lock-contention response reached identity validation and was reported misleadingly. The coordinator now preserves `MAINTENANCE_BUSY` before identity checks. |
| GUI archive rejected before checkpoint | Python's default PAX writer emitted a `path` extension for a real long vendor filename. The strict GUI validator rejected it before GUI software mutation, after remote components had updated. The GUI builder now uses GNU archive format; strict rejection of PAX headers remains in place. |
| Recovery reporting after a failed GUI preparation | An absent checkpoint or failed restore response was insufficient proof of completed recovery. New jobs durably record whether software mutation started. A failed preparation can be skipped only with a bound, explicit unchanged receipt; rollback completion requires a successful receipt matching job ID, role, operation and checkpoint. Legacy failures without that proof remain conservative, while legitimate older success receipts remain compatible. |
| U1C — actual post-swap GUI health failure | Under `umask 077`, the new GUI application root was `0700`, so real HTTP readiness failed after the source swap. The GUI automatically recovered baseline 14, and exact successful restore receipts verified recovery of MAIN and both native LBs to 14. All 21 selected business/identity checks and native producer PIDs matched the post-reboot baseline. The mode helper now sets public code permissions explicitly for fresh and resumed apply/restore paths; this failed update is not a final acceptance pass. |

During the separate U1C observation window, the watch ran for 384.42 seconds and
received 117,450 packets per node. Each node also passed 31 newly authorized TS
requests and 31 HLS checks, with zero observed errors. These results and PID
comparisons apply only within that post-reboot window; they do not establish
continuity across the WSL reboot or supply final U1D/outage acceptance.

The earlier failures explain the fixes. Their observations do not supply the
evidence for the completed sequence-19/20 cases, and they do not establish that
historical U4 passed. The latest sequence-21 results have their own verified receipts. Their private receipts, generated
signing material, compiled artifacts, VM state and customer fixtures remain
outside Git.

## Final closure and delivery boundary

Final proof passed: MAIN, both LBs and the tenant GUI are ready on candidate 15.
All four high-water marks retain sequence 21 and its immutable release ID.
The 21 selected business/identity checks and native service/producer PIDs match
the controlled baseline. Tenant GUI and operator source each verified 6,540
file hashes against `f6ed81d`; protected transport pins are unchanged.

All three sequence-21 MAIN SQL backups are retained with verified seals. Final
scoped searches found no SQL backup copies in GUI maintenance state or active
source, or in either LB's maintenance/backups scopes. This is not a whole-host
claim about every possible SQL file.

No active maintenance job, MAIN lease, held test-lock fixture or media-watch
process remains. Health faults are disarmed and the original QA nginx fragment
is restored. The QA web service and both tenant FPM services are active; SUITE2
source and FPM PID are unchanged. Exactly one verified supervised QA worker is
active, with an empty queue and unchanged PHP 8.3/ssh2 runtime and protected
configuration. The prior verified background worker was replaced by that single
supervised instance.

Isolated QA acceptance is complete with the notification limitation recorded
above. Historical U4 remains a safely failed run with an unproven original
cause. Source delivery is separate from release publication, customer-catalog
activation and production deployment; none was performed for production in this
task. Production activation remains a separate authorized step.
