# Signed maintenance acceptance — 2026-12-04

**Status: in progress. Final acceptance is not complete.**

This record covers the private `v0.1.0-lab.15` maintenance candidate from
executable source `a4772aa03ab93102d9088c8aa9c9394d141ebf00`.
Its immutable signed release ID is
`9795d68647cbcb4cc8dbc4dd039b82b7967a9ceac14e295a29ebaf9e2062bb78`,
with release sequence `19`. The tenant GUI artifact SHA256 is
`59ec9bf6e86e023d55470b4eb811182f24f1a2f473220cd420fcbf603c4d627c`.
The existing software baseline is
`v0.1.0-lab.14`.

This is isolated QA with synthetic accounts and media. No production SSH,
production deployment, public release publication or public customer-catalog
activation was performed for this task. The private QA catalog is separate from
production. Source delivery and acceptance do not authorize production activation.

## Source, package and automated checks

| Check | Observed result |
| --- | --- |
| Executable source | The private candidate identifies the exact source commit above. This acceptance document is not part of that executable package. |
| Exact-source CI | [Run 47328872345](https://github.com/mena50056/xcvm-independent/actions/runs/47328872345) passed all four jobs: `horus-ui`, `full-gui-runtime`, `verify` and `native-controls`. |
| Signed artifacts | Read-only verification passed the signature and all seven fixed artifact hashes for the release ID above. |
| GUI archive | Read-only strict parsing of the actual sequence-19 archive passed all 6,540 source files, including the complete long vendor filename without PAX headers. The subsequent U1D transaction also applied and verified this exact archive. |
| Recovery regressions | The focused root suites passed 44 runtime tests and 42 coordinator tests. These exercise the recovery state machines; they do not substitute for actual host and playback acceptance below. |
| GUI source permissions | The mode helper covers fresh and resumed apply/restore paths. It sets public code directories/files to `0755`/`0644` while retaining private journal directories/files at `0700`/`0600`. Regression checks included access by UID `65534`. |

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

U1D and its GUI-outage media check passed for the exact sequence-19 release above.
R1 also passed after the storage-capacity blocker was resolved. U2, U3 and R2
remain pending; final acceptance is still in progress.
U1C and the other earlier failed candidates are recorded separately and are not
counted as final acceptance passes.

| Case | Actual evidence or remaining requirement | Status |
| --- | --- | --- |
| U1D — signed update | Job `a1d3f1e93d1acb93d4eb930ffc4ad71b` completed all four components: MAIN, both native LBs and tenant GUI reached candidate 15. A 150,370-byte SQL backup and seal were verified on MAIN, with zero SQL files on the GUI. All 21 business/identity checks and native producer PIDs matched the controlled baseline; GUI application-root mode was `0755`. | PASS |
| GUI outage and playback | A real tenant FPM stop produced HTTP 502. Both existing viewer connections continued, each receiving another 310,200 bytes while the GUI was down. Each LB also delivered valid newly authorized TS and HLS media during the outage. FPM was restored in cleanup and GUI health passed. Detailed media counts are below. | PASS |
| R1 — requested software restore | Job `ab4d1f6f096e4373c048d8983cb42097` completed restore of all four components to baseline 14. A fresh MAIN-local SQL backup and seal were verified, with zero SQL files on the GUI. All 21 selected business/identity checks and native service/producer PIDs matched the controlled baseline. | PASS |
| U2 — late GUI health failure | MAIN and both LBs update before the induced GUI health failure; the GUI verifies its own recovery and completed peers return to their pre-job software; rollback receipts identify the exact job, role, operation and checkpoint. | PENDING |
| U3 — customer retry | A new authorized job retries the same still-valid immutable release after safe recovery and reaches candidate 15 without reducing the sequence high-water mark or duplicating an earlier mutation. | PENDING |
| R2 — failed restore recovery | An induced restore health failure returns the affected component to its pre-restore candidate-15 state; all components remain on the verified pre-restore software, with current data and identities retained and a truthful durable result. | PENDING |

Watch `433546b2f304b0fd5afbc0764a18a1cb` ran for 461.81 seconds over the same
persistent viewer connections through U1D and the outage check. It received
140,900 packets from the first LB and 140,800 from the second. Each LB passed
35 newly authorized TS requests and 35 HLS checks, with zero observed errors.
During the confirmed GUI outage, the separate new-viewer samples validated
50 TS packets and 1,792 HLS packets on each LB.

Final package assets are retained. The earlier storage-capacity blocker was
resolved when the user freed 32 GB before R1. R1 then completed on the same
executable source and signed release identified above. U2, U3 and R2 are
continuing and have not yet been accepted in this record.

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
evidence for U1D, its outage check or R1, and they do not establish that the
pending U2, U3 or R2 rows passed. Their private receipts, generated
signing material, compiled artifacts, VM state and customer fixtures remain
outside Git.

## Completion criteria

Complete this record only after reviewing the pending final receipts and filling
in the actual transaction outcomes, backup/seal counts, media counts and PID
comparisons. Report the verified source push separately from release publication,
catalog activation and deployment. Production activation remains a separate
authorized step.
