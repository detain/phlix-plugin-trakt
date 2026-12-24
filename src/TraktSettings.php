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
 * Installation-level settings for the Trakt scrobbler plugin.
 *
 * Stores OAuth tokens, sync preferences, and user identity for the ONE
 * connected Trakt account. These settings are per plugin installation, not
 * per Phlix user (finding phlix-trakt-010): the optional `linked_user_id`
 * owner binding narrows which Phlix user's playback may scrobble through
 * the link, but it does not make the connection per-user. Settings are
 * serialized to JSON and stored in the plugins.settings_json column,
 * loaded via Plugin::configure() on enable.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
final class TraktSettings
{
    /**
     * Proactive refresh buffer: refresh token when it expires within this many seconds.
     *
     * Trakt tokens typically expire in 3 months, but we refresh proactively to avoid
     * edge-case failures. 5 minutes gives enough headroom for the HTTP round-trip
     * to complete before the token actually expires.
     */
    private const TOKEN_REFRESH_BUFFER_SECONDS = 300;

    /**
     * Value substituted for a PRESENT raw OAuth token in the
     * {@see TraktSettings::redact()} projection (trakt-041): the log or
     * display surface can see a token exists without seeing the credential.
     */
    private const REDACTION_MARKER = '[redacted]';

    /**
     * Owner-binding verdicts reported to the admin SPA as
     * `linked_user_status` (finding trakt-065, S-trakt-054).
     *
     * The binding is operator-typed metadata copied out of user
     * administration, and the host deletes user rows when an account goes —
     * so a stored id can stop meaning anything while the settings document
     * keeps carrying it and the SPA keeps showing it as healthy. These four
     * values are the whole vocabulary: {@see LINKED_USER_UNBOUND} and
     * {@see LINKED_USER_OK} are the two healthy shapes,
     * {@see LINKED_USER_UNRESOLVED} is the dead binding the finding is about,
     * and {@see LINKED_USER_UNKNOWN} keeps "we could not look it up" out of
     * the same box as "no such user".
     */
    public const LINKED_USER_UNBOUND = 'unbound';

    public const LINKED_USER_OK = 'ok';

    public const LINKED_USER_UNRESOLVED = 'unresolved';

    public const LINKED_USER_UNKNOWN = 'unknown';

    /**
     * The token properties are public readonly for in-process use only. The
     * raw accessor {@see TraktPlugin::getSettings()} is protected
     * (phlix-trakt-025: no public plugin surface hands out this object), and
     * an instance obtained through it must never be serialized to a client —
     * {@see self::toSpaArray()} is the only admin-facing projection and it
     * omits the raw tokens.
     *
     * @param string|null $accessToken OAuth access token (null when not authenticated)
     * @param string|null $refreshToken OAuth refresh token (null when not authenticated)
     * @param int|null $expiresAt Unix timestamp when access token expires (null when not set)
     * @param bool $syncEnabled Whether two-way history sync is enabled
     * @param int $syncIntervalMinutes How often to run Trakt→Phlix sync (in minutes)
     * @param bool $scrobbleEnabled Whether scrobbling on playback events is enabled
     * @param string $username Trakt username for attribution
     * @param string|null $linkedUserId Phlix user id the link is bound to, or null
     *        for the unbound single-account mode (finding phlix-trakt-010): when
     *        set, playback events from any other Phlix user are ignored by the
     *        scrobble handlers; when null, every user's playback reports under
     *        the one connected account (the disclosed limitation).
     */
    public function __construct(
        public readonly ?string $accessToken = null,
        public readonly ?string $refreshToken = null,
        public readonly ?int $expiresAt = null,
        public readonly bool $syncEnabled = true,
        public readonly int $syncIntervalMinutes = 30,
        public readonly bool $scrobbleEnabled = true,
        public readonly string $username = '',
        public readonly ?string $linkedUserId = null,
    ) {
    }

    /**
     * Create settings from an array (as loaded from DB settings JSON).
     *
     * When a {@see TokenCipher} is supplied, the stored `access_token` /
     * `refresh_token` values are decrypted on the way in (they are written
     * encrypted by {@see TraktSettings::toStorageArray()}). When no cipher is
     * supplied — e.g. host has no encryption key, or a caller passing
     * plaintext test data — an ENVELOPE-MARKED field is dropped to null,
     * and with it the expiry (PG-131: the three token fields drop as one
     * unit): without a key to open it, a `v1:` value is a sealed
     * credential, not a token, and the verbatim pass-through used to hand
     * the literal envelope string onward as the bearer value (finding
     * trakt-014, S-trakt-014 — the cipher-null twin of the decrypt law
     * M-TRAKT-20 closes for corrupt envelopes). An unmarked value stays
     * legacy plaintext and passes through, so tokens written before
     * encryption was enabled still load.
     *
     * @param array<string, mixed> $data Key-value array from settings_json
     * @param TokenCipher|null $cipher Optional decryptor for the token fields
     *
     * @return self
     *
     * @since 1.1.0
     */
    public static function fromArray(array $data, ?TokenCipher $cipher = null): self
    {
        $accessToken = is_string($data['access_token'] ?? null) ? $data['access_token'] : null;
        $refreshToken = is_string($data['refresh_token'] ?? null) ? $data['refresh_token'] : null;
        $expiresAt = is_int($data['expires_at'] ?? null) ? $data['expires_at'] : null;

        if ($cipher !== null) {
            $accessToken = $accessToken !== null ? $cipher->decrypt($accessToken) : null;
            $refreshToken = $refreshToken !== null ? $cipher->decrypt($refreshToken) : null;
        } else {
            // S-trakt-014 (finding trakt-014): no cipher means nothing here
            // can open a v1: envelope, so an envelope-marked field is not a
            // token — it drops. Unmarked values keep the documented legacy
            // plaintext pass-through, so a half-ciphertext row still rides
            // its plaintext leg. An expiry drops with either sealed leg:
            // PG-131's one-unit law (see withTokenPair(), the route the
            // corruption arm takes) — leaving it behind projected
            // token_expires_at next to has_tokens: false, a live clock on a
            // credential the plugin had just declared it does not hold
            // (review r1 minor).
            $sealedLegDropped = false;
            if (SodiumTokenCipher::isEnvelope($accessToken)) {
                $accessToken = null;
                $sealedLegDropped = true;
            }
            if (SodiumTokenCipher::isEnvelope($refreshToken)) {
                $refreshToken = null;
                $sealedLegDropped = true;
            }
            if ($sealedLegDropped) {
                $expiresAt = null;
            }
        }

        return new self(
            accessToken: $accessToken,
            refreshToken: $refreshToken,
            expiresAt: $expiresAt,
            syncEnabled: is_bool($data['sync_enabled'] ?? null) ? $data['sync_enabled'] : true,
            syncIntervalMinutes: is_int($data['sync_interval_minutes'] ?? null) ? $data['sync_interval_minutes'] : 30,
            scrobbleEnabled: is_bool($data['scrobble_enabled'] ?? null) ? $data['scrobble_enabled'] : true,
            username: is_string($data['username'] ?? null) ? $data['username'] : '',
            // '' and non-strings coerce to null (unbound): the binding is only
            // ever an explicitly declared user id.
            linkedUserId: is_string($data['linked_user_id'] ?? null) && $data['linked_user_id'] !== ''
                ? $data['linked_user_id']
                : null,
        );
    }

    /**
     * Convert settings to the in-memory array (raw token values, no encryption).
     *
     * This is the plaintext representation used internally (e.g. re-applying
     * settings through {@see TraktPlugin::configure()}). It MUST NOT be written
     * verbatim to the database — use {@see TraktSettings::toStorageArray()} for
     * the at-rest payload — and MUST NOT be returned to the admin SPA — use
     * {@see TraktSettings::toSpaArray()} for that.
     *
     * Exposure law (phlix-trakt-025): this shape stays public ONLY as the
     * {@see TraktPlugin::configure()} round-trip form. The plugin never hands
     * out it, nor the object behind it, from any public method — the raw
     * accessor is protected and the TraktPluginTest reflection walk pins
     * that every public plugin surface stays off the raw token state.
     *
     * Call-site law (trakt-041, S-trakt-039): the ONLY sanctioned callers of
     * this raw serializer inside src/ are its own class internals —
     * {@see TraktSettings::toStorageArray()} and
     * {@see TraktSettings::redact()} — and the census test
     * (TraktSettingsToArrayCensusTest) fails the suite the moment any other
     * src/ file reaches for it. Anything destined for a log line, an error
     * message or a display surface must use {@see TraktSettings::redact()}
     * instead; the admin SPA keeps its own projection,
     * {@see TraktSettings::toSpaArray()}.
     *
     * @return array<string, mixed>
     *
     * @since 1.1.0
     */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'expires_at' => $this->expiresAt,
            'sync_enabled' => $this->syncEnabled,
            'sync_interval_minutes' => $this->syncIntervalMinutes,
            'scrobble_enabled' => $this->scrobbleEnabled,
            'username' => $this->username,
            'linked_user_id' => $this->linkedUserId,
        ];
    }

    /**
     * Project the settings for LOG/DISPLAY with the OAuth tokens redacted.
     *
     * trakt-041 (S-trakt-039): {@see TraktSettings::toArray()} emits the raw
     * access/refresh tokens — safe only for the allow-listed round-trip
     * consumers its call-site law pins, never for a log line. This is the
     * projection to reach for when the settings map must be written to a
     * logger, an exception context or any other display surface: the same
     * keys and shape as toArray(), with each PRESENT token replaced by the
     * {@see REDACTION_MARKER} and an absent token left null, so "no token"
     * and "token present but hidden" stay distinguishable without ever
     * carrying the credential itself.
     *
     * @return array<string, mixed>
     *
     * @since 1.6.0
     */
    public function redact(): array
    {
        $data = $this->toArray();

        if ($data['access_token'] !== null) {
            $data['access_token'] = self::REDACTION_MARKER;
        }
        if ($data['refresh_token'] !== null) {
            $data['refresh_token'] = self::REDACTION_MARKER;
        }

        return $data;
    }

    /**
     * Convert settings to the AT-REST storage array (tokens encrypted).
     *
     * Identical to {@see TraktSettings::toArray()} except the `access_token`
     * and `refresh_token` fields are encrypted with the supplied
     * {@see TokenCipher} so the raw, long-lived OAuth credentials never land in
     * `plugins.settings_json` as plaintext.
     *
     * Graceful degrade: when no cipher is supplied (host has no encryption key)
     * the tokens are stored as-is. Callers should log a warning in that case.
     *
     * @param TokenCipher|null $cipher Optional encryptor for the token fields
     *
     * @return array<string, mixed>
     *
     * @since 1.1.0
     */
    public function toStorageArray(?TokenCipher $cipher = null): array
    {
        $data = $this->toArray();

        if ($cipher === null) {
            return $data;
        }

        if ($this->accessToken !== null) {
            $data['access_token'] = $cipher->encrypt($this->accessToken);
        }
        if ($this->refreshToken !== null) {
            $data['refresh_token'] = $cipher->encrypt($this->refreshToken);
        }

        return $data;
    }

    /**
     * Whether a raw stored settings map holds tokens in ENCRYPTED form.
     *
     * S-trakt-04 (phlix-trakt-015): reads the stored fields themselves (no
     * decryption) so the plugin can tell ciphertext-at-rest from legacy
     * plaintext. Either token field carrying the cipher envelope marks the
     * row as encrypted — a half-ciphertext row still holds credentials
     * whose form must not be silently rewritten, and the SPA's
     * `token_encrypted` flag must never claim a form storage does not
     * actually have.
     *
     * @param array<string, mixed> $stored The raw stored settings map
     *
     * @return bool True when at least one token field carries the v1: envelope
     */
    public static function storageFormIsEncrypted(array $stored): bool
    {
        return SodiumTokenCipher::isEnvelope($stored['access_token'] ?? null)
            || SodiumTokenCipher::isEnvelope($stored['refresh_token'] ?? null);
    }

    /**
     * Convert settings to a REDACTED projection safe to return to the admin SPA.
     *
     * The raw OAuth token strings are NEVER included; instead a `has_tokens`
     * boolean signals whether the account is connected. Only the
     * user-facing/editable preferences and non-secret status fields are exposed.
     *
     * `token_encrypted` (PG-143) advertises whether the stored tokens sit
     * encrypted at rest. The settings object cannot know the deployment's
     * cipher posture on its own, so the default is the conservative false
     * and {@see TraktPlugin::getSettingsForSpa()} passes the truth.
     *
     * `linked_user_status` (trakt-065, S-trakt-054) is the same pattern for
     * the owner binding: the raw `linked_user_id` alone reads as healthy even
     * when the user it names no longer exists, so the projection carries the
     * validation verdict next to it. One of the {@see LINKED_USER_*} values.
     * The settings object cannot see the users table, so a null argument
     * degrades honestly — a bound id the caller has not resolved reports
     * {@see LINKED_USER_UNKNOWN} rather than pretending to be fine — and
     * {@see TraktPlugin::getSettingsForSpa()} passes the real verdict.
     *
     * @param bool $tokensEncrypted Whether the tokens at rest are cipher envelopes
     * @param string|null $linkedUserStatus Resolved owner-binding verdict
     *                                      ({@see LINKED_USER_*}); null means
     *                                      the caller has not resolved it
     *
     * @return array<string, mixed>
     *
     * @since 1.1.0
     */
    public function toSpaArray(bool $tokensEncrypted = false, ?string $linkedUserStatus = null): array
    {
        return [
            'username' => $this->username,
            'sync_enabled' => $this->syncEnabled,
            'sync_interval_minutes' => $this->syncIntervalMinutes,
            'scrobble_enabled' => $this->scrobbleEnabled,
            // Non-secret: which Phlix user the link is bound to (null = unbound).
            'linked_user_id' => $this->linkedUserId,
            // trakt-065: whether that id still resolves to a real user.
            'linked_user_status' => $linkedUserStatus
                ?? ($this->linkedUserId === null ? self::LINKED_USER_UNBOUND : self::LINKED_USER_UNKNOWN),
            // Status only — never the raw tokens.
            'has_tokens' => $this->hasTokens(),
            'token_expires_at' => $this->expiresAt,
            'token_encrypted' => $tokensEncrypted,
        ];
    }

    /**
     * Whether the OAuth tokens are present and potentially valid.
     *
     * Note: This does not validate token expiration. Use isTokenExpired()
     * for that check.
     *
     * M-TRAKT-16 (srphp m8): "present" means a USABLE token — a coerced
     * empty string (what a fieldless 2xx used to produce at the API
     * boundary) is not custody of a token. Callers gate re-auth on this,
     * so it must not report true for '' values.
     *
     * @return bool True when both access and refresh tokens are present and non-empty
     *
     * @since 1.1.0
     */
    public function hasTokens(): bool
    {
        return is_string($this->accessToken) && $this->accessToken !== ''
            && is_string($this->refreshToken) && $this->refreshToken !== '';
    }

    /**
     * Whether the access token has expired or is about to expire.
     *
     * Uses a proactive refresh buffer ({@see TOKEN_REFRESH_BUFFER_SECONDS}) to
     * refresh the token before it actually expires, preventing edge-case failures
     * where the token expires mid-request.
     *
     * trakt-044 (S-trakt-041): a NULL expiry is expired, token present or not.
     * {@see fromArray()} coerces any missing/non-int `expires_at` to null, so a
     * legacy row written before expiry was stored — or a corrupt one — arrives
     * here with no expiry to check. Reading that as "not expired" handed the
     * link's liveness entirely to the reactive 401 recovery: a token Trakt had
     * already let lapse kept its owner silently scrobble-less until a request
     * bounced. A token whose expiry is unknown cannot be PROVEN fresh, so it
     * takes the proactive refresh path in {@see TraktPlugin::ensureFreshToken()}
     * exactly like one past its buffer; the exchange rewrites a real expiry and
     * the row heals. (This mirrors the M-TRAKT-16 law at the refresh-apply
     * site: no usable expiry means the next call re-checks and refreshes again.)
     *
     * @return bool True when expired, about to expire, or the expiry is unknown
     *
     * @since 1.1.0
     */
    public function isTokenExpired(): bool
    {
        if ($this->expiresAt === null) {
            return true;
        }

        // Proactive refresh: consider token "expired" when it will expire within
        // the buffer window, so we refresh before the actual expiry.
        return time() >= ($this->expiresAt - self::TOKEN_REFRESH_BUFFER_SECONDS);
    }

    /**
     * Whether the account link is complete: tokens present and a username
     * set. This is the credential-only meaning of "configured" —
     * {@see TraktPlugin::isConfigured()} additionally folds in the `enabled`
     * master switch and the built API client before anything scrobbles.
     *
     * @return bool True when hasTokens() and username is non-empty
     *
     * @since 1.1.0
     */
    public function isConfigured(): bool
    {
        return $this->hasTokens() && $this->username !== '';
    }

    /**
     * Copy-from-base: rebuild this value object with the given field overrides.
     *
     * PG-131 (review trakt__srphp #7): every credential mutation used to
     * hand-repeat all seven constructor fields at its own call site — four
     * copies whose "keep the rest" list silently rots the day an eighth
     * field is added (a dropped line resets one preference to its default
     * on the next save). One spread of the current values is the only
     * correct copy, and it can never forget a new field — the linked user
     * id joined the spread the day it was added for exactly that reason.
     *
     * @param array{accessToken?: string|null, refreshToken?: string|null,
     *              expiresAt?: int|null, syncEnabled?: bool,
     *              syncIntervalMinutes?: int, scrobbleEnabled?: bool,
     *              username?: string, linkedUserId?: string|null} $overrides
     *              Constructor-parameter name => new value
     */
    private function copyWith(array $overrides): self
    {
        $current = [
            'accessToken' => $this->accessToken,
            'refreshToken' => $this->refreshToken,
            'expiresAt' => $this->expiresAt,
            'syncEnabled' => $this->syncEnabled,
            'syncIntervalMinutes' => $this->syncIntervalMinutes,
            'scrobbleEnabled' => $this->scrobbleEnabled,
            'username' => $this->username,
            'linkedUserId' => $this->linkedUserId,
        ];

        // String-keyed spread == named arguments: every field arrives by
        // name, so the merge can never silently reorder a value into the
        // wrong parameter.
        return new self(...array_merge($current, $overrides));
    }

    /**
     * Same settings on a different access token (credential mutation only).
     *
     * @param string $accessToken New OAuth access token
     *
     * @return self A new instance; this object is never mutated.
     */
    public function withAccessToken(string $accessToken): self
    {
        return $this->copyWith(['accessToken' => $accessToken]);
    }

    /**
     * Same settings on a different refresh token (credential mutation only).
     *
     * @param string $refreshToken New OAuth refresh token
     *
     * @return self A new instance; this object is never mutated.
     */
    public function withRefreshToken(string $refreshToken): self
    {
        return $this->copyWith(['refreshToken' => $refreshToken]);
    }

    /**
     * Same settings on a different token pair — and its expiry.
     *
     * The name highlights the access + refresh pair; the expiry travels with
     * them because the three fields move as ONE unit — they are a single
     * custody state, and mixing a rotated access token with a stale
     * expiry would fabricate a token that reads as fresh forever. Passing
     * nulls is the UNCONNECTED projection: it expresses "tokens dropped,
     * preferences kept" (the decrypt-failure custody fallback) without
     * rebuilding six fields at the call site.
     *
     * @param string|null $accessToken New access token, or null to drop it
     * @param string|null $refreshToken New refresh token, or null to drop it
     * @param int|null $expiresAt New expiry, or null to drop it
     *
     * @return self A new instance; this object is never mutated.
     */
    public function withTokenPair(?string $accessToken, ?string $refreshToken, ?int $expiresAt): self
    {
        return $this->copyWith([
            'accessToken' => $accessToken,
            'refreshToken' => $refreshToken,
            'expiresAt' => $expiresAt,
        ]);
    }

    /**
     * Same settings on a different owner binding (trakt-065, S-trakt-054).
     *
     * Used when a persist refuses to write a binding that no longer resolves
     * to a real Phlix user: the dead id is reverted to whatever storage
     * already held, and the credentials and preferences of the same write
     * ride through untouched. Passing null is the UNBOUND projection.
     *
     * @param string|null $linkedUserId The Phlix user id to bind, or null for
     *                                  the disclosed single-account mode
     *
     * @return self A new instance; this object is never mutated.
     */
    public function withLinkedUserId(?string $linkedUserId): self
    {
        return $this->copyWith(['linkedUserId' => $linkedUserId]);
    }
}
