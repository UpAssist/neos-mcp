<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Publishing and syncing of a workspace, shared by the REST bridge and the MCP tools of Editor access.
 *
 * Neos 9 stub: the signatures are the service contract of Editor access (Tests/Fixtures/service-contract.json);
 * every operation answers 501 until the Neos 9 implementation lands.
 *
 * @Flow\Scope("singleton")
 */
class PublishService
{
    public function publish(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function supportsSync(): bool
    {
        self::notImplemented();
    }

    public function syncWorkspace(string $workspaceName, bool $force): array
    {
        self::notImplemented();
    }


    private static function notImplemented(): never
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
