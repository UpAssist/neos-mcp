<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository;

use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain\AccessTokenRecord;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain\AuthCodeRecord;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain\RefreshTokenRecord;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\AccessTokenEntity;

/**
 * Writes go straight through the Doctrine entity manager (persist + flush): an issued or revoked token must be in the
 * database before the response leaves, also on requests Flow treats as "safe".
 *
 * @Flow\Scope("singleton")
 */
class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    /**
     * Do not write `lastUsedAt` more often than this (seconds).
     */
    private const TOUCH_INTERVAL = 60;

    /**
     * @Flow\Inject
     * @var EntityManagerInterface
     */
    protected $entityManager;

    /**
     * Connection start to hand on to the next access token that is persisted, per "account|client" (see rotateFrom()).
     *
     * @var array<string, \DateTimeImmutable>
     */
    private array $rotatedFrom = [];

    /**
     * @param ClientEntityInterface $clientEntity
     * @param \League\OAuth2\Server\Entities\ScopeEntityInterface[] $scopes
     * @param string|null $userIdentifier
     */
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessTokenEntity();
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        if ($userIdentifier !== null) {
            $token->setUserIdentifier((string)$userIdentifier);
        }
        return $token;
    }

    /**
     * Called by the refresh token grant: the access token that is issued next for the same account and client
     * continues the connection of the old one, so that "connected since" survives refreshes.
     */
    public function rotateFrom(string $oldAccessTokenId): void
    {
        $old = $this->findRecord($oldAccessTokenId);
        if ($old !== null && $old->getGrantedAt() !== null) {
            $this->rotatedFrom[$old->getAccountIdentifier() . '|' . $old->getClientId()] = $old->getGrantedAt();
        }
    }

    public function endRotation(): void
    {
        $this->rotatedFrom = [];
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $tokenId = (string)$accessTokenEntity->getIdentifier();
        if ($this->findRecord($tokenId) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $account = (string)$accessTokenEntity->getUserIdentifier();
        $clientId = (string)$accessTokenEntity->getClient()->getIdentifier();
        $rotationKey = $account . '|' . $clientId;
        $record = new AccessTokenRecord(
            $tokenId,
            $account,
            $clientId,
            array_map(static fn ($scope) => (string)$scope->getIdentifier(), $accessTokenEntity->getScopes()),
            $accessTokenEntity->getExpiryDateTime(),
            $this->rotatedFrom[$rotationKey] ?? null
        );
        unset($this->rotatedFrom[$rotationKey]);
        $this->entityManager->persist($record);
        $this->entityManager->flush();
    }

    /**
     * @param string $tokenId
     */
    public function revokeAccessToken($tokenId): void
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
     * Fail closed: an unknown token id counts as revoked.
     *
     * @param string $tokenId
     */
    public function isAccessTokenRevoked($tokenId): bool
    {
        $record = $this->findRecord((string)$tokenId);
        return $record === null || $record->isRevoked();
    }

    /**
     * Revokes every access token, refresh token and unused authorization code of the account (they are the same grant).
     *
     * @return int number of access tokens that were revoked
     */
    public function revokeAllForAccount(string $accountIdentifier): int
    {
        return $this->revokeMatching(['accountIdentifier' => $accountIdentifier]);
    }

    /**
     * Revokes the connection of one account with one client: its access tokens, their refresh tokens and unused
     * authorization codes. Other clients of the account, and other accounts, are untouched.
     *
     * @return int number of access tokens that were revoked
     */
    public function revokeForAccountAndClient(string $accountIdentifier, string $clientId): int
    {
        return $this->revokeMatching(['accountIdentifier' => $accountIdentifier, 'clientId' => $clientId]);
    }

    /**
     * @param array<string, string> $criteria
     */
    private function revokeMatching(array $criteria): int
    {
        $now = new \DateTimeImmutable();
        $revoked = 0;
        // Load and flip (no bulk UPDATE): keeps the unit of work consistent, and the number of tokens per account is small.
        foreach ([AccessTokenRecord::class, RefreshTokenRecord::class, AuthCodeRecord::class] as $recordClass) {
            $records = $this->entityManager->getRepository($recordClass)->findBy($criteria + ['revokedAt' => null]);
            foreach ($records as $record) {
                $record->revoke($now);
                // Explicit change tracking (Flow): persist the changed entity again.
                $this->entityManager->persist($record);
                if ($recordClass === AccessTokenRecord::class) {
                    $revoked++;
                }
            }
        }
        $this->entityManager->flush();
        return $revoked;
    }

    /**
     * Connections that can still be used: an access token that is not revoked and not expired, or one whose refresh
     * token is still valid (the client can get a new access token). Grouped by client id, newest first.
     *
     * @param string|null $accountIdentifier null = all accounts
     * @return array<string, list<AccessTokenRecord>>
     */
    public function findActiveGroupedByClient(?string $accountIdentifier): array
    {
        $now = new \DateTimeImmutable();
        $queryBuilder = $this->entityManager->createQueryBuilder();
        $queryBuilder->select('t')
            ->from(AccessTokenRecord::class, 't')
            ->where('t.revokedAt IS NULL')
            ->andWhere($queryBuilder->expr()->orX(
                't.expiresAt > :now',
                $queryBuilder->expr()->exists(
                    $this->entityManager->createQueryBuilder()
                        ->select('r.tokenId')
                        ->from(RefreshTokenRecord::class, 'r')
                        ->where('r.accessTokenId = t.tokenId')
                        ->andWhere('r.revokedAt IS NULL')
                        ->andWhere('r.expiresAt > :now')
                        ->getDQL()
                )
            ))
            ->setParameter('now', $now, 'datetime_immutable')
            ->orderBy('t.expiresAt', 'DESC');
        if ($accountIdentifier !== null) {
            $queryBuilder->andWhere('t.accountIdentifier = :account')->setParameter('account', $accountIdentifier);
        }
        $grouped = [];
        foreach ($queryBuilder->getQuery()->getResult() as $record) {
            $grouped[$record->getClientId()][] = $record;
        }
        return $grouped;
    }

    /**
     * Marks the token as used (at most once a minute, to keep requests free of writes).
     */
    public function touch(string $tokenId): void
    {
        $now = new \DateTimeImmutable();
        $this->entityManager->createQueryBuilder()
            ->update(AccessTokenRecord::class, 't')
            ->set('t.lastUsedAt', ':now')
            ->where('t.tokenId = :id')
            ->andWhere('t.lastUsedAt IS NULL OR t.lastUsedAt < :threshold')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('threshold', $now->modify('-' . self::TOUCH_INTERVAL . ' seconds'), 'datetime_immutable')
            ->setParameter('id', $tokenId)
            ->getQuery()->execute();
    }

    public function findRecord(string $tokenId): ?AccessTokenRecord
    {
        return $this->entityManager->getRepository(AccessTokenRecord::class)->findOneBy(['tokenId' => $tokenId]);
    }
}
