<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

/**
 * league's bearer token response with the granted scopes in the JSON body (RFC 6749 section 5.1: `scope`, a
 * space-separated list). league leaves the field out; some clients expect it. Used for the authorization_code and the
 * refresh_token grant alike, so the response always says what the access token may do.
 */
class ScopedBearerTokenResponse extends BearerTokenResponse
{
    /**
     * @return array<string, string>
     */
    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        return [
            'scope' => implode(' ', array_map(
                static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $accessToken->getScopes()
            )),
        ];
    }
}
