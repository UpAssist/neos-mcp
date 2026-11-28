<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * An issued access token (JWT id) of an AI client acting as a Neos user.
 *
 * Stores the token id (the `jti` / identifier), never the token itself.
 *
 * @Flow\Entity
 * @ORM\Table(name="upassist_neos_mcp_accesstoken", indexes={
 *     @ORM\Index(name="upassist_neos_mcp_accesstoken_account", columns={"accountidentifier"})
 * }, uniqueConstraints={
 *     @ORM\UniqueConstraint(name="upassist_neos_mcp_accesstoken_tokenid", columns={"tokenid"})
 * })
 */
class AccessTokenRecord
{
    /**
     * @var string
     * @ORM\Column(length=80)
     */
    protected string $tokenId;

    /**
     * Identifier of the Neos account (provider Neos.Neos:Backend).
     *
     * @var string
     * @ORM\Column(length=255)
     */
    protected string $accountIdentifier;

    /**
     * @var string
     * @ORM\Column(type="text")
     */
    protected string $clientId;

    /**
     * @var array<string>
     * @ORM\Column(type="json")
     */
    protected array $scopes = [];

    /**
     * @var \DateTimeImmutable
     * @ORM\Column(type="datetime_immutable")
     */
    protected \DateTimeImmutable $expiresAt;

    /**
     * @var \DateTimeImmutable|null
     * @ORM\Column(type="datetime_immutable", nullable=true)
     */
    protected ?\DateTimeImmutable $revokedAt = null;

    /**
     * @var \DateTimeImmutable|null
     * @ORM\Column(type="datetime_immutable", nullable=true)
     */
    protected ?\DateTimeImmutable $lastUsedAt = null;

    /**
     * When the connection (the first access token of this account and client, carried over on refresh) was
     * established. Null only for rows that were written before this column existed.
     *
     * @var \DateTimeImmutable|null
     * @ORM\Column(type="datetime_immutable", nullable=true)
     */
    protected ?\DateTimeImmutable $grantedAt = null;

    /**
     * @param list<string> $scopes
     * @param \DateTimeImmutable|null $grantedAt when the connection began; now for a new connection
     */
    public function __construct(string $tokenId, string $accountIdentifier, string $clientId, array $scopes, \DateTimeImmutable $expiresAt, ?\DateTimeImmutable $grantedAt = null)
    {
        $this->grantedAt = $grantedAt ?? new \DateTimeImmutable();
        $this->tokenId = $tokenId;
        $this->accountIdentifier = $accountIdentifier;
        $this->clientId = $clientId;
        $this->scopes = array_values($scopes);
        $this->expiresAt = $expiresAt;
    }

    public function getTokenId(): string
    {
        return $this->tokenId;
    }

    public function getAccountIdentifier(): string
    {
        return $this->accountIdentifier;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    /**
     * @return list<string>
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        return $this->expiresAt <= ($now ?? new \DateTimeImmutable());
    }

    public function revoke(?\DateTimeImmutable $at = null): void
    {
        $this->revokedAt ??= $at ?? new \DateTimeImmutable();
    }

    public function getGrantedAt(): ?\DateTimeImmutable
    {
        return $this->grantedAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }
}
