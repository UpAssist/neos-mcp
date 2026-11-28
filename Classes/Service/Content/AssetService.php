<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Media operations (list, tags, upload), shared by the REST bridge and the MCP tools of Editor access.
 *
 * Neos 9 stub: the signatures are the service contract of Editor access (Tests/Fixtures/service-contract.json);
 * every operation answers 501 until the Neos 9 implementation lands.
 *
 * @Flow\Scope("singleton")
 */
class AssetService
{
    public function listAssetTags(): array
    {
        self::notImplemented();
    }

    public function listAssets(string $mediaType = 'image', string $tag = '', int $limit = 50, int $offset = 0): array
    {
        self::notImplemented();
    }

    public function uploadAsset(UploadSource $source, array $metadata = []): array
    {
        self::notImplemented();
    }


    private static function notImplemented(): never
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
