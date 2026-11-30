<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Security;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The API token of Developer access (REST bridge and entity endpoints): the Bearer token of the Authorization header
 * or, because nginx/PHP-FPM may strip that header before PHP sees it, the X-MCP-Token header (passed through
 * unchanged).
 */
final class ApiToken
{
    /**
     * The token the request carries, '' without one.
     */
    public static function fromRequest(ServerRequestInterface $request): string
    {
        $token = trim(str_replace('Bearer ', '', $request->getHeaderLine('Authorization')));
        if ($token === '') {
            $token = trim($request->getHeaderLine('X-MCP-Token'));
        }
        if ($token === '') {
            $token = trim((string)($_SERVER['HTTP_X_MCP_TOKEN'] ?? ''));
        }
        return $token;
    }

    /**
     * Whether $token is the configured API token. Without a configured token nothing matches.
     */
    public static function matches(?string $configuredToken, string $token): bool
    {
        return $configuredToken !== null && $configuredToken !== '' && $token !== '' && hash_equals($configuredToken, $token);
    }
}
