<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use Psr\Http\Message\ServerRequestInterface;

/**
 * league's refresh token grant (rotation is switched on by the factory), with `invalid_grant` for a used, revoked,
 * expired or foreign refresh token (see InvalidGrantMapping).
 */
class RotatingRefreshTokenGrant extends RefreshTokenGrant
{
    /**
     * @param string $clientId
     * @return array<string, mixed>
     * @throws OAuthServerException
     */
    protected function validateOldRefreshToken(ServerRequestInterface $request, $clientId)
    {
        try {
            return parent::validateOldRefreshToken($request, $clientId);
        } catch (OAuthServerException $exception) {
            throw InvalidGrantMapping::forRefreshToken($exception);
        }
    }
}
