# Server resource diagnostics

The server detail page retains its existing charts, active connections, stream
actions and permission checks. A diagnostics section consumes the same sequential
poll. It does not create another polling loop or expose start/stop actions.

MAIN publishes a bounded Linux snapshot in `watchdog_data.diagnostics`. CPU,
memory, mounted block-device IO and network counters use procfs/sysfs. CPU work,
VM steal and IO wait are separate percentages. Process CPU shows both one-core
utilization and its share of the entire server. The first sample, missing
capabilities and reset counters remain unknown, rather than healthy zeroes.

Only process names, PIDs, CPU and RSS are collected. Process command lines,
source addresses, credentials and service logs are never read. Process snapshots
refresh every ten seconds; fixed service identifiers and filesystem probes are
cached for thirty seconds. Static system identity is cached for five minutes.
Disk rows represent distinct mounted block devices, avoiding parent/partition
double counting. Rates use bytes per second; storage and memory use bytes.

The GUI obtains a fresh server snapshot through the existing authenticated MAIN
service bridge. It never opens MAIN state files. Library status is a read-only,
bounded projection from SQLite and includes no provider names, identities,
addresses, configuration or credentials. Old load balancers without the new
snapshot display unavailable details while existing measurements remain usable.

## Resumable library validation

A large library previously could spend the entire worker budget on full-snapshot
validation before starting its first write. Each invocation then returned at
content cursor zero and repeated that validation indefinitely.

Validation now has a persisted `preflight` phase. It checks all addition profiles
and target/name constraints in bounded pages before writing content. Validation
has its own scan budget, capped at 2,000 rows and the worker deadline; ordinary
content writes retain their existing batch budget. Interrupted jobs resume the
same frozen snapshot and exact progress, including jobs already in cache/artwork
phases. Category approval and forced-proxy validation remain authoritative.

This change requires only a reload of the monitoring worker to begin publishing
new fields. Streaming workers, producers, MAIN package identity and database
content do not need a restart or a reset.
