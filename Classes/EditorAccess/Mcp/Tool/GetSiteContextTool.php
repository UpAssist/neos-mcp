<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * MCP tool `neos_get_site_context` of Editor access (counterpart of the stdio client's tool of the same name).
 */
class GetSiteContextTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    public static function name(): string
    {
        return 'neos_get_site_context';
    }

    public static function description(): string
    {
        return 'Get the site context: site name, available content NodeTypes with their properties, current page tree, and editorial workflow instructions. Always call this first at the start of any Neos content editing session. On a multi-site instance "sites" lists all sites; pass "site" to get the context of another site than the default one. Neos 9: each node type also lists its "references" to other nodes, see neos_list_node_types. The "dimensions" in the result list the content dimensions (for example language or country) with their default and fallback chains; pass "dimensions" to the other tools to work in one of them.'
            . ' ' . 'Editor access: "mcpWorkspace" and "workflowInstructions" name your own private AI workspace.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'site' => [
                    'type' => 'string',
                    'description' => 'Site node name (see neos_list_sites). Defaults to the default site of the instance.',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    protected function run(array $arguments): array
    {
        $workspace = $this->aiWorkspaceName();
        return $this->contentReadService->getSiteContext(self::optionalString($arguments, 'site'), [], $workspace, sprintf(
            'This is Editor access: all content changes go to your own private AI workspace "%s"; the tools have no workspace argument. '
            . 'Use neos_list_pending_changes to review the staged changes. '
            . 'The editor reviews them in the Neos backend under Management → Workspaces, at "%s" (open its review), where each change can be published or discarded. '
            . 'Tell the editor not to select the AI workspace as their own target workspace in the Neos UI: their own publishes would then go into it. '
            . 'Only call neos_publish_changes when the user explicitly asks to publish.',
            $workspace,
            $this->aiWorkspaceService->workspaceTitleFor($this->context->user)
        ));
    }

    /**
     * Big sites: leave out the page tree first (neos_list_pages has it), then the property schemas of the node types
     * (neos_list_node_types has them). Beyond that the text is cut.
     */
    protected function shrink(array $data): ?array
    {
        if (is_array($data['pages'] ?? null) && $data['pages'] !== []) {
            $data['pagesOmitted'] = sprintf('The page tree (%d pages) is left out because the result would be too large; use neos_list_pages.', count($data['pages']));
            $data['pages'] = [];
            return $data;
        }
        if (is_array($data['nodeTypes'] ?? null) && !isset($data['nodeTypesOmitted'])) {
            $data['nodeTypesOmitted'] = 'Only the names of the node types are listed because the result would be too large; use neos_list_node_types for their properties.';
            $data['nodeTypes'] = array_map(
                static fn (array $nodeType): array => array_intersect_key($nodeType, array_flip(['name', 'isContent', 'isDocument'])),
                $data['nodeTypes']
            );
            return $data;
        }
        return null;
    }
}
