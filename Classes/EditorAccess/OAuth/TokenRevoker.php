<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\CryptTrait;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\RefreshTokenRepository;

/**
 * Token revocation (RFC 7009). An access token and its refresh token belong to one grant: revoking either revokes
 * both. Access tokens are recognised by our signature (a JWT with someone else's signature revokes nothing), refresh
 * tokens by decrypting them with our encryption key; the records are then looked up by their stored ids.
 *
 * Clients are public, so holding the token is what entitles a client to revoke it. A client_id that is given must
 * match the client the token was issued to, otherwise nothing is revoked.
 *
 * @Flow\Scope("singleton")
 */
class TokenRevoker
{
    use CryptTrait;

    /**
     * @Flow\Inject(lazy=false)
     * @var KeyProvider
     */
    protected $keyProvider;

    /**
     * @Flow\Inject(lazy=false)
     * @var AuthorizationServerFactory
     */
    protected $authorizationServerFactory;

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
     * @param string|null $tokenTypeHint only decides which kind is tried first; an unknown hint is ignored
     * @return bool whether a token of ours was found and revoked (the endpoint answers 200 either way)
     */
    public function revoke(string $token, ?string $tokenTypeHint = null, ?string $clientId = null): bool
    {
        if ($token === '') {
            return false;
        }
        if ($tokenTypeHint === 'refresh_token') {
            return $this->revokeRefreshToken($token, $clientId) || $this->revokeAccessToken($token, $clientId);
        }
        return $this->revokeAccessToken($token, $clientId) || $this->revokeRefreshToken($token, $clientId);
    }

    private function revokeAccessToken(string $token, ?string $clientId): bool
    {
        $tokenId = $this->verifiedAccessTokenId($token);
        $record = $tokenId !== null ? $this->accessTokenRepository->findRecord($tokenId) : null;
        if ($record === null || ($clientId !== null && $clientId !== $record->getClientId())) {
            return false;
        }
        $this->accessTokenRepository->revokeAccessToken($record->getTokenId());
        $this->refreshTokenRepository->revokeForAccessToken($record->getTokenId());
        return true;
    }

    private function revokeRefreshToken(string $token, ?string $clientId): bool
    {
        $tokenId = $this->decryptedRefreshTokenId($token);
        $record = $tokenId !== null ? $this->refreshTokenRepository->findRecord($tokenId) : null;
        if ($record === null || ($clientId !== null && $clientId !== $record->getClientId())) {
            return false;
        }
        $this->refreshTokenRepository->revokeRefreshToken($record->getTokenId());
        $this->accessTokenRepository->revokeAccessToken($record->getAccessTokenId());
        $this->refreshTokenRepository->revokeForAccessToken($record->getAccessTokenId());
        return true;
    }

    /**
     * The jti of a JWT signed with our private key. Expiry does not matter: an expired token may be revoked too.
     */
    private function verifiedAccessTokenId(string $token): ?string
    {
        if (substr_count($token, '.') !== 2) {
            return null;
        }
        try {
            $jwt = (new Parser(new JoseEncoder()))->parse($token);
            $publicKey = $this->keyProvider->publicKey();
            $signedWith = new SignedWith(new Sha256(), InMemory::plainText($publicKey->getKeyContents(), $publicKey->getPassPhrase() ?? ''));
            if (!$jwt instanceof UnencryptedToken || !(new Validator())->validate($jwt, $signedWith)) {
                return null;
            }
        } catch (\Lcobucci\JWT\Exception | \InvalidArgumentException) {
            return null;
        }
        $jti = $jwt->claims()->get('jti');
        return is_string($jti) && $jti !== '' ? $jti : null;
    }

    /**
     * The refresh token id inside a refresh token that we encrypted (league's format).
     */
    private function decryptedRefreshTokenId(string $token): ?string
    {
        $this->setEncryptionKey($this->authorizationServerFactory->encryptionKey());
        try {
            $payload = json_decode($this->decrypt($token), true, 16, JSON_THROW_ON_ERROR);
        } catch (\LogicException | \JsonException) {
            return null;
        }
        $tokenId = is_array($payload) ? ($payload['refresh_token_id'] ?? null) : null;
        return is_string($tokenId) && $tokenId !== '' ? $tokenId : null;
    }
}
