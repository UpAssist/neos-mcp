<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Domain\Model\User;

/**
 * The private AI workspace of a user (Editor access): all changes the AI makes for an editor go here, separate from
 * the editor's personal workspace.
 *
 * Neos 9: the name and the title are the same as on the Neos 8 line; creating the workspace (ensureNameFor) answers
 * 501 until the Neos 9 implementation lands.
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
     * The name of the user's AI workspace, which is created when it does not exist yet.
     *
     * @throws BridgeException 501 until the Neos 9 implementation lands
     */
    public function ensureNameFor(User $user): string
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
