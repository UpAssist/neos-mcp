<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Utility\Algorithms;
use Psr\Log\LoggerInterface;

/**
 * The provenance records of AI workspaces (table upassist_neos_mcp_aiworkspace, mapped by
 * UpAssist\Neos\Mcp\Domain\Model\AiWorkspaceRecord). Plain DBAL instead of the ORM: a failing write must not close
 * the entity manager of the request, and the catch-up hook deletes rows outside of any unit of work.
 *
 * @Flow\Scope("singleton")
 */
class AiWorkspaceRecords
{
    private const TABLE = 'upassist_neos_mcp_aiworkspace';

    /**
     * @Flow\Inject
     * @var EntityManagerInterface
     */
    protected $entityManager;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger", lazy=false)
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * The user id the workspace was created for by Editor access, null when there is no record.
     */
    public function findUserId(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): ?string
    {
        $userId = $this->connection()->fetchOne(
            'SELECT userid FROM ' . self::TABLE . ' WHERE contentrepositoryid = ? AND workspacename = ?',
            [$contentRepositoryId->value, $workspaceName->value]
        );
        return is_string($userId) ? $userId : null;
    }

    public function remove(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): void
    {
        $this->connection()->executeStatement(
            'DELETE FROM ' . self::TABLE . ' WHERE contentrepositoryid = ? AND workspacename = ?',
            [$contentRepositoryId->value, $workspaceName->value]
        );
    }

    public function add(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, string $userId, \DateTimeImmutable $createdAt): void
    {
        $this->connection()->insert(self::TABLE, [
            'persistence_object_identifier' => Algorithms::generateUUID(),
            'contentrepositoryid' => $contentRepositoryId->value,
            'workspacename' => $workspaceName->value,
            'userid' => $userId,
            'createdat' => self::format($createdAt),
        ]);
    }

    /**
     * For the catch-up hook: removes the record of a workspace that was removed at $removedAt, if it was created before
     * (a replayed, older removal leaves the record of a workspace created again later alone). Never throws.
     */
    public function removeAfterWorkspaceRemoval(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, \DateTimeImmutable $removedAt): void
    {
        try {
            $this->connection()->executeStatement(
                'DELETE FROM ' . self::TABLE . ' WHERE contentrepositoryid = ? AND workspacename = ? AND createdat <= ?',
                [$contentRepositoryId->value, $workspaceName->value, self::format($removedAt)]
            );
        } catch (\Throwable $exception) {
            $this->logger->warning(sprintf('Could not remove the AI workspace record of removed workspace "%s" (content repository "%s"): %s', $workspaceName->value, $contentRepositoryId->value, $exception->getMessage()), ['workspace' => $workspaceName->value, 'exception' => $exception::class]);
        }
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * As Doctrine's datetime_immutable stores it: without time zone, in PHP's default time zone.
     */
    private static function format(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    }
}
