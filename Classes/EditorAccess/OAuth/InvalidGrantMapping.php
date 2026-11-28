<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * league 8.5 answers `invalid_request` (and 401 for refresh tokens) when the grant itself is bad: a used, revoked,
 * expired or undecryptable code or refresh token, a code of another client, or a redirect_uri other than the one the
 * code was issued for. RFC 6749 section 5.2 and the spec (section 5.5) want `invalid_grant` with 400 for these: Claude
 * starts a new authorization on invalid_grant. A request that is really malformed (missing parameter, malformed
 * code_verifier) stays `invalid_request`.
 */
final class InvalidGrantMapping
{
    /**
     * OAuthServerException::invalidRefreshToken() uses this code (league 8.5); all its cases are a bad refresh token.
     */
    private const INVALID_REFRESH_TOKEN_CODE = 8;

    /**
     * Hints league's AuthCodeGrant gives for a bad code (league 8.5, AuthCodeGrant::respondToAccessTokenRequest and
     * ::validateAuthorizationCode). Pinned by TokenFlowTest and TokenRepositoryTest.
     */
    private const INVALID_CODE_HINTS = [
        'Cannot decrypt the authorization code',
        'Authorization code malformed',
        'Authorization code has expired',
        'Authorization code has been revoked',
        'Authorization code was not issued to this client',
        'Invalid redirect URI',
    ];

    public static function forRefreshToken(OAuthServerException $exception): OAuthServerException
    {
        if ($exception->getErrorType() === 'invalid_request' && $exception->getCode() === self::INVALID_REFRESH_TOKEN_CODE) {
            return OAuthServerException::invalidGrant((string)$exception->getHint());
        }
        return $exception;
    }

    public static function forAuthorizationCode(OAuthServerException $exception): OAuthServerException
    {
        if ($exception->getErrorType() === 'invalid_request' && in_array($exception->getHint(), self::INVALID_CODE_HINTS, true)) {
            return OAuthServerException::invalidGrant((string)$exception->getHint());
        }
        return $exception;
    }
}
