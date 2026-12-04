# Signed maintenance acceptance — 2026-12-04

**Status: in progress. Final acceptance is not complete.**

This record covers the private `v0.1.0-lab.15` maintenance candidate from
executable source `c2706515c0653b77cb9c6726b5ce18f74b78d988`.
Its immutable signed release ID is
`7cab1ebb6ccd3389f8798ac564bbd42987f1fc5e9ab484b89ae007eb5059260a`,
with release sequence `20`. The tenant GUI artifact SHA256 is
`B3A7477C241B22BD7B654A4954E21AA75D344BF88259011A5FFB00476B156AC8`.
The existing software baseline is
`v0.1.0-lab.14`.

Completed sequence-19 cases below used executable source
`a4772aa03ab93102d9088c8aa9c9394d141ebf00`, signed release ID
`9795d68647cbcb4cc8dbc4dd039b82b7967a9ceac14e295a29ebaf9e2062bb78`
and GUI SHA256
`59ec9bf6e86e023d55470b4eb811182f24f1a2f473220cd420fcbf603c4d627c`.
The only source differences from that revision to current sequence 20 are
`maintenance.js`, its JavaScript regression test and this report. Backend,
root-driver, cryptographic and PHP sources are byte-identical. The table below
keeps actual results for the two signed artifacts separate.

This is isolated QA with synthetic accounts and media. No production SSH,
production deployment, public release publication or public customer-catalog
activation was performed for this task. The private QA catalog is separate from
production. Source delivery and acceptance do not authorize production activation.

## Source, package and automated checks

| Check | Observed result |
| --- | --- |
| Executable source | The private candidate identifies the exact source commit above. This acceptance document is not part of that executable package. |
| Exact-source CI | Current sequence-20 [run 47335071992](https://github.com/mena50056/xcvm-independent/actions/runs/47335071992) passed all four jobs: `horus-ui`, `full-gui-runtime`, `verify` and `native-controls`. The earlier sequence-19 [run 47328872345](https://github.com/mena50056/xcvm-independent/actions/runs/47328872345) also passed all four. |
| Signed artifacts | Read-only verification passed the signature and all seven fixed artifact hashes for the release ID above. |
| GUI archive | Read-only strict parsing of the actual sequence-19 and sequence-20 archives passed all 6,540 source files in each, including the complete long vendor filename without PAX headers. Sequence 19 was applied in U1D; sequence 20 was verified before U3. |
| Recovery regressions | The focused root suites passed 44 runtime tests and 42 coordinator tests. These exercise the recovery state machines; they do not substitute for actual host and playback acceptance below. |
| GUI source permissions | The mode helper covers fresh and resumed apply/restore paths. It sets public code directories/files to `0755`/`0644` while retaining private journal directories/files at `0700`/`0600`. Regression checks included access by UID `65534`. |
| UI retry identity | Fix `73a3344`, included in current source, retires the request key after authoritative acknowledgement so a subsequent deliberate attempt can create a new job. An unknown network outcome preserves the same key for safe replay. Its focused JavaScript regression and actual same-checkpoint retry R3 passed. U4 also created a distinct job and request key, but its unexpected backend failure remains unaccepted. |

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

After U1D, the actual recovery-point dialog was reviewed for checkpoint
`a1d3f1e93d1acb93d4eb930ffc4ad71b`, targeting baseline 14. The dialog explained
the software-only scope, retention of current customer data and the new
MAIN-local SQL backup made before restore. Cancel passed. This UI review did not
execute R1; the separate actual R1 transaction was subsequently verified as
recorded below.

## Final actual-host acceptance

U1D, its GUI-outage media check, R1 and the induced late GUI health-failure case
U2 passed for sequence 19. U3 and the same-checkpoint restore retry R3 passed for
current sequence 20; R2 passed its expected failed-restore recovery check. U4
returned an unexpected failure and is under investigation; it is not accepted
as a backend update pass. The optional final sequence-20 outage check was not
performed.
Final acceptance is still in progress.
U1C and the other earlier failed candidates are recorded separately and are not
counted as final acceptance passes.

| Case | Signed artifact / source | Version result or target | Actual evidence or remaining requirement | Status |
| --- | --- | --- | --- | --- |
| U1D — signed update | 19 / `a4772aa` | 14 → 15, all four | Job `a1d3f1e93d1acb93d4eb930ffc4ad71b` completed MAIN, both native LBs and tenant GUI. A 150,370-byte SQL backup and seal were verified on MAIN, with zero SQL files on the GUI. All 21 business/identity checks and native producer PIDs matched the controlled baseline; GUI application-root mode was `0755`. | PASS |
| GUI outage and playback | 19 / `a4772aa` | All four remain 15 | A real tenant FPM stop produced HTTP 502. Both existing viewer connections continued, each receiving another 310,200 bytes while the GUI was down. Each LB also delivered valid newly authorized TS and HLS media during the outage. FPM was restored in cleanup and GUI health passed. Detailed media counts are below. | PASS |
| R1 — requested software restore | 19 / `a4772aa` | 15 → 14, all four | Job `ab4d1f6f096e4373c048d8983cb42097` completed restore of all four components. A fresh 154,191-byte MAIN-local SQL backup and seal were verified, with zero SQL files on the GUI. All 21 selected business/identity checks and native service/producer PIDs matched the controlled baseline. All four protected high-water marks retained sequence 19 and its release ID. | PASS |
| U2 — late GUI health failure | 19 / `a4772aa` | Three remote components update; all four recover 14 | Job `89141ff083f52ba76b1018f1d8c147de` induced real GUI HTTP 503 after MAIN and both LBs updated. Recovery returned all four components to 14. A 154,180-byte SQL backup and seal were verified on MAIN only; all 21 checks and native producer PIDs matched. The protected high-water sequence remained 19 with the same release ID retained. | PASS |
| U3 — actual GUI update | 20 / `c270651` | 14 → 15, all four | Root submitted the Arabic confirmation button without a page reload. Job `9aed3bd38d7d714fcd1f48fb4adf5d8e` completed all four components. A 154,188-byte MAIN SQL backup and seal were verified, with zero SQL files on the GUI. All 21 business/identity checks and native/producer PIDs matched. All four protected high-water marks recorded sequence 20 and this release ID. | PASS |
| R2 — failed restore recovery | 20 / `c270651` | Expected failed restore; all four remain 15 | Actual GUI job `ea20bbd90008c5a7f21947485b6f736b` ended `failed` with `rollback=true` and `host_auto_rollback=true`. Real GUI health 503 triggered recovery to that GUI's own pre-restore candidate-15 state. Zero of four restore stages completed. MAIN made its checkpoint only; LB restores did not execute, and all native software remained on 15. A 154,192-byte MAIN SQL backup and seal were verified, with zero GUI SQL files. All 21 checks and native/producer PIDs matched; all four high-water marks retained sequence 20 and the same release ID. This passes the failure-recovery check, not the requested restore. | PASS |
| R3 — same-checkpoint retry | 20 / `c270651` | 15 → 14, all four | At 14:49 Cairo time, root submitted the same checkpoint `9aed3bd38d7d714fcd1f48fb4adf5d8e` once through the existing GUI page without reloading. A request key and job ID distinct from R2 created job `62ee63d8ecbfeee49e5106bbe7f360e0`, which completed all four restores. A 154,187-byte MAIN SQL backup and seal were verified, with zero GUI SQL files. All 21 checks and native/producer PIDs matched; all four high-water marks retained sequence 20 and the same release ID despite effective software 14. | PASS |
| U4 — same-release update again | 20 / `c270651` | Unexpected failure; all four verified 14 | The GUI created job `4f4f8473a90e1e08de21aca7afc0bdbe` with a request key distinct from U3, so UI retry identity passed. After about 11 seconds, the coordinator failed with `rollback=true` and zero of four stages completed. MAIN's checkpoint succeeded with `mutation_started=false`; no actual update journal was created. A strict MAIN restore to its own backup succeeded on 14. GUI/LB update jobs did not execute. All four components were ready on 14 with high-water 20 and the same release ID retained; the 158,029-byte MAIN SQL seal, zero GUI SQL files and unchanged 21 checks/native/producer PIDs were verified. The failure cause remains unconfirmed; no successful backend update is claimed. | FAIL (investigating) |
| Optional GUI outage and playback | 20 / `c270651` | No final candidate-15 outage result | The planned final sequence-20 outage check was not performed after the unexpected U4 failure. The earlier sequence-19 outage evidence remains separate. | NOT PERFORMED (optional) |

Watch `433546b2f304b0fd5afbc0764a18a1cb` ran for 461.81 seconds over the same
persistent viewer connections through U1D and the outage check. It received
140,900 packets from the first LB and 140,800 from the second. Each LB passed
35 newly authorized TS requests and 35 HLS checks, with zero observed errors.
During the confirmed GUI outage, the separate new-viewer samples validated
50 TS packets and 1,792 HLS packets on each LB.

The separate sequence-19 U2 watch ran for 595.55 seconds. It received 180,900
packets from the first LB and 180,850 from the second. Each LB passed 49 newly
authorized TS requests and 49 HLS checks, with zero observed errors. These are
U2 observations, separate from the U1D/outage watch and from sequence-20
cases.

Sequence-20 watch `f967726f2da289f46075d9edf2d24fba` covered U3 and R2 in a
separate 435.73-second window. Its persistent TS connections received 133,100
valid packets from LB server 2 and 133,050 from LB server 4. Each LB passed 36
fresh TS requests and 36 HLS checks. All error arrays were empty and connection
continuity passed. This window does not stand in for the later optional
sequence-20 GUI-outage check.

Final package assets are retained. The earlier storage-capacity blocker was
resolved when the user freed 32 GB before R1. R1 and U2 completed using the
sequence-19 artifact explicitly identified above. Sequence-20 U3, R3 and the R2
failure-recovery check are verified; the unexpected U4 failure remains under
investigation and has not been accepted in this record.
The final watch stopped with QA stable and ready on baseline 14, not candidate
15. No final sequence-20 outage pass is claimed.
Later documentation commits do not change the
tested executable candidate `c270651` or require another executable rebuild.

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
evidence for the completed sequence-19 cases, and they do not establish that the
unresolved sequence-20 U4 row passed. Their private receipts, generated
signing material, compiled artifacts, VM state and customer fixtures remain
outside Git.

## Completion criteria

Resolve and verify the unexpected U4 failure before completing this record.
Review the remaining final receipts and fill in actual transaction outcomes,
backup/seal counts, media counts and PID comparisons. Report the verified source
push separately from release publication,
catalog activation and deployment. Production activation remains a separate
authorized step.
