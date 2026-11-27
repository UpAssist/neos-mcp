<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security;

use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Flow\Security\Policy\PolicyService;
use Neos\Neos\Domain\Model\User;
use Neos\Party\Domain\Model\PersonName;
use Neos\Party\Domain\Repository\PartyRepository;
use Neos\Party\Domain\Service\PartyService;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ClientEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ScopeEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyProvider;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;

/**
 * Users "editor" (Neos.Neos:Editor + UpAssist.Neos.Mcp:EditorAccess) and "plain" (Neos.Neos:Editor only), plus helpers
 * that issue access tokens the way the authorization server does (league's AccessTokenEntity, stored record) or build
 * JWTs with arbitrary claims, algorithms and keys.
 */
abstract class EditorAccessTestCase extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    protected const CLIENT_ID = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    public function setUp(): void
    {
        parent::setUp();
        $this->createUser('editor', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->createUser('plain', ['Neos.Neos:Editor']);
    }

    /**
     * @param list<string> $roles
     */
    protected function createUser(string $username, array $roles): void
    {
        // Like UserService::createUser(), without hashing a password (bcrypt makes every test slow; nobody logs in here)
        $policyService = $this->objectManager->get(PolicyService::class);
        $account = new Account();
        $account->setAccountIdentifier($username);
        $account->setAuthenticationProviderName('Neos.Neos:Backend');
        $account->setCredentialsSource('no-password');
        $account->setRoles(array_map(static fn (string $role) => $policyService->getRole($role), $roles));
        $user = new User();
        $user->setName(new PersonName('', ucfirst($username), '', 'Tester'));
        $this->objectManager->get(PartyService::class)->assignAccountToParty($account, $user);
        $this->objectManager->get(PartyRepository::class)->add($user);
        $this->objectManager->get(AccountRepository::class)->add($account);
        $this->persistenceManager->persistAll();
    }

    protected function account(string $username): Account
    {
        $account = $this->objectManager->get(AccountRepository::class)->findByAccountIdentifierAndAuthenticationProviderName($username, 'Neos.Neos:Backend');
        self::assertNotNull($account, 'account ' . $username);
        return $account;
    }

    /**
     * Writes everything and forgets the identity map, so that the next lookup reads the account from the database.
     */
    protected function persistAndForget(): void
    {
        $this->persistenceManager->persistAll();
        $this->persistenceManager->clearState();
    }

    /**
     * An access token exactly as the authorization server issues it: league's JWT, and the record in the database.
     *
     * @param list<string> $scopes
     */
    protected function issueToken(string $account = 'editor', string $tokenId = 'at-1', string $expiry = '+1 hour', array $scopes = ['neos:read', 'neos:write'], string $clientId = self::CLIENT_ID): string
    {
        $repository = $this->objectManager->get(AccessTokenRepository::class);
        $token = $repository->getNewToken(new ClientEntity($clientId, 'Claude', ['https://claude.ai/api/mcp/auth_callback']), array_map(static fn ($s) => new ScopeEntity($s), $scopes), $account);
        $token->setIdentifier($tokenId);
        $token->setExpiryDateTime(new \DateTimeImmutable($expiry));
        $token->setPrivateKey($this->objectManager->get(KeyProvider::class)->privateKey());
        $repository->persistNewAccessToken($token);
        return (string)$token;
    }

    /**
     * Stores only the record (for JWTs built by hand with signedJwt()).
     */
    protected function storeRecord(string $account, string $tokenId, string $expiry = '+1 hour', string $clientId = self::CLIENT_ID): void
    {
        $repository = $this->objectManager->get(AccessTokenRepository::class);
        $token = $repository->getNewToken(new ClientEntity($clientId, 'Claude', []), [new ScopeEntity('neos:read')], $account);
        $token->setIdentifier($tokenId);
        $token->setExpiryDateTime(new \DateTimeImmutable($expiry));
        $repository->persistNewAccessToken($token);
    }

    /**
     * A JWT with league's claims (aud, jti, iat, nbf, exp, sub, scopes), overridable per claim (null = leave out).
     *
     * @param array<string, mixed> $override
     */
    protected function signedJwt(array $override = [], ?Signer $signer = null, ?string $keyContents = null): string
    {
        $now = new \DateTimeImmutable();
        $claims = array_merge([
            'aud' => self::CLIENT_ID,
            'jti' => 'at-1',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now->modify('+1 hour'),
            'sub' => 'editor',
            'scopes' => ['neos:read'],
        ], $override);
        $builder = new Builder(new JoseEncoder(), ChainedFormatter::default());
        foreach ($claims as $name => $value) {
            if ($value === null) {
                continue;
            }
            $builder = match ($name) {
                'aud' => $builder->permittedFor(...(array)$value),
                'jti' => $builder->identifiedBy($value),
                'iat' => $builder->issuedAt($value),
                'nbf' => $builder->canOnlyBeUsedAfter($value),
                'exp' => $builder->expiresAt($value),
                'sub' => $builder->relatedTo($value),
                'iss' => $builder->issuedBy($value),
                default => $builder->withClaim($name, $value),
            };
        }
        $signer ??= new Sha256();
        $keyContents ??= $this->objectManager->get(KeyProvider::class)->privateKey()->getKeyContents();
        return $builder->getToken($signer, InMemory::plainText($keyContents))->toString();
    }

    protected static function foreignPrivateKey(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        return $pem;
    }

    protected static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
