# Supported operating systems

Support is limited to the listed Ubuntu LTS releases on **amd64 (x86_64)**.
Ubuntu derivatives, Debian, ARM and other release numbers are not inferred from
similar package names or `ID_LIKE`. Unsupported hosts fail before service or
database changes.

| Component | Ubuntu 22.04 | Ubuntu 24.04 | Runtime |
| --- | --- | --- | --- |
| MAIN | Supported by new matching packages | Supported by new matching packages | Bundled PHP 8.3, native distribution libraries, MariaDB and Redis |
| Native load balancer | Supported by new matching packages | Supported by new matching packages | Native Go agent and fanout; no business MySQL or PHP |
| Independent graphical interface and manager | Supported with required PHP runtime | Supported with required PHP runtime | Dedicated PHP 8.3 pools and local vendor registry; customer SQL stays on MAIN |
| Separate proxy | Supported | Supported | Verified Nginx and the existing proxy agent |

MAIN dependencies are selected by the detected release. In particular, Ubuntu
24.04 uses the native Noble package names for libraries renamed by the time64
transition. No Jammy apt repository, foreign ICU package or system-library symlink
is installed on Noble. The actual bundled PHP executable and extensions are
checked for missing ELF libraries, PHP version and required module capabilities
before provisioning customer data. See `runtime_compat.py`.

## Package identity and upgrades

`deployment/platforms.py` defines the supported host and archive contract. New
fresh MAIN and node archives retain `platform: ubuntu-22.04-amd64` as their runtime
ABI baseline and explicitly add:

```json
"supported_platforms": ["ubuntu-22.04-amd64", "ubuntu-24.04-amd64"]
```

A legacy archive without this list remains **22.04 only**. Installing a newer
bootstrap does not silently make an old archive compatible with 24.04. Metadata
with an unknown distribution, duplicate entries or an unsupported baseline is
rejected. Checksums, source revision matching, SSH pinning, package signatures and
rollback protection retain their existing requirements.

Changing support does not change an installed server's operating system, run an
OS upgrade, move a MAIN, or replace customer databases. Fresh installation still
refuses existing panel paths, service accounts, databases and occupied ports.
Code updates and software rollback remain separate from operating-system changes.

The public installer tag and published assets are not advanced by a source push.
Use the matching tested package in the customer setup catalog; publish a new
public installer only through the existing release workflow.
