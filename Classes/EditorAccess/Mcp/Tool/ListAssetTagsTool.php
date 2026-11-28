<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\AssetService;

/**
 * MCP tool `neos_list_asset_tags` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class ListAssetTagsTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var AssetService
     */
    protected $assetService;

    public static function name(): string
    {
        return 'neos_list_asset_tags';
    }

    public static function description(): string
    {
        return 'List all available tags in the Neos Media Manager. Use these tags to filter assets with neos_list_assets.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->assetService->listAssetTags();
    }
}
