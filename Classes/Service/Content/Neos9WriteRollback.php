<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\WriteRollback;

/**
 * Neos 9: what a failed Editor-access tool call has to discard is Flow persistence only. Flow persists its unit of
 * work after the request, so a failed call clears it: entities a tool changed or added in memory (assets, tags, asset
 * collections) are not saved halfway.
 *
 * Content needs no rollback. The content repository commits every command at once (events, no unit of work), so a
 * command cannot be taken back. Instead the content services never let an operation fail after a command:
 * ContentWriteService checks all input of an operation (WriteValidator: node types and their constraints, property
 * values, reference targets, siblings and parents in the same site, dimensions, node names) and the privileges of the
 * nodes its later commands touch (EditorAccessGuard) before it sends the first command. An operation that is refused
 * sends no command; an operation of one command fails as a whole in the content repository. The shared tools call one
 * service operation each.
 *
 * @Flow\Scope("singleton")
 */
class Neos9WriteRollback implements WriteRollback
{
    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    public function discardPendingChanges(): void
    {
        $this->persistenceManager->clearState();
    }
}
