<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\EntityCrudService;

/**
 * MCP tool `neos_entity_list` of Editor access (counterpart of the stdio client's tool of the same name).
 * Only registered with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 */
class EntityListTool extends AbstractEntityCrudTool
{
    /**
     * @Flow\Inject
     * @var EntityCrudService
     */
    protected $entityCrudService;

    public static function name(): string
    {
        return 'neos_entity_list';
    }

    public static function description(): string
    {
        return 'List entities from a custom Doctrine table. Use neos_entity_discover first to see available entities and their filters.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entity' => [
                    'type' => 'string',
                    'description' => 'Entity key from neos_entity_discover, e.g. "notifications"',
                ],
                'filter' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'Named filter from the entity schema, e.g. "active" or "byFilter"',
                ],
                'filter_params' => [
                    'type' => 'string',
                    'default' => '{}',
                    'description' => 'JSON object of filter parameters, e.g. {"filter":"draft","limit":10}',
                ],
                'limit' => [
                    'type' => 'number',
                    'default' => 50,
                    'description' => 'Max items to return',
                ],
                'offset' => [
                    'type' => 'number',
                    'default' => 0,
                    'description' => 'Pagination offset',
                ],
            ],
            'required' => ['entity'],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function runEntityCrud(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->entityCrudService->listEntities(
            self::string($arguments, 'entity'),
            self::string($arguments, 'filter'),
            self::jsonObject(self::string($arguments, 'filter_params', '{}')),
            (int)($arguments['limit'] ?? 50),
            (int)($arguments['offset'] ?? 0)
        );
    }
}
