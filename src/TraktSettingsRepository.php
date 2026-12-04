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
 * Implementations should accept the same key shape produced by
 * {@see TraktSettings::toArray()}.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
interface TraktSettingsRepository
{
    /**
     * Persist the given Trakt settings map.
     *
     * @param array<string, mixed> $settings Settings to persist
     *                                        (shape: {@see TraktSettings::toArray()})
     *
     * @return void
     *
     * @since 1.1.0
     */
    public function save(array $settings): void;
}
