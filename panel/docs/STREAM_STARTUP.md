# Live channel startup

New channel forms and newly created live/import records default to
`-map 0:v:0? -map 0:a:0?` when no explicit map or Stream All selection exists.
This selects one optional video track and one optional audio track. Radio and
video-only sources remain supported. Administrators can select different tracks
with Custom Map or keep all tracks with Stream All Codecs.

The tee muxer requires explicit stream selection. Its empty-map fallback,
`-map 0 -copy_unknown`, otherwise includes every rendition of an HLS master and
sparse timed metadata in the same output TS. The creation default avoids that
fallback without changing command generation for existing channels. Edits,
imports matched to an existing record, custom mappings and Stream All retain
their current settings. Analysis sizes, buffering and proxy enforcement remain
unchanged.

MAIN's signals service now starts after MariaDB, Redis, nginx and the panel
service and restarts even after a clean exit. An initial missing database socket
can make PHP exit with status zero; previously the consumer stayed stopped and
readiness reached the stream cache only on the next minute rebuild. The fix is
an installer service policy, not a broadcast restart.

## Measurements

An isolated Ubuntu MAIN/native-LB pair used the same Koogi HLS source as the
reported channel. The original creation reached confirmed media in 25.4 seconds;
with its signals consumer stopped after boot, the cache became ready at 65.6
seconds. Selecting one video/audio track with the consumer active reached both
confirmed media and cache readiness in 5.5–8.0 seconds in two subsequent runs.
These are observations for this source and environment, not a bound on upstream
startup time.

The already-running production channel supplied its first TS packet to a test
subscriber from MAIN through the proxy in 10–12 ms. Windows VLC received its
first decoded picture at 3.9 seconds with 1-second network caching. This separates
initial source startup from later viewer joins. Test accounts use independent
connection limits and are removed after validation.
