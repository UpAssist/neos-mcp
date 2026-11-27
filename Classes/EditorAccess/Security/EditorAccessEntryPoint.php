<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Authentication\EntryPoint\AbstractEntryPoint;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\McpEndpoint;

/**
 * Entry point of the provider `UpAssist.Neos.Mcp:EditorAccess`: when Flow needs authentication for the MCP endpoint
 * (no token, an invalid, expired or revoked one, or an account without the role), the client gets the answer of the
 * MCP SDK for that Authorization header: 401 with `WWW-Authenticate: Bearer resource_metadata="…"` (Claude starts
 * OAuth only on that), 401 invalid_token, or 403 for an account without the role. Never a redirect or a login page.
 */
class EditorAccessEntryPoint extends AbstractEntryPoint
{
    /**
     * @Flow\Inject
     * @var McpEndpoint
     */
    protected $mcpEndpoint;

    public function startAuthentication(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->mcpEndpoint->challenge($request);
    }
}
