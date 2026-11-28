<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Neos\Domain\Service\WorkspaceService;
use UpAssist\Neos\Mcp\Service\AiWorkspace\WorkspaceCreationEvent;
use UpAssist\Neos\Mcp\Service\AiWorkspace\WorkspaceCreationEventFinder;
use UpAssist\Neos\Mcp\Service\AiWorkspace\WorkspaceCreationEventFinderFactory;
use Psr\Log\LoggerInterface;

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
     * @var AiWorkspaceRecords
     */
    protected $records;

    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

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
     * to call repeatedly. The workspace lives in the content repository of the default site, whatever site is
     * selected: the tools ask for it before they select the site of the call, so the site an earlier call left
     * selected (singleton state) must not decide. With sites in several content repositories, Editor access works
     * only on the sites of the default site's content repository (known limit).
     *
     * An existing workspace of that name is used only when both hold:
     * - provenance with instance binding: a record (AiWorkspaceRecords) says this package created it for this user,
     *   and names the WorkspaceWasCreated event (id and sequence number) this request produced. On adoption the
     *   latest WorkspaceWasCreated event of the workspace must be exactly that one. So a workspace an editor set up by
     *   hand with the same name, title and roles (possible on Neos 9.2, also right after the AI workspace was
     *   deleted, also when a stale record survived because the catch-up hook failed, ran on another preset or events
     *   were pruned) is never adopted. Unreadable events fail closed (409), an unusable records table (database
     *   error) with a 503. The record is also removed together with the workspace (AiWorkspaceRecordCatchUpHook) and
     *   a stale one is dropped before creating: cleanup;
     * - shape: base live, shared, no owner, and exactly one role assignment: MANAGER for this user.
     * Otherwise it is never adopted or changed: 409, and a warning in the system log (possible squatting). That
     * includes roles added later, by the owner (who is MANAGER) or by an administrator: remove them, or delete the
     * workspace (it is then created again on the next call).
     *
     * @throws BridgeException 409 when the name is taken by a workspace that is not this user's AI workspace, 503 when
     *         the records table cannot be read or written (run the database migrations)
     */
    public function ensureNameFor(User $user): string
    {
        $name = WorkspaceName::fromString($this->workspaceNameFor($user));
        $contentRepositoryId = $this->contentRepositoryService->getDefaultSiteContentRepositoryId();
        $contentRepository = $this->contentRepositoryRegistry->get($contentRepositoryId);

        $raceLost = false;
        if ($contentRepository->findWorkspaceByName($name) === null) {
            // A record only ever vouches for a workspace created in this request: drop one left from an earlier
            // workspace of that name (normally the catch-up hook already removed it together with that workspace).
            try {
                $this->records->remove($contentRepositoryId, $name);
            } catch (\Doctrine\DBAL\Exception $exception) {
                throw $this->recordsUnavailable($name, $user, $exception);
            }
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
                $raceLost = true;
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
                try {
                    // Instance binding: the WorkspaceWasCreated event this request just produced.
                    $creation = $this->latestCreation($contentRepositoryId, $name);
                    if ($creation === null) {
                        throw new \RuntimeException('No WorkspaceWasCreated event found right after creating the workspace', 1795000601);
                    }
                    $this->records->add($contentRepositoryId, $name, $user->getId()->value, new \DateTimeImmutable(), $creation->eventId, $creation->sequenceNumber);
                } catch (\Doctrine\DBAL\Exception $exception) {
                    // the records table is not usable (for instance a migration has not run): say that, not a 409
                    throw $this->recordsUnavailable($name, $user, $exception, true);
                } catch (\Throwable $exception) {
                    $this->logger->warning(sprintf('AI workspace "%s" for user "%s" was created but its record could not be stored; ask an administrator to delete "%s".', $name->value, $user->getId()->value, $name->value), ['workspace' => $name->value, 'userId' => $user->getId()->value, 'exception' => $exception::class]);
                    throw new BridgeException(409, "Workspace '{$name->value}' was created, but its record could not be stored. Ask an administrator to delete the workspace '{$name->value}'.", [], 'Conflict');
                }
                return $name->value;
            }
        }

        $refusal = $this->refusalReason($contentRepositoryId, $name, $user);
        if ($refusal !== null && $raceLost) {
            // the request that created it writes its record right after creating: look once more
            usleep(200000);
            $refusal = $this->refusalReason($contentRepositoryId, $name, $user);
        }
        if ($refusal !== null) {
            $this->logger->warning(sprintf('Refused to use workspace "%s" as the AI workspace of user "%s" (possible squatting): %s.', $name->value, $user->getId()->value, $refusal), ['workspace' => $name->value, 'userId' => $user->getId()->value]);
            throw $this->notOurs($name);
        }
        return $name->value;
    }

    /**
     * The records table cannot be read or written (for instance the migration has not run): nothing is adopted. When
     * the workspace was just created ($created), it has no record and is never adopted later either: the
     * administrator deletes it after migrating (the log and the message say so).
     */
    private function recordsUnavailable(WorkspaceName $name, User $user, \Throwable $exception, bool $created = false): BridgeException
    {
        $this->logger->warning(sprintf('AI workspace "%s" for user "%s": the AI workspace records (table upassist_neos_mcp_aiworkspace) are not available; run the database migrations%s.', $name->value, $user->getId()->value, $created ? sprintf(' and then delete the workspace "%s"', $name->value) : ''), ['workspace' => $name->value, 'userId' => $user->getId()->value, 'exception' => $exception::class]);
        return new BridgeException(503, $created
            ? "The AI workspace cannot be set up right now. Ask an administrator to run the database migrations and then delete the workspace '{$name->value}'."
            : 'The AI workspace cannot be set up right now. Ask an administrator to run the database migrations.', [], 'Service Unavailable');
    }

    private function latestCreation(ContentRepositoryId $contentRepositoryId, WorkspaceName $name): ?WorkspaceCreationEvent
    {
        /** @var WorkspaceCreationEventFinder $finder */
        $finder = $this->contentRepositoryRegistry->buildService($contentRepositoryId, new WorkspaceCreationEventFinderFactory());
        return $finder->latestCreation($name);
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
        try {
            $record = $this->records->find($contentRepositoryId, $name);
        } catch (\Doctrine\DBAL\Exception $exception) {
            // fail closed (for instance the binding columns are missing: migration not run), with the 503 that says so
            throw $this->recordsUnavailable($name, $user, $exception);
        }
        if ($record === null) {
            return 'it was not created by Editor access';
        }
        if ($record['userId'] !== $user->getId()->value) {
            return 'it was created by Editor access for another user';
        }
        // Instance binding, the primary check: the record must name the creation event of the workspace that exists
        // now. A workspace created again later (also when the catch-up hook did not remove the record), a pruned event
        // stream or a record from before the binding never matches.
        try {
            $creation = $this->latestCreation($contentRepositoryId, $name);
        } catch (\Throwable $exception) {
            return 'its creation event cannot be read (' . $exception::class . ')';
        }
        if ($creation === null || !$creation->matches($record['creationEventId'], $record['creationSequenceNumber'])) {
            return 'it is not the workspace instance Editor access created (re-created, pruned or unbound record)';
        }

        $workspace = $this->contentRepositoryRegistry->get($contentRepositoryId)->findWorkspaceByName($name);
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
}
