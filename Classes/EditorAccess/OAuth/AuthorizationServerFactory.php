<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Key;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AuthCodeRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ClientRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\RefreshTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ScopeRepository;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;

/**
 * Builds the league authorization server: authorization code (PKCE S256 required, code lives 10 minutes) and refresh
 * token with rotation (league revokes the used refresh token and issues a new one in the same response).
 *
 * The injections are not lazy: league type-checks its constructor arguments, and a lazy DependencyProxy is not a
 * repository.
 *
 * @Flow\Scope("singleton")
 */
class AuthorizationServerFactory
{
    public const AUTH_CODE_TTL = 'PT10M';

    /**
     * @Flow\Inject(lazy=false)
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    /**
     * @Flow\Inject(lazy=false)
     * @var KeyProvider
     */
    protected $keyProvider;

    /**
     * @Flow\Inject(lazy=false)
     * @var ClientRepository
     */
    protected $clientRepository;

    /**
     * @Flow\Inject(lazy=false)
     * @var AccessTokenRepository
     */
    protected $accessTokenRepository;

    /**
     * @Flow\Inject(lazy=false)
     * @var RefreshTokenRepository
     */
    protected $refreshTokenRepository;

    /**
     * @Flow\Inject(lazy=false)
     * @var AuthCodeRepository
     */
    protected $authCodeRepository;

    /**
     * @Flow\Inject(lazy=false)
     * @var ScopeRepository
     */
    protected $scopeRepository;

    /**
     * @Flow\Inject(lazy=false)
     * @var EditorAccessPermission
     */
    protected $editorAccessPermission;

    /**
     * @param ClientRepositoryInterface|null $clientRepository the client repository of this request, by default the
     *        CIMD-based ClientRepository (the authorize endpoint passes a ValidatedRedirectClientRepository)
     * @throws \UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured
     */
    public function create(?ClientRepositoryInterface $clientRepository = null): AuthorizationServer
    {
        $server = new AuthorizationServer(
            $clientRepository ?? $this->clientRepository,
            $this->accessTokenRepository,
            $this->scopeRepository,
            $this->keyProvider->privateKey(),
            $this->encryptionKey(),
            new ScopedBearerTokenResponse()
        );
        $server->revokeRefreshTokens(true);

        $accessTokenTtl = new \DateInterval('PT' . max(1, $this->configuration->accessTokenTtl()) . 'S');
        $refreshTokenTtl = new \DateInterval('PT' . max(1, $this->configuration->refreshTokenTtl()) . 'S');

        $authCodeGrant = new S256OnlyAuthCodeGrant($this->authCodeRepository, $this->refreshTokenRepository, new \DateInterval(self::AUTH_CODE_TTL));
        $authCodeGrant->setRefreshTokenTTL($refreshTokenTtl);
        $server->enableGrantType($authCodeGrant, $accessTokenTtl);

        $refreshTokenGrant = new RotatingRefreshTokenGrant($this->refreshTokenRepository);
        $refreshTokenGrant->setEditorAccessPermission($this->editorAccessPermission);
        $refreshTokenGrant->setRefreshTokenTTL($refreshTokenTtl);
        $server->enableGrantType($refreshTokenGrant, $accessTokenTtl);

        return $server;
    }

    /**
     * The key league encrypts codes and refresh tokens with. A Defuse key in its ASCII-safe form (what
     * `mcp:generateKeys` prints) becomes a Key, anything else stays a string (a password for Defuse).
     *
     * @throws \UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured
     */
    public function encryptionKey(): string|Key
    {
        $value = $this->keyProvider->encryptionKey();
        try {
            return Key::loadFromAsciiSafeString($value);
        } catch (CryptoException) {
            return $value;
        }
    }
}
