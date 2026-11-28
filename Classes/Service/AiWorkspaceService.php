<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Exception\WorkspaceAlreadyExists;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\WorkspaceClassification;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceRole;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignment;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Service\WorkspaceService;

/**
 * The private AI workspace of a user (Editor access): all changes the AI makes for an editor go here, separate from
 * the editor's personal workspace.
 *
 * Neos 9: a shared workspace with base `live` whose only role assignment is MANAGER for the user, which is exactly
 * what the Workspaces module creates for a workspace with visibility "private"
 * (WorkspaceRoleAssignments::createForPrivateWorkspace). The user can read, write and manage it; other editors have no
 * permission at all; administrators can only manage it (Neos grants them "manage" on every workspace, never read or
 * write). No group gets a role. It is not a personal workspace and has no owner in its metadata: Neos 9 allows one
 * owned workspace per user, and that is the editor's own personal workspace.
 *
 * Runs with the security context of the logged-in editor: creating a workspace only needs "read" on the base
 * workspace (live), and the role assignment is stored with the workspace.
 *
 * @Flow\Scope("singleton")
 */
class AiWorkspaceService
{
    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var WorkspaceService
     */
    protected $workspaceService;

    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $contentRepositoryService;

    /**
     * Stable across renames: `mcp-` and 24 hex characters of the hash of the user's persistence identifier (a valid
     * Neos 9 workspace name: at most 36 characters, [a-z0-9-]).
     */
    public function workspaceNameFor(User $user): string
    {
        return 'mcp-' . substr(hash('sha256', (string)$this->persistenceManager->getIdentifierByObject($user)), 0, 24);
    }

    /**
     * `AI – <full name>` (the workspace name when the user has no name): the title the Workspaces module lists.
     */
    public function workspaceTitleFor(User $user): string
    {
        $fullName = trim((string)$user->getName()?->getFullName());
        return "AI \u{2013} " . ($fullName !== '' ? $fullName : $this->workspaceNameFor($user));
    }

    /**
     * The name of the user's AI workspace, which is created (again, after it was deleted) when it does not exist. Safe
     * to call repeatedly. A workspace of that name that is not exactly this user's AI workspace (other roles, another
     * base than live, personal) is never adopted or changed. The workspace lives in the content repository of the
     * current site (ContentRepositoryService).
     *
     * @throws BridgeException 409 when the name is taken by a workspace that is not this user's AI workspace
     */
    public function ensureNameFor(User $user): string
    {
        $name = WorkspaceName::fromString($this->workspaceNameFor($user));
        $contentRepositoryId = $this->contentRepositoryService->getContentRepositoryId();
        $contentRepository = $this->contentRepositoryService->getContentRepository();

        if ($contentRepository->findWorkspaceByName($name) === null) {
            if ($contentRepository->findWorkspaceByName(WorkspaceName::forLive()) === null) {
                throw new BridgeException(409, "The 'live' workspace does not exist.", [], 'Conflict');
            }
            $fullName = trim((string)$user->getName()?->getFullName());
            try {
                $this->workspaceService->createSharedWorkspace(
                    $contentRepositoryId,
                    $name,
                    WorkspaceTitle::fromString($this->workspaceTitleFor($user)),
                    WorkspaceDescription::fromString('AI-assisted changes for ' . ($fullName !== '' ? $fullName : $name->value) . ', pending review'),
                    WorkspaceName::forLive(),
                    WorkspaceRoleAssignments::createForPrivateWorkspace($user->getId())
                );
                return $name->value;
            } catch (WorkspaceAlreadyExists) {
                // created at the same moment by another request: check it like any existing workspace
            }
        }

        $this->assertIsAiWorkspaceOf($user, $name);
        return $name->value;
    }

    private function assertIsAiWorkspaceOf(User $user, WorkspaceName $name): void
    {
        $contentRepositoryId = $this->contentRepositoryService->getContentRepositoryId();
        $workspace = $this->contentRepositoryService->getContentRepository()->findWorkspaceByName($name);
        $metadata = $this->workspaceService->getWorkspaceMetadata($contentRepositoryId, $name);
        $assignments = $this->workspaceService->getWorkspaceRoleAssignments($contentRepositoryId, $name);
        $expected = WorkspaceRoleAssignment::createForUser($user->getId(), WorkspaceRole::MANAGER);

        $isOurs = $workspace !== null
            && $workspace->baseWorkspaceName?->equals(WorkspaceName::forLive()) === true
            && $metadata->classification === WorkspaceClassification::SHARED
            && $metadata->ownerUserId === null
            && count($assignments) === 1
            && $assignments->contains($expected);
        if (!$isOurs) {
            throw new BridgeException(409, "Workspace '{$name->value}' exists but is not the AI workspace of this user.", [], 'Conflict');
        }
    }
}
