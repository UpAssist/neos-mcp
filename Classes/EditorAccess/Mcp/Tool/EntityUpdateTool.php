<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\EntityCrudService;

/**
 * MCP tool `neos_entity_update` of Editor access (counterpart of the stdio client's tool of the same name).
 * Only registered with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 */
class EntityUpdateTool extends AbstractEntityCrudTool
{
    /**
     * @Flow\Inject
     * @var EntityCrudService
     */
    protected $entityCrudService;

    public static function name(): string
    {
        return 'neos_entity_update';
    }

    public static function description(): string
    {
        return 'Update an existing entity. Only pass the fields you want to change.';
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
                'identifier' => [
                    'type' => 'string',
                    'description' => 'UUID of the entity to update',
                ],
                'properties' => [
                    'type' => 'string',
                    'description' => 'JSON object of fields to update, e.g. {"title":"Updated title"}',
                ],
            ],
            'required' => ['entity', 'identifier', 'properties'],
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
        return $this->entityCrudService->updateEntity(self::string($arguments, 'entity'), self::string($arguments, 'identifier'), self::jsonObject(self::string($arguments, 'properties', '{}')));
    }
}
