# Project delivery workflow

The user requests that every completed modification be committed and pushed to
the configured GitHub repository after the relevant checks pass. Follow that
workflow for subsequent changes unless the user explicitly says otherwise.

The working source is `panel/src`. The Git checkout is `github-ready`; inspect
its status and remote before syncing only the files changed for the task. Keep
unrelated work intact. Never commit `private`, credentials, database dumps,
runtime state, sessions, test accounts, compiled service executables or deployment secrets.
Report the verified commit link and distinguish a source push from a release
or a production deployment. Do not automatically publish a release.

# Keep the Arabic operator manual current

The user requires a complete, continuously maintained Arabic manual. Treat
documentation as part of every change to a page, action, field, permission,
validation rule, default, playback path, installer, backup, migration, update or
restore workflow. The canonical sources are `docs/manual/pages/*.json` and
`docs/manual/journeys.json`; the generated reader is `docs/manual/index-ar.html`.
Update `docs/settings-guide-ar.html` as well when settings behavior or defaults
change. Include customer setup, manager, reseller and both web players; do not
silently restrict the manual to admin pages.

Read the affected implementation and update the actual instructions and related
links. Do not invent successful tests, expose tenant data, or copy credentials
into documentation. A stored setting is not necessarily an implemented feature;
keep confirmed limitations and conditions explicit. If a source change has no
observable operating effect, record that conclusion and its reason in the review.

Before pushing, sync and stage only the authorized task files in `github-ready`,
including newly added application sources. Then, from that checkout, run:

1. `python3 tests/manual-docs.py`
2. `python3 docs/manual/manual.py review --note "Describe the reviewed behavior and documentation change"`
3. `python3 docs/manual/manual.py build`
4. `python3 docs/manual/manual.py check`

Pass `--date YYYY-MM-DD` to `review` using the client date if Cairo timezone data
is unavailable. Sync the reviewed JSON/HTML back to the primary source when the
commands run in the canonical checkout. Stage the updated manual artifacts and
re-run `check` there. The source-review guard is enforced by the existing CI
workflow; do not bypass it by refreshing hashes without reviewing the behavior.
Do not deploy production or publish a release merely to update the manual.

When delivering a new user-facing manual export, regenerate and visually inspect
the local HTML/PDF set. Keep PDFs, credentials, runtime captures and private QA
artifacts out of Git. See `docs/manual/README.md` for maintenance details.

The in-panel guide is generated from the same canonical manual. `manual.py build`
also refreshes protected `panel/src/resources/manual` data and native copies of
`hosted-ui/public/assets/usage-guide.*`; `check` rejects stale generated copies.
Keep fixed server scopes and permission filtering in all guide endpoints. Never
serve the complete manual catalog as a public asset or merely hide unauthorized
sections in the browser. Include contextual help when adding or renaming pages.
Read and write documentation and translations with explicit UTF-8 encoding;
Windows' default code page can silently corrupt Arabic. Fix source text rather
than relying on HTML rendering to repair it. The manual check rejects garbled
Arabic, and every scope must have one unique heading/anchor in the full reader.
