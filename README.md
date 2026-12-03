# phlix-plugin-trakt

[![tests](https://github.com/detain/phlix-plugin-trakt/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-trakt/actions/workflows/test.yml)

> Trakt scrobbler plugin for [Phlix](https://github.com/detain/phlix-server) —
> scrobbles playback to [Trakt.tv](https://trakt.tv) and syncs your watch
> history over the Trakt OAuth API.

## Overview

Connects a Phlix server to your Trakt.tv account:

- **Scrobbles** playback (start / pause / stop) so Trakt shows what you're
  watching in real time and marks items watched at the end.
- **Two-way history sync** — PULLS your Trakt watch history into Phlix on the
  configurable `sync_interval_minutes` interval; PUSHES Phlix completions back
  to Trakt event-driven (on playback stop at ≥ 90%), never on the interval.
  The push fires from inside the playback-stop scrobble path, so it needs
  **both** toggles: with `scrobble_enabled` off nothing is pushed even while
  pull sync stays on, and with `sync_enabled` off neither pulls nor pushes
  happen while scrobbles alone still flow. The full gate matrix is in
  [Settings](#settings).
- Authenticates via **OAuth**, refreshing tokens automatically.

It subscribes to `phlix.playback.started`, `phlix.playback.paused`,
`phlix.playback.resumed`, and `phlix.playback.stopped`.

## Requirements

Requires a Phlix server at version 1.2.4 or newer. The floor is set by the
newest of three host-side pieces this plugin depends on:

- **Per-user OAuth state** — this plugin is only usable once its host has
  completed the Trakt authorization ceremony, and that ceremony runs
  entirely host-side (the server's `Phlix\Server\Integrations\Trakt\*`
  state-store copies; the plugin's own state-store family was retired in
  S-trakt-11, finding phlix-trakt-029). Every state INSERT there writes the
  `user_id` column of `oauth_state_store`, added by server migration
  `110_oauth_state_store_user_id.sql`. As measured 2026-12-01 that
  migration is in **no released server tag**, so the floor sits beyond the
  last release (1.2.3) at the first server version that can carry it.
- **Settings metadata** — the manifest's `link` and `link_text` keys
  validate only against the host manifest schema from the `phlix-shared`
  v0.19.0 line (server tags 1.2.1+); server 1.2.0's older schema rejects
  them outright. The `tier` key needs the `phlix-shared` v0.43.0 line
  (commit ce6c60b), which no released server tag vendors — server v1.2.3
  still pins shared ^0.20.0 — so `tier` admission also rides on the first
  future release (>= 1.2.4), as with migration 110.
- **Host tick wiring** — the playback-cadence hooks resolve the entry
  instance through `PluginLoader::getEntryInstance`, first shipped in
  server 1.2.3.

`plugin.json.phlix_min_server_version` carries the same floor and
`tests/Unit/TraktManifestTest.php` pins the two surfaces together. Because
the host enforces the floor with `version_compare(Version::STRING, …)` and
server releases currently report `1.2.3`, installs from this repository's
master are refused on every tagged host until a >= 1.2.4 server is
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

> **Set `redirect_uri` before you authorize.** The redirect URI you register
> on your Trakt API app must match the one Phlix sends, byte for byte. If no
> `redirect_uri` is configured, the plugin falls back to the historic built-in
> default `https://localhost/api/v1/oauth/trakt/callback` (kept unchanged so
> existing registrations keep working) and logs a warning. That localhost
> value only suits a local install: for any other host, set
> `TRAKT_REDIRECT_URI` (or the `trakt.redirect_uri` admin setting) to your
> server's real callback URL and register the same URL with Trakt. See
> **Settings** below.

## Settings

| Setting | Type | Required | Secret | Tier | Default | Description |
|---|---|---|---|---|---|---|
| `enabled` | boolean | No | No | `standard` | `false` | Turns Trakt scrobbling and sync on or off. Optional; default off. |
| `username` | string | No | No | `advanced` | `""` | The Trakt account Phlix is linked to; set automatically during authorization. The plugin stays idle until it is present. |
| `access_token` | string | No | Yes | `advanced` | `null` | Obtained automatically when you authorize Phlix with Trakt — you do not enter this by hand. Create an [API app](https://app.trakt.tv/settings/apps/api/new) only if you self-host credentials. |
| `refresh_token` | string | No | Yes | `advanced` | `null` | Set automatically during authorization; used to renew the access token. Not entered by hand. |
| `expires_at` | integer | No | Yes | `advanced` | `null` | Unix timestamp when the access token expires. Managed automatically. |
| `sync_enabled` | boolean | No | No | `advanced` | `true` | Pulls Trakt watch history into Phlix and lets finished Phlix items be pushed to Trakt. Pulled completions are sized from the Trakt entry runtime when present, else from the local media item duration. Pushing completions additionally requires scrobbling to be enabled. Optional; default on. |
| `sync_interval_minutes` | integer | No | No | `advanced` | `30` | How often the scheduled Trakt→Phlix history pull runs. Bounds: 1–10080 (7 days); below 1 falls back to the default, above the ceiling is clamped — both logged. A change saved while enabled re-arms the timer live. Optional; default 30. |
| `scrobble_enabled` | boolean | No | No | `advanced` | `true` | Report play/pause/stop to Trakt as you watch. Optional; default on. |

Which toggles gate which behavior (all three rows also require the master
`enabled` switch and completed authorization — tokens plus username, which
together are the plugin's configured state):

| Behavior | Needs `scrobble_enabled` | Needs `sync_enabled` |
|---|---|---|
| Scrobble start / pause / resume / stop | Yes | — |
| Scheduled and on-demand history pull (Trakt→Phlix) | — | Yes |
| Completion push on stop at ≥ 90% (Phlix→Trakt) | **Yes** | **Yes** |

> **`access_token` / `refresh_token` / `expires_at` are set automatically via the
> Trakt authorization (OAuth) flow — you never enter them by hand.** Create an API
> application at <https://app.trakt.tv/settings/apps/api/new> only if you self-host your own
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

## Rate Limits and Scheduling

Trakt throttles by request rate and answers HTTP 429 with a
`Retry-After` hint. The plugin parses it and surfaces it as
`TraktRateLimitException::$retryAfter`, but **deliberately does not
auto-retry**: a scrobble
that hits 429 is logged and dropped, and the next history pull simply
waits for its regular tick — a blind deferred retry against a sustained
rate limiter would queue load instead of relieving it. For the same
reason the `X-Ratelimit-*` headers on successful (2xx) responses are not
carried: nothing in the plugin budgets against them today, so surfacing
them would be theater. `retryAfter` stays on the typed exception as an
informational value for hosts that choose to consume it.

History pulling also has **two independent schedulers**: the plugin's own
periodic timer (armed from `sync_interval_minutes` on enable, and
re-armed live when a settings save moves the cadence or the sync gates —
no restart; a saved value below 1 falls back to the default and one above
10080 minutes (7 days) is clamped, both substitutions logged) and the
host server's scheduled watch-history sweep. They now coordinate through a
shared completion ledger, the host-persisted `trakt.sync_last_run_at`
setting: when this plugin enables in a resident process it reads that stamp
first, and a pull completed inside the interval suppresses its own arm (the
active scheduler keeps the cadence). Ticks that did arm re-check the same
stamp before pulling, and a completed scheduled pull refreshes it — so
across the host's many resident processes the first scheduled pull of an
interval wins and the rest self-silence instead of multiplying full pulls.
If the store cannot be resolved — or it offers no write leg, so nothing
could refresh the ledger — the plugin falls back to arming ungated exactly
as before. On-demand paths (the admin sync, `syncHistoryFromTrakt`) stay
ungated, and the host stamps those around its own sweep. One residual
remains: a process that skipped arming at enable only re-checks the ledger
at its next enable, so it stays quiet while the host sweep is healthy.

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
(`phpstan.neon`) carries ten broad `ignoreErrors` families — every
"unknown class"/"invalid type" shape, silenced because the host classes they
refer to are not available in plugin scope. The plugin's own typed code is
analysed at level 9 with no per-line suppressions.

The entry class is `Phlix\Plugins\Scrobbler\Trakt\TraktPlugin` (implements
`Phlix\Shared\Plugin\LifecycleInterface` and
`Phlix\Shared\Plugin\ConfigurableInterface`). It runs inside a Phlix server
host, which provides the playback/library services at runtime. Host-supplied
classes (`Phlix\Auth\WatchHistory`, `Phlix\Common\Uuid`,
`Phlix\Media\Library\MediaItem`, `Phlix\Admin\SettingsRepository`,
`Workerman\MySQL\Connection`, `Workerman\Worker`, `Workerman\Http\Client`,
`Workerman\Http\Response`, `Workerman\Timer`) are stubbed from
`tests/bootstrap.php` so the unit suite runs standalone. `phpunit.xml` sets the
default suite to `Unit` and excludes `tests/Network/HttpClientNetworkTest.php`,
which talks to a third-party service.

## License

MIT — see [LICENSE](LICENSE).
