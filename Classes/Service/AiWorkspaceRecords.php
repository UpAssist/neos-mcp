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

    private const COLUMNS = ['persistence_object_identifier', 'contentrepositoryid', 'workspacename', 'userid', 'createdat', 'creationeventid', 'creationsequencenumber'];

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
     * The record of that workspace: the user it was created for and the creation event it is bound to (eventId ''
     * and sequenceNumber 0 for records from before the binding). Null when there is none.
     *
     * @return array{userId: string, creationEventId: string, creationSequenceNumber: int}|null
     */
    public function find(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT userid, creationeventid, creationsequencenumber FROM ' . self::TABLE . ' WHERE contentrepositoryid = ? AND workspacename = ?',
            [$contentRepositoryId->value, $workspaceName->value]
        );
        if ($row === false) {
            return null;
        }
        return ['userId' => (string)$row['userid'], 'creationEventId' => (string)$row['creationeventid'], 'creationSequenceNumber' => (int)$row['creationsequencenumber']];
    }

    public function remove(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): void
    {
        $this->connection()->executeStatement(
            'DELETE FROM ' . self::TABLE . ' WHERE contentrepositoryid = ? AND workspacename = ?',
            [$contentRepositoryId->value, $workspaceName->value]
        );
    }

    public function add(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, string $userId, \DateTimeImmutable $createdAt, string $creationEventId, int $creationSequenceNumber): void
    {
        $this->connection()->insert(self::TABLE, [
            'persistence_object_identifier' => Algorithms::generateUUID(),
            'contentrepositoryid' => $contentRepositoryId->value,
            'workspacename' => $workspaceName->value,
            'userid' => $userId,
            'createdat' => self::format($createdAt),
            'creationeventid' => $creationEventId,
            'creationsequencenumber' => $creationSequenceNumber,
        ]);
    }

    /**
     * For the catch-up hook (cleanup only): removes the record of a workspace that was removed at $removedAt, if it was
     * created before (a replayed, older removal leaves the record of a workspace created again later alone). Never
     * throws.
     */
    public function removeAfterWorkspaceRemoval(ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, \DateTimeImmutable $removedAt): void
    {
        // Runs inside the catch-up transaction of the content repository. On PostgreSQL a failing statement aborts
        // the whole transaction (and with it the projection update and the workspace deletion), so the statement
        // runs in a savepoint that is rolled back on failure.
        $connection = $this->connection();
        $savepoint = null;
        try {
            if ($connection->isTransactionActive()) {
                $savepoint = 'upassist_neos_mcp_aiworkspace';
                $connection->createSavepoint($savepoint);
            }
            $connection->executeStatement(
                'DELETE FROM ' . self::TABLE . ' WHERE contentrepositoryid = ? AND workspacename = ? AND createdat <= ?',
                [$contentRepositoryId->value, $workspaceName->value, self::format($removedAt)]
            );
            if ($savepoint !== null) {
                $connection->releaseSavepoint($savepoint);
            }
        } catch (\Throwable $exception) {
            if ($savepoint !== null) {
                try {
                    $connection->rollbackSavepoint($savepoint);
                } catch (\Throwable) {
                    // nothing more to do; the warning below is what matters
                }
            }
            $this->logger->warning(sprintf('Could not remove the AI workspace record of removed workspace "%s" (content repository "%s"): %s', $workspaceName->value, $contentRepositoryId->value, $exception->getMessage()), ['workspace' => $workspaceName->value, 'exception' => $exception::class]);
        }
    }

    /**
     * For `mcp:checkEditorAccess`: what is wrong with the records table (missing, columns missing, database not
     * reachable), null when it is usable. Never throws.
     */
    public function tableProblem(): ?string
    {
        try {
            $schemaManager = $this->connection()->createSchemaManager();
            if (!$schemaManager->tablesExist([self::TABLE])) {
                return sprintf('table %s is missing', self::TABLE);
            }
            $columns = array_map('strtolower', array_keys($schemaManager->listTableColumns(self::TABLE)));
            $missing = array_values(array_diff(self::COLUMNS, $columns));
            if ($missing !== []) {
                return sprintf('table %s lacks the columns %s', self::TABLE, implode(', ', $missing));
            }
        } catch (\Throwable $exception) {
            return sprintf('table %s cannot be read (%s)', self::TABLE, $exception::class);
        }
        return null;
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
