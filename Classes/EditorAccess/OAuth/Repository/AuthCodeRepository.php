<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository;

use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain\AuthCodeRecord;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\AuthCodeEntity;

/**
 * @Flow\Scope("singleton")
 */
class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    /**
     * @Flow\Inject
     * @var EntityManagerInterface
     */
    protected $entityManager;

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $codeId = (string)$authCodeEntity->getIdentifier();
        if ($this->findRecord($codeId) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $record = new AuthCodeRecord(
            $codeId,
            (string)$authCodeEntity->getUserIdentifier(),
            (string)$authCodeEntity->getClient()->getIdentifier(),
            array_map(static fn ($scope) => (string)$scope->getIdentifier(), $authCodeEntity->getScopes()),
            $authCodeEntity->getExpiryDateTime()
        );
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    /**
     * @param string $codeId
     */
    public function revokeAuthCode($codeId): void
    {
        $record = $this->findRecord((string)$codeId);
        if ($record !== null && !$record->isRevoked()) {
            $record->revoke();
            // Flow entities use explicit change tracking: a changed entity must be persisted again to be flushed.
            $this->entityManager->persist($record);
            $this->entityManager->flush();
        }
    }

    /**
     * Fail closed: an unknown code counts as revoked. An expired one does too.
     *
     * @param string $codeId
     */
    public function isAuthCodeRevoked($codeId): bool
    {
        $record = $this->findRecord((string)$codeId);
        return $record === null || $record->isRevoked() || $record->isExpired();
    }

    public function findRecord(string $codeId): ?AuthCodeRecord
    {
        return $this->entityManager->getRepository(AuthCodeRecord::class)->findOneBy(['tokenId' => $codeId]);
    }
}
