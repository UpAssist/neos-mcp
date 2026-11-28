<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataResolver;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\UnknownClient;

/**
 * @Flow\Scope("singleton")
 */
class ClientRepository implements ClientRepositoryInterface
{
    public function __construct(private readonly ClientMetadataResolver $resolver)
    {
    }

    /**
     * @param string $clientIdentifier
     */
    public function getClientEntity($clientIdentifier): ?ClientEntityInterface
    {
        if (!is_string($clientIdentifier)) {
            return null;
        }
        try {
            return $this->resolver->resolve($clientIdentifier);
        } catch (UnknownClient) {
            return null;
        }
    }

    /**
     * All clients are public: there is no secret, so authentication is the PKCE verifier. A secret is never accepted.
     *
     * @param string $clientIdentifier
     * @param string|null $clientSecret
     * @param string|null $grantType
     */
    public function validateClient($clientIdentifier, $clientSecret, $grantType): bool
    {
        if ($clientSecret !== null && $clientSecret !== '') {
            return false;
        }
        return $this->getClientEntity($clientIdentifier) !== null;
    }
}
