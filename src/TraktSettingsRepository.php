<?php

/**
 * Phlix media server component: Trakt.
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
 * the server repo at that date): NO implementation was bound — the server
 * carried only a docblock mention of this seam. That is the host-side half
 * of "Trakt connected but nothing syncs": with no writer resolved, PG-139
 * refuses token rotation outright (its one-time credential is never
 * exchanged into an unpersistable state) and a first-time link is refused
 * (TRK-4). Those refusals are the correct fail-safe; the missing binding is
 * the host defect, remediated on the server side, not papered over here.
 *
 * Until a host binds an implementation, a linked install degrades loudly
 * (boot + persist-time ERROR lines name this class); the plugin-side cure of
 * the same finding — resolving credentials and the token key from the
 * env/overlay tiers without the dead file path — lands in
 * {@see TraktOperatorConfig} and {@see TraktPlugin::loadConfig()}.
 *
 * Implementations receive the FULL settings document, not just the model's
 * keys: the plugin builds every write as a merge over the last document it
 * was configured with (see {@see TraktPlugin::persistSettings()}), so the
 * map always carries the seven {@see TraktSettings::toArray()} keys plus
 * `enabled` plus any unrelated host keys (client_id and friends) observed
 * at configure time. This matters because the host stores settings as one
 * wholesale-rewritten `plugins.settings_json` column: a save that carried
 * only the model keys would silently wipe `enabled` and every key the
 * plugin does not model, disarming the sync gate on the next boot
 * (phlix-trakt-016). Implementations must persist the map as given.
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
