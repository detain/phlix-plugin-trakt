<?php

/**
 * TraktApi.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Trakt;

use Phlix\Media\Library\MediaItem;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Trakt.tv API client (wire version `trakt-api-version: 2` — Trakt's current
 * and only released API generation; see {@see self::apiHeaders()}).
 *
 * Trakt uses a 3-state scrobble protocol (start/pause/stop) that differs
 * from Last.fm's 2-state (start/stop). This client handles:
 * - OAuth2 PKCE authentication legs — the ceremony itself (the browser
 *   redirect, the code exchange and the token storage) runs host-side (the
 *   server's `Phlix\Server\Http\Controllers\TraktOAuthController`); this
 *   client only builds the authorize URL and performs the exchange the host
 *   drives ({@see self::getAuthUrl()}, {@see self::exchangeCode()}).
 * - Token refresh requests ({@see self::refreshAccessToken()}) — the 401
 *   retry orchestration itself lives in the host plugin
 *   ({@see TraktPlugin::refreshAfterAuthFailure()}); this client never
 *   silently re-sends a failed request
 * - Scrobble start/pause/stop calls
 * - Watched history sync (pull and push)
 * - Best-effort grant revoke on unlink ({@see self::revokeToken()} —
 *   S-trakt-053; the never-blocks-the-unlink policy lives in the plugin)
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
class TraktApi
{
    private const BASE_URL = 'https://api.trakt.tv';

    /**
     * Public web host that owns the OAuth authorize page (S-trakt-09).
     *
     * The authorize flow used to ride the API host and rely on an
     * UNDOCUMENTED 301 from api.trakt.tv to trakt.tv. That redirect is a
     * browser-facing page, not API surface, so the authorize URL is now
     * built from this site host directly. It is deliberately independent of
     * {@see self::$baseUrl}: a sandbox/proxy seam (finding 038) must never
     * redirect a real user's browser at a sandbox.
     */
    private const AUTHORIZE_URL = 'https://trakt.tv';

    /**
     * Trakt's own domain, and the only one the {@see self::$baseUrl} seam
     * may point at without a deliberate override (finding trakt-043).
     *
     * Every leg over that seam carries the client credential (and, once the
     * account is linked, a Bearer token), so an unbounded override is an
     * exfiltration route waiting for someone to wire an admin field to it.
     * The seam itself stays — finding 038 funded it — but admission is now
     * https-only plus this host allowlist, and anything else has to be
     * asked for by name through {@see self::__construct()}'s
     * `$allowNonTraktBaseUrl`.
     */
    private const TRAKT_HOST = 'trakt.tv';

    /**
     * The `action` values Trakt is allowed to answer a scrobble with
     * (finding trakt-030).
     *
     * The three states this plugin itself sends (start/pause/stop) plus the
     * two verdicts only Trakt can issue: `completed` (a stop that closed the
     * item out) and `ignored` (the server declined to record the scrobble —
     * already in progress, playback too fast, high percent seen, and the
     * rest, which arrive with an `ignore_type` explaining which). Anything
     * else on the wire is reply-shape drift, never a success to absorb:
     * {@see self::scrobble()} accepts an action from this list or reports
     * that there was none.
     *
     * @var list<string>
     */
    public const SCROBBLE_ACTIONS = ['start', 'pause', 'stop', 'completed', 'ignored'];

    private readonly LoggerInterface $logger;

    /**
     * The operator's registered OAuth callback, or null when none is
     * configured (finding trakt-042).
     *
     * There is no built-in default any more. The historic one was the
     * literal `https://localhost/api/v1/oauth/trakt/callback`, which is a
     * valid-looking URL that matches no real Trakt app registration: every
     * install that forgot to set `redirect_uri` shipped it, got its code
     * rejected by Trakt after the user had already typed their password, and
     * read the failure as a Trakt problem. An unconfigured callback is now
     * simply ABSENT, and the two ceremony legs that require it refuse before
     * a browser is pointed anywhere ({@see self::getAuthUrl()},
     * {@see self::exchangeCode()}). The refresh and every API leg keep
     * working without it — they never needed the value.
     */
    private readonly ?string $redirectUri;

    /**
     * Resolved API base for every request this client makes.
     *
     * Defaults to the public {@see self::BASE_URL} host; a non-null
     * constructor argument redirects only the API surface (the OAuth
     * authorize page host stays public — see {@see self::AUTHORIZE_URL}).
     * A supplied value has already passed {@see self::admitBaseUrl()}, so
     * this property can never hold an origin the bearer credential would
     * not belong to.
     */
    private readonly string $baseUrl;

    /**
     * Dedicated transport for the unlink revoke, when it differs from the
     * general one (S-trakt-053, finding trakt-064).
     *
     * Revoking is best-effort work done on the host's behalf while it is
     * clearing the local credential, so it rides a short-timeout client
     * instead of the 15 s transport every other call uses: a black-holed
     * upstream must not be able to stall that path for the length of a
     * normal API leg. Null means "no separate transport" and
     * {@see self::revokeToken()} falls back to {@see self::$http} — the
     * shape every pre-existing construction (and every test double) keeps.
     */
    private readonly ?HttpClientInterface $revokeHttp;

    /**
     * @param HttpClientInterface $http HTTP client for API requests
     * @param string $clientId Trakt.tv application client ID
     * @param string $clientSecret Trakt.tv application client secret
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     * @param string|null $redirectUri Normalized OAuth redirect URI (PG-128:
     *                                 single source is the operator config,
     *                                 resolved by the composition root). Null
     *                                 means UNCONFIGURED — there is no
     *                                 fallback literal any more (finding
     *                                 trakt-042); the authorize and code-
     *                                 exchange legs refuse until a value is
     *                                 set. Any other value must pass
     *                                 {@see self::admitRedirectUri()}
     *                                 (finding trakt-066).
     * @param string|null $baseUrl Optional API base-URL override (finding
     *                             038): previously the private BASE_URL
     *                             const left no seam at all for a proxy,
     *                             sandbox or test double to redirect the
     *                             plugin's wire traffic. Null keeps the
     *                             public host; the authorize page host is
     *                             NOT affected by this value. A non-null
     *                             value must pass
     *                             {@see self::admitBaseUrl()} — https plus
     *                             the Trakt host allowlist — or the override
     *                             flag below must be set (finding trakt-043).
     * @param HttpClientInterface|null $revokeHttp Short-budget transport
     *                             for {@see self::revokeToken()} only
     *                             (S-trakt-053, finding trakt-064): the
     *                             unlink revoke is best-effort work and
     *                             must not be able to stall its caller for
     *                             the length of a normal API leg. Null
     *                             (every pre-existing construction) reuses
     *                             {@see self::$http}.
     * @param bool $allowNonTraktBaseUrl Explicit sandbox/proxy opt-out for
     *                             a $baseUrl outside the Trakt host
     *                             allowlist (finding trakt-043). The seam
     *                             attaches the client credential and — once
     *                             linked — a Bearer token to whatever host it
     *                             names, so pointing it at an origin Trakt
     *                             does not own has to be a decision somebody
     *                             wrote down, not a string that happened to
     *                             reach a constructor. Nothing on the shipped
     *                             host sets it.
     *
     * @throws TraktApiException When a supplied redirect URI or base URL is
     *                           malformed, not https, or off the Trakt host
     *                           allowlist without the override flag.
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $clientId,
        private readonly string $clientSecret,
        ?LoggerInterface $logger = null,
        ?string $redirectUri = null,
        ?string $baseUrl = null,
        ?HttpClientInterface $revokeHttp = null,
        bool $allowNonTraktBaseUrl = false,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->redirectUri = self::admitRedirectUri($redirectUri);
        $this->baseUrl = self::admitBaseUrl($baseUrl, $allowNonTraktBaseUrl);
        $this->revokeHttp = $revokeHttp;
    }

    /**
     * Shared shape law for every operator-supplied URL this client accepts.
     *
     * Admission happens once, in the constructor, so no request path has to
     * re-check it and no caller can hand this client an origin it would
     * attach a credential to. The rules are the ones the transport already
     * enforces on the wire (both HttpClient legs are HTTPS-only — a plain
     * `http://` request never leaves the process), applied where the value
     * is chosen instead of where it is used:
     *
     * - literal `https://` prefix, so the value is absolute and the scheme
     *   cannot be smuggled in mixed case or through a scheme-less host;
     * - no ASCII control characters or whitespace (the RemoteText TRK-S5
     *   law: a CR inside a URL is a header-splitting attempt, and a value
     *   that needs one is not a misconfiguration worth preserving);
     * - parseable, with a host;
     * - no userinfo — `https://user:pw@host` is credential smuggling in a
     *   field whose whole job is to name a server;
     * - no fragment. An OAuth redirect URI carrying a fragment violates
     *   RFC 6749 §3.1.2.3 (the fragment is reserved for the response), and
     *   on a base URL it would be appended ahead of every request path.
     *
     * A query is NOT rejected here: it is legitimate on a redirect URI and
     * meaningless-but-harmless on a base URL, which has its own law.
     *
     * @param string $url  Raw value from the composition root.
     * @param string $label Which field, for the error message.
     *
     * @return array{host: string, hasQuery: bool} The admitted host plus
     *                                             whether a query was
     *                                             present (each caller
     *                                             decides that for itself).
     *
     * @throws TraktApiException When the value fails the shape law. The
     *                           message names the field and the reason, and
     *                           quotes no more of the value than the host —
     *                           a redirect URI can itself be a secret.
     */
    private static function admitUrlShape(string $url, string $label): array
    {
        if (preg_match('/[\x00-\x1F\x7F\s]/', $url) === 1) {
            throw new TraktApiException(
                "Trakt API: {$label} is rejected: it contains whitespace or a control character"
            );
        }

        if (!str_starts_with($url, 'https://')) {
            throw new TraktApiException(
                "Trakt API: {$label} must be an absolute https:// URL (HTTPS-only law)"
            );
        }

        $parts = parse_url($url);
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : '';

        if ($host === '') {
            throw new TraktApiException("Trakt API: {$label} is not a parseable https URL");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new TraktApiException(
                "Trakt API: {$label} must not carry userinfo (host '{$host}')"
            );
        }

        if (isset($parts['fragment'])) {
            throw new TraktApiException(
                "Trakt API: {$label} must not carry a fragment (host '{$host}')"
            );
        }

        return ['host' => $host, 'hasQuery' => isset($parts['query'])];
    }

    /**
     * Is this host Trakt's own — the apex domain or any subdomain of it?
     *
     * Compared case-folded against {@see self::TRAKT_HOST} with a dot
     * boundary, so `evil-trakt.tv` and `trakt.tv.example.com` both fail:
     * a suffix test without the boundary is exactly the allowlist bypass
     * this finding is about.
     */
    private static function isTraktHost(string $host): bool
    {
        $host = strtolower($host);

        return $host === self::TRAKT_HOST || str_ends_with($host, '.' . self::TRAKT_HOST);
    }

    /**
     * Admit the OAuth base-URL override (finding trakt-043).
     *
     * Null (every production and pre-existing construction) keeps the public
     * API host. A value must be an https URL on Trakt's own domain, or the
     * caller must have set `$allowNonTraktBaseUrl` to say out loud that this
     * is a sandbox or a proxy and not a typo. A rejected value throws rather
     * than degrading to the default: silently ignoring an override would
     * send a test double's traffic to the real API.
     *
     * On top of the shared shape law, a base URL must have no query (it is
     * prefixed onto every request path, so a query there would be appended
     * to the first URL and dropped from the rest) and no trailing slash (it
     * would double the separator of every path this client builds).
     *
     * @throws TraktApiException
     */
    private static function admitBaseUrl(?string $baseUrl, bool $allowNonTraktBaseUrl): string
    {
        if ($baseUrl === null) {
            return self::BASE_URL;
        }

        $admitted = self::admitUrlShape($baseUrl, 'baseUrl');

        if ($admitted['hasQuery']) {
            throw new TraktApiException(
                "Trakt API: baseUrl must not carry a query (host '{$admitted['host']}')"
            );
        }

        if (str_ends_with($baseUrl, '/')) {
            throw new TraktApiException('Trakt API: baseUrl must not end with a trailing slash');
        }

        if (!self::isTraktHost($admitted['host']) && !$allowNonTraktBaseUrl) {
            throw new TraktApiException(
                "Trakt API: baseUrl host '{$admitted['host']}' is not a trakt.tv host;"
                . ' a sandbox or proxy base needs the explicit allowNonTraktBaseUrl override'
                . ' (the seam attaches the client credential to whatever host it names)'
            );
        }

        return $baseUrl;
    }

    /**
     * Admit the operator's OAuth redirect URI (findings trakt-042, trakt-066).
     *
     * Null passes through as "not configured" — the caller's composition
     * root normalizes an empty string to null exactly so this distinction
     * stays honest, and the ceremony legs decide for themselves whether they
     * can live without a callback. Anything non-null must be a well-shaped
     * https URL, because Trakt matches this value byte-for-byte against the
     * registered callback: a malformed one is not a warning, it is a
     * ceremony that dies after the user has authenticated.
     *
     * @throws TraktApiException When a supplied value fails the shape law.
     */
    private static function admitRedirectUri(?string $redirectUri): ?string
    {
        if ($redirectUri === null) {
            return null;
        }

        self::admitUrlShape($redirectUri, 'redirect_uri');

        return $redirectUri;
    }

    /**
     * The configured callback, or the refusal that replaces it.
     *
     * @param string $leg Which ceremony leg is asking, for the message.
     *
     * @throws TraktApiException When no redirect URI is configured.
     */
    private function requireRedirectUri(string $leg): string
    {
        if ($this->redirectUri === null) {
            throw new TraktApiException(
                "Trakt API: cannot build {$leg} without a configured redirect_uri;"
                . ' set TRAKT_REDIRECT_URI or the trakt.redirect_uri admin setting'
                . ' to the callback registered with Trakt (no built-in default is sent)'
            );
        }

        return $this->redirectUri;
    }

    /**
     * Build the mandatory Trakt API headers for every request.
     *
     * Trakt requires `trakt-api-version: 2` and `trakt-api-key: {client_id}`
     * on every request. When an access token is supplied, an
     * `Authorization: Bearer <token>` header is merged in as well.
     *
     * @param string|null $accessToken OAuth access token, or null/empty for unauthenticated calls
     *
     * @return array<string, string> Header map for the HTTP client
     *
     * @since 1.1.0
     */
    private function apiHeaders(?string $accessToken = null): array
    {
        $headers = [
            'trakt-api-version' => '2',
            'trakt-api-key' => $this->clientId,
        ];

        if ($accessToken !== null && $accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $accessToken;
        }

        return $headers;
    }

    /**
     * Build the OAuth2 PKCE authorization URL.
     *
     * The PKCE ceremony is HOST-DRIVEN: the server's
     * `Phlix\Server\Http\Controllers\TraktOAuthController` owns the browser
     * redirect and the callback, and calls this builder and
     * {@see self::exchangeCode()} to do it; the plugin never runs the
     * ceremony itself. This method only shapes the URL.
     *
     * The challenge is derived per RFC 7636 S256 —
     * `base64url(sha256(verifier))` — and the URL leads with the PUBLIC
     * site host {@see self::AUTHORIZE_URL}, never the API host: the historic
     * build rode api.trakt.tv and an undocumented 301 (finding 030), and it
     * deliberately ignores the {@see self::$baseUrl} seam so a sandbox can
     * never hijack a real user's browser redirect (finding 038's boundary).
     *
     * @param string $state CSRF protection state token
     * @param string $codeVerifier PKCE code verifier (will be hashed to code_challenge)
     *
     * @return string Full authorization URL to redirect user to
     *
     * @throws TraktApiException When no redirect URI is configured (finding
     *         trakt-042): the historic localhost placeholder default is gone,
     *         so an unconfigured install is refused HERE — before a user is
     *         sent to Trakt to type a password that cannot pay off — instead
     *         of after the callback lands on a URL nobody registered.
     * @since 1.1.0
     */
    public function getAuthUrl(string $state, string $codeVerifier): string
    {
        $codeChallenge = $this->base64UrlEncode(hash('sha256', $codeVerifier, true));
        $params = [
            'client_id' => $this->clientId,
            'redirect_uri' => $this->requireRedirectUri('the authorize URL'),
            'response_type' => 'code',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        return self::AUTHORIZE_URL . '/oauth/authorize?' . http_build_query($params);
    }

    /**
     * Exchange an authorization code for access/refresh tokens.
     *
     * The second PKCE leg, also host-driven (see
     * {@see self::getAuthUrl()}); the caller stores the returned pair.
     *
     * @param string $code Authorization code from OAuth callback
     * @param string $codeVerifier PKCE code verifier used in initial request
     *
     * @return array<string, mixed> Token response with access_token, refresh_token, expires_in
     *
     * @throws TraktApiException When no redirect URI is configured (Trakt
     *         requires the value to match the authorize request byte-for-byte,
     *         so an absent one is a doomed exchange, not a defaultable one),
     *         or when the token exchange fails.
     * @since 1.1.0
     */
    public function exchangeCode(string $code, string $codeVerifier): array
    {
        $params = [
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->requireRedirectUri('the authorization-code exchange'),
            'grant_type' => 'authorization_code',
            'code_verifier' => $codeVerifier,
        ];

        $response = $this->http->post($this->baseUrl . '/oauth/token', $params, $this->apiHeaders());

        if (isset($response['error'])) {
            $message = is_string($response['error_description'] ?? null)
                ? $response['error_description']
                : (is_string($response['error'] ?? null) ? $response['error'] : 'Token exchange failed');
            // PG-144: error_description is remote text — bound, never echoed whole.
            throw new TraktApiException(RemoteText::bound($message));
        }

        // M-TRAKT-16 (srphp m8): a 2xx without the token fields is a FAILURE,
        // not a token set. Coercing the missing fields to '' handed callers a
        // '' token that hasTokens() used to read as configured, and every
        // later Bearer call 400/401'd forever with no path back. Fail loud at
        // the boundary instead: this method's contract is now "returns a
        // non-empty access_token/refresh_token pair or throws".
        $accessToken = is_string($response['access_token'] ?? null) ? $response['access_token'] : '';
        $refreshToken = is_string($response['refresh_token'] ?? null) ? $response['refresh_token'] : '';
        if ($accessToken === '' || $refreshToken === '') {
            throw new TraktApiException('Token exchange returned a response without access_token/refresh_token');
        }

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => is_int($response['expires_in'] ?? null) ? $response['expires_in'] : 0,
        ];
    }

    /**
     * Refresh an expired access token.
     *
     * @param string $refreshToken Current refresh token
     *
     * @return array<string, mixed> Token response with access_token, refresh_token, expires_in
     *
     * @throws TraktApiException When refresh fails
     * @since 1.1.0
     */
    public function refreshAccessToken(string $refreshToken): array
    {
        // The refresh grant does not need a callback (Trakt matches
        // redirect_uri only against the authorization_code exchange), so a
        // configured install keeps the byte-ident body it always sent —
        // including the historic key order — and an unconfigured one sends
        // no redirect_uri at all, never the localhost placeholder the old
        // default put on the wire (finding trakt-042).
        $params = [
            'refresh_token' => $refreshToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ];

        if ($this->redirectUri !== null) {
            $params['redirect_uri'] = $this->redirectUri;
        }

        $params['grant_type'] = 'refresh_token';

        $response = $this->http->post($this->baseUrl . '/oauth/token', $params, $this->apiHeaders());

        if (isset($response['error'])) {
            $message = is_string($response['error_description'] ?? null)
                ? $response['error_description']
                : (is_string($response['error'] ?? null) ? $response['error'] : 'Token refresh failed');
            // PG-144: same boundary law as exchangeCode().
            throw new TraktApiException(RemoteText::bound($message));
        }

        // M-TRAKT-16 (srphp m8): same boundary law as exchangeCode() — a 2xx
        // without a usable access_token is a failed refresh, not a token set.
        $accessToken = is_string($response['access_token'] ?? null) ? $response['access_token'] : '';
        if ($accessToken === '') {
            throw new TraktApiException('Token refresh returned a response without access_token');
        }

        return [
            'access_token' => $accessToken,
            'refresh_token' => is_string($response['refresh_token'] ?? null) ? $response['refresh_token'] : '',
            'expires_in' => is_int($response['expires_in'] ?? null) ? $response['expires_in'] : 0,
        ];
    }

    /**
     * Best-effort revoke of the OAuth grant upstream (S-trakt-053, finding
     * trakt-064).
     *
     * Dropping local custody is not enough on a shared machine: Trakt keeps
     * a refresh token live until natural expiry (roughly 90 days), so an
     * unlinked install leaves a working credential upstream. Trakt exposes
     * `POST /oauth/revoke` for exactly this, and revoking the refresh token
     * ends the whole grant (the access token with it).
     *
     * This method makes ONE attempt over {@see self::$revokeHttp} — the
     * short-budget transport, so a black-holed upstream cannot stall the
     * unlink path for the length of a normal API leg — and propagates any
     * failure as the usual exception. The best-effort POLICY (never block
     * the local unlink, always log) lives in the caller
     * ({@see TraktPlugin::revokeAfterUnlink()}): a client that swallows its
     * own errors helps nobody debug them, and only the caller knows the
     * unlink must proceed regardless.
     *
     * @param string $token The decrypted refresh token (or access token) to
     *                      revoke — never a stored cipher envelope
     *
     * @return void Trakt answers a successful revoke with an empty 2xx body;
     *              there is nothing to return. A 2xx that carries an OAuth
     *              error key is NOT success — it throws like any other
     *              failure (see below).
     *
     * @throws TraktApiException|TraktAuthenticationException|TraktRateLimitException
     *         On any non-2xx, transport failure, or error-bearing 2xx body —
     *         callers catch broadly by design, this is a best-effort leg.
     * @since 1.6.0
     */
    public function revokeToken(string $token): void
    {
        $params = [
            'token' => $token,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ];

        $http = $this->revokeHttp ?? $this->http;
        $response = $http->post($this->baseUrl . '/oauth/revoke', $params, $this->apiHeaders());

        // MINOR-1 cure (review d23oh r1): the transport throws only on
        // >=400, so a middlebox (or a Trakt posture change) answering 200
        // with {"error": ...} would otherwise return as success and the
        // caller would log a grant still live upstream as revoked. Same
        // boundary law as refreshAccessToken() right above: check the shape,
        // fail loud; the never-blocks-the-unlink policy stays the caller's.
        if (isset($response['error'])) {
            $message = is_string($response['error_description'] ?? null)
                ? $response['error_description']
                : (is_string($response['error'] ?? null) ? $response['error'] : 'Token revoke failed');
            // PG-144: same boundary law as exchangeCode().
            throw new TraktApiException(RemoteText::bound($message));
        }
    }

    /**
     * Submit a scrobble start for a media item.
     *
     * Trakt's scrobble API uses a 3-state model. This method sends the
     * "start" action when playback begins.
     *
     * @param MediaItem $item Media item being played
     * @param float $progress Playback progress as a percentage (0-100)
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> Observed scrobble reply — `action` is what
     *         Trakt answered with (null plus `'drift' => true` when the reply
     *         shape is unrecognized), `ignore_type` when Trakt declined the
     *         scrobble, and `watched_at` only when the remote sent one; when
     *         the item carries no Trakt-resolvable external ID no request is
     *         sent and the response additionally carries `'skipped' => true`
     *
     * @throws TraktApiException|TraktAuthenticationException On API error or auth failure
     * @since 1.1.0
     */
    public function scrobbleStart(MediaItem $item, float $progress, string $accessToken): array
    {
        return $this->scrobble('start', $item, $progress, $accessToken);
    }

    /**
     * Submit a scrobble pause for a media item.
     *
     * Trakt's scrobble API uses a 3-state model. This method sends the
     * "pause" action when playback progress is updated.
     *
     * @param MediaItem $item Media item being played
     * @param float $progress Playback progress as a percentage (0-100)
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> Observed scrobble reply — `action` is what
     *         Trakt answered with (null plus `'drift' => true` when the reply
     *         shape is unrecognized), `ignore_type` when Trakt declined the
     *         scrobble, and `watched_at` only when the remote sent one; when
     *         the item carries no Trakt-resolvable external ID no request is
     *         sent and the response additionally carries `'skipped' => true`
     *
     * @throws TraktApiException|TraktAuthenticationException On API error or auth failure
     * @since 1.1.0
     */
    public function scrobblePause(MediaItem $item, float $progress, string $accessToken): array
    {
        return $this->scrobble('pause', $item, $progress, $accessToken);
    }

    /**
     * Submit a scrobble stop for a media item.
     *
     * Trakt's scrobble API uses a 3-state model. This method sends the
     * "stop" action when playback ends or is stopped.
     *
     * @param MediaItem $item Media item that was played
     * @param float $progress Final playback progress as a percentage (0-100)
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> Observed scrobble reply — `action` is what
     *         Trakt answered with (null plus `'drift' => true` when the reply
     *         shape is unrecognized), `ignore_type` when Trakt declined the
     *         scrobble, and `watched_at` only when the remote sent one; when
     *         the item carries no Trakt-resolvable external ID no request is
     *         sent and the response additionally carries `'skipped' => true`
     *
     * @throws TraktApiException|TraktAuthenticationException On API error or auth failure
     * @since 1.1.0
     */
    public function scrobbleStop(MediaItem $item, float $progress, string $accessToken): array
    {
        return $this->scrobble('stop', $item, $progress, $accessToken);
    }

    /**
     * Build the Trakt media payload object for an item (PG-130).
     *
     * All four item-addressed write surfaces (scrobble, /sync/history,
     * rating add, rating remove) used to carry their own byte-for-byte
     * copy of this ids block plus the resolvability gate — four copies
     * is exactly how the history push shipped a year WITHOUT the gate
     * its siblings had (the PG-129 defect). One builder, one law.
     *
     * The gate is Trakt's own contract: an item without a trakt/imdb/tmdb
     * id (movie) or trakt/tvdb/imdb/tmdb id (episode) cannot be resolved
     * server-side, so a payload for it is a doomed round-trip and never
     * leaves the wire. A slug alone is presentable but NOT counted as
     * resolvable — matching the historic gate semantics verbatim.
     *
     * An empty-string id is as unresolvable as a missing one (TRK-S8): a
     * bare `??` chain only skips null, so `'imdb_id' => ''` used to pass
     * the gate and ship a doomed payload. Every id is normalized through
     * resolvableId() first, so both coalesce chains (and the payload
     * itself) see null for null-or-'' alike.
     *
     * The episode `season`/`number` keys are emitted only when the library
     * actually carries the value (finding 039): the historic `?? 1`
     * fabricated S01E01 for every unnumbered episode and Trakt credited
     * the wrong episode. Unknown now means ABSENT — Trakt resolves the
     * episode from its ids alone, and an omitted key is honest where an
     * invented 1 is a lie. Same null-or-'' dialect as the id gate.
     *
     * @param MediaItem $item Media item to address
     *
     * @return non-empty-array<'movie'|'episode', array<string, mixed>>|null
     *         Single-key map shaped exactly as the endpoint payload expects —
     *         `['movie' => [...]]` or `['episode' => [...]]` — or null when
     *         the item cannot be resolved (caller emits its own skip marker).
     */
    private function buildMediaIds(MediaItem $item): ?array
    {
        $movie = null;
        $episode = null;

        if ($item->type === 'movie') {
            $movie = [
                'ids' => [
                    'trakt' => self::resolvableId($item->metadata['trakt_id'] ?? null),
                    'slug' => self::resolvableId($item->metadata['slug'] ?? null),
                    'imdb' => self::resolvableId($item->metadata['imdb_id'] ?? null),
                    'tmdb' => self::resolvableId($item->metadata['tmdb_id'] ?? null),
                ],
            ];
        } elseif ($item->type === 'episode') {
            $episode = [
                'ids' => [
                    'trakt' => self::resolvableId($item->metadata['trakt_id'] ?? null),
                    'tvdb' => self::resolvableId($item->metadata['tvdb_id'] ?? null),
                    'imdb' => self::resolvableId($item->metadata['imdb_id'] ?? null),
                    'tmdb' => self::resolvableId($item->metadata['tmdb_id'] ?? null),
                ],
            ];

            // Finding 039: season/number were fabricated to 1 whenever the
            // library carried neither, so every unnumbered episode shipped a
            // confidently wrong S01E01. Emit the keys only when a value
            // exists; null and '' are both "unknown" (resolvableId dialect).
            //
            // Finding trakt-001: the server scanner writes metadata_json with
            // `season`/`episode` keys (MediaScanner::3661, MediaItem::fromRow
            // decodes them verbatim), while `season_number`/`episode_number`
            // are the legacy/API-shape names. Read the server key first and
            // fall back to the legacy one — reading only the legacy name
            // dropped the numbers on every real episode row.
            $season = self::resolvableId(
                $item->metadata['season'] ?? $item->metadata['season_number'] ?? null
            );
            if ($season !== null) {
                $episode['season'] = $season;
            }

            $number = self::resolvableId(
                $item->metadata['episode'] ?? $item->metadata['episode_number'] ?? null
            );
            if ($number !== null) {
                $episode['number'] = $number;
            }
        }

        $movieIds = $movie['ids'] ?? [];
        $episodeIds = $episode['ids'] ?? [];
        $hasAnyId = (
            $item->type === 'movie'
            && ($movieIds['trakt'] ?? $movieIds['imdb'] ?? $movieIds['tmdb'] ?? null) !== null
        ) || (
            $item->type === 'episode'
            && ($episodeIds['trakt']
                ?? $episodeIds['tvdb']
                ?? $episodeIds['imdb']
                ?? $episodeIds['tmdb']
                ?? null) !== null
        );

        if (!$hasAnyId) {
            return null;
        }

        if ($movie !== null) {
            return ['movie' => $movie];
        }

        if ($episode !== null) {
            return ['episode' => $episode];
        }

        // Unreachable past the gate (it only passes for a movie/episode
        // shape), but the builder never hands back a null-payload map.
        return null;
    }

    /**
     * Normalize one external id for the resolvability gate (TRK-S8).
     *
     * Null and the empty string both mean "no id"; any other value is
     * passed through untouched (ints and non-empty strings alike).
     */
    private static function resolvableId(mixed $id): mixed
    {
        return $id === '' ? null : $id;
    }

    /**
     * Render a remote response body for a debug log line through the
     * RemoteText boundary (finding 032).
     *
     * A decoded response body is remote text end-to-end: the upstream (or
     * anything masquerading as it on the wire) chooses its size, its nesting
     * and its bytes, and the historic `'response' => $response` debug echoes
     * handed the logger the whole thing. Serialization is best-effort —
     * `JSON_INVALID_UTF8_SUBSTITUTE` keeps malformed UTF-8 from failing the
     * encode, `JSON_PARTIAL_OUTPUT_ON_ERROR` keeps a lone unencodable value
     * from discarding the rest — and the rendered string is then control-
     * stripped and length-capped exactly like every other remote surface.
     *
     * @param array<array-key, mixed> $response Decoded response body
     */
    private static function boundResponse(array $response): string
    {
        $json = json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return RemoteText::bound($json === false ? '' : $json);
    }

    /**
     * Internal scrobble dispatcher for all three actions.
     *
     * @param string $action Scrobble action (start|pause|stop)
     * @param MediaItem $item Media item
     * @param float $progress Playback progress as a percentage (0-100)
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> Observed scrobble reply: `action` is the
     *         action Trakt actually answered with (one of
     *         {@see self::SCROBBLE_ACTIONS}), or null when the reply carried
     *         no recognizable one — in which case `'drift' => true` marks the
     *         shape break instead of the historic `?? $action` absorbing it.
     *         `watched_at` is present only when the remote sent one, and
     *         `ignore_type` only when Trakt declined the scrobble. The
     *         no-external-ID path sends nothing and returns the locally-known
     *         `'action'`/`'watched_at'` plus `'skipped' => true`.
     *
     * @throws TraktApiException|TraktAuthenticationException
     */
    private function scrobble(string $action, MediaItem $item, float $progress, string $accessToken): array
    {
        $media = $this->buildMediaIds($item);

        if ($media === null) {
            $this->logger->debug('Trakt API: scrobble skipped: no external ID available', [
                'action' => $action,
                'item' => $item->name,
            ]);
            return [
                'action' => $action,
                'watched_at' => date('c'),
                'skipped' => true,
            ];
        }

        // Trakt's scrobble endpoint encodes the action in the URL path
        // (/scrobble/start|pause|stop) — NOT the body — and the body carries
        // EITHER a `movie` OR an `episode` object plus `progress`. Sending the
        // action in the body or a null sibling key is rejected/ignored by Trakt,
        // and posting to /scrobble/movie|episode (the previous behavior) 404s.
        $payload = ['progress' => $progress] + $media;

        $response = $this->http->post(
            $this->baseUrl . '/scrobble/' . $action,
            $payload,
            $this->apiHeaders($accessToken)
        );

        $this->logger->debug('Trakt API: scrobble response', [
            'action' => $action,
            'item' => $item->name,
            'response' => self::boundResponse($response),
        ]);

        // Finding trakt-030: Trakt documents the scrobble reply as a NESTED
        // {"status":{"action":…,"ignore_type":…}} object; the historic code
        // read only top-level keys and papered over a missing one with
        // `?? $action` / `?? date('c')`, so any reply-shape drift was
        // indistinguishable from a confirmed scrobble. Read the documented
        // nested shape first, tolerate the legacy top-level shape, and
        // invent nothing: an answer outside SCROBBLE_ACTIONS is reported as
        // no answer (action null + drift flag), never as the request we sent.
        $status = is_array($response['status'] ?? null) ? $response['status'] : [];

        $result = ['action' => self::scrobbleAction($status['action'] ?? $response['action'] ?? null)];
        if ($result['action'] === null) {
            $result['drift'] = true;
        }

        // An ignore carries the reason beside the action (already_playing,
        // paused, too_high_percent, …). Surface it to the caller rather than
        // discarding the only answer that says "Trakt did not record this".
        $ignoreType = self::replyText($status['ignore_type'] ?? $response['ignore_type'] ?? null);
        if ($ignoreType !== null) {
            $result['ignore_type'] = $ignoreType;
        }

        // Finding 032 still holds on this leg: a remote watched_at is remote
        // text, bound on the way out. It is now emitted only when the remote
        // actually sent one — the local `date('c')` fabrication is gone, so a
        // missing value can no longer masquerade as a server timestamp.
        $watchedAt = self::replyText($status['watched_at'] ?? $response['watched_at'] ?? null);
        if ($watchedAt !== null) {
            $result['watched_at'] = $watchedAt;
        }

        return $result;
    }

    /**
     * Narrow a remote scrobble `action` to the enumerated set (trakt-030).
     *
     * Anything that is not a string, or is a string Trakt has no such answer
     * for, is shape drift and reports as null.
     *
     * @param mixed $value Raw decoded value from the reply
     *
     * @return string|null One of {@see self::SCROBBLE_ACTIONS}, or null
     */
    private static function scrobbleAction(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::SCROBBLE_ACTIONS, true) ? $value : null;
    }

    /**
     * Read one remote string field through the RemoteText bound (trakt-030).
     *
     * A non-string or empty answer is "the remote did not say"; an honest
     * value passes {@see RemoteText::bound()} byte-identical while an
     * oversized one can no longer flood a log line (finding 032 law).
     *
     * @param mixed $value Raw decoded value from the reply
     *
     * @return string|null The bounded text, or null when there is none
     */
    private static function replyText(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return RemoteText::bound($value);
    }

    /**
     * Get watched history for a user (for Trakt→Phlix sync).
     *
     * Hits the USER HISTORY endpoint `/users/{id}/history`, whose entries are
     * flat `{id, watched_at, action, type, movie|episode[, show]}` objects —
     * exactly the shape {@see TraktHistorySync} parses. This replaces the
     * historic `/users/{id}/watched` call: that endpoint is the watched-movies
     * summary whose show entries nest `{seasons: [{episodes: [...]}]}` under a
     * `show` key (no top-level `episode`, only `last_watched_at`), so every
     * episode entry resolved to null and the TV half of history sync silently
     * never imported (review trakt__srphp M5).
     *
     * Note this reader does not request `extended=full`, and the DEFAULT
     * history payload it receives carries no `runtime` on its embedded
     * movie/episode objects (Trakt only adds `runtime`, in whole minutes,
     * under `extended=full`). The sync therefore sizes completed rows from
     * local truth — the existing row's duration or the media item's
     * metadata duration (PG-127); when neither side has one, the
     * preserve-local guard still keeps the row untouched (no destructive
     * 0/0 write). Any `runtime` an entry does carry is read as minutes
     * (TRK-S9), the same unit the local metadata arm uses.
     *
     * The access token is REQUIRED and sits in second position, the same
     * dialect as {@see self::getRatings()} and the other authenticated
     * readers (PG-140). The historic optional-trailing-token shape let a
     * caller silently dial with `''` — an unauthenticated request the API
     * rejects with 401 long after the call site looked correct.
     *
     * @param string $username Trakt username
     * @param string $accessToken OAuth access token
     * @param int $page Page number (1-indexed; the endpoint is paginated — see X-Pagination headers)
     * @param int $limit Items per page (default 100, max 1000)
     * @param int|null $startAt Unix epoch — return only history watched at
     *        or after this moment (S-trakt-06 / phlix-trakt-007 delta pulls).
     *        Null (default) fetches from the beginning of time: callers that
     *        have no watermark ask for everything, exactly as before.
     *
     * @return array<mixed> Watched history items
     *
     * @throws TraktApiException|TraktAuthenticationException On API error
     * @since 1.1.0
     */
    public function getWatchedHistory(
        string $username,
        string $accessToken,
        int $page = 1,
        int $limit = 100,
        ?int $startAt = null
    ): array {

        $params = [
            'page' => $page,
            'limit' => min($limit, 1000),
        ];

        if ($startAt !== null) {
            $params['start_at'] = $startAt;
        }

        $response = $this->http->get(
            $this->baseUrl . '/users/' . urlencode($username) . '/history',
            $params,
            $this->apiHeaders($accessToken)
        );

        $this->logger->debug('Trakt API: watched history response', [
            'username' => $username,
            'page' => $page,
            'count' => count($response),
        ]);

        return $response;
    }

    /**
     * Add a media item to Trakt watched history (for Phlix→Trakt sync).
     *
     * Items Trakt cannot resolve — no trakt/imdb/tmdb id (episodes: plus
     * tvdb) — are skipped without a request: `['added' => false,
     * 'skipped' => true]`, the same shape the rating surfaces use.
     *
     * @param MediaItem $item Media item that was watched
     * @param \DateTimeImmutable $watchedAt When the item was watched
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> API response, or the skip marker
     *
     * @throws TraktApiException|TraktAuthenticationException On API error
     * @since 1.1.0
     */
    public function addToHistory(MediaItem $item, \DateTimeImmutable $watchedAt, string $accessToken): array
    {
        // PG-129: the scrobble and rating surfaces refuse to talk about an
        // item Trakt cannot resolve; history push carries the same law —
        // now literally, through the one shared builder (PG-130). An
        // empty-ids payload is a doomed round-trip (Trakt rejects it), so
        // it never leaves the wire.
        $media = $this->buildMediaIds($item);

        if ($media === null) {
            $this->logger->debug('Trakt API: add to history skipped: no external ID available', [
                'item' => $item->name,
            ]);
            return [
                'added' => false,
                'skipped' => true,
            ];
        }

        // Trakt's /sync/history contract wraps items in a plural array keyed by
        // media kind (`movies` OR `episodes`), and each item carries its OWN
        // `watched_at` — NOT a single object with a top-level `watched_at` and a
        // null sibling (the historic bug, which Trakt rejected/ignored).
        $watchedAtStr = $watchedAt->format('Y-m-d\TH:i:s.vP');
        $key = array_key_first($media);
        $media[$key]['watched_at'] = $watchedAtStr;
        $payload = [$key === 'movie' ? 'movies' : 'episodes' => [$media[$key]]];

        $response = $this->http->post(
            $this->baseUrl . '/sync/history',
            $payload,
            $this->apiHeaders($accessToken)
        );

        $this->logger->debug('Trakt API: add to history response', [
            'item' => $item->name,
            'watched_at' => $watchedAt->format('c'),
            'response' => self::boundResponse($response),
        ]);

        /** @var array<string, mixed> */
        return $response;
    }

    /**
     * Get ratings for a user from Trakt (one page per call).
     *
     * PG-133: like /users/{id}/history, this endpoint is PAGINATED by Trakt.
     * The historic no-params call silently capped every pull at page 1;
     * {@see TraktHistorySync::fetchAllRatings()} now walks the pages with
     * the same stop laws as the history pager. The page/limit pair is sent
     * on EVERY call (defaults 1/100) with the same server-side cap clamp
     * the history endpoint carries (limit <= 1000), so both list surfaces
     * speak one pagination dialect.
     *
     * @param string $username Trakt username
     * @param string $accessToken OAuth access token
     * @param string $type Filter by type: movies, shows, episodes, all (default: all)
     * @param int $page 1-based page number
     * @param int $limit Items per page (clamped to Trakt's 1000 maximum)
     *
     * @return array<mixed> Rated items on the requested page
     *
     * @throws TraktApiException|TraktAuthenticationException On API error
     * @since 1.1.0
     */
    public function getRatings(
        string $username,
        string $accessToken,
        string $type = 'all',
        int $page = 1,
        int $limit = 100
    ): array {
        $params = [
            'page' => $page,
            'limit' => min($limit, 1000),
        ];
        if ($type !== 'all') {
            $params['type'] = $type;
        }

        $response = $this->http->get(
            $this->baseUrl . '/users/' . urlencode($username) . '/ratings',
            $params,
            $this->apiHeaders($accessToken)
        );

        $this->logger->debug('Trakt API: ratings response', [
            'username' => $username,
            'type' => $type,
            'count' => count($response),
        ]);

        return $response;
    }

    /**
     * Add a rating to a movie or episode on Trakt.
     *
     * @param MediaItem $item Media item to rate
     * @param int $rating Rating value (1-10)
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> API response
     *
     * @throws TraktApiException|TraktAuthenticationException On API error
     * @since 1.1.0
     */
    public function addRating(MediaItem $item, int $rating, string $accessToken): array
    {
        $rating = max(1, min(10, $rating)); // Clamp to 1-10

        $media = $this->buildMediaIds($item);

        if ($media === null) {
            $this->logger->debug('Trakt API: rating skipped: no external ID available', [
                'item' => $item->name,
            ]);
            return [
                'added' => false,
                'skipped' => true,
            ];
        }

        // Build the ratings item with only the relevant media type (not both)
        $payload = ['ratings' => [['rating' => $rating] + $media]];

        $response = $this->http->post(
            $this->baseUrl . '/sync/ratings',
            $payload,
            $this->apiHeaders($accessToken)
        );

        $this->logger->debug('Trakt API: add rating response', [
            'item' => $item->name,
            'rating' => $rating,
            'response' => self::boundResponse($response),
        ]);

        /** @var array<string, mixed> */
        return $response;
    }

    /**
     * Remove a rating from a movie or episode on Trakt.
     *
     * @param MediaItem $item Media item to unrate
     * @param string $accessToken OAuth access token
     *
     * @return array<string, mixed> API response
     *
     * @throws TraktApiException|TraktAuthenticationException On API error
     * @since 1.1.0
     */
    public function removeRating(MediaItem $item, string $accessToken): array
    {
        $media = $this->buildMediaIds($item);

        if ($media === null) {
            $this->logger->debug('Trakt API: rating removal skipped: no external ID available', [
                'item' => $item->name,
            ]);
            return [
                'deleted' => false,
                'skipped' => true,
            ];
        }

        // Trakt removes ratings via POST /sync/ratings/remove with the media
        // objects in the BODY — not DELETE with query params. The earlier
        // "DELETE uses query params" comment and the $params/$ids/$type block
        // it described were dead code: the payload below is what is sent.
        // Build the remove payload with only the relevant media type (not both)
        $key = array_key_first($media);
        $removePayload = [$key === 'movie' ? 'movies' : 'episodes' => [$media[$key]]];

        $response = $this->http->post(
            $this->baseUrl . '/sync/ratings/remove',
            $removePayload,
            $this->apiHeaders($accessToken)
        );

        $this->logger->debug('Trakt API: remove rating response', [
            'item' => $item->name,
            'response' => self::boundResponse($response),
        ]);

        /** @var array<string, mixed> */
        return $response;
    }

    /**
     * Base64url encode without padding.
     *
     * @param string $data Raw bytes to encode
     *
     * @return string Base64url encoded string
     */
    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
