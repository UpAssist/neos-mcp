<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;

/**
 * MCP tool `neos_create_node_variant` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class CreateNodeVariantTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    public static function name(): string
    {
        return 'neos_create_node_variant';
    }

    public static function description(): string
    {
        return 'Create a variant of a page or content node in another content dimension (for example a translation when the dimension is a language), starting from the node as it exists in the source dimensions. Use mode "copy" to start from the source content, or "empty" for a variant without properties and content. The parent has to exist in the target dimensions first: create variants top-down. Writes to the mcp workspace. Needed before you can change a node that is only shown in the target dimensions through a fallback.'
            . ' ' . self::WRITES_AI_WORKSPACE;
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'node_id' => [
                    'type' => 'string',
                    'description' => 'Node identifier — use nodeAggregateId (Neos 9) or contextPath/path (Neos 8)',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Target dimensions the variant is created in, e.g. {"language":"nl"}, several dimensions can be combined (see "dimensions" in neos_get_site_context)',
                ],
                'source_dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Dimensions of the node to start from. Defaults to the default dimensions.',
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => ['copy', 'empty'],
                    'default' => 'copy',
                    'description' => '"copy": copy properties and content from the source. "empty": no properties (except the URL segment) and no content.',
                ],
            ],
            'required' => ['node_id', 'dimensions'],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    public static function requiredScope(): string
    {
        return self::SCOPE_WRITE;
    }

    protected function run(array $arguments): array
    {
        $source = $arguments['source_dimensions'] ?? null;
        return $this->contentWriteService->createNodeVariant(
            $this->aiWorkspaceName(),
            self::string($arguments, 'node_id'),
            is_array($source) && $source !== [] ? json_encode($source, JSON_THROW_ON_ERROR) : '',
            self::string($arguments, 'mode', 'copy'),
            $this->dimensions($arguments)
        );
    }
}
