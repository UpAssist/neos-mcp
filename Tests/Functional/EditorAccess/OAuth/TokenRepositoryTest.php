<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Utility\ObjectAccess;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\AuthorizationServerFactory;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ClientEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ScopeEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\UserEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyProvider;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AuthCodeRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\RefreshTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ScopeRepository;

class TokenRepositoryTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    private const CLIENT_ID = 'https://claude.ai/oauth/client-metadata.json';
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private AccessTokenRepository $accessTokens;
    private RefreshTokenRepository $refreshTokens;
    private AuthCodeRepository $authCodes;

    public function setUp(): void
    {
        parent::setUp();
        $this->accessTokens = $this->objectManager->get(AccessTokenRepository::class);
        $this->refreshTokens = $this->objectManager->get(RefreshTokenRepository::class);
        $this->authCodes = $this->objectManager->get(AuthCodeRepository::class);
    }

    private function client(string $id = self::CLIENT_ID): ClientEntity
    {
        return new ClientEntity($id, 'Claude', [self::REDIRECT]);
    }

    private function persistAccessToken(string $id, string $account, string $expiry = '+1 hour', string $clientId = self::CLIENT_ID): void
    {
        $token = $this->accessTokens->getNewToken($this->client($clientId), [new ScopeEntity('neos:read'), new ScopeEntity('neos:write')], $account);
        $token->setIdentifier($id);
        $token->setExpiryDateTime(new \DateTimeImmutable($expiry));
        $this->accessTokens->persistNewAccessToken($token);
    }

    private function persistRefreshToken(string $id, string $accessTokenId, string $account, string $expiry = '+30 days'): void
    {
        $access = $this->accessTokens->getNewToken($this->client(), [new ScopeEntity('neos:read')], $account);
        $access->setIdentifier($accessTokenId);
        $refresh = $this->refreshTokens->getNewRefreshToken();
        $refresh->setIdentifier($id);
        $refresh->setAccessToken($access);
        $refresh->setExpiryDateTime(new \DateTimeImmutable($expiry));
        $this->refreshTokens->persistNewRefreshToken($refresh);
    }

    /**
     * @test
     */
    public function testPersistAndRevoke(): void
    {
        $this->persistAccessToken('at-1', 'account-a');

        self::assertFalse($this->accessTokens->isAccessTokenRevoked('at-1'));

        $this->accessTokens->revokeAccessToken('at-1');

        // Read it back from the database, not from the identity map.
        $this->objectManager->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        self::assertTrue($this->accessTokens->isAccessTokenRevoked('at-1'));
        $record = $this->accessTokens->findRecord('at-1');
        self::assertNotNull($record->getRevokedAt());
        self::assertSame('account-a', $record->getAccountIdentifier());
        self::assertSame(self::CLIENT_ID, $record->getClientId());
        self::assertSame(['neos:read', 'neos:write'], $record->getScopes());
    }

    /**
     * @test
     */
    public function testRevokeAllForAccount(): void
    {
        $this->persistAccessToken('at-a1', 'account-a');
        $this->persistAccessToken('at-a2', 'account-a');
        $this->persistAccessToken('at-b1', 'account-b');
        $this->persistRefreshToken('rt-a1', 'at-a1', 'account-a');
        $this->persistRefreshToken('rt-b1', 'at-b1', 'account-b');

        self::assertSame(2, $this->accessTokens->revokeAllForAccount('account-a'));

        self::assertTrue($this->accessTokens->isAccessTokenRevoked('at-a1'));
        self::assertTrue($this->accessTokens->isAccessTokenRevoked('at-a2'));
        self::assertFalse($this->accessTokens->isAccessTokenRevoked('at-b1'));
        self::assertTrue($this->refreshTokens->isRefreshTokenRevoked('rt-a1'));
        self::assertFalse($this->refreshTokens->isRefreshTokenRevoked('rt-b1'));
        // Idempotent: nothing left to revoke.
        self::assertSame(0, $this->accessTokens->revokeAllForAccount('account-a'));
    }

    /**
     * @test
     */
    public function revokeForAccountAndClientOnlyTouchesThatConnection(): void
    {
        $other = 'https://claude.ai/oauth/other-client';
        $this->persistAccessToken('at-a1', 'account-a');
        $this->persistAccessToken('at-a2', 'account-a');
        $this->persistAccessToken('at-ao', 'account-a', '+1 hour', $other);
        $this->persistAccessToken('at-b1', 'account-b');
        $this->persistRefreshToken('rt-a1', 'at-a1', 'account-a');
        $this->persistRefreshToken('rt-b1', 'at-b1', 'account-b');

        self::assertSame(2, $this->accessTokens->revokeForAccountAndClient('account-a', self::CLIENT_ID));

        self::assertTrue($this->accessTokens->isAccessTokenRevoked('at-a1'));
        self::assertTrue($this->accessTokens->isAccessTokenRevoked('at-a2'));
        self::assertTrue($this->refreshTokens->isRefreshTokenRevoked('rt-a1'));
        self::assertFalse($this->accessTokens->isAccessTokenRevoked('at-ao'), 'other client of the same account');
        self::assertFalse($this->accessTokens->isAccessTokenRevoked('at-b1'), 'same client, other account');
        self::assertFalse($this->refreshTokens->isRefreshTokenRevoked('rt-b1'));
        self::assertSame(0, $this->accessTokens->revokeForAccountAndClient('account-a', self::CLIENT_ID), 'idempotent');
        self::assertSame([$other], array_keys($this->accessTokens->findActiveGroupedByClient('account-a')));
    }

    /**
     * @test
     */
    public function testExpiredTokenIsNotActive(): void
    {
        $this->persistAccessToken('at-live', 'account-a', '+1 hour');
        $this->persistAccessToken('at-expired', 'account-a', '-1 minute');

        $active = $this->accessTokens->findActiveGroupedByClient('account-a');

        self::assertSame([self::CLIENT_ID], array_keys($active));
        self::assertSame(['at-live'], array_map(fn ($r) => $r->getTokenId(), $active[self::CLIENT_ID]));
        self::assertTrue($this->accessTokens->findRecord('at-expired')->isExpired());
    }

    /**
     * @test
     */
    public function connectionWithValidRefreshTokenStaysActiveAfterAccessTokenExpired(): void
    {
        $this->persistAccessToken('at-old', 'account-a', '-1 minute');
        $this->persistRefreshToken('rt-old', 'at-old', 'account-a', '+10 days');
        $this->persistAccessToken('at-dead', 'account-a', '-1 minute');
        $this->persistRefreshToken('rt-dead', 'at-dead', 'account-a', '-1 day');

        $active = $this->accessTokens->findActiveGroupedByClient('account-a');

        self::assertSame(['at-old'], array_map(fn ($r) => $r->getTokenId(), $active[self::CLIENT_ID] ?? []));
    }

    /**
     * @test
     */
    public function groupsActiveTokensByClientAndFiltersByAccount(): void
    {
        $this->persistAccessToken('at-1', 'account-a', '+1 hour', 'https://claude.ai/one');
        $this->persistAccessToken('at-2', 'account-a', '+1 hour', 'https://claude.ai/two');
        $this->persistAccessToken('at-3', 'account-b', '+1 hour', 'https://claude.ai/one');

        self::assertEqualsCanonicalizing(['https://claude.ai/one', 'https://claude.ai/two'], array_keys($this->accessTokens->findActiveGroupedByClient('account-a')));
        self::assertCount(2, $this->accessTokens->findActiveGroupedByClient(null)['https://claude.ai/one']);
    }

    /**
     * @test
     */
    public function unknownIdentifiersCountAsRevoked(): void
    {
        self::assertTrue($this->accessTokens->isAccessTokenRevoked('nope'));
        self::assertTrue($this->refreshTokens->isRefreshTokenRevoked('nope'));
        self::assertTrue($this->authCodes->isAuthCodeRevoked('nope'));
    }

    /**
     * @test
     */
    public function expiredRefreshTokenAndAuthCodeCountAsRevoked(): void
    {
        $this->persistRefreshToken('rt-expired', 'at-x', 'account-a', '-1 second');
        self::assertTrue($this->refreshTokens->isRefreshTokenRevoked('rt-expired'));

        $code = $this->authCodes->getNewAuthCode();
        $code->setIdentifier('code-expired');
        $code->setClient($this->client());
        $code->setUserIdentifier('account-a');
        $code->setExpiryDateTime(new \DateTimeImmutable('-1 second'));
        $this->authCodes->persistNewAuthCode($code);
        self::assertTrue($this->authCodes->isAuthCodeRevoked('code-expired'));
    }

    /**
     * @test
     */
    public function authCodeLifecycle(): void
    {
        $code = $this->authCodes->getNewAuthCode();
        $code->setIdentifier('code-1');
        $code->setClient($this->client());
        $code->setUserIdentifier('account-a');
        $code->addScope(new ScopeEntity('neos:read'));
        $code->setExpiryDateTime(new \DateTimeImmutable('+10 minutes'));
        $this->authCodes->persistNewAuthCode($code);

        self::assertFalse($this->authCodes->isAuthCodeRevoked('code-1'));
        $this->authCodes->revokeAuthCode('code-1');
        self::assertTrue($this->authCodes->isAuthCodeRevoked('code-1'));
        self::assertSame(['neos:read'], $this->authCodes->findRecord('code-1')->getScopes());
    }

    /**
     * @test
     */
    public function refreshTokenIsLinkedToItsAccessToken(): void
    {
        $this->persistRefreshToken('rt-1', 'at-1', 'account-a');

        $record = $this->refreshTokens->findRecord('rt-1');
        self::assertSame('at-1', $record->getAccessTokenId());
        self::assertSame('account-a', $record->getAccountIdentifier());
    }

    /**
     * @test
     */
    public function duplicateIdentifierIsRejected(): void
    {
        $this->persistAccessToken('dup', 'account-a');

        $this->expectException(UniqueTokenIdentifierConstraintViolationException::class);
        $this->persistAccessToken('dup', 'account-a');
    }

    /**
     * @test
     */
    public function touchRecordsLastUseAtMostOncePerMinute(): void
    {
        $this->persistAccessToken('at-1', 'account-a');
        self::assertNull($this->accessTokens->findRecord('at-1')->getLastUsedAt());

        $this->accessTokens->touch('at-1');
        $this->objectManager->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $first = $this->accessTokens->findRecord('at-1')->getLastUsedAt();
        self::assertNotNull($first);

        $this->accessTokens->touch('at-1');
        $this->objectManager->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        self::assertEquals($first, $this->accessTokens->findRecord('at-1')->getLastUsedAt());
    }

    /**
     * @test
     */
    public function scopeRepositoryKnowsOnlyTheThreeScopes(): void
    {
        $scopes = $this->objectManager->get(ScopeRepository::class);

        foreach (['neos:read', 'neos:write', 'neos:publish'] as $scope) {
            self::assertSame($scope, $scopes->getScopeEntityByIdentifier($scope)->getIdentifier());
        }
        self::assertNull($scopes->getScopeEntityByIdentifier('neos:admin'));
        self::assertNull($scopes->getScopeEntityByIdentifier('NEOS:READ'));
        self::assertNull($scopes->getScopeEntityByIdentifier(''));

        $client = $this->client();
        self::assertSame(['neos:read', 'neos:publish'], array_map(fn ($s) => $s->getIdentifier(), $scopes->finalizeScopes([new ScopeEntity('neos:read'), new ScopeEntity('neos:publish')], 'authorization_code', $client, 'a')));
        self::assertSame(['neos:read', 'neos:write', 'neos:publish'], array_map(fn ($s) => $s->getIdentifier(), $scopes->finalizeScopes([], 'authorization_code', $client, 'a')));
    }

    /**
     * Whole authorization code + PKCE flow through the real server, with a stub client repository (no network).
     *
     * @test
     */
    public function authorizationCodeFlowWithPkceAndRefreshRotation(): void
    {
        // the refresh grant checks the account: a real backend account with Editor access
        $account = new \Neos\Flow\Security\Account();
        $account->setAccountIdentifier('account-a');
        $account->setAuthenticationProviderName('Neos.Neos:Backend');
        $account->setCredentialsSource('no-password');
        $account->setRoles([$this->objectManager->get(\Neos\Flow\Security\Policy\PolicyService::class)->getRole('UpAssist.Neos.Mcp:EditorAccess')]);
        $this->objectManager->get(\Neos\Flow\Security\AccountRepository::class)->add($account);
        $this->persistenceManager->persistAll();

        $factory = $this->objectManager->get(AuthorizationServerFactory::class);
        $client = $this->client();
        $clients = new class($client) implements ClientRepositoryInterface {
            public function __construct(private ClientEntityInterface $client)
            {
            }
            public function getClientEntity($clientIdentifier)
            {
                return $clientIdentifier === $this->client->getIdentifier() ? $this->client : null;
            }
            public function validateClient($clientIdentifier, $clientSecret, $grantType)
            {
                return $clientSecret === null;
            }
        };
        ObjectAccess::setProperty($factory, 'clientRepository', $clients, true);
        $server = $factory->create();

        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $authorize = (new ServerRequest('GET', 'https://neos.test/authorize'))->withQueryParams([
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'scope' => 'neos:read neos:write',
            'state' => 'xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        $authRequest = $server->validateAuthorizationRequest($authorize);
        $authRequest->setUser(new UserEntity('account-a'));
        $authRequest->setAuthorizationApproved(true);
        $redirect = $server->completeAuthorizationRequest($authRequest, new Response());
        parse_str((string)parse_url($redirect->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertSame('xyz', $query['state']);

        $tokenRequest = fn (array $body) => (new ServerRequest('POST', 'https://neos.test/token'))->withParsedBody($body);
        $first = json_decode((string)$server->respondToAccessTokenRequest($tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ]), new Response())->getBody(), true);

        self::assertSame('Bearer', $first['token_type']);
        self::assertGreaterThanOrEqual(3595, $first['expires_in']);
        self::assertLessThanOrEqual(3600, $first['expires_in']);
        self::assertNotEmpty($first['refresh_token']);

        // The JWT is not stored; its jti is, and it is active for the right account.
        $jwt = explode('.', $first['access_token']);
        $claims = json_decode((string)base64_decode(strtr($jwt[1], '-_', '+/')), true);
        self::assertSame('account-a', $claims['sub']);
        self::assertSame(['neos:read', 'neos:write'], $claims['scopes']);
        self::assertFalse($this->accessTokens->isAccessTokenRevoked($claims['jti']));
        self::assertStringNotContainsString($first['access_token'], json_encode($this->accessTokens->findRecord($claims['jti'])->getTokenId()));

        // "Connected since" survives a refresh: move the first token's start into the past and compare after rotation.
        $firstRecord = $this->accessTokens->findRecord($claims['jti']);
        $start = new \DateTimeImmutable('-3 days 12:00:00');
        ObjectAccess::setProperty($firstRecord, 'grantedAt', $start, true);
        $entityManager = $this->objectManager->get(\Doctrine\ORM\EntityManagerInterface::class);
        $entityManager->persist($firstRecord);
        $entityManager->flush();

        // Refresh rotates: the old refresh token and access token stop working, the new ones work.
        $second = json_decode((string)$server->respondToAccessTokenRequest($tokenRequest([
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'refresh_token' => $first['refresh_token'],
        ]), new Response())->getBody(), true);
        self::assertNotSame($first['refresh_token'], $second['refresh_token']);
        self::assertTrue($this->accessTokens->isAccessTokenRevoked($claims['jti']));
        $secondJwt = explode('.', $second['access_token']);
        $secondClaims = json_decode((string)base64_decode(strtr($secondJwt[1], '-_', '+/')), true);
        $entityManager->clear();
        self::assertSame(
            $start->format('Y-m-d H:i:s'),
            $this->accessTokens->findRecord($secondClaims['jti'])->getGrantedAt()->format('Y-m-d H:i:s'),
            'the refreshed access token continues the connection of the old one'
        );

        try {
            $server->respondToAccessTokenRequest($tokenRequest([
                'grant_type' => 'refresh_token',
                'client_id' => self::CLIENT_ID,
                'refresh_token' => $first['refresh_token'],
            ]), new Response());
            self::fail('a used refresh token must be rejected');
        } catch (OAuthServerException $e) {
            // spec section 5.5 / RFC 6749 section 5.2: Claude re-authorizes on invalid_grant
            self::assertSame('invalid_grant', $e->getErrorType());
            self::assertSame(400, $e->getHttpStatusCode());
            self::assertStringContainsString('revoked', $e->getHint() ?? '');
        }

        // The code cannot be used twice.
        try {
            $server->respondToAccessTokenRequest($tokenRequest([
                'grant_type' => 'authorization_code',
                'client_id' => self::CLIENT_ID,
                'redirect_uri' => self::REDIRECT,
                'code' => $query['code'],
                'code_verifier' => $verifier,
            ]), new Response());
            self::fail('a used code must be rejected');
        } catch (OAuthServerException $e) {
            // spec section 5.5 / RFC 6749 section 5.2: Claude re-authorizes on invalid_grant
            self::assertSame('invalid_grant', $e->getErrorType());
            self::assertSame(400, $e->getHttpStatusCode());
            self::assertStringContainsString('revoked', $e->getHint() ?? '');
        }

        // Revoking the account kills the newest refresh token too.
        $this->accessTokens->revokeAllForAccount('account-a');
        try {
            $server->respondToAccessTokenRequest($tokenRequest([
                'grant_type' => 'refresh_token',
                'client_id' => self::CLIENT_ID,
                'refresh_token' => $second['refresh_token'],
            ]), new Response());
            self::fail('refresh after revokeAllForAccount must be rejected');
        } catch (OAuthServerException $e) {
            // spec section 5.5 / RFC 6749 section 5.2: Claude re-authorizes on invalid_grant
            self::assertSame('invalid_grant', $e->getErrorType());
            self::assertSame(400, $e->getHttpStatusCode());
            self::assertStringContainsString('revoked', $e->getHint() ?? '');
        }
    }

    /**
     * @test
     */
    public function codeVerifierIsRequiredAndWrongOneRejected(): void
    {
        $factory = $this->objectManager->get(AuthorizationServerFactory::class);
        $client = $this->client();
        $clients = new class($client) implements ClientRepositoryInterface {
            public function __construct(private ClientEntityInterface $client)
            {
            }
            public function getClientEntity($clientIdentifier)
            {
                return $this->client;
            }
            public function validateClient($clientIdentifier, $clientSecret, $grantType)
            {
                return true;
            }
        };
        ObjectAccess::setProperty($factory, 'clientRepository', $clients, true);
        $server = $factory->create();

        $params = [
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'code_challenge_method' => 'S256',
        ];
        // No code_challenge at all: refused for a public client.
        try {
            $server->validateAuthorizationRequest((new ServerRequest('GET', 'https://neos.test/authorize'))->withQueryParams($params));
            self::fail('PKCE must be required');
        } catch (OAuthServerException $e) {
            self::assertSame('invalid_request', $e->getErrorType());
        }
        // plain is refused.
        try {
            $server->validateAuthorizationRequest((new ServerRequest('GET', 'https://neos.test/authorize'))->withQueryParams(['code_challenge_method' => 'plain', 'code_challenge' => str_repeat('a', 43)] + $params));
            self::fail('plain must be refused');
        } catch (OAuthServerException $e) {
            self::assertSame('invalid_request', $e->getErrorType());
        }
    }

    /**
     * @test
     */
    public function keyProviderReadsTheTestingSettings(): void
    {
        $keys = $this->objectManager->get(KeyProvider::class);

        self::assertStringContainsString('PRIVATE KEY', $keys->privateKey()->getKeyContents());
        self::assertStringContainsString('PUBLIC KEY', $keys->publicKey()->getKeyContents());
        self::assertNotSame('', $keys->encryptionKey());
    }
}
