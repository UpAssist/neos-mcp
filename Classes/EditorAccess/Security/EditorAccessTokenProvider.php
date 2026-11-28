<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Authentication\Provider\AbstractProvider;
use Neos\Flow\Security\Authentication\Token\BearerToken;
use Neos\Flow\Security\Authentication\TokenInterface;
use Neos\Flow\Security\Exception\UnsupportedAuthenticationTokenException;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;

/**
 * Authentication provider `UpAssist.Neos.Mcp:EditorAccess`: authenticates the Bearer access token of an MCP request as
 * the editor's own Neos account (provider Neos.Neos:Backend, with its own persisted roles), so that Neos' normal
 * policies and node privileges apply to everything the AI client does.
 *
 * - Stateless: BearerToken is a SessionlessTokenInterface, so Flow never stores it in, or restores it from, a session.
 *   Every request is checked again, which is what makes revoking, deactivating or removing the role take effect at once.
 * - Only configured for the MCP server endpoint of Editor access (request pattern in Settings.yaml). The developer
 *   provider `UpAssist.Neos.Mcp:ApiToken` is configured for the developer controllers only, so neither falls back to
 *   the other: an editor JWT is never a developer token, and the developer token is no JWT of ours.
 * - No `X-MCP-Token` fallback (that header belongs to developer access).
 */
class EditorAccessTokenProvider extends AbstractProvider
{
    /**
     * @Flow\Inject
     * @var AccessTokenVerifier
     */
    protected $accessTokenVerifier;

    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    public function getTokenClassNames(): array
    {
        return [EditorAccessBearerToken::class];
    }

    public function authenticate(TokenInterface $authenticationToken): void
    {
        if (!$authenticationToken instanceof BearerToken) {
            throw new UnsupportedAuthenticationTokenException('This provider only supports BearerToken.', 1795700002);
        }
        if ($authenticationToken->getAuthenticationStatus() !== TokenInterface::AUTHENTICATION_NEEDED) {
            // no "Authorization: Bearer" header: nothing to check
            return;
        }
        $bearer = $authenticationToken->getBearer();
        if ($bearer === '') {
            $authenticationToken->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
            return;
        }
        if (!$this->configuration->isEnabled()) {
            $authenticationToken->setAuthenticationStatus(TokenInterface::WRONG_CREDENTIALS);
            return;
        }

        try {
            $this->configuration->assertReady();
            $verified = $this->accessTokenVerifier->verify($bearer);
        } catch (InvalidAccessToken) {
            $authenticationToken->setAuthenticationStatus(TokenInterface::WRONG_CREDENTIALS);
            return;
        } catch (EditorAccessMisconfigured) {
            // fail closed: the entry point (McpEndpoint::challenge) then answers 503, never a 500
            $authenticationToken->setAuthenticationStatus(TokenInterface::WRONG_CREDENTIALS);
            return;
        }

        $authenticationToken->setAccount($verified->account);
        $authenticationToken->setAuthenticationStatus(TokenInterface::AUTHENTICATION_SUCCESSFUL);
    }
}
