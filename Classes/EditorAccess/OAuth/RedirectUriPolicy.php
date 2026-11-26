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
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1'];
    private const LOOPBACK_PATH = '/callback';

    public function __construct(private readonly EditorAccessConfiguration $configuration)
    {
    }

    public function isAllowed(string $uri): bool
    {
        if (in_array($uri, $this->configuration->allowedRedirectUris(), true)) {
            return true;
        }
        return $this->configuration->allowLoopbackRedirects() && $this->isAllowedLoopback($uri);
    }

    private function isAllowedLoopback(string $uri): bool
    {
        // http://<localhost|127.0.0.1>:<digits>/callback and nothing else: no userinfo, query, fragment,
        // dot segments, trailing slash, IPv6 or https. \z, not $, so a trailing newline does not match.
        if (preg_match('#\Ahttp://(localhost|127\.0\.0\.1):([0-9]{1,5})/callback\z#', $uri, $match) !== 1) {
            return false;
        }
        $port = (int)$match[2];
        if ($port < 1 || $port > 65535) {
            return false;
        }

        // Cross-check with the parser that PHP itself uses, so both agree on what the host is.
        $parts = parse_url($uri);
        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'http'
            && in_array($parts['host'] ?? null, self::LOOPBACK_HOSTS, true)
            && ($parts['port'] ?? null) === $port
            && ($parts['path'] ?? null) === self::LOOPBACK_PATH
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment']);
    }
}
