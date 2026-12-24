# phlix-plugin-trakt

[![tests](https://github.com/detain/phlix-plugin-trakt/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-trakt/actions/workflows/test.yml)

> Trakt scrobbler plugin for [Phlix](https://github.com/detain/phlix-server) —
> scrobbles playback to [Trakt.tv](https://trakt.tv) and syncs your watch
> history over the Trakt OAuth API.

## Overview

Connects a Phlix server to your Trakt.tv account:

- **Scrobbles** playback (start / pause / resume / stop) so Trakt shows what
  you're watching in real time and marks items watched at the end.
- **Two-way history sync** — pulls your Trakt watch history into Phlix on the
  configurable `sync_interval_minutes` interval, and pushes Phlix completions
  back to Trakt event-driven (on playback stop at ≥ 90%), never on the
  interval. A push lost to a transient failure is queued in
  `TraktPushJournal` (process-lifetime, drained on the next sync tick)
  instead of dropped. The push fires from inside the playback-stop
  scrobble path, so it needs **both** toggles. With `scrobble_enabled` off, nothing is pushed
  even while pull sync stays on. With `sync_enabled` off, nothing is pulled
  or pushed while scrobbles alone still flow. The full gate matrix is in
  [Settings](#settings).
- Authenticates via **OAuth**, refreshing tokens automatically — but only
  on a host that binds the plugin's settings writer (see the limitation
  below; today's shipped host does not).

It subscribes to `phlix.playback.started`, `phlix.playback.paused`,
`phlix.playback.resumed`, and `phlix.playback.stopped`.

> **Known limitation — a link dies roughly 90 days after you connect it
> on today's host.** The shipped Phlix server binds **no** implementation
> of this plugin's settings-persistence seam (`TraktSettingsRepository`,
> and its read companion `TraktSettingsReader`): grep the server
> src/config/start.php/bin and there is nowhere the plugin's settings
> document round-trips to storage. Trakt one-time-rotates the refresh
> token on every exchange, and refresh tokens expire roughly **90 days**
> after last use. So that a rotation cannot strand a consumed credential
> in process memory, the plugin **refuses the exchange outright** (PG-139)
> whenever no writer is bound — the fail-safe, not a cure. The visible
> consequence is a clock: scrobbles and sync run fine while the stored
> access/refresh pair is still valid, then silently stop when it ages
> out, and the only recovery is pressing **Connect to Trakt** again.
> The plugin makes this loud rather than quiet — boot logs an ERROR
> naming the missing binding (linked or not, finding phlix-trakt-003 /
> S-trakt-003) — but nothing plugin-side can persist what the host
> refuses to store. The cure is a host-side binding that round-trips
> `plugins.settings_json` through these seams; until one ships, expect
> to re-link about every 90 days. See
> [What a plugin install must provide for persistence](#what-a-plugin-install-must-provide-for-persistence).

### Terms: account, link, connection

Three words in this document name three different things and are not used
interchangeably:

- **account** — the Trakt.tv user account the server reports to: the
  external service identity (one Trakt account can be shared by every Phlix
  user).
- **link** — the pairing between this Phlix server and that account: the
  stored credential set and its lifecycle. You connect, re-link or unlink a
  *link*; when a link dies, the account and its history upstream are
  untouched.
- **connection** — the state a link is in, as the admin Services page
  labels it (**Connected** / disconnected). Prose names the label; the
  thing itself is a link.

## Requirements

Requires a Phlix server at version 1.2.4 or newer. The floor is the first
server release that carries all three host-side pieces this plugin depends
on:

- **Per-user OAuth state** — this plugin is only usable once its host has
  completed the Trakt authorization ceremony, and that ceremony runs
  entirely host-side (the server's `Phlix\Server\Integrations\Trakt\*`
  state-store copies; the plugin's own state-store family was retired in
  S-trakt-11, finding phlix-trakt-029). Every state INSERT there writes the
  `user_id` column of `oauth_state_store`, added by server migration
  `110_oauth_state_store_user_id.sql`. As measured 2026-12-01 that
  migration is in **no released server tag**, so the floor sits beyond the
  last release (v1.2.3) at the first server version that can carry it.
- **Settings metadata** — the manifest's `link` and `link_text` keys
  validate only against the host manifest schema from the `phlix-shared`
  v0.19.0 line (server tags v1.2.1+); server v1.2.0's older schema rejects
  them outright. The `tier` key needs the `phlix-shared` v0.43.0 line
  (commit ce6c60b), which no released server tag vendors — server v1.2.3
  still pins shared ^0.20.0 — so `tier` admission also rides on the first
  future release (>= v1.2.4), as with migration 110.
- **Host tick wiring** — the playback-cadence hooks resolve the entry
  instance (a live plugin object) through `PluginLoader::getEntryInstance`,
  first shipped in server v1.2.3.

`plugin.json.phlix_min_server_version` carries the same floor and
`tests/Unit/TraktManifestTest.php` pins the two surfaces together. Because
the host enforces the floor with `version_compare(Version::STRING, …)` and
server releases currently report `1.2.3`, installs from this repository's
master are refused on every tagged host until a >= v1.2.4 server is
released — that is the honest state of this dependency set, not a bug in
the version check.

### PHP extensions

Beyond the server version, the plugin needs three PHP extensions loaded in
the interpreter that runs the host server. All three are hard `require`
entries in this package's `composer.json`, so a `composer install` on a
PHP build without them fails before the plugin is ever enabled:

- **ext-curl** — the blocking HTTP fallback in `src/HttpClient.php`, used
  for every request made outside a coroutine context (inside one, the
  async path rides the host's Workerman HTTP client). Its response reader
  enforces the response-body ceiling while streaming.
- **ext-mbstring** — UTF-8-safe bounding of remote-sourced error text
  (`src/RemoteText.php`) before it is echoed into exception messages and
  log lines.
- **ext-sodium** — libsodium's authenticated `crypto_secretbox`
  (XSalsa20-Poly1305) backs `src/SodiumTokenCipher.php`, which encrypts
  OAuth tokens at rest with the host-provided `token_encryption_key`.

On the reference deployment (`apt`-based PHP), they install as
`php-curl`, `php-mbstring` and `php-sodium` (packages vary by distro —
ext-sodium ships with PHP on many builds, and mbstring/curl commonly do
too; verify with `php -m | grep -Ei 'curl|mbstring|sodium'`).

## Install

From the Phlix admin **Plugins** section, paste this repo's URL:

```
https://github.com/detain/phlix-plugin-trakt
```

…or from the CLI:

```bash
php bin/phlix plugin:install https://github.com/detain/phlix-plugin-trakt
```

> **Installs resolve through the host's catalog trust model.** A catalog
> entry pins the artifact (a 40-hex commit ref plus its sha256) and the
> server verifies both before loading anything. A repository URL that is not
> in the catalog is un-pinned: the host refuses it by default, and installs
> it only when the server runs with `PHLIX_PLUGINS_ALLOW_UNVERIFIED=1` — a
> deliberate opt-out for operators who vouch for the source themselves.
> Release-line commits reach installs through the catalog's dev channel.

> **Set `redirect_uri` before you authorize.** The redirect URI you register
> on your Trakt API app must match the one Phlix sends, byte for byte. There
> is no built-in default: with no `redirect_uri` configured the plugin logs a
> warning and **refuses to build the authorize URL or exchange the code** —
> it no longer substitutes the historic `https://localhost/...` placeholder,
> which matched no real Trakt app registration and only failed the ceremony
> after the user had already authenticated. Set `TRAKT_REDIRECT_URI` (or the
> `trakt.redirect_uri` admin setting) to your server's real callback URL and
> register the same URL with Trakt. The value must be an absolute `https://`
> URL with a host, and it may not carry userinfo or a fragment; a malformed
> one is rejected at startup rather than mid-ceremony. See **Settings** below.

### Authorizing Trakt

The OAuth ceremony runs **host-side**: the Phlix server performs the
authorization redirect, exchanges the code and stores the resulting tokens;
the plugin never shows an authorize button — it reads back what the server
stored. In order:

1. **Install** the plugin (above). Leave it disabled until step 4 — with no
   account connected the toggles have nothing to gate.
2. **Set the API credentials host-side.** On the admin **Settings** page
   (`/app/admin/settings`, **Scrobblers** section — the writable credential
   form) enter your Trakt `client_id` and `client_secret` — they save as the
   `trakt.client_id` / `trakt.client_secret` admin keys, which take
   precedence over the `TRAKT_CLIENT_ID` / `TRAKT_CLIENT_SECRET` environment
   variables. The admin **Services** page has no credential fields: it shows
   the Trakt connection status and the connect/disconnect controls only, so
   credentials typed there cannot exist (step 3 keeps that page). Create a
   Trakt API application at
   <https://app.trakt.tv/settings/apps/api/new> only if you self-host your
   own Trakt credentials. Set `redirect_uri` first (warning above).
3. **Press "Connect to Trakt"** on the admin **Services** page
   (`/app/admin/services`, Trakt.tv section). Your browser is sent to
   `https://trakt.tv/oauth/authorize`, Trakt returns to the server callback
   (`/api/v1/oauth/trakt/callback`), and the server exchanges the code. The
   `username` / `access_token` / `refresh_token` / `expires_at` settings then
   appear filled — you never type them.
4. **Enable the plugin** (the `enabled` master switch) and choose the
   behavior toggles (`scrobble_enabled`, `sync_enabled`).

## Settings

| Setting | Type | Required | Secret | Tier | Default | Description |
|---|---|---|---|---|---|---|
| `enabled` | boolean | No | No | `standard` | `false` | Master switch for the integration: turns Trakt scrobbling and history sync on or off — every other Trakt setting does nothing while this is off. Optional; default off. |
| `username` | string | No | No | `advanced` | `""` | The Trakt account Phlix is connected to; set automatically when the Trakt authorization (OAuth) flow completes. The plugin stays idle until it is present. |
| `linked_user_id` | string | No | No | `advanced` | `null` | Optional owner binding: the Phlix user id whose playback may scrobble through this connection. When set, playback events from any other user are ignored (no scrobble, no completion push). When unset, every user's playback reports under the one connected Trakt account (finding phlix-trakt-010, see README). Copy the id from the host's user administration; it does not replace the Trakt connection. The id is validated against the host users table: a binding naming a user that does not exist is refused at persist, and one whose user was deleted since is reported as unresolved on the admin plugins page rather than as healthy (finding trakt-065). |
| `access_token` | string | No | Yes | `advanced` | `null` | Obtained automatically when the Trakt authorization (OAuth) flow completes — you do not enter this by hand. Self-host API credentials (client id/secret/redirect URI) are set host-side on the Phlix server (TRAKT_* environment variables or admin Settings), not in this field; see the README. |
| `refresh_token` | string | No | Yes | `advanced` | `null` | Set automatically when the Trakt authorization (OAuth) flow completes; used to renew the access token. Not entered by hand. |
| `expires_at` | integer | No | No | `advanced` | `null` | Unix timestamp when the access token expires. Managed automatically. |
| `sync_enabled` | boolean | No | No | `advanced` | `true` | Pulls Trakt watch history into Phlix and lets finished Phlix items be pushed to Trakt; like every Trakt behavior, this is gated by the master switch above. Pulled completions are sized from the Trakt entry runtime when present, else from the local media item duration. Pushing completions additionally requires scrobbling to be enabled. Pulled Trakt items are marked watched at the time the import runs, not at their Trakt watched-at moment, because the host watch-history write seam takes no timestamp parameter (finding phlix-trakt-009); a bulk import can therefore reorder Recently Watched and Continue Watching. An item with a live in-progress Phlix session — an in-progress row with a watch heartbeat within the last 15 minutes — is skipped by the pull so an import never clobbers the resume position being watched right now (finding trakt-048). The server connects one Trakt account shared by every Phlix user (finding phlix-trakt-010). Optional; default on. |
| `sync_interval_minutes` | integer | No | No | `advanced` | `30` | How often this plugin's own scheduled Trakt→Phlix history pull runs (minutes), and the window the shared 'trakt.sync_last_run_at' completion stamp is gated against: an enable, or a tick, that finds a scheduled pull completed more recently than this interval stays quiet while the other scheduler keeps the cadence. The host server may also run its own watch-history sweep on a separate cadence; both coordinate through that stamp. Bounds: values below 1 fall back to the default 30 and values above 10080 (7 days) are clamped to it — both substitutions are logged. Saving a change persists the new value, but the shipped host stores settings without re-delivering them to the running plugin, so the new interval takes effect at the next enable: restart the host or re-toggle the plugin (finding trakt-021; the plugin does re-arm the timer live whenever the host re-delivers settings). Optional; default 30. |
| `scrobble_enabled` | boolean | No | No | `advanced` | `true` | Report playback start, pause, resume and stop to Trakt as you watch; like every Trakt behavior, this is gated by the master switch above. Phlix playback events are not mapped per user: unless the 'linked_user_id' owner binding is set, every user's scrobbles are reported under the one connected Trakt account; when it is set, events from any other user are ignored (finding phlix-trakt-010). Optional; default on. |

Which toggles gate which behavior (all three rows also require the master
`enabled` switch and completed authorization — tokens plus username, which
together are the plugin's configured state):

| Behavior | Needs `scrobble_enabled` | Needs `sync_enabled` |
|---|---|---|
| Scrobble start / pause / resume / stop | Yes | — |
| Scheduled and on-demand history pull (Trakt→Phlix) | — | Yes |
| Completion push on stop at ≥ 90% (Phlix→Trakt) | **Yes** | **Yes** |

> **`access_token` / `refresh_token` / `expires_at` are written by the Trakt
> authorization (OAuth) flow.** There is nothing to fill in here — press
> **Connect to Trakt** on the admin Services page (see **Authorizing Trakt**
> under Install). Create a Trakt API application at
> <https://app.trakt.tv/settings/apps/api/new> only if you self-host your own
> Trakt credentials.

> **Self-host credentials are configured host-side, not in this table.** Your
> app's `client_id` / `client_secret` / `redirect_uri` live on the Phlix
> **server**, which supplies them to the plugin at runtime: set the
> `TRAKT_CLIENT_ID`, `TRAKT_CLIENT_SECRET` and `TRAKT_REDIRECT_URI`
> environment variables, or enter them in the admin Settings page — the
> `trakt.client_id` / `trakt.client_secret` / `trakt.redirect_uri` keys
> there take precedence. The server's `config/scrobblers/trakt.php`
> documents that layer, and its `token_encryption_key` is what the plugin
> uses to encrypt OAuth tokens at rest.

### Credential resolution tiers

The plugin resolves its operator credentials through three tiers, lowest
precedence first:

1. **Config file** — `<phlix>/config/scrobblers/trakt.php` (`client_id`,
   `client_secret`, `redirect_uri`, `token_encryption_key`). The plugin
   looks for it five directories above its own `src/`, so in a vendored
   install (`<srv>/vendor/detain/phlix-plugin-trakt/src`) the path lands
   ABOVE the server root and this tier typically never loads (finding
   trakt-038).
2. **Environment** — `TRAKT_CLIENT_ID`, `TRAKT_CLIENT_SECRET`,
   `TRAKT_REDIRECT_URI`, `TRAKT_TOKEN_ENCRYPTION_KEY`. These are read by
   the plugin itself (via `getenv()`, then `$_ENV`, then `$_SERVER`), so
   they work in **any** install shape; an empty value counts as unset.
3. **Admin Settings** — `trakt.client_id`, `trakt.client_secret`,
   `trakt.redirect_uri`, applied when the host binds its
   `Phlix\Admin\SettingsRepository` implementation in the plugin
   container. There is no admin key for `token_encryption_key`.

A saved admin value beats an environment value; an environment value beats
a file literal. Where the file tier does not load, the env and admin tiers
still supply the three credentials needed to initialize the Trakt API
client — but because the admin tier carries no encryption key, in a
vendored install `TRAKT_TOKEN_ENCRYPTION_KEY` is the **only** live route to
`token_encryption_key`. Set that variable (or bind a `TokenCipher`, see
below); writing a `config/scrobblers/trakt.php` next to the server is read
by a standard host install only.

### What a plugin install must provide for persistence

Resolving credentials makes scrobbling and sync run; **saving** the OAuth
tokens needs a persistence writer, because the plugin never writes the
server's database by itself:

- Bind a `Phlix\Plugins\Scrobbler\Trakt\TraktSettingsRepository`
  implementation in the plugin container to persist settings and rotated
  tokens. **No released Phlix server binds one today** (finding
  phlix-trakt-003), so on a stock install this is the limitation callout
  at the top of this README: rotations are refused and the link ages out
  in roughly 90 days. Without
  it the plugin refuses token refresh once a link exists (PG-139) and
  refuses to establish a new encrypted link without a key (TRK-4) —
  fail-safe by design: Trakt one-time-rotates refresh tokens, and
  rotating one into memory that cannot be persisted destroys the link.
  The plugin says so loudly: `onEnable()` logs an ERROR naming the class
  on **every** boot with no writer bound — linked or not, since an
  unlinked install is already on the same clock (S-trakt-003).
- Bind a `Phlix\Plugins\Scrobbler\Trakt\TraktSettingsReader`
  implementation (the read companion — hosts typically bind one object
  that does both) so the stale-aware custody protections are live: it
  lets the plugin compare its write against what is at rest right now,
  instead of trusting a configure()-time snapshot that other plugin
  processes and host saves have moved past. A writer-only binding keeps
  working, minus those protections, and is named by a one-shot WARNING at
  boot (S-trakt-003; it used to wait for a persist that may never come).
- Bind a `Phlix\Plugins\Scrobbler\Trakt\TokenCipher` implementation, or
  provide `token_encryption_key` (env `TRAKT_TOKEN_ENCRYPTION_KEY` or the
  config file entry) — either one lets the plugin encrypt new links at
  rest.
  A pre-existing link on a cipher-less host depends on the form at rest: a
  link already stored as plaintext keeps storing that way (the plugin warns
  **`no token cipher available; storing OAuth tokens unencrypted`**), but a
  link stored as cipher envelopes is **refused** rather than downgraded —
  **`refusing to re-persist a token stored encrypted while no token cipher is
  available`** — because rewriting ciphertext as plaintext while still
  reporting it encrypted would strand the link. Restore the key (or re-bind
  the cipher) and re-authorize; see **Troubleshooting**.

### Cross-process token-refresh lock

Trakt one-time-rotates the refresh token, so two server processes that
refresh at the same moment burn the link. The plugin therefore takes an
advisory `flock` before every exchange, and **fails closed**: if the lock
cannot be opened the exchange is refused outright (an ERROR is logged and the
rotation retries on the next call) rather than continuing unserialized.

Resolution order for the lock file:

1. The `processLockPath` constructor seam (host/test wiring).
2. **`TRAKT_TOKEN_REFRESH_LOCK`** — an absolute path to one file shared by
   every worker of the install. Read through the same env helper as every
   other operator value (`getenv()`, then `$_ENV`, then `$_SERVER`; an empty
   value counts as unset), so it works in any install shape.
3. A default under the plugin's own data directory
   (`<plugin-home>/data/phlix-trakt-refresh-<sha256(client_id)[0:32]>.lock`),
   created lazily with mode **0700** — the directory permission is the
   defense against a local user pre-creating or squatting the path, and the
   hashed name keeps it per-account so distinct installs never queue behind
   each other.

The default deliberately avoids the system temp dir. The shipped server
systemd unit runs with `PrivateTmp=true`, which gives every worker a private
`/tmp`: a lock under `/tmp` never crosses processes there, so the
serialization would be a silent no-op. `<plugin-home>/data` sits outside that
namespace (and inside the unit's `ReadWritePaths` grant for a standard host
install). **A vendored install** (`<srv>/vendor/detain/phlix-plugin-trakt`)
under `ProtectSystem=strict` may find the plugin tree read-only; there the
data dir cannot be created, the gate fails closed, and the operator must set
`TRAKT_TOKEN_REFRESH_LOCK` to a writable path every worker can reach (for
example under `/var/phlix`).

## Network egress: proxy, DNS and IPv6 posture

Both HTTP transports (the coroutine async leg and the blocking cURL leg)
dial `api.trakt.tv` directly by default. **An install whose network
requires an egress proxy must set `TRAKT_HTTP_PROXY`** — without it every
Trakt call fails at connect time, and the failure reads as a plain
transport error, not as "a proxy is required":

- **`TRAKT_HTTP_PROXY`** — the proxy endpoint, in libcurl's
  `[scheme://]host[:port]` form, for example `http://proxy.internal:3128`
  or `socks5://proxy.internal:1080`. Read through the same env helper as
  every other operator value (`getenv()`, then `$_ENV`, then `$_SERVER`;
  an empty value counts as unset, i.e. direct egress) and applied to
  **every** request on both transports: `CURLOPT_PROXY` on the blocking
  leg, the vendored http-client's per-request `proxy` option on the async
  leg. The async vendor accepts `http://` and `socks5://` schemes (with
  optional `user:pass@` credentials); an `https://` proxy URL is rejected
  by the vendor, and a scheme it cannot parse surfaces as a connection
  error.

Proxying does **not** relax the TLS law. The proxy is a tunnel, not a
termination point: certificate verification stays fully on
(`CURLOPT_SSL_VERIFYPEER`/`VERIFYHOST=2`; `verify_peer`/`verify_peer_name`
with `peer_name` pinned to the real API host on the async leg), so a proxy
presenting its own certificate fails the handshake loudly. The HTTPS-only
scheme guard, the redirect kill (`max_redirect=0` / `allow_redirects
max=0`) and the response-body ceiling all apply unchanged through a proxy.

**DNS and address-family posture:** the plugin resolves the peer hostname
at connect time through the system resolver on both legs — libcurl on the
blocking leg (which follows the host's IPv4/IPv6 configuration, including
Happy Eyeballs where the build supports it), PHP's stream layer on the
async leg. There is no DNS-over-TLS, no address pinning and no forced
address family: the TLS pins name the peer **host**, not an IP, so an
IPv4-only, IPv6-only or dual-stack network all work as long as the
resolver answers. A resolution failure surfaces as a transport error
(`cURL error: …` / the async error callback), is bounded by the
`RemoteText` log-hygiene law, and is retried only at the caller's backoff
— the client itself never re-sends.

## Unlinking, and what happens to the credential upstream

Pressing **Disconnect** on the admin Services page clears the stored
`access_token` / `refresh_token` / `expires_at` / `username`. On the shipped
host that write reaches **storage only** — the host stores settings without
re-delivering them to the running plugin (finding trakt-021; see "Rate limits
and scheduling"), so the resident process keeps its in-memory credential
until it notices otherwise. It can notice — but only through a seam the
shipped host does not provide: the plugin's own custody read seam
(S-trakt-053 cure, review d23oh r1) compares what this instance holds with
what storage carries now, on every credential use — a playback event, a
sync tick, a token freshness check. When storage no longer carries the pair
while this instance still does, that is the unlink signal: local custody
drops immediately (the scrobble/sync legs stop on the spot) and one
best-effort revoke rides the next event-loop tick. A host that *does*
re-deliver settings fires the same revoke inline on the delivery edge.

**The precondition, stated plainly:** the read-seam detection runs only on a
host that binds `TraktSettingsReader`. The shipped Phlix server binds
**neither** of this plugin's settings seams — the "Known limitation" above
names the same missing binding behind the ~90-day re-link clock — and with
no reader bound the plugin fails open before any comparison. So on a stock
install neither unlink edge fires: not the delivery edge (trakt-021) and not
the read seam (no reader). **No automated revoke runs after Disconnect on
the shipped host**; the automated legs are what a host that binds both seams
gets.

Clearing local custody is not the whole story, and the plugin says so
(finding trakt-064): **Trakt keeps a refresh token live until natural expiry
(roughly 90 days after last use)**, so on a shared machine an unlink that
only dropped local bytes would leave a working grant upstream. On the unlink
edge the plugin therefore makes one **best-effort** call to
`POST /oauth/revoke`, revoking the refresh token — Trakt ends the whole grant
when its refresh token is revoked, so the access token goes with it (a link
that ever held only an access token revokes that instead).

The reachability boundary, stated plainly: even where the detection runs, the
automated revoke fires only while a process that still holds the credential
is alive to detect the clear. If the worker restarts before the plugin's next
credential use, the fresh process hydrates the already-cleared row, never
held the pair, and no revoke is attempted — the grant stays live upstream
until Trakt expiry. And on the shipped host the detection never runs at all,
because no reader is bound. Until the host binds both settings seams and
re-delivers settings to resident plugins, **plan on the manual revoke below
as the primary check after any Disconnect**, not as a fallback.

The posture is deliberately asymmetric, and it is a privacy posture, not just
an error-handling one:

| Concern | What the plugin does |
|---|---|
| When does the revoke actually run? | Only on a host that binds `TraktSettingsReader`: on the plugin's next credential use after the clear (playback event or sync tick), via the read-seam detection. A restart that beats that moment skips the automated leg entirely, and on the shipped host — which binds neither settings seam — no automated leg runs at all; there the manual revoke below is the only remedy. See the boundary above. |
| Does the revoke ever block or reverse the local unlink? | **No.** The detection drops local custody first and the leg rides the house one-shot timer, so no caller waits on it; the delivery edge likewise runs the revoke after hydration already completed. |
| How long can a leg wait on Trakt? | **At most 5 s.** The revoke rides its own short-budget transport (`REVOKE_TIMEOUT_SEC`), not the 15 s every ordinary API leg may use. |
| How many attempts? | **One.** No retry, no queue — a leg that can't land now isn't worth stalling anything for. |
| Is a failure silent? | **No.** It logs a WARNING naming the consequence and the manual remedy. The token value is never echoed to the log. A 2xx answer that carries an OAuth error body is treated as a failure, not a success. |
| What if there is no API client at all (operator credentials absent)? | The unlink still completes, and a WARNING states plainly that the credential **stays live upstream until Trakt expiry** — the gap is disclosed, not hidden. |

**Manual remedy** — the primary check after any Disconnect, and the fallback
whenever the automated leg fails or never ran: revoke the Phlix application
from your Trakt account at <https://app.trakt.tv/settings/connections>. That
ends the grant regardless of what this install has in memory.

## History and multi-user limitations

Two disclosed limitations shape what two-way sync can promise today.
They are pinned by tests in `tests/Unit/TraktPluginTest.php` and named
by finding id in the settings copy above.

- **Import chronology is the import moment, not the Trakt watched-at
  moment** (finding phlix-trakt-009). A pulled Trakt item is marked
  watched when the import runs, because the host watch-history write
  seam (`WatchHistory::updateProgress()`) has no timestamp parameter.
  A bulk import therefore reorders Recently Watched and Continue
  Watching listings and skews any "watched on" ordering derived from
  them. Restoring per-event chronology needs a host-side timestamp on
  that write seam; until then the pull trades chronology for the
  presence of the completion. The stamping damage is bounded at the
  seams that exist: an item whose local row shows a live in-progress
  session (playing/paused with a `last_watched_at` heartbeat inside the
  last 15 minutes) is skipped outright, so a still-playing resume
  position is never overwritten nor promoted into Recently Watched
  (finding trakt-048); every other pulled row takes the write instant.
- **One Trakt account for every Phlix user** (finding phlix-trakt-010).
  The link is per server, not per user, and every history pull
  writes into the one default profile. To stop user B's viewing from
  scrobbling under user A's account, set the `linked_user_id` owner
  binding: while it is set, playback start/pause/resume/stop events
  from any other user are ignored outright — no scrobble, no
  completion push — and each refusal is logged as a warning. The
  binding is validated against the host users table (finding
  trakt-065): a new binding naming a user that does not exist is
  refused at persist (reverted to the stored value, logged as an
  error), and a binding whose user was deleted since never blocks a
  credential write but is reported as `unresolved` in the admin SPA
  projection instead of looking healthy, with a warning naming the
  dead id. Left unset, every user's playback reports under the single
  connected account, and user B's local history still receives user A's
  Trakt pulls. Narrowing the scrobble leg is not per-user linkage: one
  account per user needs a link-to-user model on the host side
  (future work), so until that lands, run this plugin where one
  shared viewing identity is acceptable — or bind it to one owner.

## Rate limits and scheduling

Trakt throttles by request rate and answers HTTP 429 with a
`Retry-After` hint. The plugin **consumes** it: any 429 opens a
process-wide defer window of `Retry-After` plus a 60-second floor
(`TraktRateLimitException::$retryAfter` → `TraktPlugin::noteRateLimit()`).
While the window is open, scheduled sync ticks and on-demand history pulls
defer without stamping completion, scrobbles that hit the limiter are
logged and dropped (scrobbles are ephemeral), and completed-history pushes
are queued instead of attempted. A page-walk cut short by a 429 keeps and
processes the pages fetched so far and — like any truncated walk — does
not advance the sync watermark, so the next tick re-walks from the last
trusted point. Failed or deferred completion pushes are journaled and
replayed once per scheduled tick — a tick suppressed by the shared ledger
drains the journal too, and so does each on-demand `syncHistoryFromTrakt()`
pull, so a process that never arms its own timer still replays its
completions (finding phlix-trakt-006). Trakt's `/sync/history` endpoint is
idempotent, so a replay is never a double count; the journal is
process-lifetime and does not survive a restart. Only failures a replay can
actually fix take a slot: a completion skipped by local validation — the item
carries no external ID at all, so nothing was ever sent and nothing ever
could land — is logged as a skip and deliberately not journaled. The `X-Ratelimit-*`
headers on successful (2xx) responses are not carried for the same kind of
reason — no consumer: nothing in the plugin budgets against them today, so
surfacing them would be theater.

History pulling also has **two independent schedulers**: the plugin's own
periodic timer (armed from `sync_interval_minutes` on enable; a settings
save persists a new cadence, but the shipped host stores settings without
re-delivering them to the running plugin, so the change takes effect at the
next enable — restart the host or re-toggle the plugin (finding trakt-021;
the plugin does re-arm the timer live whenever the host re-delivers
settings); a saved value below 1 falls back to the default and one above
10080 minutes (7 days) is clamped, both substitutions logged) and the
host server's scheduled watch-history sweep. They now coordinate through a
shared completion ledger, the host-persisted `trakt.sync_last_run_at`
setting: when this plugin enables in a resident process it reads that stamp
first, and a pull completed inside the interval suppresses its own arm (the
active scheduler keeps the cadence). Ticks that did arm re-check the same
stamp before pulling, and a completed scheduled pull refreshes it. The
suppression is after-the-fact, not atomic: the stamp is written only when a
pull COMPLETES, so processes whose timers fire in the same second used to all
start a full walk before any of them could stamp (finding trakt-017). Each arm
now adds a per-process initial-delay offset — a hash of the worker pid capped
at 5 minutes and a quarter of the cadence — so the host's co-booted workers
reach each boundary staggered, the first scheduled pull of an interval wins,
and the staggered siblings self-silence instead of multiplying full pulls.
If the store cannot be resolved — or it offers no write leg, so nothing
could refresh the ledger — the plugin falls back to arming ungated exactly
as before. On-demand paths (the admin sync, `syncHistoryFromTrakt`) stay
ungated, and the host stamps those around its own sweep. One residual
remains: a process that skipped arming at enable only re-checks the ledger
at its next enable, so it stays quiet for pulls while the host sweep is
healthy. Its journaled completions are not stranded there: the on-demand
pull drains them after each run (finding phlix-trakt-006).

Each scheduled pull itself is a delta walk: the syncer remembers the newest
`watched_at` it has seen for the configured user (in-process, per username —
a restart simply re-pulls, which is safe) and sends it as Trakt's `start_at`
history filter, so an idle account costs almost no bandwidth instead of
re-pulling the full 10,000-entry window every tick. Pages are requested at
Trakt's maximum of 1,000 entries (ten pages per walk, same bounded worst
case as before at a tenth of the requests), local media-item lookups for both
paths compare external ids in the same JSON-quoted domain, and completions
that need a duration are sized from a single batched metadata read rather
than one query per entry. History entries that resolve to no local media item
are no longer silent: each is debug-logged, and a tick that dropped any
warns once with the count and carries `items_unresolved` in its completion
line, so `items_written: 0` is distinguishable from "nothing new". Delta
walks advance past entries that failed to resolve, so a history row whose
media item joined the library only later is retried at the next full pull
(a process restart).

## Troubleshooting

Every failure the plugin cannot recover from by itself is logged with the
`Trakt plugin:` prefix. The phrases an operator can act on, and what to do
about them — this list is deliberately **not exhaustive**: the source emits
many more transient `Trakt plugin:` and `Trakt history sync:` warnings that
name themselves and need no action beyond what the line already says:

- **`expired access token and refresh failed (manual re-authorization
  required)`** — warnings on `scrobble start skipped` / `scrobble pause
  skipped` / `scrobble stop skipped` / `history push dropped` / `history
  pull skipped` (a resume rides the `scrobble start` message) — or the error
  form **`still unauthorized after refresh; manual re-authorization
  required`** on a history push/pull. The refresh grant is dead; the usual
  causes are a password change or a revoke on Trakt, which end it. Scrobbles
  are skipped and the history legs stay unauthorized until you re-authorize:
  press **Connect to Trakt** again on the admin Services page. One completed
  OAuth flow replaces the whole token set.
- **`stored tokens could not be decrypted (key rotation or corruption);
  re-link required`** — the server's `token_encryption_key` changed (or a
  stored envelope was damaged), so the plugin cannot read its own token
  store, and it will never fall back to plaintext. Re-authorize once; the
  tokens are re-encrypted under the current key.
- **`refusing to persist a newly linked account unencrypted; no token cipher
  (configure token_encryption_key or bind
  Phlix\Plugins\Scrobbler\Trakt\TokenCipher, then re-link)`** — the first
  ever link on a host with no token cipher fails closed: the fresh tokens
  are dropped rather than written in plaintext (your other settings are
  kept). Configure `token_encryption_key` (the server's
  `config/scrobblers/trakt.php` documents that layer) and re-authorize. A
  pre-existing link on a cipher-less host degrades instead, warning
  **`no token cipher available; storing OAuth tokens unencrypted`**.
- **`refusing to re-persist a token stored encrypted while no token cipher is
  available (restore token_encryption_key or re-bind
  Phlix\Plugins\Scrobbler\Trakt\TokenCipher to keep the stored ciphertext,
  then re-link)`** — the sibling arm of the refusal above, for a host that
  already HAS a link whose stored tokens are cipher envelopes and has now
  LOST its cipher (the key was removed, or the `TokenCipher` binding went
  away). Writing now would silently downgrade that ciphertext to plaintext
  while still reporting it encrypted, so the plugin refuses and fails closed
  in memory too: the tokens are dropped from this process rather than
  half-rewritten on disk. Restore `token_encryption_key` (or re-bind the
  cipher) and re-authorize — a half-rewritten row would strand the link
  mid-flight.
- **`operator config is missing client_id, client_secret; Trakt OAuth API
  client was not initialized`** — the plugin process has no API credentials,
  so every Trakt leg stays inert. Because the Services page reads the
  *stored tokens*, the link can still show **Connected** while no traffic
  flows (estate finding phlix-trakt-003; its host-side half is tracked
  there). Save the credentials as the `trakt.client_id` /
  `trakt.client_secret` admin keys (they take precedence) or set the
  `TRAKT_CLIENT_ID` / `TRAKT_CLIENT_SECRET` environment variables, then
  restart the host or re-toggle the plugin.
- **`operator config has no redirect_uri; the OAuth authorize and code-exchange
  legs stay refused until one is configured`** — there is no built-in default
  to fall back on any more, so the ceremony is gated at the front instead of
  failing at Trakt after the user authenticates. Set `TRAKT_REDIRECT_URI` /
  `trakt.redirect_uri` to the callback registered with your Trakt app; the
  plugin itself stays enabled and every already-linked account keeps
  scrobbling and syncing (only the authorize and code-exchange legs need a
  callback). See the `redirect_uri` warning under **Install**.
- **`operator config was rejected by URL admission; Trakt OAuth API client was
  not initialized`** — the configured `redirect_uri` (or, if one is ever wired,
  the API base URL) broke the shape law: not absolute `https://`, no host,
  userinfo or a fragment embedded, a control character, a base outside
  `trakt.tv`, or a base with a query or trailing slash. The message names the
  field and the reason. The plugin runs inert on this path exactly as it does
  with missing credentials — nothing dials a host the operator never chose.
- **HTTP 429** responses are logged with the parsed `Retry-After` hint, and
  the hint opens a process-wide defer window: scheduled pulls, on-demand
  pulls and history pushes defer during it, queued completions replay on the
  next scheduled tick, and scrobbles are not pre-gated — one that meets the
  limiter is logged and dropped by design, its own hint extending the window
  for everything else (see **Rate limits and scheduling**).
- **`queued history completion dropped after repeated push failures`** — an
  ERROR: a journaled Phlix→Trakt completion has now failed
  `TraktPushJournal::MAX_ATTEMPTS` (10) replays and leaves the journal for
  good. The line carries the `media_item_id` and the attempt count. If the
  completion matters it can still be re-pushed by hand — watch the item to
  ≥ 90% again to emit a fresh stop event; an on-demand sync cannot recover
  it, because the entry has already left the journal that sync drains.
- **`could not persist scheduled-sync bookkeeping`** — a WARNING: a
  scheduled Trakt→Phlix pull completed but the shared `trakt.sync_last_run_at`
  stamp could not be written. Nothing is lost — the pull already happened; the
  only cost is that another scheduler may run one more pull inside the
  interval (the safe direction). It repeats while the settings store stays
  unwritable, so fix the store, not the sync.

## Development

```bash
composer install
vendor/bin/phpunit                       # default: deterministic Unit suite
vendor/bin/phpunit --testsuite Network   # live httpbin round trips, on demand
vendor/bin/phpstan analyse src --level=9 # CI static-analysis gate
vendor/bin/phpcs src --standard=PSR12    # CI coding-standards gate
php scripts/security-audit-check.php     # audit composer.lock (runtime + dev)
```

These deterministic gates run in CI on PHP 8.3, 8.4 and 8.5. The phpstan config
(`phpstan.neon`) carries seven `class.notFound` baseline entries — one per
concrete host class `src/` names that is absent from this package's dependency
closure: `Phlix\Auth\WatchHistory`, `Phlix\Media\Library\MediaItem`,
`Phlix\Media\Library\ItemRepository`, `Phlix\Admin\SettingsRepository`,
`Workerman\MySQL\Connection`, `Workerman\Timer`, `Workerman\Http\Client`. Per the
PG-138 rule the baseline enumerates one concrete message per class and never
widens to a wildcard or a category (the older nine-wildcard config was retired
precisely because new type errors slipped through it unnoticed);
`Workerman\Http\Response` is deliberately not listed, because `src/` never
names it. The plugin's own typed code is analysed at level 9 with no per-line
suppressions.

The entry class is `Phlix\Plugins\Scrobbler\Trakt\TraktPlugin` (implements
`Phlix\Shared\Plugin\LifecycleInterface` and
`Phlix\Shared\Plugin\ConfigurableInterface`). It runs inside a Phlix server
host, which provides the playback/library services at runtime. Host-supplied
names (`Phlix\Auth\WatchHistory`, `Phlix\Admin\SettingsRepository`,
`Phlix\Common\Http\EventLoopTls`, `Phlix\Common\Runtime\WorkerContext`,
`Phlix\Common\Uuid`, `Phlix\Media\Library\MediaItem`, `Workerman\Http\Client`,
`Workerman\Http\Response`, `Workerman\MySQL\Connection`, `Workerman\Timer`)
are provided by the test harness so the unit suite runs standalone: the four
`Workerman\*` names are class stubs in files under `tests/stubs/` that
`tests/bootstrap.php` requires, and the six `Phlix\*` names are `class_alias`
bindings defined inline in that bootstrap. Two names you may grep for are
deliberately **not** in the harness list: `Workerman\Worker` survives only in
a historical-approach docblock in `src/HttpClient.php` and nothing stubs it,
and `Phlix\Media\Library\ItemRepository` is the one host class `src/` names
without a stub — it is covered by the phpstan baseline above, and the tests
that need it alias a local fake inside `tests/Unit/TraktPluginTest.php`.
`tests/Unit/TraktManifestTest.php` re-censuses this list on every run.
`phpunit.xml` sets the default suite to `Unit` and excludes the whole
`tests/Network/` directory (its `<exclude>` names the directory, not one
file), whose tests talk to a third-party service; today that directory
holds `HttpClientNetworkTest.php` alone.

## Documentation identifiers

Docblocks, comments, and commit messages in this repo cite finding and law
ids from the estate review campaigns. Where each family resolves:

- `M-TRAKT-NN` — a review finding; the entry lives in this repo's
  `fixlog/M-TRAKT-NN__fix.md` (verdict, landing SHA, and rationale).
- `phlix-trakt-NNN` — an audit finding id from the plugin review ledger;
  the landing commit cites it in its subject or body
  (`git log --grep 'phlix-trakt-NNN'`). Disclose-only rows that landed as
  CHANGELOG prose carry no commit citation and resolve in `CHANGELOG.md`
  instead (e.g. phlix-trakt-010, -031, -042): an id counts as resolved by
  `git log` **or** the CHANGELOG.
- `PG-NNN` — an estate plan-gap id; landings are recorded the same way,
  in this repo's git history (`git log --grep 'PG-NNN'`).
- `TRK-N` / `TRK-SNN` — a Trakt law id from the 2026-11 security and
  documentation campaign; the commit that shipped the law carries the id,
  and docblocks reference the law by name (`git log --grep 'TRK-'`).
- `S-trakt-NN` — an execution-queue step id; commits landing a step carry
  the id in their subject (`git log --grep 'S-trakt-NN'`) — as the
  `[S-trakt-NN]` prefix in the earlier generations, as the trailing
  `(phlix-plugin-trakt::S-trakt-NN)` in the current lane protocol.
- `S1`, `B1`..`B8` — step letters of the 2026-06 original build plan,
  cited in `src/` and test docblocks and comments (e.g. "step S1",
  "B5:") and in the fixlog; the table below defines each letter and names
  its introducing commit on `master`.

### Build-plan step letters (S1, B1–B8)

| Letter | Shipped | Introducing commit |
| --- | --- | --- |
| S1 | Encrypt Trakt OAuth tokens at rest + redact them from the SPA | `4c0bf3e` |
| B1 | Send mandatory Trakt headers on every API call | `89ced28` |
| B2 | Wire token-refresh into the scrobble path + persist rotated tokens | `df3d2ee` |
| B3 | `findMediaItemId` id-mapping using TMDB/TVDB/IMDB | `c9482ce` |
| B4 | Single-flight lock around Trakt OAuth token refresh | `d8d494f` |
| B5 | Non-blocking async scrobble via a one-shot Workerman timer | `30c8b8b` |
| B6 | Pause/resume scrobble handlers (3-state scrobble model) | `13a1899` |
| B7 | Skip scrobble when the media item has no external ID | `5ae7c99` |
| B8 | Periodic Trakt→Phlix history sync timer | `13a1899` |

`B6` and `B8` shipped together in `13a1899`.

### Review-citation form

One canonical form for review provenance: the board lane id
`trakt__<campaign>` with the finding number, cited as
`[review trakt__secaudit Major-1]` in commit subjects and current prose;
run-scoped review rounds cite as `review <run-label> r<round>` (e.g.
`review d23oh r1`). The same campaigns appear under older aliases — bare
`secaudit`, `srphp` and `docmaint` in fixlog headers, `srphp review` in
fixlog prose, `reviews/...` path references — which stay as written: the
fixlog and CHANGELOG are verbatim history, corrected by forward entries,
never rewritten (S-trakt-059, findings trakt-080/081/084).

### Doc style

Three laws keep the prose in one voice (S-trakt-060, findings
trakt-086/089/090/091/092/093):

- **Heading case**: sentence case throughout — capitalize only the first
  word and proper nouns. Applies to `README.md` and `AGENTS.md` alike.
- **Version citations**: a released version is cited `vX.Y.Z` (`v1.2.3`,
  `v0.43.0`). The one exception is a bare field value — the literal
  `phlix_min_server_version` string and the pinned
  "version 1.2.4 or newer" sentence `TraktManifestTest` binds to it carry
  no prefix, because that prefix is not part of the stored value.
- **Terms**: *account*, *link* and *connection* mean the three things the
  [glossary above](#terms-account-link-connection) names; don't swap them.

Fixlog `## Verdict` headings stay one short line: the landing SHA and any
qualifying detail go in the body beneath, not inside the heading.

## License

MIT — see [LICENSE](LICENSE).
