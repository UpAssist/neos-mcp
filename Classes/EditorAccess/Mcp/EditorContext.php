<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Neos\Flow\Security\Account;
use Neos\Neos\Domain\Model\User;

/**
 * Who an MCP request of Editor access works for: the Neos.Neos:Backend account that the access token authenticated
 * (through the Flow security context, with its own persisted roles), its Neos user, and the scopes of the validated
 * access token.
 */
final class EditorContext
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public readonly Account $account,
        public readonly User $user,
        public readonly array $scopes,
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
