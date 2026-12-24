<?php

/**
 * TraktSettings.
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
     * Storage-document key recording that this row's token fields have been
     * written through a cipher (trakt-067, S-trakt-045).
     *
     * The envelope marker on a leg proves the CURRENT bytes are ciphertext;
     * it says nothing once a settings-column writer rewrites the legs with
     * legacy-shaped plaintext. The provenance stamp is the durable claim:
     * once a row has been adopted into encrypted form, an unmarked leg
     * arriving afterwards is a substitution, not a pre-encryption legacy
     * token, and {@see self::fromArray()} refuses it.
     */
    public const TOKEN_PROVENANCE_KEY = 'token_provenance';

    /**
     * Provenance value stamped when the at-rest payload carries THIS
     * package's v1: envelopes ({@see SodiumTokenCipher}).
     */
    public const TOKEN_PROVENANCE_V1 = 'v1';

    /**
     * Storage-form verdicts of {@see self::storageFormOf()} (trakt-049):
     * no envelope marker anywhere ({@see STORAGE_FORM_PLAIN}), our own v1:
     * envelope ({@see STORAGE_FORM_ENCRYPTED}), or an encrypted claim the
     * plugin cannot itself open — a foreign `vN:` envelope shape, or a
     * provenance stamp whose envelope bytes are gone
     * ({@see STORAGE_FORM_ENCRYPTED_UNKNOWN}). Both encrypted verdicts count
     * as "storage claims encrypted" for the SPA flag and the
     * plaintext-downgrade gate; only ENCRYPTED is openable by this cipher.
     */
    public const STORAGE_FORM_PLAIN = 'plain';

    public const STORAGE_FORM_ENCRYPTED = 'encrypted';

    public const STORAGE_FORM_ENCRYPTED_UNKNOWN = 'encrypted-unknown';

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
     * Provenance law (trakt-067, S-trakt-045): an unmarked token is legacy
     * plaintext ONLY while the row makes no encrypted claim. Once
     * {@see self::storageFormOf()} reads the document as encrypted — a v1:
     * leg, a foreign envelope leg, or a {@see TOKEN_PROVENANCE_KEY} stamp
     * left behind by an adoption — an unmarked leg can no longer be a
     * pre-encryption token, because this row was never pre-encryption. It is
     * a substituted value written by something holding the shared
     * `plugins.settings_json` column, and it drops like any other sealed
     * leg. A row that has never been through a cipher keeps the documented
     * pass-through, so the upgrade path still loads.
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

        // trakt-067: the row's own encrypted claim, read from the stored
        // document before any leg is trusted.
        $claimsEncrypted = self::storageFormOf($data) !== self::STORAGE_FORM_PLAIN;

        $sealedLegDropped = false;

        // Each leg is judged on its own stored shape (trakt-049, trakt-067):
        // our v1: envelope opens through the cipher and, with no cipher,
        // drops as sealed (S-trakt-014); a foreign envelope shape drops
        // whichever cipher posture the row has, since decrypt() would hand
        // it back verbatim as legacy plaintext and every later Bearer call
        // would loop the literal envelope into 400/401s; an unmarked leg is
        // legacy plaintext only while the row makes no encrypted claim. The
        // expiry drops with any sealed or refused leg: PG-131's one-unit law
        // (see withTokenPair(), the route the corruption arm takes) — leaving
        // it behind projected token_expires_at next to has_tokens: false, a
        // live clock on a credential the plugin had just declared it does not
        // hold (review r1 minor).
        if ($accessToken !== null) {
            $accessToken = self::hydrateTokenLeg($accessToken, $cipher, $claimsEncrypted);
            $sealedLegDropped = $accessToken === null;
        }
        if ($refreshToken !== null) {
            $refreshToken = self::hydrateTokenLeg($refreshToken, $cipher, $claimsEncrypted);
            $sealedLegDropped = $sealedLegDropped || $refreshToken === null;
        }

        if ($sealedLegDropped) {
            $expiresAt = null;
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

        // trakt-067 (S-trakt-045): the first write that puts this row through
        // a cipher stamps the adoption. The envelope marker proves the bytes
        // sitting here now; the stamp is the claim that survives them — after
        // a settings-column rewrite puts legacy-shaped plaintext back, only
        // the provenance key tells {@see self::fromArray()} that the row was
        // never pre-encryption and the plain-looking leg is a substitution.
        if (
            SodiumTokenCipher::isEnvelope($data['access_token'] ?? null)
            || SodiumTokenCipher::isEnvelope($data['refresh_token'] ?? null)
        ) {
            $data[self::TOKEN_PROVENANCE_KEY] = self::TOKEN_PROVENANCE_V1;
        }

        return $data;
    }

    /**
     * Decide one stored token leg, or null when it must not be trusted.
     *
     * The single per-leg rule {@see self::fromArray()} applies to both token
     * fields, so the v1: / foreign-envelope / unmarked verdicts cannot drift
     * apart between the access and the refresh leg the way two hand-written
     * copies did (PG-131's one-law-per-shape discipline).
     *
     * @param string $leg The raw stored token value
     * @param TokenCipher|null $cipher The resolved cipher, if any
     * @param bool $claimsEncrypted Whether the row makes an encrypted claim
     *
     * @return string|null The usable bearer value, or null to drop the leg
     */
    private static function hydrateTokenLeg(string $leg, ?TokenCipher $cipher, bool $claimsEncrypted): ?string
    {
        if (SodiumTokenCipher::isEnvelope($leg)) {
            // Our own shape: openable only with a key. Without one it is a
            // sealed credential, never a token (S-trakt-014).
            return $cipher === null ? null : $cipher->decrypt($leg);
        }

        if (self::isForeignEnvelope($leg)) {
            // trakt-049: another cipher's envelope. Nothing in this package
            // can open it and decrypt() would pass it through verbatim as if
            // it were legacy plaintext, so it is not a bearer token.
            return null;
        }

        // trakt-067: unmarked. Legacy plaintext only while the row makes no
        // encrypted claim; under a provenance stamp or a sealed sibling leg,
        // a plain-looking value is a substitution written by whoever else can
        // reach the shared settings column.
        if ($claimsEncrypted) {
            return null;
        }

        return $cipher === null ? $leg : $cipher->decrypt($leg);
    }

    /**
     * Whether a stored value carries the envelope SHAPE of another version of
     * this scheme (trakt-049): a `vN:` version tag with N other than the one
     * {@see SodiumTokenCipher} writes. Such a value is unambiguously
     * somebody's ciphertext — no cipher bound in this package can open it,
     * and {@see SodiumTokenCipher::decrypt()} would hand it back verbatim as
     * if it were legacy plaintext, which is the literal-envelope-in-the-
     * Authorization-header loop the decrypt law exists to close.
     *
     * Only the version-tag family is inferred. Other marker shapes are not:
     * a differently-marked value can be the honest output of a foreign
     * {@see TokenCipher} the host legitimately binds (the suite's own seam is
     * one), and guessing there would break the custody path rather than
     * close it. A real OAuth token is base64url and never carries a `:` after
     * a short `vN` tag, so no unmarked legacy credential trips this test.
     *
     * @param mixed $value A raw stored field value
     *
     * @return bool True when the value is marked as another version's ciphertext
     */
    public static function isForeignEnvelope(mixed $value): bool
    {
        if (!is_string($value) || SodiumTokenCipher::isEnvelope($value)) {
            return false;
        }

        return preg_match('/^v[0-9]+:.++/', $value) === 1;
    }

    /**
     * The storage form a raw settings document claims (trakt-049).
     *
     * Three verdicts, not one boolean, because "encrypted" is not the same
     * claim as "encrypted by the cipher I have":
     *  - {@see STORAGE_FORM_ENCRYPTED} — at least one leg carries our v1:
     *    envelope, so the row holds ciphertext this package's cipher can open
     *    (given the key);
     *  - {@see STORAGE_FORM_ENCRYPTED_UNKNOWN} — the row claims encryption in
     *    a form this cipher cannot recognise: a foreign envelope leg, or a
     *    {@see TOKEN_PROVENANCE_KEY} stamp whose envelope bytes are gone.
     *    Treated as encrypted everywhere the boolean was read — the SPA flag
     *    must not promise a protection the row does not have, and the
     *    plaintext-downgrade gate must not rewrite a row it cannot open —
     *    while never being passed to decrypt() as if it were ours;
     *  - {@see STORAGE_FORM_PLAIN} — no marker, no stamp: legacy plaintext.
     *
     * Either token field carrying the claim marks the WHOLE row: a
     * half-ciphertext row still holds credentials whose form must not be
     * silently rewritten (phlix-trakt-015).
     *
     * @param array<string, mixed> $stored The raw stored settings map
     *
     * @return string One of the {@see STORAGE_FORM_*} verdicts
     */
    public static function storageFormOf(array $stored): string
    {
        $access = $stored['access_token'] ?? null;
        $refresh = $stored['refresh_token'] ?? null;

        // No token bytes at rest means nothing to make a claim ABOUT: an
        // unlinked row can still carry a stale provenance stamp (the key
        // rides the merge base), and reading that as "encrypted" would leave
        // the refuse gate armed against a row holding no credential.
        if (!is_string($access) || $access === '') {
            if (!is_string($refresh) || $refresh === '') {
                return self::STORAGE_FORM_PLAIN;
            }
        }

        if (SodiumTokenCipher::isEnvelope($access) || SodiumTokenCipher::isEnvelope($refresh)) {
            return self::STORAGE_FORM_ENCRYPTED;
        }

        if (self::isForeignEnvelope($access) || self::isForeignEnvelope($refresh)) {
            return self::STORAGE_FORM_ENCRYPTED_UNKNOWN;
        }

        // A provenance stamp with no envelope left at rest: the row has been
        // through a cipher, so whatever sits in the token fields now is not a
        // pre-encryption legacy token. Same claim, unopenable form.
        $provenance = $stored[self::TOKEN_PROVENANCE_KEY] ?? null;
        if (is_string($provenance) && $provenance !== '') {
            return self::STORAGE_FORM_ENCRYPTED_UNKNOWN;
        }

        return self::STORAGE_FORM_PLAIN;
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
     * trakt-049 (S-trakt-045): the boolean is {@see self::storageFormOf()}
     * read as "makes an encrypted claim", so a FOREIGN envelope or a bare
     * provenance stamp counts too. Answering false for those told the SPA the
     * row was plaintext and left the refuse-re-persist gate blind: either one
     * let a later write rewrite credentials the plugin cannot open.
     *
     * @param array<string, mixed> $stored The raw stored settings map
     *
     * @return bool True when the row claims its tokens are encrypted at rest
     */
    public static function storageFormIsEncrypted(array $stored): bool
    {
        return self::storageFormOf($stored) !== self::STORAGE_FORM_PLAIN;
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
     * `token_storage_form` (trakt-049, S-trakt-045) is the same pattern for
     * the FORM claim: the boolean cannot tell "encrypted with our v1:" from
     * "encrypted with something this plugin cannot open", and a foreign
     * envelope used to be reported as plain false. One of the
     * {@see STORAGE_FORM_*} values; when the caller passes only the boolean
     * the form degrades to its honest mirror (encrypted/plain).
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
     * @param string|null $tokenStorageForm Resolved stored-form verdict
     *                                      ({@see STORAGE_FORM_*}); null means
     *                                      the caller passed only the boolean
     *
     * @return array<string, mixed>
     *
     * @since 1.1.0
     */
    public function toSpaArray(
        bool $tokensEncrypted = false,
        ?string $linkedUserStatus = null,
        ?string $tokenStorageForm = null,
    ): array {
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
            // trakt-049: the FORM behind that boolean. A caller that passes
            // only the boolean gets the honest mirror of it; a caller that
            // read storageFormOf() passes the three-way verdict, so a foreign
            // envelope never reads as plain "encrypted by us".
            'token_storage_form' => $tokenStorageForm
                ?? ($tokensEncrypted ? self::STORAGE_FORM_ENCRYPTED : self::STORAGE_FORM_PLAIN),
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
