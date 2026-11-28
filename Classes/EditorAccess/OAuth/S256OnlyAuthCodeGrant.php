<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * league accepts `plain` next to `S256` and treats a missing method as `plain`. Editor access allows S256 only (the
 * method is signed into the code, so rejecting it at the authorization request is sufficient).
 *
 * At the token step a bad code is answered with `invalid_grant` instead of league's `invalid_request` (see
 * InvalidGrantMapping).
 */
class S256OnlyAuthCodeGrant extends AuthCodeGrant
{
    /**
     * @return AuthorizationRequestInterface
     * @throws OAuthServerException
     */
    public function validateAuthorizationRequest(ServerRequestInterface $request)
    {
        $method = $this->getQueryStringParameter('code_challenge_method', $request);
        if ($method !== 'S256') {
            throw OAuthServerException::invalidRequest('code_challenge_method', 'The `code_challenge_method` parameter must be `S256`');
        }
        return parent::validateAuthorizationRequest($request);
    }

    /**
     * @return ResponseTypeInterface
     * @throws OAuthServerException
     */
    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        \DateInterval $accessTokenTTL
    ) {
        try {
            return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
        } catch (OAuthServerException $exception) {
            throw InvalidGrantMapping::forAuthorizationCode($exception);
        }
    }
}
