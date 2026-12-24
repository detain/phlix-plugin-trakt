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
 * Read seam for the CURRENT stored Trakt settings document.
 *
 * Companion to {@see TraktSettingsRepository}: the writer tells the plugin
 * where settings GO, this seam tells it what is at REST right now. The host
 * rewrites the whole `plugins.settings_json` column wholesale and other
 * plugin processes rotate the same one-time refresh credential concurrently
 * (phlix-trakt-004), so a write-only view forces the plugin to treat its
 * configure()-time snapshot as the truth of storage — exactly the stale
 * assumption that lets a last-writer-wins clobber bury a newer credential
 * generation, and that made a host save of unmodelled keys invisible until
 * the next restart (S-trakt-04 deferred half, S-trakt-04c).
 *
 * The plugin holds one repository object and asks it for both roles
 * (`instanceof`), so a host binds a single reader/writer instance; an older
 * writer-only binding keeps working, only without the stale-aware custody
 * protections (S-trakt-003: the plugin names that degradation once, loudly,
 * at boot when it resolves such a writer — earlier it waited for the first
 * persist through it, which an install that never writes never saw).
 *
 * Implementations return the document in its STORED form: cipher envelopes
 * exactly as written, never decrypted and never normalized — the plugin's
 * drift comparison byte-compares against the stored bytes IT last wrote, so
 * both sides of every comparison are storage-shaped. An empty array means
 * "no observable row" (fresh install, or storage the plugin cannot see);
 * it is deliberately NOT treated as "the row was cleared", because a
 * transient empty read is indistinguishable from storage the plugin cannot
 * see, and reading it as a clear would discard live in-memory credentials.
 * A genuine clear IS observable: the host's disconnect write replaces the
 * token fields with nulls, so the document stays non-empty while carrying
 * no credential — {@see TraktPlugin::revokeIfStorageCleared()} detects that
 * shape on the custody paths, but only on a host that binds this seam: the
 * shipped host binds neither settings seam, so there the detection fails
 * open at the no-reader refusal and no automated revoke runs after a
 * Disconnect at all (it also does not re-deliver settings to the resident
 * plugin, finding trakt-021).
 *
 * A read that cannot be answered should throw: the plugin fails OPEN to its
 * last-observed document (a read flake must never become a custody outage)
 * and logs a warning naming the error.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.6.0
 */
interface TraktSettingsReader
{
    /**
     * The current stored settings document, in stored form.
     *
     * @return array<string, mixed> The whole stored map (the same shape
     *                              {@see TraktSettingsRepository::save()}
     *                              receives), or [] when no row is
     *                              observable. Keys the plugin does not
     *                              model must be carried verbatim — they
     *                              are the host's, and the merge in
     *                              {@see TraktPlugin::persistSettings()}
     *                              protects them on the next write.
     *
     * @throws \Throwable When storage cannot be answered; the plugin
     *                    degrades to its last-observed document.
     */
    public function current(): array;
}
