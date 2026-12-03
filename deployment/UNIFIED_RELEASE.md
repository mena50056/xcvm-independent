# Unified private MAIN, LB and GUI candidates

`deployment/repository.json` supplies the candidate version. A suite is built
from one clean committed checkout, not by patching an older runtime archive's
application files. Existing runtime archives supply only the verified binaries.
The current private candidate is `v0.1.0-lab.14`; this is not a published release
and does not move `installer-public-v13` or change a deployed customer catalog.

Build on Linux using the tested PHP migration extensions and Linux amd64
management executable compiled from the same checkout:

```sh
python3 deployment/build_suite.py \
  --source /path/to/clean-checkout \
  --source-output /private/new-suite-source \
  --output /private/new-suite \
  --php-runtime /private/verified-main-runtime.tar.gz \
  --go-runtime /private/verified-node-runtime.tar.gz \
  --management-binary /private/horus-management \
  --migration-extensions /private/migration-extensions \
  --native-agent-gzip /private/xc_agent-linux-amd64.gz \
  --from-version v0.1.0-lab.13
python3 deployment/build_suite.py --verify /private/new-suite
```

The output includes regular MAIN and native LB installers, the headless MAIN
catalog image, original full PHP GUI, and code-only MAIN/native-only LB update
assets. `horus-suite.json` binds each component's SHA256 to the common repository,
version, source commit and source fingerprint. Verification also checks the
embedded LB, runtime hashes, GUI business files shared with MAIN, headless route
exclusions and update payload identities. `SHA256SUMS` covers all output files.
Nothing is uploaded, activated or published by these commands.

The suite's MAIN update is for the `hosted-full` profile and contains no GUI
controllers/templates. The updater also preserves that boundary when accepting
an older code-only payload. Hosted readiness checks the MAIN-local service
endpoint instead of the deliberately absent local admin login; no GUI-host
availability is required. Local standalone MAINs retain their login check.
Unchanged files are checksum-checked without being rewritten or linted, and an
identical payload advances its version only after health, without a web restart.
Changed application files are linted and written as the application account.
The fixed runtime PHP allowlist uses the root worker only when every parent is
root-owned and protected from application writes; it keeps runtime ownership
without making protected directories writable by the application.

An existing older updater must first receive the reviewed root-owned worker
through an operator-controlled deployment. A code-only payload does not replace
the updater itself, installer assets, native binaries, database schema, system
services or customer configuration. The suite's separate LB payload updates only
the two native executables; unchanged binaries do not restart streaming units.
The fresh MAIN image already contains the matching LB installer and current
root-owned updater. Do not use the fresh installer to upgrade an installed MAIN.

Before activating a customer catalog, complete disposable-VM acceptance for
customer creation, SSH identity/plan approvals, installation, connect/change,
LB enrollment, saves and playback. Exercise update success, rejected/tampered
payloads, automatic rollback after failed health and MAIN-local backup recovery.
Keep SQL, credentials, VM state and compiled artifacts outside Git. Test existing
and new viewers while the GUI and private management service are unavailable,
then restore management and verify producer continuity. Check the original GUI
and client center on desktop and mobile. Publication requires a separate decision.
