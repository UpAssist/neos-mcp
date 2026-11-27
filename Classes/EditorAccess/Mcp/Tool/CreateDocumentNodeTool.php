<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;

/**
 * MCP tool `neos_create_document_node` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class CreateDocumentNodeTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    public static function name(): string
    {
        return 'neos_create_document_node';
    }

    public static function description(): string
    {
        return 'Create a new page (document node) as a child of a parent page. Call neos_get_site_context first to see available document NodeTypes and the page tree. Always writes to the mcp workspace.'
            . ' ' . self::WRITES_AI_WORKSPACE;
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'parent_id' => [
                    'type' => 'string',
                    'description' => 'Parent node identifier — use nodeAggregateId (Neos 9) or path (Neos 8).',
                ],
                'node_type' => [
                    'type' => 'string',
                    'description' => 'Document node type name, e.g. UpAssist.Site:Document.Page',
                ],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => new \stdClass(),
                    'default' => new \stdClass(),
                    'description' => 'Property key-value pairs, e.g. { title: "About us", uriPathSegment: "about-us" }. Values are resolved like in neos_update_node_property (asset identifiers, link URIs or { href, … } objects, nodeAggregateIds for references).',
                ],
                'node_name' => [
                    'type' => 'string',
                    'description' => 'URL slug used as the node name (auto-generated from nodeType if omitted)',
                ],
                'insert_before' => [
                    'type' => 'string',
                    'description' => 'Sibling node identifier — insert the new page before this sibling',
                ],
                'insert_after' => [
                    'type' => 'string',
                    'description' => 'Sibling node identifier — insert the new page after this sibling',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used. The page is created in these dimensions; the parent has to exist there.',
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
        return $this->contentWriteService->createDocumentNode(
            $this->aiWorkspaceName(),
            self::string($arguments, 'parent_id'),
            self::string($arguments, 'node_type'),
            is_array($properties) ? $properties : [],
            self::string($arguments, 'node_name'),
            self::string($arguments, 'insert_before'),
            self::string($arguments, 'insert_after'),
            $this->dimensions($arguments)
        );
    }
}
