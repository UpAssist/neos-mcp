<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;

/**
 * MCP tool `neos_update_node_property` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class UpdateNodePropertyTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    public static function name(): string
    {
        return 'neos_update_node_property';
    }

    public static function description(): string
    {
        return 'Update a single property on an existing content node. Call neos_get_site_context first if you have not already done so this session. Always writes to the mcp workspace.'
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
                'property' => [
                    'type' => 'string',
                    'description' => 'Property or reference name to update',
                ],
                'value' => [
                    'description' => 'New property value (string, number, boolean, or object). Image/asset properties: the asset identifier. Link properties (type Neos\\Neos\\Domain\\Link\\Link): a URI string such as "node://<nodeAggregateId>", "asset://<id>" or "https://…", or an object { href, title?, target?, rel?, download? }; an empty string clears the link. A node:// target must exist in the workspace (check with neos_list_pages), otherwise the write is rejected. References (Neos 9: listed under "references" of the node type in neos_list_node_types, not under "properties"): a nodeAggregateId for type "reference", an array of nodeAggregateIds for type "references" (the complete new list in the desired order, it replaces the old one); an empty string or empty array clears them. Every target must exist in the workspace and be of one of the reference\'s "targetNodeTypes" (if set), otherwise the write is rejected. The current targets are shown under "references" in neos_get_page_content / neos_get_document_properties.',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used. The property is changed in exactly these dimensions; a node that only exists in another dimension is refused, create a variant first with neos_create_node_variant.',
                ],
            ],
            'required' => ['node_id', 'property'],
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
        return $this->contentWriteService->updateNodeProperty(
            $this->aiWorkspaceName(),
            self::string($arguments, 'node_id'),
            self::string($arguments, 'property'),
            self::valueAsString($arguments['value'] ?? ''),
            $this->dimensions($arguments)
        );
    }

    /**
     * The value as the REST bridge receives it: strings as they are, objects and lists (links, references) as JSON,
     * booleans as "true"/"false" (the property resolver turns them back into the property's type).
     */
    private static function valueAsString(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string)$value,
            $value === null => '',
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        };
    }
}
