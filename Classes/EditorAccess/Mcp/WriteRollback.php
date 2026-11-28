<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

/**
 * Throws away what a failed tool call changed but did not save yet, so that a failed call does not get half saved at
 * the end of the request. The implementation depends on the Neos line (bound in Objects.yaml): the services of Neos 8
 * write through the persistence unit of work and the node context, those of Neos 9 through events.
 */
interface WriteRollback
{
    public function discardPendingChanges(): void;
}
