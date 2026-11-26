<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * A public client (no secret), identified by its Client ID Metadata Document URL.
 */
class ClientEntity implements ClientEntityInterface
{
    use EntityTrait;
    use ClientTrait;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(string $clientId, string $name, array $redirectUris)
    {
        $this->identifier = $clientId;
        $this->name = $name;
        $this->redirectUri = $redirectUris;
        $this->isConfidential = false;
    }
}
