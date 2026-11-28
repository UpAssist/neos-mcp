<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Exception\WorkspaceAlreadyExists;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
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
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\Domain\Model\AiWorkspaceRecord;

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
 * workspace (live), and the role assignment is stored with the workspace. Which workspaces this package created, for
 * whom, is kept in AiWorkspaceRecord (table upassist_neos_mcp_aiworkspace): see ensureNameFor().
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
     * @Flow\Inject
     * @var EntityManagerInterface
     */
    protected $entityManager;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger", lazy=false)
     * @var LoggerInterface
     */
    protected $logger;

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
     * to call repeatedly. The workspace lives in the content repository of the current site (ContentRepositoryService).
     *
     * An existing workspace of that name is used only when both hold:
     * - provenance: an AiWorkspaceRecord says this package created it for this user (written right after creating it),
     *   so a workspace an editor set up by hand with the same name, title and roles (possible on Neos 9.2) is never
     *   adopted;
     * - shape: base live, shared, no owner, and exactly one role assignment: MANAGER for this user.
     * Otherwise it is never adopted or changed: 409, and a warning in the system log (possible squatting). That
     * includes roles added later, by the owner (who is MANAGER) or by an administrator: remove them, or delete the
     * workspace (it is then created again on the next call).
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
            $created = false;
            try {
                $this->workspaceService->createSharedWorkspace(
                    $contentRepositoryId,
                    $name,
                    WorkspaceTitle::fromString($this->workspaceTitleFor($user)),
                    WorkspaceDescription::fromString('AI-assisted changes for ' . ($fullName !== '' ? $fullName : $name->value) . ', pending review'),
                    WorkspaceName::forLive(),
                    WorkspaceRoleAssignments::createForPrivateWorkspace($user->getId())
                );
                $created = true;
            } catch (WorkspaceAlreadyExists) {
                // created at the same moment by another request: check it like any existing workspace
            } catch (UniqueConstraintViolationException|\RuntimeException $exception) {
                // The content repository workspace was created, but Neos' metadata or roles of an earlier workspace of
                // that name were left behind (deleted without Neos' WorkspaceService). Neos wraps the DBAL exception
                // in a RuntimeException ("Failed to add metadata for workspace ...").
                if (!$exception instanceof UniqueConstraintViolationException && !$exception->getPrevious() instanceof UniqueConstraintViolationException) {
                    throw $exception;
                }
                $this->logger->warning(sprintf('AI workspace "%s" for user "%s" could not be created: metadata of an earlier workspace of that name is left behind.', $name->value, $user->getId()->value), ['workspace' => $name->value, 'userId' => $user->getId()->value, 'exception' => $exception::class]);
                throw $this->notOurs($name);
            }
            if ($created) {
                $this->recordCreation($contentRepositoryId, $name, $user);
                return $name->value;
            }
        }

        $refusal = $this->refusalReason($contentRepositoryId, $name, $user);
        if ($refusal !== null) {
            $this->logger->warning(sprintf('Refused to use workspace "%s" as the AI workspace of user "%s" (possible squatting): %s.', $name->value, $user->getId()->value, $refusal), ['workspace' => $name->value, 'userId' => $user->getId()->value]);
            throw $this->notOurs($name);
        }
        return $name->value;
    }

    private function notOurs(WorkspaceName $name): BridgeException
    {
        return new BridgeException(409, "Workspace '{$name->value}' exists but is not the AI workspace of this user. Ask an administrator to remove or rename the workspace '{$name->value}'.", [], 'Conflict');
    }

    /**
     * Why the existing workspace is not this user's AI workspace, null when it is.
     */
    private function refusalReason(ContentRepositoryId $contentRepositoryId, WorkspaceName $name, User $user): ?string
    {
        $record = $this->findRecord($contentRepositoryId, $name);
        if ($record === null) {
            return 'it was not created by Editor access';
        }
        if ($record->getUserId() !== $user->getId()->value) {
            return 'it was created by Editor access for another user';
        }

        $workspace = $this->contentRepositoryService->getContentRepository()->findWorkspaceByName($name);
        $metadata = $this->workspaceService->getWorkspaceMetadata($contentRepositoryId, $name);
        $assignments = $this->workspaceService->getWorkspaceRoleAssignments($contentRepositoryId, $name);
        $isOurs = $workspace !== null
            && $workspace->baseWorkspaceName?->equals(WorkspaceName::forLive()) === true
            && $metadata->classification === WorkspaceClassification::SHARED
            && $metadata->ownerUserId === null
            && count($assignments) === 1
            && $assignments->contains(WorkspaceRoleAssignment::createForUser($user->getId(), WorkspaceRole::MANAGER));
        return $isOurs ? null : 'its base, classification, owner or roles differ from an AI workspace';
    }

    /**
     * Right after creating the workspace (same request): a new record, or the one of an earlier, deleted workspace of
     * that name refreshed.
     */
    private function recordCreation(ContentRepositoryId $contentRepositoryId, WorkspaceName $name, User $user): void
    {
        $now = new \DateTimeImmutable();
        $record = $this->findRecord($contentRepositoryId, $name);
        if ($record === null) {
            $record = new AiWorkspaceRecord($contentRepositoryId->value, $name->value, $user->getId()->value, $now);
        } else {
            $record->refresh($user->getId()->value, $now);
        }
        // Flow entities use explicit change tracking: a changed entity must be persisted again to be flushed.
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    private function findRecord(ContentRepositoryId $contentRepositoryId, WorkspaceName $name): ?AiWorkspaceRecord
    {
        return $this->entityManager->getRepository(AiWorkspaceRecord::class)->findOneBy([
            'contentRepositoryId' => $contentRepositoryId->value,
            'workspaceName' => $name->value,
        ]);
    }
}
