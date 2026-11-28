<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Controller;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Security\Context as SecurityContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\McpEndpoint;

/**
 * The MCP server of Editor access (Streamable HTTP), and its Protected Resource Metadata (RFC 9728).
 *
 * Security design:
 * - handleAction is in the privilege target `UpAssist.Neos.Mcp:EditorAccess` only (role UpAssist.Neos.Mcp:EditorAccess).
 *   Its only authentication provider is `UpAssist.Neos.Mcp:EditorAccess` (Bearer access token → the editor's own
 *   Neos.Neos:Backend account). A request without a valid token for an account with the role never runs this action:
 *   Flow raises "authentication required" and the provider's entry point (EditorAccessEntryPoint) answers with the
 *   SDK's 401 + `WWW-Authenticate: Bearer resource_metadata="…"` (403 for an account without the role).
 * - Inside the action, McpEndpoint checks the token once more, and the SDK's AuthorizationMiddleware a third time
 *   before the transport reads any message.
 * - No CSRF token: the credential is the Authorization header, which a browser never adds by itself.
 * - protectedResourceMetadataAction is public (`UpAssist.Neos.Mcp:EditorAccessPublic`): Claude reads it before it has
 *   a token.
 *
 * The SDK's PSR-7 response is handed to Flow as is. Flow's RequestHandler sends the headers before it reads the body,
 * so a streamed (SSE) body is produced only after `Content-Type: text/event-stream` and `Mcp-Session-Id` are out.
 */
class McpServerController extends ActionController
{
    public const PROVIDER = 'UpAssist.Neos.Mcp:EditorAccess';

    /**
     * Streamable HTTP clients accept JSON and SSE; the SDK picks which one it answers with.
     *
     * @var list<string>
     */
    protected $supportedMediaTypes = ['application/json', 'text/event-stream'];

    /**
     * @Flow\Inject
     * @var McpEndpoint
     */
    protected $mcpEndpoint;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * POST, GET and DELETE /neos/mcp/server
     *
     * @Flow\SkipCsrfProtection
     */
    public function handleAction(): StreamInterface
    {
        return $this->respond($this->mcpEndpoint->handle(
            $this->request->getHttpRequest(),
            $this->securityContext->getAccountByAuthenticationProviderName(self::PROVIDER)
        ));
    }

    /**
     * GET /.well-known/oauth-protected-resource and /.well-known/oauth-protected-resource/neos/mcp/server
     */
    public function protectedResourceMetadataAction(): StreamInterface
    {
        return $this->respond($this->mcpEndpoint->protectedResourceMetadata($this->request->getHttpRequest()));
    }

    /**
     * Status and headers from the PSR-7 response; its body object is passed on untouched (never read here).
     */
    private function respond(ResponseInterface $response): StreamInterface
    {
        $this->response->replaceHttpResponse($response);
        if ($response->hasHeader('Content-Type')) {
            // otherwise Flow sets the negotiated media type over the SDK's (e.g. text/event-stream)
            $this->response->setContentType($response->getHeaderLine('Content-Type'));
        }
        return $response->getBody();
    }
}
