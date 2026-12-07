# Automatic external libraries

Full administrators can connect an Xtream account from **Distribution → External
libraries**. **Connect and copy automatically** saves the connection and queues
discovery, category-name review, import and artwork enrichment on MAIN. Closing the interface does not
cancel the job. **Analyze only** previews an immutable source snapshot without
creating content. Initial import and later synchronization include every content
type the source account exposes.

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
