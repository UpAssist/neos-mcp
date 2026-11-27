<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Mcp\Server\Builder;
use Neos\Flow\Annotations as Flow;

/**
 * The MCP tools of Editor access. Empty for now; the tools follow in a later step.
 *
 * @Flow\Scope("singleton")
 */
class ToolRegistry
{
    public function registerAll(Builder $builder, EditorContext $context): void
    {
    }

    /**
     * Scopes a `tools/call` needs per tool name, on top of the default `neos:read` (for the SDK's ScopePolicy).
     *
     * @return array<string, list<string>>
     */
    public function requiredScopes(): array
    {
        return [];
    }
}
