<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\TokenValidator;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security\EditorAccessTestCase;

class TokenValidatorTest extends EditorAccessTestCase
{
    private function validator(): TokenValidator
    {
        return $this->objectManager->get(TokenValidator::class);
    }

    /**
     * @test
     */
    public function validTokenIsAllowedWithScopesSubjectAndClient(): void
    {
        $jwt = $this->issueToken('editor', 'at-1', '+1 hour', ['neos:read', 'neos:write']);
        $this->persistAndForget();

        $result = $this->validator()->validate($jwt);

        self::assertInstanceOf(AuthorizationTokenValidatorInterface::class, $this->validator());
        self::assertTrue($result->isAllowed());
        $accessToken = $result->getAccessToken();
        self::assertNotNull($accessToken);
        self::assertSame(['neos:read', 'neos:write'], $accessToken->getScopes());
        self::assertSame('editor', $accessToken->getSubject());
        self::assertSame(self::CLIENT_ID, $accessToken->getClientId());
        self::assertSame(['sub' => 'editor', 'client_id' => self::CLIENT_ID], $accessToken->getClaims());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejections(): array
    {
        return [
            'revoked' => ['revoked'],
            'expired' => ['expired'],
            'invalid' => ['invalid'],
        ];
    }

    /**
     * @test
     * @dataProvider rejections
     */
    public function rejectedTokenIsUnauthorizedInvalidToken(string $reason): void
    {
        $jwt = match ($reason) {
            'revoked' => $this->issueToken('editor'),
            'expired' => $this->issueToken('editor', 'at-1', '-5 minutes'),
            'invalid' => 'garbage',
        };
        if ($reason === 'revoked') {
            $this->objectManager->get(AccessTokenRepository::class)->revokeAccessToken('at-1');
        }
        $this->persistAndForget();

        $result = $this->validator()->validate($jwt);

        self::assertFalse($result->isAllowed());
        self::assertSame(401, $result->getStatusCode());
        self::assertSame('invalid_token', $result->getError());
        self::assertSame($reason, $result->getErrorDescription());
        self::assertNull($result->getAccessToken());
    }

    /**
     * @test
     */
    public function tokenOfAccountWithoutTheRoleIsForbidden(): void
    {
        $jwt = $this->issueToken('plain');
        $this->persistAndForget();

        $result = $this->validator()->validate($jwt);

        self::assertFalse($result->isAllowed());
        self::assertSame(403, $result->getStatusCode());
        self::assertSame('insufficient_scope', $result->getError());
        self::assertSame('no access', $result->getErrorDescription());
        self::assertSame(['neos:read'], $result->getScopes(), 'the challenge asks for the basic scope, not all scopes');
        self::assertNull($result->getAccessToken());
    }
}
