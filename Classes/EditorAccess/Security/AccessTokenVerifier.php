<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Lcobucci\JWT\Validation\Validator;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Psr\Clock\ClockInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\AccessTokenSignature;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;

/**
 * Checks the Bearer access token of an MCP request (Editor access) and finds the editor's own Neos account.
 *
 * In this order, each failure ending in InvalidAccessToken:
 * 1. RS256 signature with our public key (no other algorithm, no other key)                         → invalid
 * 2. `jti`, `sub` and `aud` present; `exp` not passed (leeway {@see LEEWAY_SECONDS})               → invalid / expired
 *    `iat` and `nbf` present and not in the future (same leeway); `iss`, if present, is our issuer   → invalid
 * 3. The stored record for `jti`: unknown or revoked (fail closed)                                    → revoked
 *    its account and client equal `sub` and `aud` (the JWT is bound to what we stored)               → invalid
 *    the stored expiry has not passed                                                                → expired
 * 4. An active (not expired) account of provider Neos.Neos:Backend with identifier `sub`             → no access
 * 5. That account, by its persisted roles, still has Editor access                                   → no access
 * Only then is the token marked as used (touch()).
 *
 * About `aud`: league/oauth2-server 8.5 puts the client id in `aud` (permittedFor(client id)) and sets no `iss` and no
 * resource indicator. So `aud` is checked against the client the token was stored for, not against the resource URL.
 * The binding to this Neos installation comes from the signature: only this installation holds the private key, and
 * only tokens stored in its own database are accepted.
 *
 * @Flow\Scope("singleton")
 */
class AccessTokenVerifier
{
    public const LEEWAY_SECONDS = 30;
    public const ACCOUNT_PROVIDER = 'Neos.Neos:Backend';

    /**
     * @Flow\Inject
     * @var AccessTokenSignature
     */
    protected $accessTokenSignature;

    /**
     * @Flow\Inject
     * @var AccessTokenRepository
     */
    protected $accessTokenRepository;

    /**
     * @Flow\Inject
     * @var AccountRepository
     */
    protected $accountRepository;

    /**
     * @Flow\Inject
     * @var EditorAccessPermission
     */
    protected $editorAccessPermission;

    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    /**
     * @throws InvalidAccessToken
     * @throws \UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured when the public key is missing or unusable
     */
    public function verify(string $jwt): VerifiedAccessToken
    {
        $token = $this->accessTokenSignature->parse($jwt) ?? throw InvalidAccessToken::invalid();
        [$tokenId, $accountIdentifier] = $this->checkClaims($token);

        $record = $this->accessTokenRepository->findRecord($tokenId);
        if ($record === null || $record->isRevoked()) {
            throw InvalidAccessToken::revoked();
        }
        if ($record->getAccountIdentifier() !== $accountIdentifier || !$token->isPermittedFor($record->getClientId())) {
            throw InvalidAccessToken::invalid();
        }
        if ($record->isExpired()) {
            throw InvalidAccessToken::expired();
        }

        $account = $this->accountRepository->findActiveByAccountIdentifierAndAuthenticationProviderName($accountIdentifier, self::ACCOUNT_PROVIDER);
        if (!$account instanceof Account || !$this->editorAccessPermission->isGrantedTo($account)) {
            throw InvalidAccessToken::noAccess();
        }

        $this->accessTokenRepository->touch($tokenId);
        return new VerifiedAccessToken($tokenId, $account, $record->getClientId(), array_values($record->getScopes()));
    }

    /**
     * @return array{0: string, 1: string} token id and account identifier
     * @throws InvalidAccessToken
     */
    private function checkClaims(UnencryptedToken $token): array
    {
        $claims = $token->claims();
        $tokenId = $claims->get(RegisteredClaims::ID);
        $accountIdentifier = $claims->get(RegisteredClaims::SUBJECT);
        if (!is_string($tokenId) || $tokenId === '' || !is_string($accountIdentifier) || $accountIdentifier === ''
            || $claims->get(RegisteredClaims::AUDIENCE, []) === []
        ) {
            throw InvalidAccessToken::invalid();
        }

        $leeway = new \DateInterval('PT' . self::LEEWAY_SECONDS . 'S');
        if (!$claims->has(RegisteredClaims::EXPIRATION_TIME)) {
            throw InvalidAccessToken::invalid();
        }
        if ($token->isExpired((new \DateTimeImmutable())->sub($leeway))) {
            throw InvalidAccessToken::expired();
        }
        $clock = new class () implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        };
        // exp again (already checked), iat and nbf: required and not in the future
        if (!(new Validator())->validate($token, new StrictValidAt($clock, $leeway))) {
            throw InvalidAccessToken::invalid();
        }

        if ($claims->has(RegisteredClaims::ISSUER) && !$token->hasBeenIssuedBy($this->configuration->issuer())) {
            throw InvalidAccessToken::invalid();
        }
        return [$tokenId, $accountIdentifier];
    }
}
