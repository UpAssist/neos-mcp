<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * Provenance of an AI workspace (Editor access, Neos 9): this package created the workspace `workspaceName` in
 * content repository `contentRepositoryId` for the Neos user `userId`. Written only by AiWorkspaceService::ensureNameFor()
 * right after it created the workspace, removed together with the workspace (AiWorkspaceRecordCatchUpHook). Read and
 * written with DBAL by AiWorkspaceRecords; this class maps the table. A workspace of that name without this record (for instance one an editor
 * created by hand with the same name, title and roles) is never adopted.
 *
 * @Flow\Entity
 * @ORM\Table(name="upassist_neos_mcp_aiworkspace", uniqueConstraints={
 *     @ORM\UniqueConstraint(name="upassist_neos_mcp_aiworkspace_workspace", columns={"contentrepositoryid", "workspacename"})
 * })
 */
class AiWorkspaceRecord
{
    /**
     * @var string
     * @ORM\Column(length=16)
     */
    protected string $contentRepositoryId;

    /**
     * @var string
     * @ORM\Column(length=36)
     */
    protected string $workspaceName;

    /**
     * Neos 9 UserId: the persistence identifier of the Neos user.
     *
     * @var string
     * @ORM\Column(length=40)
     */
    protected string $userId;

    /**
     * @var \DateTimeImmutable
     * @ORM\Column(type="datetime_immutable")
     */
    protected \DateTimeImmutable $createdAt;

    /**
     * Instance binding: the id of the WorkspaceWasCreated event of the workspace this record vouches for ('' for
     * records from before the binding, which never match).
     *
     * @var string
     * @ORM\Column(length=36)
     */
    protected string $creationEventId;

    /**
     * Instance binding: the sequence number of that event in the content repository's event store (0 = unbound).
     *
     * @var int
     * @ORM\Column(type="bigint")
     */
    protected int|string $creationSequenceNumber;

    public function __construct(string $contentRepositoryId, string $workspaceName, string $userId, \DateTimeImmutable $createdAt, string $creationEventId, int $creationSequenceNumber)
    {
        $this->contentRepositoryId = $contentRepositoryId;
        $this->workspaceName = $workspaceName;
        $this->userId = $userId;
        $this->createdAt = $createdAt;
        $this->creationEventId = $creationEventId;
        $this->creationSequenceNumber = $creationSequenceNumber;
    }

    public function getContentRepositoryId(): string
    {
        return $this->contentRepositoryId;
    }

    public function getWorkspaceName(): string
    {
        return $this->workspaceName;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreationEventId(): string
    {
        return $this->creationEventId;
    }

    public function getCreationSequenceNumber(): int
    {
        return (int)$this->creationSequenceNumber;
    }
}
