<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\WriteRollback;

/**
 * Neos 8: Flow persists the unit of work after the request, so a failed call clears it, and the node contexts (their
 * node cache) are reset so that nothing changed there is read again.
 *
 * @Flow\Scope("singleton")
 */
class Neos8WriteRollback implements WriteRollback
{
    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

    public function discardPendingChanges(): void
    {
        $this->persistenceManager->clearState();
        $this->contextFactory->reset();
    }
}
