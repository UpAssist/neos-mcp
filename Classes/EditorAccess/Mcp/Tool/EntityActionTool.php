<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\EntityCrudService;

/**
 * MCP tool `neos_entity_action` of Editor access (counterpart of the stdio client's tool of the same name).
 * Only registered with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 */
class EntityActionTool extends AbstractEntityCrudTool
{
    /**
     * @Flow\Inject
     * @var EntityCrudService
     */
    protected $entityCrudService;

    public static function name(): string
    {
        return 'neos_entity_action';
    }

    public static function description(): string
    {
        return 'Execute a named action on an entity (e.g. publish, archive, unpublish). Use neos_entity_discover to see available actions.';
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
                'action' => [
                    'type' => 'string',
                    'description' => 'Action name from entity schema, e.g. "publish"',
                ],
                'identifier' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'UUID of the entity (required if the action operates on a specific entity)',
                ],
                'params' => [
                    'type' => 'string',
                    'default' => '{}',
                    'description' => 'JSON object of additional action parameters',
                ],
            ],
            'required' => ['entity', 'action'],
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
        return $this->entityCrudService->executeAction(
            self::string($arguments, 'entity'),
            self::string($arguments, 'action'),
            self::string($arguments, 'identifier'),
            self::jsonObject(self::string($arguments, 'params', '{}'))
        );
    }
}
