<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\AssetService;

/**
 * MCP tool `neos_list_assets` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class ListAssetsTool extends AbstractTool
{
    /** At most this many assets per call (a larger limit is lowered silently; page with offset). */
    public const MAX_LIMIT = 200;

    /**
     * @Flow\Inject
     * @var AssetService
     */
    protected $assetService;

    public static function name(): string
    {
        return 'neos_list_assets';
    }

    public static function description(): string
    {
        return 'List assets (images, documents, etc.) from the Neos Media Manager. Filter by media type or tag. Returns identifier, title, filename, mediaType, fileSize, tags, and collections.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'mediaType' => [
                    'type' => 'string',
                    'default' => 'image',
                    'description' => 'Media type prefix to filter on, e.g. "image", "video", "application". Empty string for all types.',
                ],
                'tag' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'Filter by tag label (exact match). Empty string for no tag filter.',
                ],
                'limit' => [
                    'type' => 'number',
                    'default' => 50,
                    'description' => 'Maximum number of assets to return (default 50).',
                ],
                'offset' => [
                    'type' => 'number',
                    'default' => 0,
                    'description' => 'Offset for pagination (default 0).',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->assetService->listAssets(
            self::string($arguments, 'mediaType', 'image'),
            self::string($arguments, 'tag'),
            min(self::MAX_LIMIT, max(0, (int)($arguments['limit'] ?? 50))),
            max(0, (int)($arguments['offset'] ?? 0))
        );
    }
}
