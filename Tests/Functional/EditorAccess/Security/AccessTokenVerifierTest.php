<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security;

use Lcobucci\JWT\Signer\Hmac\Sha256 as HmacSha256;
use Lcobucci\JWT\Signer\Rsa\Sha512;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\Policy\PolicyService;
use Neos\Flow\Security\AccountRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyProvider;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\Security\AccessTokenVerifier;
use UpAssist\Neos\Mcp\EditorAccess\Security\InvalidAccessToken;

class AccessTokenVerifierTest extends EditorAccessTestCase
{
    private function verifier(): AccessTokenVerifier
    {
        return $this->objectManager->get(AccessTokenVerifier::class);
    }

    private function assertRejectedWith(string $expectedReason, string $jwt): void
    {
        try {
            $this->verifier()->verify($jwt);
            self::fail('token was accepted');
        } catch (InvalidAccessToken $exception) {
            self::assertSame($expectedReason, $exception->getReason());
            self::assertSame($expectedReason, $exception->getMessage(), 'the message is the reason, nothing more');
        }
        self::assertNull($this->objectManager->get(AccessTokenRepository::class)->findRecord('at-1')?->getLastUsedAt(), 'no touch() when rejected');
    }

    /**
     * @test
     */
    public function validTokenGivesAccountClientAndScopes(): void
    {
        $jwt = $this->issueToken('editor', 'at-1', '+1 hour', ['neos:read', 'neos:publish']);
        $this->persistAndForget();

        $verified = $this->verifier()->verify($jwt);

        self::assertSame('at-1', $verified->tokenId);
        self::assertSame(self::CLIENT_ID, $verified->clientId);
        self::assertSame(['neos:read', 'neos:publish'], $verified->scopes);
        self::assertInstanceOf(Account::class, $verified->account);
        self::assertSame('editor', $verified->account->getAccountIdentifier());
        $this->persistenceManager->clearState();
        self::assertNotNull($this->objectManager->get(AccessTokenRepository::class)->findRecord('at-1')->getLastUsedAt());
    }

    /**
     * @test
     */
    public function expiredTokenGivesReasonExpired(): void
    {
        $this->storeRecord('editor', 'at-1');
        $this->assertRejectedWith('expired', $this->signedJwt(['exp' => new \DateTimeImmutable('-61 seconds')]));
    }

    /**
     * @test
     */
    public function smallClockSkewIsAccepted(): void
    {
        $this->storeRecord('editor', 'at-1');
        $now = new \DateTimeImmutable();
        $this->verifier()->verify($this->signedJwt(['exp' => $now->modify('-10 seconds'), 'nbf' => $now->modify('+10 seconds'), 'iat' => $now->modify('+10 seconds')]));
        $this->addToAssertionCount(1);
    }

    /**
     * @test
     */
    public function recordExpiredGivesReasonExpired(): void
    {
        $this->storeRecord('editor', 'at-1', '-5 minutes');
        $this->assertRejectedWith('expired', $this->signedJwt());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidClaims(): array
    {
        return [
            // relative times are resolved in the test, not when the data provider runs
            'not yet valid' => [['nbf' => '+5 minutes']],
            'issued in the future' => [['iat' => '+5 minutes']],
            'no exp' => [['exp' => null]],
            'no nbf' => [['nbf' => null]],
            'no iat' => [['iat' => null]],
            'no jti' => [['jti' => null]],
            'no sub' => [['sub' => null]],
            'no aud' => [['aud' => null]],
            'sub differs from the record' => [['sub' => 'plain']],
            'aud differs from the record' => [['aud' => 'https://evil.example/client.json']],
            'foreign issuer' => [['iss' => 'https://evil.example']],
        ];
    }

    /**
     * @test
     * @dataProvider invalidClaims
     * @param array<string, mixed> $override
     */
    public function invalidClaimsGiveReasonInvalid(array $override): void
    {
        foreach (['iat', 'nbf', 'exp'] as $timeClaim) {
            if (is_string($override[$timeClaim] ?? null)) {
                $override[$timeClaim] = new \DateTimeImmutable($override[$timeClaim]);
            }
        }
        $this->storeRecord('editor', 'at-1');
        $this->assertRejectedWith('invalid', $this->signedJwt($override));
    }

    /**
     * @test
     */
    public function ownIssuerIsAccepted(): void
    {
        $this->storeRecord('editor', 'at-1');
        $verified = $this->verifier()->verify($this->signedJwt(['iss' => 'https://neos.test']));
        self::assertSame('at-1', $verified->tokenId);
    }

    /**
     * @test
     */
    public function foreignKeyIsRejected(): void
    {
        $this->storeRecord('editor', 'at-1');
        $this->assertRejectedWith('invalid', $this->signedJwt([], null, self::foreignPrivateKey()));
    }

    /**
     * @test
     */
    public function otherRsaAlgorithmIsRejected(): void
    {
        $this->storeRecord('editor', 'at-1');
        $this->assertRejectedWith('invalid', $this->signedJwt([], new Sha512()));
    }

    /**
     * Key confusion: HS256 with our public key as the shared secret.
     *
     * @test
     */
    public function hmacWithPublicKeyIsRejected(): void
    {
        $this->storeRecord('editor', 'at-1');
        $publicKey = $this->objectManager->get(KeyProvider::class)->publicKey()->getKeyContents();
        $this->assertRejectedWith('invalid', $this->signedJwt([], new HmacSha256(), $publicKey));
    }

    /**
     * @test
     */
    public function algNoneIsRejected(): void
    {
        $this->storeRecord('editor', 'at-1');
        [, $payload] = explode('.', $this->signedJwt());
        $this->assertRejectedWith('invalid', self::base64Url('{"typ":"JWT","alg":"none"}') . '.' . $payload . '.');
    }

    /**
     * @test
     */
    public function tamperedPayloadIsRejected(): void
    {
        $this->storeRecord('editor', 'at-1');
        $this->storeRecord('plain', 'at-2');
        [$header, , $signature] = explode('.', $this->signedJwt());
        [, $otherPayload] = explode('.', $this->signedJwt(['jti' => 'at-2', 'sub' => 'plain']));
        $this->assertRejectedWith('invalid', $header . '.' . $otherPayload . '.' . $signature);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function garbage(): array
    {
        return [
            'empty' => [''],
            'developer token' => ['functional-test-token'],
            'two parts' => ['a.b'],
            'not base64' => ['%%%.%%%.%%%'],
            'json garbage' => [self::base64Url('{"alg":"RS256"}') . '.' . self::base64Url('[]') . '.' . self::base64Url('x')],
        ];
    }

    /**
     * @test
     * @dataProvider garbage
     */
    public function garbageIsInvalid(string $token): void
    {
        $this->assertRejectedWith('invalid', $token);
    }

    /**
     * Fail closed: a correctly signed token whose id is not in the database counts as revoked.
     *
     * @test
     */
    public function unknownTokenIdIsRevoked(): void
    {
        $this->assertRejectedWith('revoked', $this->signedJwt(['jti' => 'at-unknown']));
    }

    /**
     * @test
     */
    public function revokedTokenGivesReasonRevoked(): void
    {
        $jwt = $this->issueToken('editor');
        $this->objectManager->get(AccessTokenRepository::class)->revokeAllForAccount('editor');
        $this->persistAndForget();
        $this->assertRejectedWith('revoked', $jwt);
    }

    /**
     * @test
     */
    public function accountWithoutRoleGivesNoAccess(): void
    {
        $jwt = $this->issueToken('plain');
        $this->persistAndForget();
        $this->assertRejectedWith('no access', $jwt);
    }

    /**
     * Only the Neos backend account counts: an account with the same identifier at another provider gives no access.
     *
     * @test
     */
    public function accountOfAnotherProviderGivesNoAccess(): void
    {
        $policyService = $this->objectManager->get(PolicyService::class);
        $account = new Account();
        $account->setAccountIdentifier('frontend-user');
        $account->setAuthenticationProviderName('Neos.Neos:Frontend');
        $account->setCredentialsSource('no-password');
        $account->setRoles([$policyService->getRole('Neos.Neos:Editor'), $policyService->getRole('UpAssist.Neos.Mcp:EditorAccess')]);
        $this->objectManager->get(AccountRepository::class)->add($account);
        $jwt = $this->issueToken('frontend-user');
        $this->persistAndForget();
        $this->assertRejectedWith('no access', $jwt);
    }
}
