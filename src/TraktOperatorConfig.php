<?php

/**
 * TraktOperatorConfig.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

use Phlix\Admin\SettingsRepository;

/**
 * Loads the operator's Trakt application credentials, with admin-saved
 * `server_settings` values overlaid on top of the env/file config.
 *
 * ## Why this class exists
 *
 * The credentials were loaded in TWO places that disagreed (in the host
 * repo, where this class was first written):
 *
 * | site | behavior before |
 * |---|---|
 * | `TraktOAuthController::loadConfig()` | included the file, then overlaid `server_settings` |
 * | `TraktPlugin::loadConfig()` | raw `include` of the file, **no overlay** |
 *
 * A raw `include` cannot see a saved override, so the two paths could never
 * agree. The user-visible consequence was a split brain:
 * an operator who entered their credentials in the admin Settings page could
 * complete the OAuth *connect* flow, because the controller honored them, and
 * then watch history sync silently do nothing forever, because
 * `TraktPlugin::initApi()` read only the file and left `$this->api` null — at
 * which point `isConfigured()` is false and every tick is a no-op. No error is
 * logged on that path, so it presents as "Trakt connected but nothing syncs".
 *
 * ## Where each copy is consumed
 *
 * The cure above was applied to the HOST's copy of this class
 * (`Phlix\Server\Integrations\Trakt\TraktOperatorConfig`), and it is that
 * copy whose two live callers route through it: the OAuth controller reads
 * with the admin overlay applied, and the host's token-key wiring reads
 * with an explicit `null` (config/env tier by design). This repo's copy was
 * vendored in by the consolidation port — byte-identical apart from the
 * namespace — so the catalog plugin is the complete superset the host can
 * run once its embedded copy is deleted.
 *
 * In THIS repo the sole production caller is {@see TraktPlugin::loadConfig()},
 * routed through {@see self::load()}. Since phlix-trakt-003 the plugin hands
 * over a container-resolved `Phlix\Admin\SettingsRepository` when its host
 * binds one (absent → null → config/env tiers only), and the environment
 * tier is read HERE, inside the shared class — because in a vendored install
 * the production file path resolves ABOVE the server root and the file tier
 * never loads, so env is the only tier such an install can actually reach.
 * {@see TraktSettingsRepository} is a different store (the per-plugin
 * `plugins.settings_json` tier) and overrides nothing.
 * `tests/Unit/TraktLoadConfigRoutingTest.php` pins that the plugin read and
 * this class resolve the same shape and cannot drift.
 *
 * ## Precedence
 *
 * A saved setting BEATS the environment variable, which beats the file
 * literal. That is the same (initially surprising) ordering the host's
 * admin-settings path established — in a host install
 * `config/scrobblers/trakt.php` already reads `getenv()` at include time, and
 * the DB overlay is applied afterwards; the env tier {@see self::applyEnv()}
 * reproduces that ordering for every install, vendored or not. An empty env
 * value counts as unset, never as a blanking override.
 *
 * An override is applied only when it is a **non-empty string**, so clearing a
 * field in the admin UI falls back to the environment rather than blanking the
 * credential.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.5.0
 */
final class TraktOperatorConfig
{
    /**
     * Maps dotted `server_settings` keys to the local config keys they
     * override.
     *
     * These three keys exist in `phlix-shared`'s server-settings schema
     * (`trakt.client_id`, `trakt.client_secret`, `trakt.redirect_uri`).
     * `sync_interval` is deliberately absent: the sync cadence is a per-plugin
     * setting living in `plugins.settings_json`
     * ({@see TraktSettings::$syncIntervalMinutes}), not a server setting.
     *
     * @var array<string, string>
     */
    public const SETTING_KEY_MAP = [
        'trakt.client_id'     => 'client_id',
        'trakt.client_secret' => 'client_secret',
        'trakt.redirect_uri'  => 'redirect_uri',
    ];

    /**
     * Maps environment variable names to the local config keys they set.
     *
     * The names mirror the host's `config/scrobblers/trakt.php` (which reads
     * them at include time), so the same deployment env works for both
     * install shapes. `TRAKT_SYNC_INTERVAL` is deliberately absent: the sync
     * cadence is a per-plugin setting
     * ({@see TraktSettings::$syncIntervalMinutes}), same law as the admin
     * map above. Added by phlix-trakt-003: the plugin's file path is dead in
     * vendored installs, so the environment is read HERE, not only inside a
     * host file that never loads there. `TRAKT_HTTP_PROXY` is trakt-034
     * (S-trakt-033): the operator egress-proxy posture, consumed per dial by
     * HttpClient on BOTH transports ({@see HttpClient::PROXY_ENV_VAR} pins
     * the name); unlike the credentials it is never an admin setting, so it
     * lives in the env tier only.
     *
     * @var array<string, string>
     */
    public const ENV_KEY_MAP = [
        'TRAKT_CLIENT_ID'             => 'client_id',
        'TRAKT_CLIENT_SECRET'         => 'client_secret',
        'TRAKT_REDIRECT_URI'          => 'redirect_uri',
        'TRAKT_TOKEN_ENCRYPTION_KEY'  => 'token_encryption_key',
        'TRAKT_HTTP_PROXY'            => 'http_proxy',
    ];

    /**
     * Read one environment value across the three PHP channels.
     *
     * getenv() is the real process environment; the $_ENV/$_SERVER mirrors are
     * consulted too because SAPIs gate them via `variables_order`. An empty
     * string (or false/unset) is NOT an override — it reads as unset, so a
     * half-populated deployment can never blank a working credential.
     *
     * @param string $name Variable name
     *
     * @return string|null The non-empty value, or null when unset/empty.
     */
    public static function envValue(string $name): ?string
    {
        $raw = getenv($name);
        if ($raw === false || $raw === '') {
            $raw = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * Overlay the environment tier on top of an already-loaded config array.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function applyEnv(array $config): array
    {
        foreach (self::ENV_KEY_MAP as $envName => $configKey) {
            $value = self::envValue($envName);
            if ($value !== null) {
                $config[$configKey] = $value;
            }
        }

        return $config;
    }

    /**
     * Resolve the operator config through all three tiers.
     *
     * Order of application (later beats earlier):
     *  1. the config file (when present and array-returning);
     *  2. the environment tier ({@see self::applyEnv()});
     *  3. admin-saved `server_settings` ({@see self::applyOverrides()}).
     *
     * @param string                  $configFile Absolute path to `config/scrobblers/trakt.php`
     * @param SettingsRepository|null $settings   When null, the file/env values are
     *                                            returned unchanged — which is what
     *                                            happens in contexts with no database.
     *
     * @return array<string, mixed>
     */
    public static function load(string $configFile, ?SettingsRepository $settings): array
    {
        $config = [];

        if (is_file($configFile)) {
            /** @var mixed $loaded */
            $loaded = include $configFile;
            if (is_array($loaded)) {
                /** @var array<string, mixed> $config */
                $config = $loaded;
            }
        }

        $config = self::applyEnv($config);

        return self::applyOverrides($config, $settings);
    }

    /**
     * Overlay admin-saved operator credentials on top of an already-loaded
     * config array.
     *
     * Split out from {@see self::load()} so it can be exercised without
     * touching the filesystem, and so a caller that already holds the file
     * contents does not have to re-include it.
     *
     * @param array<string, mixed>    $config
     * @param SettingsRepository|null $settings
     *
     * @return array<string, mixed>
     */
    public static function applyOverrides(array $config, ?SettingsRepository $settings): array
    {
        if ($settings === null) {
            return $config;
        }

        foreach (self::SETTING_KEY_MAP as $settingKey => $configKey) {
            // getOverride(), not getEffective(): the schema default for these
            // keys is an empty string, so an effective read would overwrite a
            // real env-supplied credential with "" on every install that has
            // never visited the Settings page.
            $override = $settings->getOverride($settingKey);
            $value = $override['value'] ?? null;
            if (is_string($value) && $value !== '') {
                $config[$configKey] = $value;
            }
        }

        return $config;
    }
}
