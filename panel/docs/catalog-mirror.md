# Automatic external libraries

Full administrators can connect an Xtream account from **Distribution → External
libraries**. **Connect and copy automatically** saves the connection and queues
discovery, category-name review, import and artwork enrichment on MAIN. Closing the interface does not
cancel the job. **Analyze only** previews an immutable source snapshot without
creating content. Initial import and later synchronization include only the
chosen content types and source categories.

New category names wait for a full administrator's approval. The source job
pauses before publishing categories, its bouquet or content; the review list
itself is private and does not appear in the live category lists. The
administrator can edit a proposed name and approve individual rows or approve
the remaining names together. Once all required names are approved, the same
job resumes automatically in the original source order. Pending jobs remain
deduplicated and cannot be edited or overtaken by scheduled synchronization.

Existing imported categories remain approved with their current names. An
administrator's approved alias survives later synchronization. A changed name
from the source requires a fresh decision while the old approved name stays
live. Category approval never changes channel, movie, series or episode names.

Each source owns one bouquet, its categories, live channels, movies, series and
episodes. Category and content order come from the source response. Stable source
IDs map to stable local IDs; retries and later synchronizations update those rows.
Unrelated content is not merged or rewritten. Removed source items are retained
in the database and omitted from the refreshed source bouquet.

Source image URLs are discarded before snapshots are stored. Live logos stay
empty. Movie, series and episode artwork is resolved independently from TMDB;
only verified official TMDB image URLs are saved. Missing credentials, unmatched
titles, ambiguous matches or API errors leave images empty and eligible for retry.
Artwork never renames or reorders imported content.

Sources can select live channels, movies, series, or any nonempty combination.
Series include their episodes. Existing configurations with no selection use all
three types. Category selection is separate for each type: `null` means all
categories, a list means exactly those source category IDs, and an empty list
means none. A disappeared or unknown selected ID never expands to all categories.
Loading category choices reads only category metadata and creates no content.
Unselected content and its existing bouquet membership are retained; narrowing
a synchronization scope is not a deletion operation.

Optional title replacement rules contain `find`, `replace`, and `scope`
(`all`, `live`, `movie`, `series`, or `episode`). Rules use literal Unicode text,
ignore letter case, and run once each in the configured order. They are not
regular expressions: brackets, dollar signs and backslashes remain literal.
An empty replacement can remove a provider prefix. Each rule is limited to
128 characters per text value and a source can have at most 25 rules. A rule
that makes a previously nonempty title empty or exceeds the target name limit
is rejected before publishing that transformed name.

Rules affect local channel, movie, series and episode display names only.
Original normalized titles remain available for TMDB matching and source
identity hashes. Rules do not rename approved categories or the source bouquet,
alter source IDs, reorder content, change playback URLs, or copy upstream
artwork. A job freezes its rules, content types and category selection; a later
source edit applies to a new synchronization. Pending jobs remain protected from
edits. Source-only recovery preserves these options without replaying old jobs.
The name preview uses sample text and does not query the source or write content.

Playback uses Direct Source redirects. A viewer therefore connects to the source
and uses an upstream account connection; the source address and credentials in
its playback URL are visible to the player. An enforced backend proxy policy
blocks new copies, and also blocks an imported direct redirect if the policy is
enabled later. The feature never disables proxy protection automatically.

The worker uses bounded, resumable chunks and does not start media producers.
Software updates and recovery pause its scheduler and current chunk; checkpoints
resume afterwards without duplicating imported records.
Fresh MAIN installations configure `xcvm-catalog-mirror.timer`. Existing MAIN
deployments must install the scheduler before exposing this feature:

```sh
python3 /opt/horus_xc/deployment/setup_catalog_mirror.py /opt/horus_xc
systemctl daemon-reload
systemctl enable --now xcvm-catalog-mirror.timer
```

Private connection and job state resides in
`$XCVM_LAB_STATE/catalog-mirror`. Source credentials are sealed with its private
`source.key`. The encrypted recovery bundle includes the source key and
`sources.recovery.json`, preserving source IDs and ownership UUIDs without
replaying pending jobs. MySQL backups include the additive
`catalog_mirror_items` ownership table. Restore the paired SQL and recovery
bundle together; the first post-recovery synchronization is explicit.

Source authentication, public-address validation, TLS validation, catalog-size
limits and original database column capabilities are checked before content
creation. Legacy columns that cannot store a source title are reported rather
than silently changing the title. API keys and source credentials are never
included in public source/job responses.

Verification uses isolated HTTP fixtures, a disposable private-socket MariaDB
with the real installation schema, four-language desktop/mobile UI checks,
TMDB fixtures, cache/order checks, and recovery/security regressions. A real
provider's catalog still needs verification with that provider's own account.
