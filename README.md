# files_sharding — Trusted federations for Nextcloud

Distribute users across Nextcloud nodes.

**Author:** Frederik Orellana, Technical University of Denmark (fror@dtu.dk) — developed for the ScienceData cloud platform.  
**License:** AGPL-3.0

## Overview

`files_sharding` implements a master/silo architecture:

- One **master** Nextcloud instance acts as the central identity and redirect hub. Users log in at the master URL and are immediately redirected to their assigned silo.
- N **silo** Nextcloud instances each run a full, independent Nextcloud installation. A user's files live entirely on their silo.
- **Federated shares** link silos together using stable `user@master` identities, so users on different silos can share files without knowing which silo the other user is on.
- The master holds the server registry and user-to-silo assignments. Silos report free space back to the master; new users are auto-assigned to a silo by identity regex, falling back to the least-loaded silo (see *Silo selection*).

WebDAV and desktop/mobile sync clients connect directly to the silo after the initial redirect. Write operations (PUT, MKCOL, etc.) are never proxied — clients must target the silo URL directly.

## Requirements

- Nextcloud 34+ on all nodes
- PHP 8.2+
- All nodes must share the same `files_sharding_shared_secret` in `config.php`
- The master must be reachable by all silos and vice versa
- SAML login is recommended so users authenticate at the master and are redirected transparently

## Installation

Enable the app on **every** node (master and all silos):

```bash
occ app:enable files_sharding
```

Then configure each node and register the silo URLs with the master.

## Configuration

### config.php keys

| Key | Required | Description |
|-----|----------|-------------|
| `files_sharding_shared_secret` | All nodes | Long random string. Authenticates inter-server API calls. |
| `files_sharding_master` | Master only | Set to `true`. Omit or `false` on silos. |
| `files_sharding_master_url` | Silos | Public URL of the master, e.g. `https://sciencedata.dk`. |
| `files_sharding_master_internal_url` | Silos (optional) | Internal URL for silo→master calls. Falls back to `files_sharding_master_url`. |
| `files_sharding_logout_url` | Master (optional) | Where the browser lands after logout (e.g. a public welcome page). Default: `/` — note that with user_saml + multiple user backends, an anonymous `/` shows the backend-select page. |
| `files_sharding_sso_cookie_domain` | All nodes (optional) | Parent domain for the cluster SSO marker cookie (see *Cluster SSO hop*). Default: the master host minus its first label (`lab.example.org` → `.example.org`); a two-label master host disables the marker. |
| `files_sharding_hide_password_change` | All nodes (optional) | `true` hides Settings → Security → Password for every user (CSS, no core change): one story for master- and silo-homed accounts — institutional/ORCID login on the web, device/app passwords (which also work on the web login form) for everything else. |
| `files_sharding_hide_contactsmenu` | All nodes (optional) | `true` hides the header's contacts menu (the user-directory dropdown, which lists every account - in a cluster also the federation duplicates) for every user (CSS, no core change). Sharing is unaffected. |
| `files_sharding_hidden_users` | All nodes (optional) | List of uids hidden from people-search (share dialog and group member-add). Meant for service accounts. Example: `['cloud','batch']`. |

### Required appconfig (stock Nextcloud settings the cluster depends on)

```bash
occ config:app:set files_sharing show_federated_shares_to_trusted_servers_as_internal --value=true --type=boolean
```

Load-bearing (stock NC key, set on **every** node): the share dialog's
"Internal shares" box only requests remote share types when this is on — without
it cluster users on other silos cannot appear there at all, on any node. The
cluster nodes must also be in each other's trusted-servers list (Federation).
See [`docs/share-dialog.md`](docs/share-dialog.md).

### Registering silos

On the master, use the OCC commands to register each silo and assign users:

```bash
# Register a silo (positional URL and numeric id; internal URL for node-to-node calls)
occ files_sharding:server:add https://silo1.example.org 1 \
    --internal-url http://10.0.0.2 --site "Copenhagen" --user-regex '@example\.org$'

# Assign (or move) a user to a silo; --readonly for a frozen copy, --unassign to home them on the master
occ files_sharding:user:assign alice 1        # 1 = server id

# Auto-assign a user (user-regex first, then free space); --force to reassign
occ files_sharding:user:auto-assign alice

# List registered silos / user assignments
occ files_sharding:server:list
occ files_sharding:user:list [--server=1]
```

## Workaround: no file locking for listed clients

```php
'files_sharding.no_locking_user_agents' => ['Cyberduck/'],
```

A request whose User-Agent contains one of these strings runs without Nextcloud's file locking (`Application::noLockingForListedClients()`, which swaps in core's own `NoopLockingProvider` for that request, as `filelocking.enabled = false` does). Reason: Cyberduck 8.3's "edit" uploads the same file two or three times at once on each save; with locking the extra uploads get `423 Locked` and Cyberduck reports a failed upload (sometimes all of them fail). Without locking they overwrite each other with the same contents, as on the old service. Other clients keep locking. Unset/empty: off. **Remove the value once Cyberduck is fixed** (reported to iterate-ch, December 2026).

## Account policy (`Service/AccountPolicy.php`)

Cluster-wide facts about accounts, kept on the master; silos ask the master over the internal API (`internal/restricted-users`, `internal/users/{uid}/wayf`, shared-secret auth) and cache the answers.

**Restricted accounts.** Accounts that may only be used from the addresses in the system config `adminips` (comma- or space-separated prefixes; loopback always allowed; empty = off): the admin account, the privileged `cloud` (`vlantrusteduser`) account, test accounts. The list is explicit - edited under *Administration → Sharding* on the master - and applies on every node; membership of the admin group plays no part (it replaced the old admin-group rule in 1.0.29, seeded with the admin group's members plus `vlantrusteduser`). Enforced on web pages and OCS (`AdminIpMiddleware`: logout and back to the front page) and on WebDAV, device passwords included (`DAV/RestrictedAccountPlugin`: 403). Pods acting as `cloud` come from the pod network, which belongs in `adminips`.

**WAYF login.** Whether an account has ever logged in through SAML (WAYF) on the master: recorded at that login (`SamlLoginListener`, user value `files_sharding/wayf_login`), backfilled once from user_saml's accounts. The account backend alone cannot tell, as migrated accounts are ordinary database accounts until their first WAYF login, and silos hold plain copies. Used by user_pods to decide who may start containers.

## Access on request for new federated accounts (`Service/AccessRequestService.php`)

Master only, off unless configured:

```php
'files_sharding.open_signup_suffixes' => ['.dk'],              // domains let straight in
'files_sharding.access_request_notify' => ['admin@example.org'], // who is told of a request
```

A **new** account at its first SAML login (no earlier SAML login recorded, no home server) whose ID's domain (`user@domain`, the eppn scope) does not end in one of the suffixes is disabled at once (`AccessGateListener`, on user_saml's `UserFirstTimeLoggedInEvent` in the assertion consumer) and sent to a public form (`/apps/files_sharding/access-request?t=<signed token, 30 days>`): why they need access, their collaborator or project here, and an e-mail address. The request is mailed to the notify list and shown under **Access requests** on the admin page (also `occ files_sharding:access-requests [--approve UID | --decline UID]`). Approve enables the account; decline keeps it disabled; both mail the person. Logging in again while pending or declined leads back to the form.

Never gated: existing accounts (all earlier SAML accounts are marked, migrated ones have a home server), domains in the list, and anyone whose login is on its way to accepting a valid user_group_admin invitation (the inviter vouches; a gated account is then enabled). State is kept as user preferences (`access_state` = pending | approved | declined, plus the request's fields).

## Login clients for pods (`Service/OidcClients.php`)

With the OpenID Connect provider app (`oidc`, H2CK) enabled on the master, services can log people in with their ScienceData accounts. `internal/oidc/clients` (POST name, redirect_uri, gid) creates a confidential client with that one redirect URI, restricted to the group `gid` - the provider's own check: only members get a token; `internal/oidc/clients/delete` (POST client_id) removes it. Both shared-secret, master only. The answer carries the client's id and secret and the provider's addresses (issuer = the master). Used by user_pods for group pods (Overleaf). The provider has no API for other apps, so its entity classes are used directly (guarded; checked against oidc 2.6.x). Set `oidc allow_user_settings=no`, or users are asked to consent for each pod. Its authorize/consent pages are master-served (RedirectMiddleware::isMasterServedPath).

## SSH access: scp, sftp and rsync to one's files (`ssh/`)

Users copy files to and from their own files with scp (SFTP mode, the default since OpenSSH 9), sftp
and rsync, directly on their **home server**: at disk speed, with rsync's delta transfer, and Nextcloud
up to date as soon as a transfer ends (sizes, etags - parent folders included - so sync clients see it).

**How it works.** Everyone logs in as one account, `data`; the key decides who it is. The key is the
one users get with their personal certificate (Settings -> *Access & certificates*, *Download SSH key*). SSH access is
**opt-in per user**: off until the user enters the addresses they connect from (same page,
*SSH access (scp, sftp, rsync)*), so a key that ends up in the wrong place is useless elsewhere.

1. `CertificateService` keeps an index, `<datadirectory>/.files_sharding_ssh_keys`: one line
   `<uid> <ssh-rsa key> <addresses>` per user with a certificate and SSH addresses (generate/delete
   certificate and the setting update it; `occ files_sharding:ssh-keys` rebuilds it).
2. sshd's `AuthorizedKeysCommand` (`sd_ssh_keys`, run as the web server's user) finds the user by the
   key and returns `from="<addresses>",restrict,command="sd_transfer <uid>"`: sshd itself refuses other
   addresses, shells, terminals and forwarding.
3. `sd_transfer` hands over to the web server's user (sudo, this command only), `sd_transfer_www` serves
   the session confined to `<datadirectory>/<uid>/files`:
   - `rsync --server ...` -> `rrsync -munge -no-lock` (rsync's restricted mode; symlinks defused);
   - SFTP (scp, sftp, file managers) -> `rclone serve sftp --stdio` (local disk; cannot leave the folder);
   - `scp -O` (old protocol) and anything else -> refused with a short message.
4. Afterwards every folder whose inode changed during the session (new, overwritten, renamed, deleted
   entries - also where rsync keeps the source's modification times) gets a shallow `files:scan`;
   symbolic links created by the session are removed (Nextcloud has no use for them).

**Limits (tell users):** no quota check during the transfer; overwrites make no versions and deletions
skip the trash bin; no locking against simultaneous edits in the web interface; only one's own files
(not shares with you, not grant folders); one's home server only.

**Requirements:** OpenSSH, rsync, python3, rclone, sudo:

```sh
pkg install rsync python3 rclone sudo          # FreeBSD
apt install rsync python3 rclone sudo          # Debian/Ubuntu (their rsync package includes rrsync)
```

`rrsync` (rsync's restricted mode) is used from the system if it has it; otherwise `install.sh` installs
the copy bundled in `ssh/rrsync` (rsync 3.4.4's `support/rrsync`, GPL-3.0-or-later) pointed at the
local rsync.

**Installation** (as root, on each node that is a home server):

```sh
cd /usr/local/www/nextcloud/apps/files_sharding/ssh      # or the app's path on Linux
./install.sh          # scripts -> /usr/local/libexec (root-owned: sshd demands it), sd_transfer.conf,
                      # sudo rule, account 'data', log /var/log/sd_transfer.log
```

Then sshd: append `ssh/sshd_config.add` (the `Match User data` block) to `sshd_config`. If
`hosts.allow` limits sshd to admin networks, move that check into sshd as the file's example shows
(`Match User *,!data ... DenyUsers *`, `UseDNS yes` at the TOP for host names) and put
`sshd : ALL : allow` first in `hosts.allow`. Check with `sshd -t` and, before reloading,
`sshd -T -C user=root,host=<name>,addr=<address>` for the admins' and other addresses; reload with a way
back (keep a session open). Finally `sudo -u www php occ files_sharding:ssh-keys`.

Paths are in `/usr/local/etc/sd_transfer.conf` (examples: `ssh/sd_transfer.conf.freebsd`, `.linux`).
Log: `/var/log/sd_transfer.log` (session, command, folders rescanned, refusals).

**Expiry.** Access lasts as long as the user's certificate: the index leaves out expired certificates,
and the hourly background job `SshKeyIndexJob` rebuilds it, so access ends within an hour of expiry.
Renewing keeps the key; deleting the certificate removes the key at once.

**Published datasets.** SSH sessions write on the disk past Nextcloud, so Nextcloud's read-only rule for
frozen (published) datasets does not stop them. files_picocms makes them immutable on disk - see its
README, "Frozen datasets on disk".

**Removal:** delete the `Match User data` block from `sshd_config` (and restore `hosts.allow` if you moved
its admin check into sshd), reload sshd; remove `/usr/local/libexec/sd_*`, the sudo rule
(`sudoers.d/sd_transfer`), `/usr/local/etc/sd_transfer.conf`, the account `data`, and the index
`<datadirectory>/.files_sharding_ssh_keys`.

## Folder rules (Settings → Personal → folder rules)

A user can put a rule on any of their folders, at any depth (`/Data`, `/Projects/Raw/2019`):

- **Hide from sync clients:** the folder and everything in it are left out of listings and refused
  on access for the desktop and mobile sync clients (user agent `mirall/` or `ownCloudSync/`). The
  browser and other WebDAV clients still see it.
- **Allowed from:** comma-separated addresses or CIDRs; from anywhere else the folder is hidden and
  refused, for every client.

Every rule on a path or on a folder above it applies, and all must allow it. Rules are kept on the
user's home node (`files_sharding_folders`) and follow a move. The old service's "data folders" are
imported with `occ files_sharding:migrate:folders folders.json` (from the migration export; each
node takes its own users, `--dry-run` first).

## Moving a user to another home node

On the **new** home node: `occ files_sharding:user:move <user>` (`--copy-only` for a first copy
ahead of time; re-runnable). It copies the user's data folder from the old node over internal
endpoints (`internal/move/{user}/list`, `/fetch`: a tar stream of new and changed files; received
shares are mounts, not files, so they are not copied), blocks the account on the master and the old
node, copies what changed, runs each app's export on the old node and its import here, sets the new
home on the master, unblocks the account, and has the old node release what would compete (links,
websites). If an import cannot place everything, the move stops with the account blocked and
nothing released. On the old node, once the user has checked: `occ files_sharding:user:purge <user>`
(refuses while that node is the home).

**Contract for apps with per-user state on a node** (agreed 2026-09-18, no hook API): one command
class named `UserMove`, registered in the app's `info.xml`:
`occ <app>:user-move export|import|release <user> [file]`.
`export` writes JSON to the file; `import` reads it, after the files are copied and scanned, and
exits non-zero if anything cannot be placed; `release` drops the user's state on the old node.
Anything tied to a file is carried by its path in the user's home (`files/...`): file ids differ
on the new node. files_sharding runs the commands in-process on both nodes. Present: files_sharding
(Nextcloud's own state: links with the same token, shares with cluster users and groups, system
tags, favorites, comments, version records, trash, activity, preferences, password hash, device
passwords when both nodes have the same `secret`, folder rules), meta_data, markdown_notes,
files_picocms.

**Shares follow the move unnoticed.** Each recipient of a share the user made gets it in the form
that fits where they live now - a local share if on the new node, a federated share to `user@master`
otherwise (group shares: a member row, or a federated fan-out child) - at the folder they already
had, accepted, without a notification. Their received-share record is changed in place on the master
and on their home node in one call (`internal/move/share`, `Service/ShareMoveService.php`): a record
keyed by (remote, remote_id) that simply changed would be pruned and re-created by ShareSyncService,
with a notification. The old node's share rows are deleted directly, not unshared. Not moved (a given,
ARCHITECTURE decision 4): shares with servers outside the cluster, and the user's WebDAV/sync endpoint.

## Health check

    sudo -u www php occ files_sharding:check [--users] [--quiet-ok]

Read-only; exit code 1 if anything FAILs, so it can run from cron. Checks that the node
works as a cluster member: config keys set, config writable by the web server; every value
encrypted with `secret` decrypts (OCM signing key, sensitive app/user settings, stored
credentials) - after a `secret` change these silently break federated sharing; the master
answers the internal API; every other cluster node (and, on a silo, the master) is a trusted
server, so incoming shares are auto-accepted; every background job the enabled apps declare
is registered and cron runs; the nightly backup copies (zfs_backup.sh, physical boxes) are
fresh. `--users` (silos): local accounts the master places on another node. Run it after
any reinstall or restore - all of this broke unnoticed on a test node after a database rebuild.

## Architecture

### Server registry

The master stores silo metadata in `files_sharding_servers` (url, internal_url, site, total_gb, free_gb, x509_dn, user_regex). User-to-silo assignments live in `files_sharding_user_servers`.

### Silo selection (auto-assignment)

When a user with no silo assignment logs in interactively for the first time, `PostLoginListener` calls `ShardingService::autoAssign()` on the master to pick their home silo, in this priority order:

1. **Admins are skipped.** Members of the `admin` group stay on the master (they need the admin UI) and are never pushed to a silo.
2. If **no silos are registered**, the user stays on the master.
3. **Regex match first.** Each silo may define a `user_regex` (in `files_sharding_servers`). Silos whose regex matches the user ID are the candidates, sorted by free space (`free_gb`, descending); the emptiest match wins. This lets you route users to a silo by identity — e.g. send `@dtu.dk` users to a DTU silo.
4. **Default node.** If no regex matches and a default node is configured (`occ config:app:set files_sharding default_server --value <server id>`), the user goes there.
5. **Free-space fallback.** If no regex matches and there is no default node, all silos are sorted by free space and the emptiest is chosen.

Placement by institution is then pure configuration: one regex per institution node, the default node for everyone else. A node with neither a regex nor the default role only gets users by explicit assignment (e.g. a node for testing). Example: lab as default node, silo8 with `/@(?:[^@]+\.)?(?:cbs|au|aau|viauc|ucsyd)\.dk$/i`, silo9 with nothing. The rule itself is `ShardingService::chooseServer()`; `occ files_sharding:migrate:placement <users.json>` prints its decision for a list of users without assigning (migration).

The choice is stored in `files_sharding_user_servers`, then `getRedirectUrl()` sends the user there. User IDs are WAYF UIDs (`eduPersonPrincipalName`); for some institutions (e.g. DTU) this is the same as the user's email.

Because auto-assignment fires on the login event, users created **without** an interactive login (bulk/scripted provisioning or migration) are *not* assigned automatically — run `occ files_sharding:user:auto-assign <uid>` for each, or assign explicitly with `occ files_sharding:user:assign <uid> <serverId>`.

### Login redirect flow

1. User logs in at the master.
2. `PostLoginListener` looks up the user's assigned silo, auto-assigning one on first login if the user has none (see *Silo selection* above).
3. Master issues a short-lived token and redirects the browser to `https://silo/index.php/apps/files_sharding/login?token=…`.
4. The silo validates the token with the master (`/internal/token/validate`) and creates a local NC session.

### Cluster SSO hop (silo-homed user on a master-hosted page)

NC sessions are per node. A silo-homed user who opens a page served by the
**master** — typically a website (`files_picocms`) owned by a master-homed
account — has no master session, so the page would treat them as anonymous even
when its folder is shared with them. The old service copied sessions between
nodes; here the equivalent is a marker plus a token round-trip:

1. **Marker.** On login at the user's *home* node (`PostLoginListener`, or the
   silo `exchange()` that completes a master-redirected login) `SsoCookie` sets
   `files_sharding_home=<home node URL>` on the cluster's shared parent domain
   (`files_sharding_sso_cookie_domain`, else the master host minus its first
   label, e.g. `.example.org`). It names a node, never a user. Cleared on logout.
2. **Hop.** A master-served page that finds no session but sees the marker naming
   another node redirects the browser to
   `<home>/index.php/apps/files_sharding/sso/issue?target=<master>&return=<path>`.
3. **Issue.** `ssoIssue` (home node, session-authenticated) asks the master for a
   one-time token (`/internal/token`) and bounces to
   `<master>/index.php/apps/files_sharding/login?token=…&user=…&return=…`.
4. **Exchange.** The master's `exchange()` validates the token locally and opens a
   session for the user's **directory account** (every cluster user has one on
   the master — nothing is created), then redirects to `return`.

A stale marker (no session at the home node either) makes `ssoIssue` send the
browser straight back and the page renders anonymously; the caller must guard
against repeating the hop (`files_picocms` uses a 60 s host-only cookie). The
target is restricted to the master: silo-to-silo hops would have to create
accounts on the visited silo and are not offered.

### Device passwords of your own choosing

Nextcloud's *Create new app password* only generates random passwords. On
personal-settings pages this app adds an optional **Password** field to that
form (`js/device-password.js`); when filled, the submit goes to
`POST /ocs/v2.php/apps/files_sharding/api/v1/device-password` instead, which
runs the value through the password-policy app and creates a permanent app
token from it (`IProvider::generateToken()` — the token store hashes whatever
string it is given). The token appears in *Devices & sessions* like any other
and works for WebDAV/OCS clients, scripts and *Direct login*. Left empty, the
stock generated-password flow runs untouched. Not config-gated.

Hard limit from core: a device password must be at least
`PublicKeyTokenProvider::TOKEN_MIN_LENGTH` characters — **22 in stock
Nextcloud**. Core never looks shorter strings up in the token table — it takes
them for account passwords — so a shorter one could be created but never used;
the endpoint refuses them with a message (it reads the constant). The
ScienceData image lowers the constant to **8** with a one-line core patch
(mfsbsd `patch_authtoken_min_length.pl`); `js/device-password.js` assumes 8
for its early client-side message, so on a stock core the server message wins.
The password-policy app's rules apply in either case.
The endpoint also works without a browser session (HTTP basic auth):
`curl -u user:pass -H 'OCS-APIREQUEST: true' -d name=laptop -d password=… …/device-password`.

### Public links carry the master's address

A public link is a persistent identifier, so the *Public link* popup, the
link-name API and the catalog present every link in its canonical form
`<master>/shared/<token>` (`ShardingService::publicLinkUrl()`) — the old
service's form, memorable when the token is a user-chosen name, and never the
silo the owner happens to live on. The deployment must rewrite `/shared/<token>`
to `/index.php/s/<token>` (the image does, in `nc_htaccess_custom.conf`).
The master forwards a token it does not hold to the silo that does
(`Middleware/ShareLinkResolveMiddleware`, on the 404 of the share/preview
controllers; `appinfo/public.php` probes the same way for anonymous DAV), so
links keep working when users are moved between nodes. Initial state
`files_sharding.master_url` feeds the popup.

### File links that work across nodes

Nextcloud's *Internal link* (`/index.php/f/<fileid>`, from the sharing
sidebar) names a file id that exists only on the owner's node. Someone who lives
on another node has no session there, so core sends them to that node's login
page, where they cannot sign in. files_sharding adds two link forms, both
resolved through the master:

```
<master>/index.php/apps/files_sharding/f/<owner>/<fileid>/<path>
<master>/index.php/apps/files_sharding/fid/<fileid>?node=<owner's node URL>
```

- **`f/<owner>/<fileid>/<path>`, the cluster link.** This is the form to write
  into documents and notes (e.g. a lab notebook linking its data). `<owner>` is
  the uid and `<path>` the file's path in the owner's files, URL-encoded per
  segment and optional. The file id finds the file after a rename. The path
  finds it after the owner has been moved to another node, which gives every
  file a new id. The link fails only if both have happened.
  `ClusterLinkService::linkFor($owner, $fileId, $path)` builds it;
  `linkForReceived($viewer, $mountPoint, $subpath)` builds it for a file in a
  share the viewer received from another node, naming the owner's copy (the
  owner's node supplies id and path), so a sharee's link works for others too.
- **`fid/<fileid>?node=…`** is not written by anyone. `ClusterLinkMiddleware`
  sends a visitor here when they open a node's own `/index.php/f/<id>` without a
  session on that node, so a pasted *Internal link* works too. It carries no
  owner or path, so trying ids tells an anonymous caller nothing about users or
  files.

How a link resolves, for bob opening a file of alice's:

1. The master (`ClusterLinkController::f` / `fid`) sends bob through
   `dispatch`, which signs him in and lands him on his own node at `open`.
2. Bob's node asks the master (`internal/cluster-link/resolve`). The master
   looks up alice's node in its registry and asks it
   (`internal/cluster-link/shares`) which of alice's remote shares to
   `bob@<master>` contain the file, and where the file sits in each. Only the
   master knows where users live, so no node takes a server address from the
   browser.
3. Bob's node maps each answer (alice's node + share id) through its own
   `oc_share_external` rows to bob's copy of the share, and redirects him to
   `/index.php/f/<his file id>`. If owner and visitor live on the same node, core
   finds the file directly. Otherwise bob gets a plain "not shared with you"
   page (404) that names no files.

Known gap: a visitor who already has a session on the owner's node (e.g. from
an SSO hop) is not redirected, and sees core's own "not found".

### Addresses for scripts on public link pages

`PublicLinkToolsListener` + `js/public-link-tools.js` (an init script; the icons are kept in the breadcrumb row by a MutationObserver) add to every public link page that allows downloads:

- next to the "Public share" breadcrumb, for the current folder as a zip: a download icon (`<service>/shared/<token>?download[&path=…]`, no password) and a copy button (that address, or for a password link a curl command for `<service>/public/<token>/<path>/?accept=zip` with `-u x:PASSWORD`);
- "Copy download link" in a file's menu and in the toolbar of a selection: `<service>/public/<token>/<path>` (a folder: `?accept=zip`), as a curl command with `-u x:PASSWORD` for password links;
- the DICOM viewer's file action is removed on link pages.

`<service>` is `files_picocms.public_master_url`, else the master's URL; the master redirects to the server holding the files. `appinfo/public.php` serves `GET …/public/<token>/[<folder>/]?accept=zip` (or `Accept: application/zip`) as one zip archive, with read permission and unless the link forbids downloads (no tar: Nextcloud 34's tar streamer is broken).

### "Require login" on public links + access audit

The *Public link* popup has a **Require login** checkbox (share attribute
`files_sharding:require_login`, set via `PUT /ocs/v2.php/apps/files_sharding/api/v1/link-require-login`
`{path, requireLogin}`). Such a link opens only for people who hold an account
on the service, and every access is logged with their username — the old
service's feature for review workflows (requested by the DTU administration).

Enforced on every surface a link is served from (`Service/LinkPolicy`): the
share page, download and preview routes (`Middleware/RequireLoginMiddleware`),
core's public DAV `/public.php/dav/files/<token>` (`DAV/RequireLoginPlugin`,
added through `BeforeSabrePubliclyLoadedEvent`) and our anonymous
`/remote.php/public/<token>` (`appinfo/public.php`, which then accepts the
account's Basic credentials, e.g. `curl -u user:devicepassword`).

Who counts as identified on the node serving the link: a logged-in user, or a
**link visitor** — someone logged in on another cluster node. The visitor is
passed through the SSO hop: `LoginController::ssoIssue` on their home node
(now accepts any cluster node as `target`) issues a one-time master token and
sends the browser to the content node's `sso/visit`, which validates it and
records `{uid, display_name}` in the PHP session (`files_sharding_visitor`) —
no account is created on the content node. With no session anywhere, the
visitor is sent to the master's login page with `sso/issue` as `redirect_url`,
so after logging in they land back on the link. Hops are attempted once per
minute (`files_sharding_sso_tried` cookie), so a stale marker cannot loop.

Audit: `Application::boot` registers a shutdown hook that calls
`apache_note('username', <identity>)` for every request with an identified
person (logged-in user or link visitor); a LogFormat containing `%{username}n`
(the ScienceData image has it) then records who fetched what. mod_php only —
a no-op under PHP-FPM.

### WebDAV

**Where users find it.** Two places say plainly what a WebDAV client needs — server, username (raw, never URL-encoded) and that the password is a device password: the Files app's settings, where our section replaces core's WebDAV section (`js/webdav-settings.js` through the Files settings API; core's section and its navigation entry hidden by `css/webdav-settings.css`), and the Security page above *Create new app password* (`js/device-password.js`). System values: `files_sharding_webdav_url` — the address shown, a path like `/files/` (the image's rewrite) or a full URL; unset shows core's `/remote.php/dav/files/<user>/` — and `files_sharding_webdav_docs_url` — the deployment's guide, linked instead of Nextcloud's mounting guide. (`WebDavInfoListener` provides both as initial state.)

The desktop sync client and WebDAV clients belong on the user's **home** server. A client pointed at the master for a user homed on a silo is redirected there (`DAV/HomeRedirectPlugin`, 307 to the same path, method and body kept) — on `/remote.php/dav/files/<user>/…`, `/remote.php/webdav/…` and the legacy `/files/…`, `/grid/…`. It runs before authentication, since device passwords exist only on the home silo, and decides from the username alone (the path, or the Basic-auth header for the user-relative endpoints); the silo checks the credentials. Requests for another user's files and requests without a username are left alone. Note that clients generally do not resend credentials to a different host on redirect unless told to (curl: `--location-trusted`), so pointing a client straight at the home server remains the recommendation.

### Federation

Users are identified as `user@masterhost` in federation. The master proxies share acceptance and syncs share state to the correct silo via the internal API.

### Sharing model — one authority, derived caches

Sharing is **not** distributed state. The **master is the single authority** and is consulted to *resolve* what a user can access; each silo holds only a **derived cache** that it reconciles against the master. This mirrors the pre-Nextcloud ScienceData design (sharing as a function of a few authoritative tables) and is what keeps silo replacement, user migration, and downtime from being sharing problems: the worst case is staleness until the next reconcile, never permanent drift.

- **Authority (master):** incoming federated shares aggregate in the master's `oc_share_external`; the master's rows are **pull-validated** against the owning silos by `ShareAuthorityReconcileJob` (see `docs/share-lifecycle.md` — the canonical description of the share model, delivery, invariants and DAV surface).
- **Group shares** are delivered by **per-member federated fan-out** (`GroupShareFanoutService`): one real federated child `owner→member@master` per cross-silo member, riding the ordinary OCM path with a proper per-recipient token — no public link, no owner impersonation. Reconcile is stateless and idempotent; membership changes re-reconcile via `GroupMembershipListener`.
- **Cache (silo):** `ShareSyncService` materialises the master's export as `oc_share_external` mounts, **fully reconciled** (add new / prune gone) on every refresh — login, each Files-app load (`SyncExternalSharesListener`), and a master→silo push for immediacy.

**WebDAV surface** — the default endpoint serves the user's OWN data only; shares are reached through dedicated endpoints (old-service model):

| Endpoint | Content |
|---|---|
| `/remote.php/webdav`, `/remote.php/dav/files/{uid}` (also the legacy `/files`, `/grid`) | own files only for external clients (sync/curl/mounts); received shares + grant folders are concealed for requests with an `Authorization` header — the cookie-authenticated web UI keeps the stock view. Exempt: our own infrastructure acting for the user — credential-less pod-VLAN requests (`IpAuthBackend`) and trusted X.509 daemons (`X509Backend`), e.g. the PDF-signing service fetching a PDF that sits in a share |
| `/remote.php/sharingin/<owner_id>/<item>` | shares received, one dir per owner, **read/write** per share permissions |
| `/remote.php/sharingout/` | what the user has shared, flat (fan-out children collapsed) |
| `/remote.php/user_group_admin/{gid}/` | grant folders (user_group_admin app) |

## API

### OCS (admin-authenticated)

| Method | URL | Description |
|--------|-----|-------------|
| `GET` | `/ocs/v2.php/apps/files_sharding/api/v1/servers` | List silos |
| `POST` | `/ocs/v2.php/apps/files_sharding/api/v1/servers` | Register silo |
| `PUT` | `/ocs/v2.php/apps/files_sharding/api/v1/servers/{id}` | Update silo |
| `DELETE` | `/ocs/v2.php/apps/files_sharding/api/v1/servers/{id}` | Remove silo |
| `GET` | `/ocs/v2.php/apps/files_sharding/api/v1/users/{userId}/server` | Get user's silo |
| `POST` | `/ocs/v2.php/apps/files_sharding/api/v1/users/{userId}/server` | Assign user to silo |
| `DELETE` | `/ocs/v2.php/apps/files_sharding/api/v1/users/{userId}/server` | Unassign user |

### Internal (shared-secret Bearer token)

Called node-to-node; no Nextcloud session required.

| Method | URL | Description |
|--------|-----|-------------|
| `POST` | `/internal/token` | Issue login token (master) |
| `POST` | `/internal/token/validate` | Validate token (silo→master) |
| `POST` | `/internal/servers/{id}/free` | Update free GB (silo→master) |
| `GET` | `/internal/servers` | List servers (any→master) |
| `GET` | `/internal/users/search` | Search users |
| `GET` | `/internal/users/{userId}/external-shares` | Resolve share state (direct + group) |
| `POST` | `/internal/users/{userId}/sync-shares` | Sync incoming shares |
| `POST` | `/internal/shares/proxy-accept` | Proxy share acceptance |
| `POST` | `/internal/shares/live-ids` | Liveness batch: which of these share ids does this silo still serve? (master's share-authority reconcile) |
| `POST` | `/internal/users/{userId}/update` | Propagate user changes |
| `POST` | `/internal/users/{userId}/delete` | Propagate user deletion |
| `POST` | `/internal/cluster-link/resolve` | File links: where the owner lives + the owner node's answer (visitor's node→master) |
| `POST` | `/internal/cluster-link/shares` | File links: the owner's remote shares to a recipient that cover a file, with the file's path inside each (master→owner's node) |
| `POST` | `/internal/cluster-link/owner-file` | File links: a file inside a received share, as its owner has it (recipient's node→master) |
| `POST` | `/internal/cluster-link/owner-file-local` | Same, answered by the owner's node after checking the share goes to that recipient (master→owner's node) |

## Documentation

- [`docs/share-lifecycle.md`](docs/share-lifecycle.md) — the share model, cross-silo delivery, invariants and the DAV surface.
- [`docs/share-dialog.md`](docs/share-dialog.md) — the share dialog's two search boxes: all cluster users in the Internal box via the canonical `user@master` identity, the collaborator-search plugins, and the appconfig this depends on.
- [`docs/x509-auth.md`](docs/x509-auth.md) — X.509 client-certificate authentication: the `/grid/` endpoint, trusted-daemon impersonation (batch/GridFactory I/O), user-pod certs, the two headers, config keys, and the web-server forgery invariant.

## Development

No build step. Pure PHP + plain JS.

```bash
# Deploy to one node
rsync -av --delete apps/files_sharding/ server:/var/www/nextcloud/apps/files_sharding/

# Run pending migrations after schema changes
occ migrations:execute files_sharding <VersionClass>
```

## Ownership transfer (Settings → Sharing) is same-node only

Stock *Transfer ownership of a file or folder* moves the files into the
recipient's home **on the node where the sender is**. In the cluster the picker
offers every user (the sharee search lists cluster users as internal), and a
remote-homed user typically has a directory account on this node as well — so
a transfer to them would land in a home they never log into and the data would
vanish for both. `Middleware/TransferOwnershipMiddleware` therefore refuses
`TransferOwnershipController::transfer` unless the recipient is homed on this
node: on the master from the user→silo map, on a silo by asking the master
(`internal/users/search`, exact uid; fail-closed when unreachable). The stock
dialog can only show its generic error, so `js/transfer-hint.js`
(`Listener/TransferHintScriptListener`, Settings → Sharing) states the rule on
the page. Cross-node transfers would need a move between nodes — not built.
