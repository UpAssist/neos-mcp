<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Security\Authentication\Token\BearerToken;
use Neos\Flow\Security\Authentication\TokenInterface;

/**
 * The Bearer token of provider `UpAssist.Neos.Mcp:EditorAccess`.
 *
 * Flow's BearerToken only recognises the scheme spelled "Bearer " (case-sensitive). RFC 7235 makes the scheme
 * case-insensitive, and the MCP SDK's AuthorizationMiddleware (which checks the same request again) accepts any case,
 * so "bearer <jwt>" would be refused by Flow but allowed by the SDK: the client would get a confusing 403. This token
 * reads the header exactly as the SDK does. It also forgets the credentials of an earlier request when a request has
 * no Bearer header (BearerToken keeps them; irrelevant under PHP-FPM, but wrong in a long-running process).
 */
class EditorAccessBearerToken extends BearerToken
{
    public function updateCredentials(ActionRequest $actionRequest)
    {
        $this->credentials = ['bearer' => ''];
        $this->setAuthenticationStatus(self::AUTHENTICATION_NEEDED);
        $httpRequest = $actionRequest->getHttpRequest();
        if (!$httpRequest->hasHeader('Authorization')) {
            return;
        }

        $this->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
        foreach ($httpRequest->getHeader('Authorization') as $authorizationHeader) {
            if (preg_match('/^Bearer +([A-Za-z0-9\-._~+\/]+=*) *$/i', $authorizationHeader, $matches) === 1) {
                $this->credentials['bearer'] = $matches[1];
                $this->setAuthenticationStatus(TokenInterface::AUTHENTICATION_NEEDED);
                return;
            }
        }
    }
}
