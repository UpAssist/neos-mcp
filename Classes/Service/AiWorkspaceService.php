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
 * the editor reviews it in the Workspaces module (Management → Workspaces → "AI – <name>" → Review). In Neos 8 the
 * editor should not select it as their own target workspace: their own publishes would then go into it.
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
     * `AI – <full name>` (the workspace name when the user has no name): the title the Workspaces module lists.
     */
    public function workspaceTitleFor(User $user): string
    {
        $fullName = trim((string)$user->getName()?->getFullName());
        return "AI \u{2013} " . ($fullName !== '' ? $fullName : $this->workspaceNameFor($user));
    }

    /**
     * The name of the user's AI workspace, which is created when it does not exist yet. The only method Editor access
     * uses to get at the workspace: it never touches a Workspace object, which differs between Neos 8 and Neos 9.
     *
     * @throws BridgeException 409 when the name is taken by a workspace that is not this user's AI workspace
     */
    public function ensureNameFor(User $user): string
    {
        return $this->ensureFor($user)->getName();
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
        $workspace->setTitle($this->workspaceTitleFor($user));
        $workspace->setDescription('AI-assisted changes for ' . $fullName . ', pending review');
        $workspace->setOwner($user);
        $this->workspaceRepository->add($workspace);
        // A full flush is fine here: the workspace (and its root node) must be in the database before anything else
        // (a node write, a switch in the Neos UI) refers to it, and this runs once per user.
        $this->persistenceManager->persistAll();

        return $workspace;
    }
}
