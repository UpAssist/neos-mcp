<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Domain\Model\User;

/**
 * The private AI workspace of a user (Editor access): all changes the AI makes for an editor go here, separate from
 * the editor's personal workspace. Base `live`, owner the user, so no other editor can read it (Neos' own rules);
 * the editor reviews it by switching to it in the Neos UI.
 *
 * @Flow\Scope("singleton")
 */
class AiWorkspaceService
{
    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * Stable across renames: `mcp-` and 24 hex characters of the hash of the user's persistence identifier (also a
     * valid Neos 9 workspace name: at most 36 characters, [a-z0-9-]).
     */
    public function workspaceNameFor(User $user): string
    {
        return 'mcp-' . substr(hash('sha256', (string)$this->persistenceManager->getIdentifierByObject($user)), 0, 24);
    }

    /**
     * The user's AI workspace, created when it does not exist yet. Safe to call repeatedly. A workspace of that name that
     * is not ours (other owner or another base than live) is never adopted.
     *
     * @throws BridgeException 409 when the name is taken by a workspace that is not this user's AI workspace
     */
    public function ensureFor(User $user): Workspace
    {
        $name = $this->workspaceNameFor($user);
        $existing = $this->workspaceRepository->findByIdentifier($name);
        if ($existing instanceof Workspace) {
            if ($existing->getOwner() !== $user || $existing->getBaseWorkspace()?->getName() !== 'live') {
                throw new BridgeException(409, "Workspace '{$name}' exists but is not the AI workspace of this user.", [], 'Conflict');
            }
            return $existing;
        }

        $live = $this->workspaceRepository->findByIdentifier('live');
        if (!$live instanceof Workspace) {
            throw new BridgeException(409, "The 'live' workspace does not exist.", [], 'Conflict');
        }

        $fullName = trim((string)$user->getName()?->getFullName());
        if ($fullName === '') {
            $fullName = $name;
        }
        $workspace = new Workspace($name, $live);
        $workspace->setTitle("AI \u{2013} " . $fullName);
        $workspace->setDescription('AI-assisted changes for ' . $fullName . ', pending review');
        $workspace->setOwner($user);
        $this->workspaceRepository->add($workspace);
        // A full flush is fine here: the workspace (and its root node) must be in the database before anything else
        // (a node write, a switch in the Neos UI) refers to it, and this runs once per user.
        $this->persistenceManager->persistAll();

        return $workspace;
    }
}
