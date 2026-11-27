<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;

/**
 * league's refresh token grant (rotation is switched on by the factory), with `invalid_grant` for a used, revoked,
 * expired or foreign refresh token (see InvalidGrantMapping), and for an account that is no longer active or no
 * longer has Editor access (EditorAccessPermission, the same lookup as every MCP request).
 */
class RotatingRefreshTokenGrant extends RefreshTokenGrant
{
    private ?EditorAccessPermission $editorAccessPermission = null;

    public function setEditorAccessPermission(EditorAccessPermission $editorAccessPermission): void
    {
        $this->editorAccessPermission = $editorAccessPermission;
    }

    public function respondToAccessTokenRequest(ServerRequestInterface $request, ResponseTypeInterface $responseType, \DateInterval $accessTokenTTL)
    {
        try {
            return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
        } finally {
            if ($this->accessTokenRepository instanceof AccessTokenRepository) {
                $this->accessTokenRepository->endRotation();
            }
        }
    }

    /**
     * @param string $clientId
     * @return array<string, mixed>
     * @throws OAuthServerException
     */
    protected function validateOldRefreshToken(ServerRequestInterface $request, $clientId)
    {
        try {
            $refreshToken = parent::validateOldRefreshToken($request, $clientId);
        } catch (OAuthServerException $exception) {
            throw InvalidGrantMapping::forRefreshToken($exception);
        }
        // fail closed: without the permission service no refresh at all
        $accountIdentifier = $refreshToken['user_id'] ?? null;
        if ($this->editorAccessPermission === null
            || !is_string($accountIdentifier)
            || $this->editorAccessPermission->activeAccountWithEditorAccess($accountIdentifier) === null
        ) {
            throw OAuthServerException::invalidGrant('The account is no longer active or no longer has Editor access');
        }
        if ($this->accessTokenRepository instanceof AccessTokenRepository && is_string($refreshToken['access_token_id'] ?? null)) {
            // the access token is revoked by league next; its connection start moves on to the new one
            $this->accessTokenRepository->rotateFrom($refreshToken['access_token_id']);
        }
        return $refreshToken;
    }
}
