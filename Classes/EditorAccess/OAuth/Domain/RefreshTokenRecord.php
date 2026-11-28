<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * An issued refresh token, linked to the access token it was issued with.
 *
 * Stores the token id (the `jti` / identifier), never the token itself.
 *
 * @Flow\Entity
 * @ORM\Table(name="upassist_neos_mcp_refreshtoken", indexes={
 *     @ORM\Index(name="upassist_neos_mcp_refreshtoken_account", columns={"accountidentifier"}),
 *     @ORM\Index(name="upassist_neos_mcp_refreshtoken_accesstoken", columns={"accesstokenid"})
 * }, uniqueConstraints={
 *     @ORM\UniqueConstraint(name="upassist_neos_mcp_refreshtoken_tokenid", columns={"tokenid"})
 * })
 */
class RefreshTokenRecord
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
     * Token id of the access token this refresh token was issued with.
     *
     * @var string
     * @ORM\Column(length=80)
     */
    protected string $accessTokenId;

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
     * @param list<string> $scopes
     */
    public function __construct(string $tokenId, string $accountIdentifier, string $clientId, array $scopes, \DateTimeImmutable $expiresAt, string $accessTokenId)
    {
        $this->tokenId = $tokenId;
        $this->accountIdentifier = $accountIdentifier;
        $this->clientId = $clientId;
        $this->scopes = array_values($scopes);
        $this->expiresAt = $expiresAt;
        $this->accessTokenId = $accessTokenId;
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

    public function getAccessTokenId(): string
    {
        return $this->accessTokenId;
    }
}
