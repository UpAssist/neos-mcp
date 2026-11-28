<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Mcp\Schema\Tool;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\Content\PublishService;

/**
 * MCP tool `neos_publish_changes` of Editor access (counterpart of the stdio client's tool of the same name).
 * Where the AI workspace can be synchronised (PublishService::supportsSync(), Neos 9) the description also names
 * neos_sync_workspace.
 */
class PublishChangesTool extends AbstractTool
{
    public const SYNC_SENTENCE = 'If publishing fails because the AI workspace conflicts with changes published to live in the meantime, call neos_sync_workspace.';

    /**
     * @Flow\Inject
     * @var PublishService
     */
    protected $publishService;

    public static function name(): string
    {
        return 'neos_publish_changes';
    }

    public static function description(): string
    {
        return 'Publish all pending changes from the mcp workspace to live. This is irreversible. Always call neos_list_pending_changes first and confirm with the user before publishing. On a multi-site instance, pass "site" to publish only the changes of that site; without it, the changes of all sites go live. Without "dimensions" the changes of all content dimensions go live; with "dimensions" only the changes made in those dimensions (on Neos 9 a node that also changed in another dimension is skipped and listed in skippedNodes, because Neos publishes whole nodes).'
            . ' ' . 'Editor access: publishes your own private AI workspace to live; there is no "workspace" argument. '
            . 'Only call this when the user explicitly asks to publish. '
            . "Drafts in the editor's personal workspace are never included. "
            . 'If the editor also changed the same node themselves, whoever publishes last wins.';
    }

    public function definition(): Tool
    {
        $description = static::description();
        if ($this->publishService->supportsSync()) {
            $description .= ' ' . self::SYNC_SENTENCE;
        }
        return new Tool(static::name(), null, static::inputSchema(), $description, null);
    }

    public static function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'site' => [
                    'type' => 'string',
                    'description' => 'Only publish changes of this site (site node name, see neos_list_sites). Without it, all pending changes of all sites are published.',
                ],
                'dimensions' => [
                    'type' => 'object',
                    'additionalProperties' => [
                        'type' => 'string',
                    ],
                    'description' => 'Content dimensions as an object, e.g. {"language":"nl"} or {"language":"nl","country":"be"} (see "dimensions" in neos_get_site_context for the available values). Dimensions you leave out keep their default value; without this argument the default dimensions are used. Only publish the changes made in these dimensions. Without it, the changes of all dimensions go live.',
                ],
            ],
            'additionalProperties' => false,
            '$schema' => 'http://json-schema.org/draft-07/schema#',
        ];
    }

    public static function requiredScope(): string
    {
        return self::SCOPE_PUBLISH;
    }

    protected function run(array $arguments): array
    {
        return $this->publishService->publish($this->aiWorkspaceName(), self::optionalString($arguments, 'site'), $this->dimensions($arguments));
    }
}
