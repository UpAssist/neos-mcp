<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity;

use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * The identifier is the identifier of the Neos account (provider Neos.Neos:Backend) that gave consent.
 */
class UserEntity implements UserEntityInterface
{
    public function __construct(private readonly string $accountIdentifier)
    {
    }

    public function getIdentifier(): string
    {
        return $this->accountIdentifier;
    }
}
