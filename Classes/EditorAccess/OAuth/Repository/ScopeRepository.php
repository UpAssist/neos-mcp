<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ScopeEntity;

/**
 * Knows exactly the three Editor access scopes. A scope never adds rights: the Neos role of the user stays the limit.
 *
 * @Flow\Scope("singleton")
 */
class ScopeRepository implements ScopeRepositoryInterface
{
    public const SCOPES = ['neos:read', 'neos:write', 'neos:publish'];

    /**
     * @param string $identifier
     */
    public function getScopeEntityByIdentifier($identifier): ?ScopeEntityInterface
    {
        if (!is_string($identifier) || !in_array($identifier, self::SCOPES, true)) {
            return null;
        }
        return new ScopeEntity($identifier);
    }

    /**
     * The requested scopes, or all three when none were requested.
     *
     * @param ScopeEntityInterface[] $scopes
     * @param string $grantType
     * @param string|null $userIdentifier
     * @return ScopeEntityInterface[]
     */
    public function finalizeScopes(
        array $scopes,
        $grantType,
        ClientEntityInterface $clientEntity,
        $userIdentifier = null
    ): array {
        if ($scopes !== []) {
            return $scopes;
        }
        return array_map(static fn (string $scope) => new ScopeEntity($scope), self::SCOPES);
    }
}
