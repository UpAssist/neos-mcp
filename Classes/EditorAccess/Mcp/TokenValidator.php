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
            return AuthorizationResult::unauthorized('invalid_token', $exception->getReason());
        }
        return AuthorizationResult::allow(new AccessToken($verified->scopes, [
            'sub' => $verified->account->getAccountIdentifier(),
            'client_id' => $verified->clientId,
        ]));
    }
}
