<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\CatchUpHook;

use Neos\ContentRepository\Core\EventStore\EventInterface;
use Neos\ContentRepository\Core\Feature\WorkspaceModification\Event\WorkspaceWasRemoved;
use Neos\ContentRepository\Core\Projection\CatchUpHook\CatchUpHookInterface;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\Subscription\SubscriptionStatus;
use Neos\EventStore\Model\EventEnvelope;
use UpAssist\Neos\Mcp\Service\AiWorkspaceRecords;

/**
 * Cleanup only: when a workspace is removed, by any path (Workspaces module, Neos' WorkspaceService, a raw
 * DeleteWorkspace command), the provenance record of an AI workspace of that name (AiWorkspaceRecord) is removed too.
 *
 * Security does NOT rest on this hook: it may not run (an error, a content repository on another preset, events
 * pruned by cr:prune / site:pruneAll without a WorkspaceWasRemoved). AiWorkspaceService adopts a workspace only when
 * its record names the exact WorkspaceWasCreated event of the workspace that exists now (instance binding), so a
 * stale record never vouches for a workspace created again later.
 *
 * Runs synchronously during the content repository's catch-up after the command (Neos 9.0–9.2). Only records created
 * before the event are removed, so replaying old WorkspaceWasRemoved events does not drop the record of a workspace
 * created again later. Never throws: an error here would make the whole catch-up report failure (and stop
 * WorkspaceService::deleteWorkspace() before it removes the metadata); AiWorkspaceRecords runs the statement in a
 * savepoint (PostgreSQL aborts the surrounding transaction on a failed statement) and logs a failure instead.
 */
final class AiWorkspaceRecordCatchUpHook implements CatchUpHookInterface
{
    public function __construct(
        private readonly ContentRepositoryId $contentRepositoryId,
        private readonly AiWorkspaceRecords $records,
    ) {
    }

    public function onBeforeCatchUp(SubscriptionStatus $subscriptionStatus): void
    {
    }

    public function onBeforeEvent(EventInterface $eventInstance, EventEnvelope $eventEnvelope): void
    {
    }

    public function onAfterEvent(EventInterface $eventInstance, EventEnvelope $eventEnvelope): void
    {
        if ($eventInstance instanceof WorkspaceWasRemoved) {
            $this->records->removeAfterWorkspaceRemoval($this->contentRepositoryId, $eventInstance->workspaceName, $eventEnvelope->recordedAt);
        }
    }

    public function onAfterBatchCompleted(): void
    {
    }

    public function onAfterCatchUp(): void
    {
    }
}
