<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Security\Authentication\Provider\AbstractProvider;
use Neos\Flow\Security\Authentication\Token\BearerToken;
use Neos\Flow\Security\Authentication\Token\SessionlessTokenInterface;
use Neos\Flow\Security\Authentication\TokenAndProviderFactoryInterface;
use Neos\Flow\Security\Authentication\TokenInterface;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\RequestPatternInterface;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService;
use Neos\Party\Domain\Repository\PartyRepository;
use Neos\Party\Domain\Service\PartyService;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessTokenProvider;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryFixture;

/**
 * The provider UpAssist.Neos.Mcp:EditorAccess turns the Bearer JWT into the editor's own Neos account.
 * Called directly (no HTTP): the MCP endpoint controller it is configured for comes in a later task.
 */
class EditorAccessTokenProviderTest extends EditorAccessTestCase
{
    use ContentRepositoryFixture;

    protected $testableHttpEnabled = true;

    private const PROVIDER = 'UpAssist.Neos.Mcp:EditorAccess';
    private const MCP_SERVER_CONTROLLER = 'UpAssist\Neos\Mcp\EditorAccess\Controller\McpServerController';

    private function provider(): AbstractProvider
    {
        $providers = $this->objectManager->get(TokenAndProviderFactoryInterface::class)->getProviders();
        self::assertArrayHasKey(self::PROVIDER, $providers);
        return $providers[self::PROVIDER];
    }

    /**
     * A fresh Bearer token for the provider, filled from an HTTP request the way Flow does it.
     */
    private function authenticate(?string $authorizationHeader): BearerToken
    {
        $token = new BearerToken();
        $token->setAuthenticationProviderName(self::PROVIDER);
        $headers = $authorizationHeader !== null ? ['Authorization' => $authorizationHeader] : [];
        $token->updateCredentials(ActionRequest::fromHttpRequest(new ServerRequest('POST', 'https://neos.test/neos/mcp/server', $headers)));
        $this->provider()->authenticate($token);
        return $token;
    }

    private function assertRejected(BearerToken $token): void
    {
        self::assertSame(TokenInterface::WRONG_CREDENTIALS, $token->getAuthenticationStatus());
        self::assertFalse($token->isAuthenticated());
        self::assertNull($token->getAccount());
    }

    private function lastUsedAt(string $tokenId): ?\DateTimeImmutable
    {
        $this->persistenceManager->clearState();
        return $this->objectManager->get(AccessTokenRepository::class)->findRecord($tokenId)?->getLastUsedAt();
    }

    /**
     * @test
     */
    public function testValidTokenAuthenticatesAccountWithItsRoles(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        $token = $this->authenticate('Bearer ' . $jwt);

        self::assertSame(TokenInterface::AUTHENTICATION_SUCCESSFUL, $token->getAuthenticationStatus());
        $account = $token->getAccount();
        self::assertNotNull($account);
        // The real, persisted Neos account, not a synthetic one like the developer token's
        self::assertSame('editor', $account->getAccountIdentifier());
        self::assertSame('Neos.Neos:Backend', $account->getAuthenticationProviderName());
        self::assertNotNull($this->persistenceManager->getIdentifierByObject($account));
        self::assertFalse($this->persistenceManager->isNewObject($account));
        $roles = array_keys($account->getRoles());
        sort($roles);
        self::assertSame(['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess'], $roles);
        self::assertNotContains('Neos.Neos:Administrator', $roles);
        // Stateless: Flow never writes this token into a session
        self::assertInstanceOf(SessionlessTokenInterface::class, $token);
        self::assertNotNull($this->lastUsedAt('at-1'), 'touch() after success');
    }

    /**
     * @test
     */
    public function testRevokedTokenRejected(): void
    {
        $jwt = $this->issueToken('editor');
        $this->objectManager->get(AccessTokenRepository::class)->revokeAccessToken('at-1');
        $this->persistAndForget();

        $this->assertRejected($this->authenticate('Bearer ' . $jwt));
        self::assertNull($this->lastUsedAt('at-1'));
    }

    /**
     * @test
     */
    public function testExpiredTokenRejected(): void
    {
        $jwt = $this->issueToken('editor', 'at-1', '-2 minutes');
        $this->persistAndForget();

        $this->assertRejected($this->authenticate('Bearer ' . $jwt));
        self::assertNull($this->lastUsedAt('at-1'));
    }

    /**
     * Review focus 3: a deactivated Neos user (account expirationDate in the past) loses access at once, even with a valid JWT.
     *
     * @test
     */
    public function testDeactivatedAccountRejected(): void
    {
        $jwt = $this->issueToken('editor');
        $userService = $this->objectManager->get(UserService::class);
        $userService->deactivateUser($this->user('editor'));
        $this->persistAndForget();
        $expiration = $this->account('editor')->getExpirationDate();
        self::assertNotNull($expiration);
        self::assertLessThanOrEqual(new \DateTime(), $expiration);

        $this->assertRejected($this->authenticate('Bearer ' . $jwt));
        self::assertNull($this->lastUsedAt('at-1'), 'no touch() for a rejected token');
    }

    /**
     * Review focus 3: the role is read from the account's persisted roles on every request.
     *
     * @test
     */
    public function testRoleRemovedRejected(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        self::assertSame(TokenInterface::AUTHENTICATION_SUCCESSFUL, $this->authenticate('Bearer ' . $jwt)->getAuthenticationStatus());

        $this->objectManager->get(UserService::class)->removeRoleFromAccount($this->account('editor'), 'UpAssist.Neos.Mcp:EditorAccess');
        $this->persistAndForget();

        $this->assertRejected($this->authenticate('Bearer ' . $jwt));
    }

    /**
     * Review focus 3.
     *
     * @test
     */
    public function testDeletedAccountRejected(): void
    {
        $jwt = $this->issueToken('editor');
        // Neos 9: UserService::deleteUser() also deletes the user's workspaces in the content repository (not set up
        // here); remove what it removes from Flow: the accounts and the user
        $user = $this->user('editor');
        foreach ($user->getAccounts() as $account) {
            $this->objectManager->get(AccountRepository::class)->remove($account);
        }
        $this->objectManager->get(PartyRepository::class)->remove($user);
        $this->persistAndForget();

        $this->assertRejected($this->authenticate('Bearer ' . $jwt));
    }

    /**
     * A token for an account that never had the role (e.g. issued before the role check, or forged into the DB).
     *
     * @test
     */
    public function testAccountWithoutRoleRejected(): void
    {
        $jwt = $this->issueToken('plain');
        $this->persistAndForget();

        $this->assertRejected($this->authenticate('Bearer ' . $jwt));
    }

    /**
     * @test
     */
    public function testForeignSignatureRejected(): void
    {
        $this->issueToken('editor');
        $this->persistAndForget();

        $this->assertRejected($this->authenticate('Bearer ' . $this->signedJwt([], null, self::foreignPrivateKey())));
        self::assertNull($this->lastUsedAt('at-1'));
    }

    /**
     * @test
     */
    public function testNoBearerMeansNoCredentials(): void
    {
        self::assertSame(TokenInterface::NO_CREDENTIALS_GIVEN, $this->authenticate(null)->getAuthenticationStatus());
        self::assertSame(TokenInterface::NO_CREDENTIALS_GIVEN, $this->authenticate('Basic dXNlcjpwYXNz')->getAuthenticationStatus());
    }

    /**
     * No fallback from one access to the other: the developer token is no editor token.
     *
     * @test
     */
    public function testDeveloperTokenIsRejectedByEditorAccessProvider(): void
    {
        $this->assertRejected($this->authenticate('Bearer functional-test-token'));
    }

    /**
     * @test
     */
    public function testProviderIsConfiguredOnlyForTheMcpServerController(): void
    {
        self::assertInstanceOf(EditorAccessTokenProvider::class, $this->provider());
        // a BearerToken subclass that reads the scheme case-insensitively (RFC 7235), see McpEndpointTest
        self::assertSame([\UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessBearerToken::class], $this->provider()->getTokenClassNames());

        $editorPatterns = $this->requestPatternsOf(self::PROVIDER);
        $developerPatterns = $this->requestPatternsOf('UpAssist.Neos.Mcp:ApiToken');
        self::assertNotEmpty($editorPatterns);

        $mcpServer = $this->requestFor(self::MCP_SERVER_CONTROLLER);
        $bridge = $this->requestFor('UpAssist\Neos\Mcp\Controller\McpBridgeController');
        $oauth = $this->requestFor('UpAssist\Neos\Mcp\EditorAccess\Controller\OAuthController');

        self::assertTrue($this->matchesAll($editorPatterns, $mcpServer));
        self::assertFalse($this->matchesAll($editorPatterns, $bridge), 'editor provider must not run on developer endpoints');
        self::assertFalse($this->matchesAll($editorPatterns, $oauth));
        self::assertFalse($this->matchesAll($developerPatterns, $mcpServer), 'developer provider must not run on the editor endpoint');
        self::assertTrue($this->matchesAll($developerPatterns, $bridge));
    }

    /**
     * Developer access is unchanged: the instance token still works on the REST endpoints, an editor JWT does not.
     *
     * @test
     */
    public function testDeveloperTokenStillWorksOnRestEndpoints(): void
    {
        // The REST bridge needs a (default) site in a content repository
        $this->setUpContentFixture();
        try {
            $this->assertDeveloperTokenAndEditorJwtOnRestEndpoints();
        } finally {
            $this->resetContentRuntimeState();
        }
    }

    private function assertDeveloperTokenAndEditorJwtOnRestEndpoints(): void
    {
        $response = $this->browser->request('http://localhost/neos/mcp/listSites', 'GET', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer functional-test-token']);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $sites = json_decode((string)$response->getBody(), true);
        self::assertSame(['test-site', 'second-site'], array_column($sites['sites'], 'nodeName'));

        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $this->resetSecurity();
        $response = $this->browser->request('http://localhost/neos/mcp/listSites', 'GET', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);
        // 403 in the functional test; 401 in a real request (Flow's Testing-only providers change the "no token authenticated" path)
        self::assertSame(403, $response->getStatusCode(), 'an editor token must not open developer endpoints');
        self::assertStringNotContainsString('test-site', (string)$response->getBody());

        // also not via the X-MCP-Token fallback header
        $this->resetSecurity();
        $_SERVER['HTTP_X_MCP_TOKEN'] = $jwt;
        try {
            $response = $this->browser->request('http://localhost/neos/mcp/listSites', 'GET', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_MCP_TOKEN' => $jwt]);
        } finally {
            unset($_SERVER['HTTP_X_MCP_TOKEN']);
        }
        self::assertSame(403, $response->getStatusCode(), 'an editor token must not open developer endpoints via X-MCP-Token');
    }

    /**
     * Via the account: UserService::getUser() keeps a runtime cache that outlives the test database.
     */
    private function user(string $username): User
    {
        $user = $this->objectManager->get(PartyService::class)->getAssignedPartyOfAccount($this->account($username));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    private function resetSecurity(): void
    {
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            $token->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
        }
        $this->objectManager->get(\Neos\Flow\Security\Context::class)->clearContext();
    }

    /**
     * @return list<RequestPatternInterface>
     */
    private function requestPatternsOf(string $providerName): array
    {
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            if ($token->getAuthenticationProviderName() === $providerName) {
                return array_values($token->getRequestPatterns());
            }
        }
        self::fail('no token for provider ' . $providerName);
    }

    private function requestFor(string $controllerObjectName): ActionRequest
    {
        $request = $this->getMockBuilder(ActionRequest::class)->disableOriginalConstructor()->getMock();
        $request->method('getControllerObjectName')->willReturn($controllerObjectName);
        return $request;
    }

    /**
     * @param list<RequestPatternInterface> $patterns
     */
    private function matchesAll(array $patterns, ActionRequest $request): bool
    {
        if ($patterns === []) {
            return true;
        }
        foreach ($patterns as $pattern) {
            if (!$pattern->matchRequest($request)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @test
     */
    public function testUnusableKeysFailClosedWithoutException(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $configuration = $this->objectManager->get(\UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration::class);
        $original = \Neos\Utility\ObjectAccess::getProperty($configuration, 'settings', true);
        $settings = $original;
        $settings['oauth']['publicKey'] = "-----BEGIN PUBLIC KEY-----\\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA\\n-----END PUBLIC KEY-----";
        \Neos\Utility\ObjectAccess::setProperty($configuration, 'settings', $settings, true);
        try {
            $this->assertRejected($this->authenticate('Bearer ' . $jwt));
        } finally {
            \Neos\Utility\ObjectAccess::setProperty($configuration, 'settings', $original, true);
        }
    }
}

