<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Write operations on the content repository, shared by the REST bridge and the MCP tools of Editor access.
 *
 * Neos 9 stub: the signatures are the service contract of Editor access (Tests/Fixtures/service-contract.json);
 * every operation answers 501 until the Neos 9 implementation lands.
 *
 * @Flow\Scope("singleton")
 */
class ContentWriteService
{
    public function createContentNode(string $workspaceName, string $parentPath, string $nodeType, array $properties = [], array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function createDocumentNode(string $workspaceName, string $parentPath, string $nodeType, array $properties = [], string $nodeName = '', string $insertBefore = '', string $insertAfter = '', array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function createNodeVariant(string $workspaceName, string $contextPath, string $sourceDimensions = '', string $mode = 'copy', array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function deleteNode(string $workspaceName, string $contextPath, array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function moveNode(string $workspaceName, string $contextPath, string $insertBefore = '', string $insertAfter = '', string $newParentPath = '', array $dimensions = []): array
    {
        self::notImplemented();
    }

    public function updateNodeProperty(string $workspaceName, string $contextPath, string $property, string $value, array $dimensions = []): array
    {
        self::notImplemented();
    }


    private static function notImplemented(): never
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
