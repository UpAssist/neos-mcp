<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\AiWorkspace;

use Neos\Flow\Annotations as Flow;

/**
 * The WorkspaceWasCreated event of one instance of a workspace.
 *
 * @Flow\Proxy(false)
 */
final class WorkspaceCreationEvent
{
    public function __construct(
        public readonly string $eventId,
        public readonly int $sequenceNumber,
        public readonly \DateTimeImmutable $recordedAt,
    ) {
    }

    public function matches(string $eventId, int $sequenceNumber): bool
    {
        return $eventId !== '' && $sequenceNumber > 0 && $this->eventId === $eventId && $this->sequenceNumber === $sequenceNumber;
    }
}
