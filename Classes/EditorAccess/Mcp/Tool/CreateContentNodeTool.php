<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;

/**
 * MCP tool `neos_create_content_node` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class CreateContentNodeTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    public static function name(): string
    {
        return 'neos_create_content_node';
    }

    public static function description(): string
    {
        return 'Create a new content element inside a page\'s content collection. Call neos_get_site_context first if you have not already done so this session. Always writes to the mcp workspace.'
            . ' ' . self::WRITES_AI_WORKSPACE;
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'parent_id' => [
                    'type' => 'string',
                    'description' => 'Parent node identifier — the content collection to add to. Use nodeAggregateId (Neos 9) or path (Neos 8).',
                ],
                'node_type' => [
                    'type' => 'string',
                    'description' => 'Node type name, e.g. UpAssist.Site:Content.Headline',
                ],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => new \stdClass(),
                    'default' => new \stdClass(),
                    'description' => 'Property key-value pairs to set on the new node. Use neos_list_node_types to see available properties. Values are resolved like in neos_update_node_property (asset identifiers, link URIs or { href, … } objects, nodeAggregateIds for references).',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used. The content is created in these dimensions; the parent has to exist there.',
                ],
            ],
            'required' => ['parent_id', 'node_type'],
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
        $properties = $arguments['properties'] ?? [];
        return $this->contentWriteService->createContentNode(
            $this->aiWorkspaceName(),
            self::string($arguments, 'parent_id'),
            self::string($arguments, 'node_type'),
            is_array($properties) ? $properties : [],
            $this->dimensions($arguments)
        );
    }
}
