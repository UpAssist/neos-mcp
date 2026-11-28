<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Mcp\Server\Builder;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;

/**
 * The MCP tools of Editor access: every tool of the stdio client except neos_setup_workspace (the AI workspace is
 * created on the first call), neos_get_preview_url (review happens in the Neos UI) and neos_restart (no local process).
 * The entity CRUD tools only with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud.
 *
 * Scopes: reading neos:read (every request needs it), changing and uploading neos:write, publishing neos:publish.
 *
 * @Flow\Scope("singleton")
 */
class ToolRegistry
{
    /**
     * In the order of the stdio client.
     *
     * @var list<class-string<Tool\AbstractTool>>
     */
    private const CONTENT_TOOLS = [
        Tool\GetSiteContextTool::class,
        Tool\ListSitesTool::class,
        Tool\ListPagesTool::class,
        Tool\GetPageContentTool::class,
        Tool\GetDocumentPropertiesTool::class,
        Tool\ListNodeTypesTool::class,
        Tool\ListPendingChangesTool::class,
        Tool\CreateContentNodeTool::class,
        Tool\UpdateNodePropertyTool::class,
        Tool\DeleteNodeTool::class,
        Tool\PublishChangesTool::class,
        Tool\CreateDocumentNodeTool::class,
        Tool\MoveNodeTool::class,
        Tool\CreateNodeVariantTool::class,
        Tool\ListAssetsTool::class,
        Tool\ListAssetTagsTool::class,
        Tool\UploadAssetTool::class,
    ];

    /**
     * @var list<class-string<Tool\AbstractEntityCrudTool>>
     */
    private const ENTITY_CRUD_TOOLS = [
        Tool\EntityDiscoverTool::class,
        Tool\EntityListTool::class,
        Tool\EntityShowTool::class,
        Tool\EntityCreateTool::class,
        Tool\EntityUpdateTool::class,
        Tool\EntityDeleteTool::class,
        Tool\EntityActionTool::class,
    ];

    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    /**
     * @Flow\Inject
     * @var EditorAccessPermission
     */
    protected $permission;

    public function registerAll(Builder $builder, EditorContext $context): void
    {
        foreach ($this->toolClassesFor($context) as $className) {
            $tool = new $className($context);
            $builder->add($tool->definition(), $tool);
        }
    }

    /**
     * The tools this editor gets.
     *
     * @return list<class-string<Tool\AbstractTool>>
     */
    public function toolClassesFor(EditorContext $context): array
    {
        $classes = self::CONTENT_TOOLS;
        if ($this->configuration->entityCrudEnabled()
            && $this->permission->isPrivilegeTargetGrantedTo($context->account, Tool\AbstractEntityCrudTool::PRIVILEGE_TARGET)
        ) {
            $classes = array_merge($classes, self::ENTITY_CRUD_TOOLS);
        }
        return $classes;
    }

    /**
     * Scopes a `tools/call` needs per tool name, on top of the default `neos:read` (for the SDK's ScopePolicy).
     *
     * @return array<string, list<string>>
     */
    public function requiredScopes(): array
    {
        $scopes = [];
        foreach (array_merge(self::CONTENT_TOOLS, self::ENTITY_CRUD_TOOLS) as $className) {
            $scope = $className::requiredScope();
            if ($scope !== Tool\AbstractTool::SCOPE_READ) {
                $scopes[$className::name()] = [$scope];
            }
        }
        return $scopes;
    }
}
