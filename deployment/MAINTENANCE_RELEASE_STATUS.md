# Installed release presentation

An installed release is separate from a release that can be applied. Previously,
after a successful update, the version/replay gate correctly refused another
application but the client center described that refusal as an incompatibility.

The coordinator now publishes `release.installed` after verifying the selected
signed release and inspecting the identity-pinned targets. Every actual target
must have its exact version, sequence and release ID, a successful signed update
receipt for its role, and no active or uncertain host maintenance job. Missing
receipts, mixed versions, a foreign release ledger or rollback cannot establish
this presentation state. An empty LB inventory requires only MAIN and GUI.

The client center presents a proven installed release as **Current release** and
**Installed**, with an informational message in English, Arabic, French and
Spanish. It continues to disable the update action. Equal version labels alone,
an unverified signature, an inspection failure or an active task do not produce
the up-to-date message. A subsequently published candidate restores the normal
available-release presentation.

Compatibility, signature enforcement, authorization and replay checks still
decide whether an update can run. The presentation flag never authorizes it.
Focused coordinator and UI regressions cover these states and language changes.
