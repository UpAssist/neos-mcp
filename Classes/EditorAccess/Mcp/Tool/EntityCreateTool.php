<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\EntityCrudService;

/**
 * MCP tool `neos_entity_create` of Editor access (counterpart of the stdio client's tool of the same name).
 * Only registered with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 */
class EntityCreateTool extends AbstractEntityCrudTool
{
    /**
     * @Flow\Inject
     * @var EntityCrudService
     */
    protected $entityCrudService;

    public static function name(): string
    {
        return 'neos_entity_create';
    }

    public static function description(): string
    {
        return 'Create a new entity. Use neos_entity_discover to see required fields and their types. For markdown fields, pass raw markdown text.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entity' => [
                    'type' => 'string',
                    'description' => 'Entity key, e.g. "notifications"',
                ],
                'properties' => [
                    'type' => 'string',
                    'description' => 'JSON object of field values, e.g. {"title":"New notification","contentMarkdown":"**Hello** world"}',
                ],
            ],
            'required' => ['entity', 'properties'],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    public static function requiredScope(): string
    {
        return self::SCOPE_WRITE;
    }

    protected function runEntityCrud(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->entityCrudService->createEntity(self::string($arguments, 'entity'), self::jsonObject(self::string($arguments, 'properties', '{}')));
    }
}
