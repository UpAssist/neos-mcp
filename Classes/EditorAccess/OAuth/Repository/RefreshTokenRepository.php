<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository;

use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain\RefreshTokenRecord;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\RefreshTokenEntity;

/**
 * @Flow\Scope("singleton")
 */
class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    /**
     * @Flow\Inject
     * @var EntityManagerInterface
     */
    protected $entityManager;

    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $tokenId = (string)$refreshTokenEntity->getIdentifier();
        if ($this->findRecord($tokenId) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $accessToken = $refreshTokenEntity->getAccessToken();
        $record = new RefreshTokenRecord(
            $tokenId,
            (string)$accessToken->getUserIdentifier(),
            (string)$accessToken->getClient()->getIdentifier(),
            array_map(static fn ($scope) => (string)$scope->getIdentifier(), $accessToken->getScopes()),
            $refreshTokenEntity->getExpiryDateTime(),
            (string)$accessToken->getIdentifier()
        );
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    /**
     * @param string $tokenId
     */
    public function revokeRefreshToken($tokenId): void
    {
        $record = $this->findRecord((string)$tokenId);
        if ($record !== null && !$record->isRevoked()) {
            $record->revoke();
            // Flow entities use explicit change tracking: a changed entity must be persisted again to be flushed.
            $this->entityManager->persist($record);
            $this->entityManager->flush();
        }
    }

    /**
     * Fail closed: an unknown token id counts as revoked. An expired one does too.
     *
     * @param string $tokenId
     */
    public function isRefreshTokenRevoked($tokenId): bool
    {
        $record = $this->findRecord((string)$tokenId);
        return $record === null || $record->isRevoked() || $record->isExpired();
    }

    public function findRecord(string $tokenId): ?RefreshTokenRecord
    {
        return $this->entityManager->getRepository(RefreshTokenRecord::class)->findOneBy(['tokenId' => $tokenId]);
    }
}
