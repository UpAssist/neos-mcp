<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\OAuth;

use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\S256OnlyAuthCodeGrant;

class S256OnlyAuthCodeGrantTest extends UnitTestCase
{
    private function grant(): S256OnlyAuthCodeGrant
    {
        return new S256OnlyAuthCodeGrant(
            $this->createMock(AuthCodeRepositoryInterface::class),
            $this->createMock(RefreshTokenRepositoryInterface::class),
            new \DateInterval('PT10M')
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function rejectedMethods(): array
    {
        return [
            'plain' => [['code_challenge_method' => 'plain']],
            'missing (league would assume plain)' => [[]],
            'lowercase' => [['code_challenge_method' => 's256']],
        ];
    }

    /**
     * @test
     * @dataProvider rejectedMethods
     * @param array<string, string> $query
     */
    public function rejectsEveryMethodExceptS256(array $query): void
    {
        $request = (new ServerRequest('GET', 'https://neos.test/authorize'))->withQueryParams($query + ['client_id' => 'x', 'response_type' => 'code', 'code_challenge' => str_repeat('a', 43)]);

        try {
            $this->grant()->validateAuthorizationRequest($request);
            self::fail('expected exception');
        } catch (OAuthServerException $e) {
            self::assertSame('invalid_request', $e->getErrorType());
            self::assertStringContainsString('code_challenge_method', $e->getHint() ?? '');
            self::assertStringContainsString('S256', $e->getHint() ?? '');
        }
    }

    /**
     * @test
     */
    public function s256ContinuesWithLeaguesOwnValidation(): void
    {
        $request = (new ServerRequest('GET', 'https://neos.test/authorize'))->withQueryParams(['code_challenge_method' => 'S256', 'response_type' => 'code']);

        try {
            $this->grant()->validateAuthorizationRequest($request);
            self::fail('expected exception');
        } catch (OAuthServerException $e) {
            // league now complains about the (missing) client_id, not about the method.
            self::assertStringContainsString('client_id', $e->getHint() ?? '');
        }
    }
}
