<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Read operations on the content repository, shared by the REST bridge and the MCP tools of Editor access.
 *
 * Neos 9 stub: the signatures are the service contract of Editor access (Tests/Fixtures/service-contract.json);
 * every operation answers 501 until the Neos 9 implementation lands.
 *
 * @Flow\Scope("singleton")
 */
class ContentReadService
{
    public function getDocumentProperties(string $workspaceName, string $nodePath, array $dimensions): array
    {
        self::notImplemented();
    }

    public function getPageContent(string $workspaceName, string $nodePath, array $dimensions): array
    {
        self::notImplemented();
    }

    public function getSiteContext(?string $site, array $dimensions = [], ?string $workspaceName = null, ?string $workflowInstructions = null): array
    {
        self::notImplemented();
    }

    public function listNodeTypes(string $filter = 'content'): array
    {
        self::notImplemented();
    }

    public function listPages(string $workspaceName, ?string $site, array $dimensions): array
    {
        self::notImplemented();
    }

    public function listPendingChanges(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function listSites(): array
    {
        self::notImplemented();
    }


    private static function notImplemented(): never
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
