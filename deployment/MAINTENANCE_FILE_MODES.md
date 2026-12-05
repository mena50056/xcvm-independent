# Public installer permissions after maintenance

The maintenance atomic writer now applies the requested file mode explicitly,
independent of the root worker's inherited umask. A restrictive `077` umask had
turned requested `0644` installer helpers into `0600` files, so the panel's
non-root account could not read otherwise valid, root-owned, matching helpers.

The fix retains `0600` for private documents and checkpoint copies. Its root
regression installs and restores the four actual public helper paths under
umask `077`, reads them as an unprivileged user, and checks private-file modes.
The existing version-14 production checkpoint records `0644` for these helpers.

The current production incident was repaired by verifying all four original
hashes and root ownership, backing up their modes and bytes, and changing only
those public-code modes to `0644`. The application account's real `releasePlan`
then passed. No source bytes, services or business records changed in that
repair. The administrator's subsequent LB install succeeded and produced a
fresh authenticated heartbeat and system-trusted HTTPS.
