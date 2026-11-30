# IPTV-org in the channel source form

Open Add Stream or Edit Stream → Sources → Search IPTV-org. Search by channel
name/alternative name and country, select a channel, then choose a source.
The manual source list, order, channel settings, bouquets and server assignments
continue through the existing StreamService save path.

“Use source” fills an empty source row or appends a backup. An explicit target
replaces exactly one row. A duplicate URL is refused before changing metadata.
Empty channel names/logos can be filled; existing values require the replace
checkbox. Source HTTP settings have a separate opt-in, with their values shown
before use; these are shared by all sources of that channel. Multi-line headers
are preserved by the form. EPG bindings are not inferred from catalog IDs.

Tests require an explicitly chosen online MAIN/LB. The catalog URL is resolved
on the server from its opaque ID. Tests pass the form's effective User-Agent,
headers, cookies and proxy through ServerRepository to that selected server.
Native LBs need agent `0.16.0-independent.3` advertising `native_source_probe`.
Older native agents receive an explicit update-required message. The updated
agent runs bounded HTTP(S) ffprobe through signed node.rpc, without PHP or a
shell, with one probe at a time, a 20-second deadline and bounded output.

Discovery downloads fixed HTTPS API files from `iptv-org.github.io/api/` in a
background `cron:iptv_org` job. Search requests read the local channel index and
paginate 20 results. Selecting a channel reads its source choices. No catalog
request inserts streams, assigns servers, changes bouquets or starts playback.

The application cache is `TMP_PATH/iptv-org-catalog`. First use initializes it.
An initialized catalog is refreshed after 12 hours by MAIN maintenance or on
subsequent use. Refresh is locked and rate limited. A complete snapshot replaces
the manifest atomically; a failed or empty upstream result retains the preceding
snapshot. The UI shows freshness/update failure and continues serving that data.
This cache is disposable discovery data, excluded from source/release assets.

Catalog imports exclude known blocked/adult/closed entries and unusable URLs;
channels without stream URLs do not appear. Availability labels are displayed.
Stream availability, geography and redistribution permission remain properties
of the upstream broadcaster; this integration does not remove those constraints.

## Validation

- `php tests/iptv-org-catalog.php`
- `python3 tests/iptv-org-http.py`
- `node panel/tests/Support/iptv-org.mjs`
- `go test ./internal/clusteragent -run '^TestNativeProbe'` in `native/fanout`

The local QA catalog indexed 12,871 channels / 19,310 sources. Sample authenticated
searches took 47–85 ms. Chrome checks passed at 1440, 390 and 320 px with no
horizontal overflow or JavaScript errors. The actual add/save/edit/save round
trip preserved the other source and custom name, logo, User-Agent and headers.

Two retained Ubuntu QA VMs verified real probe routing: the synthetic loopback
source existed only on the native LB, so explicit MAIN probing returned no media
while explicit LB probing returned H.264 video and AAC audio. The synthetic
source also required the exact User-Agent, Referer and a custom HTTP header;
probing succeeded with those settings and failed when they were absent. Only
the QA agent was updated during these isolated checks. Releases and production
deployment remain separate from the source push.

## Upgrading an existing native LB

Agent .3 persists supervision receipts containing only hashes of the portable
spec and node layout, bound to the supervisor's kernel boot/process identity.
An agent restart verifies the same daemon is still supervising before restoring
its deduplication state. Changed specs, paths or daemon instances take the normal
supervision path. Explicit stream start/restart commands retain their behavior.

Legacy agents did not write receipts. Before an authorized agent-only upgrade,
run `python3 deployment/prepare_agent_handoff.py` as root on the native LB, then
repeat with `--apply` immediately before restarting only the agent. The helper
performs GET requests only, requires confirmed running producers, matches the
cached command's literal arguments against the actual producer, and rechecks
live state before writing app-owned private receipts. It refuses ambiguous
wrappers or changed state instead of guessing. Back up the agent and node state
first; keep a live playback response open and compare producer/daemon PIDs.

The retained Ubuntu QA LB passed both a legacy handoff and a second .3 agent
restart with its confirmed encoder PID and supervisor PID unchanged. The native
regression suite also covers unchanged-spec adoption and refusal after a spec,
layout or daemon-identity change.
