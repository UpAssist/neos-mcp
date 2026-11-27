<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\Security\AccessTokenVerifier;
use UpAssist\Neos\Mcp\EditorAccess\Security\InvalidAccessToken;

/**
 * Bearer token check for the MCP SDK's HTTP transport (Editor access), with the same verifier as the Flow provider.
 * Invalid, expired or revoked: 401 invalid_token. Account without the role, inactive or gone: 403 insufficient_scope.
 *
 * @Flow\Scope("singleton")
 */
class TokenValidator implements AuthorizationTokenValidatorInterface
{
    /**
     * @Flow\Inject
     * @var AccessTokenVerifier
     */
    protected $accessTokenVerifier;

    public function validate(string $accessToken): AuthorizationResult
    {
        try {
            $verified = $this->accessTokenVerifier->verify($accessToken);
        } catch (InvalidAccessToken $exception) {
            if ($exception->getReason() === InvalidAccessToken::NO_ACCESS) {
                // A valid token, but its account may not use Editor access (any more): 403, not a new login (MCP
                // authorization: 403 for insufficient permissions). A new authorization ends on the no-access page.
                // The challenge asks for the basic scope only: no scope would help, so do not ask for all of them.
                return AuthorizationResult::forbidden('insufficient_scope', $exception->getReason(), McpEndpoint::DEFAULT_SCOPES);
            }
            return AuthorizationResult::unauthorized('invalid_token', $exception->getReason());
        }
        return AuthorizationResult::allow(new AccessToken($verified->scopes, [
            'sub' => $verified->account->getAccountIdentifier(),
            'client_id' => $verified->clientId,
        ]));
    }
}
