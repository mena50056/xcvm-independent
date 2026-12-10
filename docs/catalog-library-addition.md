# Library addition settings

Library discovery remains read-only. A completed preview can be configured as a
draft with defaults for live channels, movies, series metadata and episodes.
Searchable pages retain the provider's original per-kind order. An item can
inherit its type's defaults or override individual fields, including explicit
false, zero and empty values.

The selection control can include the whole scope except exclusions, or include
only explicitly selected items. Page actions save at most 50 decisions at once.
Selecting a series includes its episodes by default; an excluded parent always
excludes its children. Previously imported items are retained when excluded from a
later run, including their ownership mappings and bouquet memberships. Only
required source categories and their ancestors enter category-name review when a
partial selection is used. An explicit empty selection cannot be published; a
scheduled job that no longer matches any items ends without writing content.

## Applying a draft

Connection, content scope, category-name approval and naming rules retain their
existing workflow. Addition drafts are separate from the published configuration.
Editing a draft never queues an import or changes the settings of a running job.
Applying it publishes its settings and queues an import in one SQLite transaction.
Every job receives its own immutable, encrypted settings snapshot. Repeating the
same apply request returns the original job.

By default, local settings apply to newly created items. The explicit existing-item
option applies the chosen fields to existing owned items once. Later scheduled
syncs do not repeat that overwrite. The MySQL ownership ledger keeps hashes of
the values actually applied, so subsequent edits in the normal content forms are
preserved during content and artwork refreshes. Legacy items without a baseline
keep uncertain local settings instead of being silently adopted as managed.

## Delivery and references

* Direct Link preserves the library's account-based redirect behavior.
* Proxy Protection relays the source through an eligible selected server. Live
  playback uses MPEG-TS output. Protected movies and episodes currently require
  MAIN, because serve-only load balancers do not have PHP VOD admission.
* Server processing uses normal server assignments, including supported parent
  distribution and On Demand settings. Copying does not itself start producers;
  the normal content pages manage starting and processing the resulting items.

Only options consumed by the selected mode are exposed as applicable. Changing
an item's mode omits incompatible inherited defaults; explicitly contradictory
overrides still fail validation. Category and bouquet routing supports source,
append and replace. Episode access remains governed by its parent series bouquet.
Symlinks are not offered for HTTP library URLs. Provider IDs, watch URLs, order and
episode relationships remain managed. Artwork URLs remain TMDB-only; per-item
TMDB hints do not change provider identity. Episode hints identify the parent TV
series.

Every effective item's references, text representation, delivery and node settings
are checked before the worker creates content. The importer checks final existing
delivery and assignments again within its transaction. An invalid later item
cannot bypass whole-job preflight by appearing on another review page.

## Optional synchronization and incremental publication

New connections default to manual synchronization. An administrator can opt in
to 15-minute, hourly, six-hour or daily runs, or turn automatic runs off without
changing the source credentials, reviewed snapshot or in-flight job. The
independent schedule action never triggers a preview. Turning it off affects
future automatic runs; an already queued or running import continues. Manual
synchronization remains available. Existing schedules are preserved when editing
a connection unless the administrator explicitly changes them.

The provider API still supplies complete catalogue indexes and series details;
it does not offer a reliable changed-items feed. Newly queued imports and syncs
compare normalized metadata, source order, routing, effective settings and watch
URLs against the owned target. Unchanged items avoid business and ownership
writes, producer notifications and per-item cache publication. Successful TMDB
matches are reused; unresolved artwork retains its retry backoff. Manual target
edits, one-time application of existing-item settings, deleted targets and changed
episode relationships retain their normal handling.

Changed stream/series IDs and catalogue invalidations are recorded in an InnoDB
outbox in the same transaction as their target writes. Cache publication drains
only these intents, publishing membership maps before stream entries, and
acknowledges them after success. A later job recovers unfinished publications for
the same source without touching another source. Unchanged repeated imports do
not rebuild the whole library twice. Jobs already in progress at deployment keep
their original full-cache path so a partial legacy run cannot lose invalidations.

## Secrets and recovery

Credentials in local source options are encrypted with the MAIN source-state key
in published settings, drafts and job snapshots. Public replies expose configured
status and blank controls. A blank unchanged secret retains its value; explicit
clear actions remove it. Source-only recovery schema 3 includes encrypted published
settings and item overrides, but no drafts, jobs or automatic replay. Schemas 1 and
2 remain readable.

Item pages and save batches are limited to 50 entries and the existing 128 KiB
request limit. Profiles, total private configuration and the number of overrides
are bounded. User-entered values never become SQL column names or file paths for
configuration storage.
