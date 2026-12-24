<?php

/**
 * TraktSettingsRepository.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

/**
 * Persistence seam for Trakt scrobbler settings.
 *
 * The host application is expected to provide an implementation bound into
 * the PSR-11 container that writes the supplied settings map back to wherever
 * plugin settings live (e.g. the `plugins.settings_json` column). The plugin
 * uses this to persist rotated OAuth tokens after a refresh so the new
 * access/refresh tokens survive a restart.
 *
 * Host-reality note (finding phlix-trakt-003, adversarial review census of
 * the server repo at that date): NO implementation is bound — the server
 * carries only a docblock mention of this seam. That is the host-side half
 * of "Trakt connected but nothing syncs": with no writer resolved, PG-139
 * refuses token rotation outright (its one-time credential is never
 * exchanged into an unpersistable state) and a first-time link is refused
 * (TRK-4). Those refusals are the correct fail-safe, but they are NOT a cure.
 *
 * This is NOT remediated on the server side (the earlier wording here was
 * false as measured against the shipped host): no host binding for this seam
 * exists today. Until one lands, every install runs writer-less, and the
 * consequence is a clock, not merely a degraded mode. Trakt access tokens
 * last ~1 hour and refresh tokens expire roughly 90 days after last use, and
 * Trakt one-time-rotates the refresh token on every exchange. Because a
 * plugin without a writer cannot persist a rotated pair (PG-139 refuses the
 * exchange rather than strand it), the credential sitting in storage simply
 * ages out: scrobbling and sync stop working at the ~90-day mark and the only
 * recovery is a fresh OAuth re-link. README.md states this limitation
 * prominently.
 *
 * The plugin's posture toward the unbound seam is deliberately loud: an
 * unconditional ERROR at boot names this class whether or not the install is
 * linked yet (S-trakt-003), and a persist through a writer-less plugin logs
 * ERROR once linked (PG-139). The plugin-side cure of the credential-RESOLUTION
 * half of the same finding — reading client id/secret/redirect and the token
 * key from the env/overlay tiers without the dead file path — lands in
 * {@see TraktOperatorConfig} and {@see TraktPlugin::loadConfig()}; it makes
 * an existing link usable but cannot persist a rotation, which is what the
 * missing binding here costs.
 *
 * Implementations receive the FULL settings document, not just the model's
 * keys: the plugin builds every write as a merge over the last document it
 * was configured with (see {@see TraktPlugin::persistSettings()}), so the
 * map always carries the eight {@see TraktSettings::toArray()} keys
 * (`access_token`, `refresh_token`, `expires_at`, `sync_enabled`,
 * `sync_interval_minutes`, `scrobble_enabled`, `username`,
 * `linked_user_id`) plus `enabled` plus any unrelated host keys (client_id
 * and friends) observed at configure time. This matters because the host
 * stores settings as one
 * wholesale-rewritten `plugins.settings_json` column: a save that carried
 * only the model keys would silently wipe `enabled` and every key the
 * plugin does not model, disarming the sync gate on the next boot
 * (phlix-trakt-016). Implementations must persist the map as given.
 *
 * Atomicity (trakt-020, S-trakt-020): because the column is rewritten
 * whole, the plugin's merge-read and this save form ONE critical section —
 * every call is made while the plugin holds the same advisory flock that
 * serializes the OAuth token exchange (see
 * {@see TraktPlugin::persistSettings()}). A save can therefore never
 * interleave with a rotation and bury a consumed credential generation.
 * Implementations hold no lock of their own; the flock is the plugin's.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
interface TraktSettingsRepository
{
    /**
     * Persist the given Trakt settings map.
     *
     * @param array<string, mixed> $settings Full merged settings document to
     *                                        persist verbatim (shape: the
     *                                        stored map from configure()
     *                                        merged with the model's
     *                                        {@see TraktSettings::toArray()}
     *                                        keys and the live `enabled`
     *                                        gate — see the class note on
     *                                        why saves are whole-document)
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function save(array $settings): void;
}
