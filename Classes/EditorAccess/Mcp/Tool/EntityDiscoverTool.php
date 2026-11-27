<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\EntityCrudService;

/**
 * MCP tool `neos_entity_discover` of Editor access (counterpart of the stdio client's tool of the same name).
 * Only registered with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 */
class EntityDiscoverTool extends AbstractEntityCrudTool
{
    /**
     * @Flow\Inject
     * @var EntityCrudService
     */
    protected $entityCrudService;

    public static function name(): string
    {
        return 'neos_entity_discover';
    }

    public static function description(): string
    {
        return 'Discover all Doctrine entities exposed via MCP. Returns entity schemas with fields, filters, and available actions. Call this first before using other entity tools.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function runEntityCrud(array $arguments): array
    {
        $this->aiWorkspaceName();
        return $this->entityCrudService->getEntityConfigurations();
    }
}
