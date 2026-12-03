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

## Browser acceptance and publication gate

Desktop/mobile visual acceptance is **pending**. The local QA HTTPS page is
blocked by the browser's private-certificate warning. It must be accepted manually
before the interactive review can continue; backend API and playback checks do
not substitute for viewport review. No physical-device review is claimed.

The source workflow for tested commit 77f7caa passed all jobs:
[GitHub Actions run](https://github.com/mena50056/xcvm-independent/actions/runs/47185302415).
This receipt is a documentation change after that executable source. Finish the
browser review, record any resulting fixes, rebuild from the final clean source
and verify the suite before proposing activation. No release, installer tag or
production catalog was published by this QA work.
