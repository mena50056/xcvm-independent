# Arabic operator manual

Open [index-ar.html](index-ar.html) for the complete Arabic reader. It includes
admin, reseller, customer setup, panel manager and both player scopes. The linked
[settings volume](../settings-guide-ar.html) explains the 382 settings controls.

## Authoritative content

- `pages/*.json`: one entry for each registered route and hosted UI state.
- `journeys.json`: complete operating sequences across several pages.
- `catalog.py`: static route and form discovery; never boots the application.
- `manual.py`: content validation, deterministic HTML generation and source guard.
- `source-review.json`: hashes of reviewed, Git-indexed application files.
- `reviews.json`: bounded review history, with a concrete explanation per review.

Page IDs use `scope:route`; hosted screens use stable topics such as
`client:main` or `manager:security`. Mark internal routes as `utility`, `action`
or `alias` rather than claiming they are independent HTML pages. Document both
the normal result and relevant failure conditions. Field and action descriptions
must come from the current controller, template and handler, not from the route
name alone. Related links must point to existing page IDs.

The operational [source-protection guide](../source-protection-ar.md) supplements
the existing stream, movie, server and settings topics. Keep it and the protected
source journey current when the protocol, key lifecycle, activation audit,
supported modes, diagnostic policy or rollout behavior changes. It does not
represent an additional web route or a new settings checkbox. Portable exports
include this guide beside the searchable reader and combined PDF.

## Update after application changes

Read the source diff first. Update affected JSON entries, the cross-page journeys
and the settings volume as necessary. New routes require new entries. A feature
that is disabled or not implemented must not be presented as an available action.
Do not put real account names, IP addresses, passwords, tokens or runtime dumps
in these public sources.

After staging new application files in the Git index, run from the Git checkout:

```sh
python3 tests/manual-docs.py
python3 docs/manual/manual.py review --note "Explain the reviewed behavior and the corresponding guide changes"
python3 docs/manual/manual.py build
python3 docs/manual/manual.py check
```

The review date defaults to Africa/Cairo. Use an explicit client date with
`--date YYYY-MM-DD` if timezone data is unavailable. `inventory` prints the
current route registry for reconciliation.

Use explicit UTF-8 when reading and writing source JSON/HTML, especially on
Windows. Validation rejects recoverable Arabic encoding corruption before the
protected runtime JSON is built. Scope categories render contiguously even when
their entries appear in different source documents, preserving unique anchors.

The guard reads tracked application source, not private files or server state.
It fails when a route is undocumented, an application fingerprint changes without
review, a related link or source reference breaks, content changes without review,
or generated HTML is stale. It is a consistency guard, not a substitute for
reviewing what a code change means. A no-behavior-change refactor still requires
an explicit review note; never update fingerprints to conceal an undocumented
feature change.

`index-ar.html` embeds its fonts and works locally without a service or network.
Search and filters execute only in the document. It does not send requests to a
panel. The operating manual is documentation only: running these commands does
not save settings, start streams, install services or publish a release.

## Exports and scheduled upkeep

For a portable manual, place `index-ar.html` under a `manual` directory and the
settings guide one directory above it. Export both volumes using the browser's
print styles, and combine them if a single PDF is needed. Inspect the rendered
PDF pages and confirm the expected routes before delivery. PDFs and private
captures are local delivery artifacts and are not committed.

The Codex upkeep job, when enabled and its local environment is available,
checks committed application changes and updates documentation only. CI remains
the immediate check on every push. A local hourly job cannot guarantee execution
while the device or app is unavailable, and it does not inspect runtime-installed
third-party module pages absent from the repository.

## In-panel contextual reader

The `دليل الاستخدام` button opens the current page in a read-only dialog. Native admin, reseller, both players, customer control and manager sessions each use an authenticated server endpoint with a fixed scope. Permission-hidden topics and related links are removed before JSON is returned. Limited administrators and resellers receive a safe overview on allowed pages rather than operational instructions for actions they may not perform. No source/API appendices or tenant records are sent. Closing the reader clears its contents; opening it rechecks the session and permissions.

`manual.py build` also generates protected `panel/src/resources/manual/pages/*.json` and mirrors the shared reader JS/CSS to the three native asset trees. These outputs ship in normal packages and are checked byte-for-byte by `manual.py check`. They are excluded from the source-review hash to avoid a generation cycle, but stale or missing copies fail the dedicated output check. Edit the canonical docs and `hosted-ui/public/assets/usage-guide.*`, not generated copies. Custom module pages need a reviewed manual entry and an explicit permission gate; otherwise the reader shows its allowed index.
