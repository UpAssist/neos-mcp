<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;

/**
 * Decides which redirect URIs an authorization code may be sent to.
 *
 * Nothing here is a prefix or substring check: a URI is either exactly one of the configured URIs,
 * or (when loopback redirects are on) a loopback URI whose every component is validated.
 *
 * @Flow\Scope("singleton")
 */
class RedirectUriPolicy
{
    private const LOOPBACK_PATH = '/callback';

    public function __construct(private readonly EditorAccessConfiguration $configuration)
    {
    }

    /**
     * Whether a URI may appear in a client's registered redirect_uris (a portless loopback URI is fine there:
     * the port is chosen at runtime, RFC 8252 section 7.3) or be requested.
     * For the redirect_uri of an actual authorization request use matchesRegistered().
     */
    public function isAllowed(string $uri): bool
    {
        if (in_array($uri, $this->configuration->allowedRedirectUris(), true)) {
            return true;
        }
        return $this->configuration->allowLoopbackRedirects() && $this->parseLoopback($uri) !== null;
    }

    /**
     * The requested redirect_uri must be allowed and match a registered entry: exactly, or for loopback the same
     * host and path with only the port ignored. A requested loopback URI needs a numeric port (1-65535), and
     * localhost does not match a registered 127.0.0.1 or the other way round.
     *
     * @param list<string> $registeredUris
     */
    public function matchesRegistered(string $requested, array $registeredUris): bool
    {
        if (!$this->isAllowed($requested)) {
            return false;
        }
        $requestedLoopback = $this->parseLoopback($requested);
        if ($requestedLoopback === null) {
            return in_array($requested, $registeredUris, true);
        }
        if ($requestedLoopback['port'] === null) {
            return false;
        }
        foreach ($registeredUris as $registered) {
            if (!is_string($registered)) {
                continue;
            }
            $registeredLoopback = $this->parseLoopback($registered);
            if ($registeredLoopback !== null && $registeredLoopback['host'] === $requestedLoopback['host']) {
                return $this->configuration->allowLoopbackRedirects();
            }
        }
        return false;
    }

    /**
     * @return array{host: string, port: int|null}|null
     */
    private function parseLoopback(string $uri): ?array
    {
        // http://<localhost|127.0.0.1>[:<digits>]/callback and nothing else: no userinfo, query, fragment,
        // dot segments, trailing slash, IPv6 or https. \z, not $, so a trailing newline does not match.
        if (preg_match('#\Ahttp://(localhost|127\.0\.0\.1)(?::([0-9]{1,5}))?/callback\z#', $uri, $match) !== 1) {
            return null;
        }
        $port = isset($match[2]) ? (int)$match[2] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        // Cross-check with the parser that PHP itself uses, so both agree on what the host is.
        $parts = parse_url($uri);
        if (!is_array($parts)
            || ($parts['scheme'] ?? null) !== 'http'
            || ($parts['host'] ?? null) !== $match[1]
            || ($parts['port'] ?? null) !== $port
            || ($parts['path'] ?? null) !== self::LOOPBACK_PATH
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return null;
        }
        return ['host' => $match[1], 'port' => $port];
    }
}
