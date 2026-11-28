<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\AiWorkspace;

use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceInterface;
use Neos\ContentRepository\Core\Feature\WorkspaceEventStreamName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\EventStore\EventStoreInterface;
use Neos\EventStore\Model\Event\EventType;
use Neos\EventStore\Model\Event\EventTypes;
use Neos\EventStore\Model\EventStream\EventStreamFilter;

/**
 * Finds the latest WorkspaceWasCreated event of a workspace in the content repository's event store (the workspace's
 * own stream "Workspace:<name>"): the identity of the current instance of a workspace of that name. Same API on
 * Neos 9.0–9.2 (neos/eventstore is identical there).
 */
final class WorkspaceCreationEventFinder implements ContentRepositoryServiceInterface
{
    public function __construct(
        private readonly EventStoreInterface $eventStore,
    ) {
    }

    public function latestCreation(WorkspaceName $workspaceName): ?WorkspaceCreationEvent
    {
        $stream = $this->eventStore->load(
            WorkspaceEventStreamName::fromWorkspaceName($workspaceName)->getEventStreamName(),
            EventStreamFilter::create(eventTypes: EventTypes::create(EventType::fromString('WorkspaceWasCreated')))
        )->backwards()->limit(1);
        foreach ($stream as $envelope) {
            return new WorkspaceCreationEvent($envelope->event->id->value, $envelope->sequenceNumber->value, $envelope->recordedAt);
        }
        return null;
    }
}
