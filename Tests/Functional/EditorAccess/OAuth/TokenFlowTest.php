<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;

/**
 * Token and revoke endpoints over HTTP, the way Claude calls them: form-encoded POSTs without a session cookie, after
 * a real login → consent → code flow.
 */
class TokenFlowTest extends OAuthFlowTestCase
{
    // RFC 7636 appendix B: this verifier belongs to self::CHALLENGE
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const LOOPBACK = 'http://localhost:54321/callback';

    /**
     * login → consent → allow; returns the code from the redirect.
     */
    private function obtainCode(string $redirectUri = self::REDIRECT): string
    {
        [, $form] = $this->openConsent('editor', ['redirect_uri' => $redirectUri]);
        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);
        $query = $this->redirectQuery($response, $redirectUri);
        self::assertArrayHasKey('code', $query);
        return $query['code'];
    }

    /**
     * Like Claude: no session cookie, no CSRF token, and no login left over from the browser requests of this test.
     *
     * @param array<string, mixed> $body
     */
    private function post(string $endpoint, array $body): ResponseInterface
    {
        $this->resetTokens();
        return $this->send('POST', 'neos/mcp/oauth/' . $endpoint, $body, false);
    }

    /**
     * @param array<string, mixed> $override null removes a parameter
     */
    private function exchange(string $code, array $override = []): ResponseInterface
    {
        $body = array_merge([
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => self::VERIFIER,
        ], $override);
        return $this->post('token', array_filter($body, static fn ($value) => $value !== null));
    }

    private function refresh(string $refreshToken): ResponseInterface
    {
        return $this->post('token', [
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_ID,
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), (string)$response->getBody());
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function tokens(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 1500));
        return $this->json($response);
    }

    private function assertOAuthError(string $error, ResponseInterface $response, int $status = 400): void
    {
        self::assertSame($status, $response->getStatusCode(), substr((string)$response->getBody(), 0, 1500));
        self::assertSame($error, $this->json($response)['error'] ?? null);
        $this->assertNoStore($response);
    }

    /**
     * RFC 6749 section 5.1.
     */
    private function assertNoStore(ResponseInterface $response): void
    {
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
    }

    private function jti(string $accessToken): string
    {
        $parts = explode('.', $accessToken);
        self::assertCount(3, $parts, 'access token is a JWT');
        $claims = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        return $claims['jti'];
    }

    private function accessTokens(): AccessTokenRepository
    {
        return $this->objectManager->get(AccessTokenRepository::class);
    }

    // ---- tests -------------------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function testCodeExchangeReturnsTokens(): void
    {
        $response = $this->exchange($this->obtainCode());
        $tokens = $this->tokens($response);

        self::assertSame('Bearer', $tokens['token_type']);
        self::assertGreaterThanOrEqual(3595, $tokens['expires_in']);
        self::assertLessThanOrEqual(3600, $tokens['expires_in']);
        self::assertSame('neos:read neos:write neos:publish', $tokens['scope']);
        self::assertIsString($tokens['access_token']);
        self::assertIsString($tokens['refresh_token']);
        self::assertNotSame('', $tokens['refresh_token']);
        self::assertFalse($this->accessTokens()->isAccessTokenRevoked($this->jti($tokens['access_token'])));
        $this->assertNoStore($response);
        // no session: the token endpoint never sets a cookie
        self::assertSame([], $response->getHeader('Set-Cookie'));
    }

    /**
     * @test
     */
    public function testCodeCanBeUsedOnce(): void
    {
        $code = $this->obtainCode();
        $this->tokens($this->exchange($code));

        $this->assertOAuthError('invalid_grant', $this->exchange($code));
    }

    /**
     * @test
     */
    public function testWrongVerifierFails(): void
    {
        $code = $this->obtainCode();

        $this->assertOAuthError('invalid_grant', $this->exchange($code, ['code_verifier' => str_repeat('a', 43)]));
    }

    /**
     * @test
     */
    public function testMissingVerifierFails(): void
    {
        $code = $this->obtainCode();

        $this->assertOAuthError('invalid_request', $this->exchange($code, ['code_verifier' => null]));
        // the code was not used up by the failed attempt
        $this->tokens($this->exchange($code));
    }

    /**
     * @test
     */
    public function testGarbageCodeIsAnInvalidGrant(): void
    {
        $this->assertOAuthError('invalid_grant', $this->exchange('not-a-code'));
    }

    /**
     * @test
     */
    public function testMissingCodeIsAnInvalidRequest(): void
    {
        $this->assertOAuthError('invalid_request', $this->exchange('', ['code' => null]));
    }

    /**
     * Claude Code: the code was issued for a loopback URI with a port; league's own validator would not accept it.
     *
     * @test
     */
    public function testLoopbackCodeCanBeExchanged(): void
    {
        $code = $this->obtainCode(self::LOOPBACK);

        $tokens = $this->tokens($this->exchange($code, ['redirect_uri' => self::LOOPBACK]));
        self::assertSame('Bearer', $tokens['token_type']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mismatchingRedirects(): array
    {
        return [
            'other port' => [self::LOOPBACK, 'http://localhost:54322/callback'],
            'loopback instead of claude.ai' => [self::REDIRECT, self::LOOPBACK],
            'claude.ai instead of loopback' => [self::LOOPBACK, self::REDIRECT],
            'not registered' => [self::REDIRECT, 'https://evil.example/callback'],
        ];
    }

    /**
     * @test
     * @dataProvider mismatchingRedirects
     */
    public function testRedirectUriMustMatchTheOneOfTheCode(string $issuedFor, string $presented): void
    {
        $code = $this->obtainCode($issuedFor);

        $this->assertOAuthError('invalid_grant', $this->exchange($code, ['redirect_uri' => $presented]));
        // still usable with the right one
        $this->tokens($this->exchange($code, ['redirect_uri' => $issuedFor]));
    }

    /**
     * @test
     */
    public function testMissingRedirectUriIsAnInvalidRequest(): void
    {
        $code = $this->obtainCode();

        $this->assertOAuthError('invalid_request', $this->exchange($code, ['redirect_uri' => null]));
    }

    /**
     * @test
     */
    public function testRefreshRotates(): void
    {
        $first = $this->tokens($this->exchange($this->obtainCode()));

        $refreshed = $this->refresh($first['refresh_token']);
        $second = $this->tokens($refreshed);
        $this->assertNoStore($refreshed);
        self::assertGreaterThanOrEqual(3595, $second['expires_in']);
        self::assertLessThanOrEqual(3600, $second['expires_in']);
        self::assertSame('neos:read neos:write neos:publish', $second['scope']);
        self::assertNotSame($first['refresh_token'], $second['refresh_token']);
        self::assertTrue($this->accessTokens()->isAccessTokenRevoked($this->jti($first['access_token'])));
        self::assertFalse($this->accessTokens()->isAccessTokenRevoked($this->jti($second['access_token'])));

        // the old refresh token is spent; Claude re-authorizes on invalid_grant
        $this->assertOAuthError('invalid_grant', $this->refresh($first['refresh_token']));
        // the new one works
        $this->tokens($this->refresh($second['refresh_token']));
    }

    /**
     * @test
     */
    public function testGarbageRefreshTokenIsAnInvalidGrant(): void
    {
        $this->assertOAuthError('invalid_grant', $this->refresh('garbage'));
    }

    /**
     * @test
     */
    public function testRefreshAfterAccountRevocationIsAnInvalidGrant(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));
        $this->accessTokens()->revokeAllForAccount('editor');

        $this->assertOAuthError('invalid_grant', $this->refresh($tokens['refresh_token']));
    }

    /**
     * Changes the persisted account of "editor" (outside the request's security context).
     *
     * @param \Closure(\Neos\Flow\Security\Account): void $change
     */
    private function editorAccount(\Closure $change): void
    {
        $this->objectManager->get(\Neos\Flow\Security\Context::class)->withoutAuthorizationChecks(function () use ($change): void {
            $accounts = $this->objectManager->get(\Neos\Flow\Security\AccountRepository::class);
            $account = $accounts->findByAccountIdentifierAndAuthenticationProviderName('editor', 'Neos.Neos:Backend');
            self::assertNotNull($account);
            $change($account);
            $accounts->update($account);
            $this->persistenceManager->persistAll();
        });
    }

    /**
     * @test
     */
    public function testRefreshAfterTheRoleWasRemovedIsAnInvalidGrant(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));
        $this->editorAccount(function (\Neos\Flow\Security\Account $account): void {
            $this->objectManager->get(\Neos\Neos\Domain\Service\UserService::class)->removeRoleFromAccount($account, 'UpAssist.Neos.Mcp:EditorAccess');
        });

        $response = $this->refresh($tokens['refresh_token']);

        $this->assertOAuthError('invalid_grant', $response);
        self::assertStringNotContainsString('access_token', (string)$response->getBody());
    }

    /**
     * @test
     */
    public function testRefreshForADeactivatedAccountIsAnInvalidGrant(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));
        // what UserService::deactivateUser() does: the account expires
        $this->editorAccount(function (\Neos\Flow\Security\Account $account): void {
            $account->setExpirationDate(new \DateTime('-1 minute'));
        });

        $this->assertOAuthError('invalid_grant', $this->refresh($tokens['refresh_token']));
    }

    /**
     * @test
     */
    public function testUnsupportedGrantType(): void
    {
        $this->assertOAuthError('unsupported_grant_type', $this->post('token', ['grant_type' => 'password', 'client_id' => self::CLIENT_ID]));
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function nonStringParameters(): array
    {
        return [
            'token: code' => ['token', ['grant_type' => 'authorization_code', 'client_id' => self::CLIENT_ID, 'redirect_uri' => self::REDIRECT, 'code' => ['x'], 'code_verifier' => self::VERIFIER]],
            'token: code_verifier' => ['token', ['grant_type' => 'authorization_code', 'client_id' => self::CLIENT_ID, 'redirect_uri' => self::REDIRECT, 'code' => 'x', 'code_verifier' => ['x']]],
            'token: client_id' => ['token', ['grant_type' => 'authorization_code', 'client_id' => ['x'], 'redirect_uri' => self::REDIRECT, 'code' => 'x', 'code_verifier' => self::VERIFIER]],
            'token: redirect_uri' => ['token', ['grant_type' => 'authorization_code', 'client_id' => self::CLIENT_ID, 'redirect_uri' => ['x'], 'code' => 'x', 'code_verifier' => self::VERIFIER]],
            'token: grant_type' => ['token', ['grant_type' => ['refresh_token'], 'client_id' => self::CLIENT_ID, 'refresh_token' => 'x']],
            'token: refresh_token' => ['token', ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT_ID, 'refresh_token' => ['x']]],
            'token: scope' => ['token', ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT_ID, 'refresh_token' => 'x', 'scope' => ['neos:read']]],
            'revoke: token' => ['revoke', ['token' => ['x']]],
            'revoke: token_type_hint' => ['revoke', ['token' => 'x', 'token_type_hint' => ['access_token']]],
        ];
    }

    /**
     * @test
     * @dataProvider nonStringParameters
     */
    public function testNonStringParametersAreInvalidRequests(string $endpoint, array $body): void
    {
        $this->assertOAuthError('invalid_request', $this->post($endpoint, $body));
    }

    /**
     * A browser that is logged in to Neos sends its session cookie and no CSRF token: still a plain token request.
     *
     * @test
     */
    public function testTokenEndpointNeedsNoCsrfToken(): void
    {
        $code = $this->obtainCode();

        $response = $this->send('POST', 'neos/mcp/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => self::VERIFIER,
        ]);
        $this->tokens($response);
    }

    /**
     * @test
     */
    public function testRevokeMakesAccessTokenRevoked(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));
        $jti = $this->jti($tokens['access_token']);

        $response = $this->post('revoke', ['token' => $tokens['access_token'], 'token_type_hint' => 'access_token']);

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertSame([], $response->getHeader('Set-Cookie'));
        $this->assertNoStore($response);
        self::assertTrue($this->accessTokens()->isAccessTokenRevoked($jti));
        // its refresh token goes with it
        $this->assertOAuthError('invalid_grant', $this->refresh($tokens['refresh_token']));
    }

    /**
     * @test
     */
    public function testRevokeAccessTokenWithoutHint(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));

        self::assertSame(200, $this->post('revoke', ['token' => $tokens['access_token']])->getStatusCode());
        self::assertTrue($this->accessTokens()->isAccessTokenRevoked($this->jti($tokens['access_token'])));
    }

    /**
     * @test
     */
    public function testRevokeRefreshTokenAlsoRevokesItsAccessToken(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));
        $jti = $this->jti($tokens['access_token']);

        // a wrong hint must not stop the search (RFC 7009 section 2.1)
        $response = $this->post('revoke', ['token' => $tokens['refresh_token'], 'token_type_hint' => 'access_token']);

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertTrue($this->accessTokens()->isAccessTokenRevoked($jti));
        $this->assertOAuthError('invalid_grant', $this->refresh($tokens['refresh_token']));
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function unknownTokens(): array
    {
        return [
            'garbage' => [['token' => 'garbage']],
            'garbage with hint' => [['token' => 'garbage', 'token_type_hint' => 'refresh_token']],
            'unknown hint' => [['token' => 'garbage', 'token_type_hint' => 'id_token']],
            'forged JWT' => [['token' => 'eyJhbGciOiJSUzI1NiJ9.eyJqdGkiOiJ4In0.c2lnbmF0dXJl']],
            'empty' => [['token' => '']],
        ];
    }

    /**
     * RFC 7009 section 2.2: an invalid or unknown token is answered with 200 as well.
     *
     * @test
     * @dataProvider unknownTokens
     */
    public function testRevokeUnknownTokenReturns200(array $body): void
    {
        $response = $this->post('revoke', $body);

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertNoStore($response);
    }

    /**
     * A JWT with a known jti but a signature that is not ours revokes nothing.
     *
     * @test
     */
    public function testRevokeIgnoresTokenWithForeignSignature(): void
    {
        $tokens = $this->tokens($this->exchange($this->obtainCode()));
        $jti = $this->jti($tokens['access_token']);
        [$header, $payload] = explode('.', $tokens['access_token']);

        self::assertSame(200, $this->post('revoke', ['token' => $header . '.' . $payload . '.' . rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '=')])->getStatusCode());
        self::assertFalse($this->accessTokens()->isAccessTokenRevoked($jti));
    }

    /**
     * @test
     */
    public function testRevokeWithoutTokenIsAnInvalidRequest(): void
    {
        $this->assertOAuthError('invalid_request', $this->post('revoke', []));
    }

    /**
     * @test
     */
    public function testRespondsWithin10Seconds(): void
    {
        $code = $this->obtainCode();

        $start = microtime(true);
        $response = $this->exchange($code);
        $duration = microtime(true) - $start;

        $this->tokens($response);
        self::assertLessThan(10.0, $duration);
    }

    /**
     * @test
     */
    public function testDisabledReturns404(): void
    {
        $this->useSettings(['enabled' => false] + $this->originalSettings);

        self::assertSame(404, $this->post('token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x'])->getStatusCode());
        self::assertSame(404, $this->post('revoke', ['token' => 'x'])->getStatusCode());
    }
}
