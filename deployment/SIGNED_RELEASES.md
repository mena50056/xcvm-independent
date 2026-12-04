# Signed maintenance release trust

The maintenance publisher signs one canonical `horus-release.json` with an
offline Ed25519 private key. `horus-release.sig` is the detached raw 64-byte
signature. The signed document binds the repository, committed source identity,
version, publication sequence/expiry, compatible installed versions and exact
filenames, sizes and SHA256 values for seven fixed update artifacts.

Verification uses OpenSSL's Ed25519 `pkeyutl -verify -rawin` operation over the
exact manifest bytes, with no external digest or downloaded cryptographic code.
See the [OpenSSL 3.0 pkeyutl documentation](https://docs.openssl.org/3.0/man1/openssl-pkeyutl/).
Whitespace and field order have one canonical representation; duplicate JSON
keys, extra capabilities and non-finite values are refused.

Generate signing material outside source/release directories on an offline
publisher, with a chosen public-key validity deadline:

```sh
python3 deployment/build_signed_release.py keygen \
  --private-key /private/offline/horus-ed25519.pem \
  --public-key /private/offline/horus-ed25519-public.der \
  --trust-output /private/offline/proposed-trust.json \
  --not-after PUBLIC_KEY_EXPIRY_EPOCH
```

The command does not install or activate trust. Keep the private key offline;
never copy it to MAIN, LB, GUI, Git or a release. Independently provision the
reviewed public trust policy and the verifier during the initial root-controlled
maintenance bootstrap. Every trust-file ancestor must be root-owned and protected
from group/other writes. Release uploads cannot select or replace trust.

Sign a verified suite using its exact clean committed source:

```sh
python3 deployment/build_signed_release.py build \
  --suite /private/verified-suite \
  --source /private/clean-source \
  --output /private/new-signed-release \
  --private-key /private/offline/horus-ed25519.pem \
  --sequence NEXT_MONOTONIC_SEQUENCE \
  --expires-at RELEASE_EXPIRY_EPOCH \
  --from-version main=INSTALLED_MAIN_VERSION \
  --from-version node=INSTALLED_NODE_VERSION \
  --from-version gui=INSTALLED_GUI_VERSION
```

Publication lifetimes are bounded to 90 days and must lie within the pinned
key's validity. Repeat a `--from-version` option for each explicitly supported
source version. MAIN and LB compatibility must match their underlying update
manifests. The output must be a new directory; the tool does not publish it.

The bootstrap artifact contains only a fixed Python-helper allowlist. Validation
rejects links, duplicate paths, ownership/mode surprises, unknown hooks and
oversized expansion without extracting or executing anything. Package signatures
are checked before bootstrap inspection. Native binaries and application payloads
continue through their existing role-specific validation and health checks.

On an installed target, verify the independently staged release using its
separately provisioned public policy:

```sh
sudo python3 deployment/build_signed_release.py verify \
  --directory /var/lib/horus-maintenance/releases/RELEASE_ID \
  --trust /etc/horus-maintenance/trust.json
```

Revocation and the minimum accepted sequence come from that root-owned policy.
The executor additionally retains a monotonic accepted sequence outside rollback
checkpoints. Restoring a previous code checkpoint must not roll back this
high-water mark or trust. Recovery of an interrupted job must distinguish the
same persisted job from a different request replaying its release.

An enrolled MAIN/LB also has a protected `signed-mode.json` in its legacy update
state directory. That marker references the independently installed maintenance
configuration. The older MAIN and native-LB apply entry points then refuse
unsigned requests, alternate trust files, network asset URLs and artifacts
outside the pinned catalog/release directory. Their additional gate rechecks
the signature, current-version compatibility and the exact role-specific local
bytes. It cannot be disabled by an HTTP request or an attestation flag. Targets
that have not received this initial root-controlled enrollment retain their
existing legacy updater behavior.

Tests use disposable generated keys, including actual OpenSSL signature checks.
No test trust or generated key is shipped in the product. Production publisher
keys and their out-of-band distribution remain an operator setup requirement.
