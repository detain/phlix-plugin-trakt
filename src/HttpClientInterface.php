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
 * HTTP client interface for Trakt API requests.
 *
 * @package Phlix\Plugins\Scrobbler\Trakt
 * @since 1.1.0
 */
interface HttpClientInterface
{
    /**
     * Perform a GET request.
     *
     * @param string $url Full URL to request
     * @param array<string, mixed> $params Query parameters
     * @param array<string, string> $headers Additional headers
     *
     * @return array<mixed> Decoded JSON body — object endpoints yield string
     *         keys, list endpoints integer keys; callers narrow per endpoint
     *
     * @throws TraktApiException On HTTP error
     * @throws TraktAuthenticationException On 401 Unauthorized
     * @throws TraktRateLimitException On 429 Too Many Requests (extends
     *         TraktApiException, so existing broad catches keep working)
     */
    public function get(string $url, array $params = [], array $headers = []): array;

    /**
     * Perform a POST request.
     *
     * @param string $url Full URL to request
     * @param array<string, mixed> $data JSON-serializable body data
     * @param array<string, string> $headers Additional headers
     *
     * @return array<mixed> Decoded JSON body — object endpoints yield string
     *         keys, list endpoints integer keys; callers narrow per endpoint
     *
     * @throws TraktApiException On HTTP error
     * @throws TraktAuthenticationException On 401 Unauthorized
     * @throws TraktRateLimitException On 429 Too Many Requests (extends
     *         TraktApiException, so existing broad catches keep working)
     */
    public function post(string $url, array $data = [], array $headers = []): array;
}
