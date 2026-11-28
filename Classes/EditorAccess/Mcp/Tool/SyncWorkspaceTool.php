<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\PublishService;

/**
 * MCP tool `neos_sync_workspace` of Editor access (no counterpart in the stdio client): rebases the editor's AI
 * workspace onto its base workspace. Only offered where PublishService::supportsSync() is true (Neos 9, see
 * ToolRegistry); Neos 8 has no such operation.
 */
class SyncWorkspaceTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var PublishService
     */
    protected $publishService;

    public static function name(): string
    {
        return 'neos_sync_workspace';
    }

    public static function description(): string
    {
        return 'Rebase the AI workspace onto its base. Without force a conflict changes nothing and lists the conflicting nodes. Use force only when the user explicitly asks for it, after naming the changes that will be lost.';
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'force' => [
                    'type' => 'boolean',
                    'description' => 'Discard the changes of the AI workspace that conflict with its base and rebase anyway. Only when the user explicitly asks for it, after naming the changes that will be lost (the conflicts of a call without force).',
                ],
            ],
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
        return $this->publishService->syncWorkspace($this->aiWorkspaceName(), ($arguments['force'] ?? false) === true);
    }
}
