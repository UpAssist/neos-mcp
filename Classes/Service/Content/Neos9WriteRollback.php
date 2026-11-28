<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\WriteRollback;

/**
 * Neos 9: what a failed Editor-access tool call has to discard.
 *
 * Temporary: does nothing yet. The Neos 9 content repository writes through commands (no unit of work to clear); the
 * real implementation follows with the write services.
 *
 * @Flow\Scope("singleton")
 */
class Neos9WriteRollback implements WriteRollback
{
    public function discardPendingChanges(): void
    {
    }
}
