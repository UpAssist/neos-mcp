<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Security;

use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Feature\Security\Dto\UserId;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * Wraps the content repository's own auth provider. While a valid `_mcpPreview` token is active for the current
 * request ({@see \UpAssist\Neos\Mcp\Http\Middleware\PreviewTokenMiddleware}), it grants reading nodes from exactly
 * the token's workspace. Every other decision (other workspaces, visibility constraints, commands, the user) is
 * the wrapped provider's.
 *
 * @Flow\Proxy(false)
 */
final class PreviewAuthProvider implements AuthProviderInterface
{
    public function __construct(
        private readonly AuthProviderInterface $wrapped,
        private readonly PreviewTokenService $previewTokenService,
    ) {
    }

    public function getAuthenticatedUserId(): ?UserId
    {
        return $this->wrapped->getAuthenticatedUserId();
    }

    public function canReadNodesFromWorkspace(WorkspaceName $workspaceName): Privilege
    {
        $previewWorkspace = $this->previewTokenService->getActiveWorkspace();
        if ($previewWorkspace !== null && $previewWorkspace === $workspaceName->value) {
            return Privilege::granted('MCP preview token for workspace "' . $previewWorkspace . '"');
        }
        return $this->wrapped->canReadNodesFromWorkspace($workspaceName);
    }

    public function getVisibilityConstraints(WorkspaceName $workspaceName): VisibilityConstraints
    {
        return $this->wrapped->getVisibilityConstraints($workspaceName);
    }

    public function canExecuteCommand(CommandInterface $command): Privilege
    {
        return $this->wrapped->canExecuteCommand($command);
    }
}
