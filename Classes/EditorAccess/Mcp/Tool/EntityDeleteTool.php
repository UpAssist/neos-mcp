<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\EntityCrudService;

/**
 * MCP tool `neos_entity_delete` of Editor access (counterpart of the stdio client's tool of the same name).
 * Only registered with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 */
class EntityDeleteTool extends AbstractEntityCrudTool
{
    /**
     * @Flow\Inject
     * @var EntityCrudService
     */
    protected $entityCrudService;

    public static function name(): string
    {
        return 'neos_entity_delete';
    }

    public static function description(): string
    {
        return 'Delete an entity by its UUID.';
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
                    'description' => 'UUID of the entity to delete',
                ],
            ],
            'required' => ['entity', 'identifier'],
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
        return $this->entityCrudService->deleteEntity(self::string($arguments, 'entity'), self::string($arguments, 'identifier'));
    }
}
