<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use GuzzleHttp\Psr7\Utils;
use Neos\Flow\Cache\CacheManager;
use Neos\Flow\Security\Authentication\AuthenticationProviderManager;
use Neos\Flow\Security\Authentication\Token\BearerToken;
use Neos\Flow\Security\Authentication\TokenAndProviderFactoryInterface;
use Neos\Flow\Security\Authentication\TokenInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Model\User;
use Neos\Party\Domain\Service\PartyService;
use Neos\Utility\ObjectAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security\EditorAccessTestCase;

/**
 * The MCP endpoint of Editor access over HTTP, as Claude calls it: Streamable HTTP with a Bearer access token.
 */
class McpEndpointTest extends EditorAccessTestCase
{
    protected $testableHttpEnabled = true;

    private const ENDPOINT = 'http://localhost/neos/mcp/server';
    private const RESOURCE = 'https://neos.test/neos/mcp/server';
    private const METADATA_URL = 'https://neos.test/.well-known/oauth-protected-resource/neos/mcp/server';
    private const PROTOCOL_VERSION = '2025-06-18';

    /** @var array<string, mixed>|null */
    private ?array $originalSettings = null;

    /** @var list<array{object, mixed}> */
    private array $originalEntryPoints = [];

    /** @var array<class-string, int> */
    private array $originalStrategies = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->createUser('other', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->setInterfaceLanguage('editor', 'nl');
        $this->browser->setFollowRedirects(false);
        $this->objectManager->get(CacheManager::class)->getCache('UpAssist_Neos_Mcp_Sessions')->flush();

        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        $this->originalSettings = ObjectAccess::getProperty($configuration, 'settings', true);

        // Testing context: the TestingProvider matches every request and has an entry point of its own (a redirect),
        // and "anyToken" never asks for authentication. Production (Neos) has no such provider and uses "oneToken".
        $this->resetTokens();
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            if ($token->getAuthenticationProviderName() === 'TestingProvider') {
                $this->originalEntryPoints[] = [$token, ObjectAccess::getProperty($token, 'entryPoint', true)];
                ObjectAccess::setProperty($token, 'entryPoint', null, true);
            }
        }
        foreach ([AuthenticationProviderManager::class, SecurityContext::class] as $className) {
            $object = $this->objectManager->get($className);
            $this->originalStrategies[$className] = ObjectAccess::getProperty($object, 'authenticationStrategy', true);
            ObjectAccess::setProperty($object, 'authenticationStrategy', SecurityContext::AUTHENTICATE_ONE_TOKEN, true);
        }
    }

    public function tearDown(): void
    {
        $this->resetTokens();
        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        ObjectAccess::setProperty($configuration, 'settings', $this->originalSettings, true);
        foreach ($this->originalStrategies as $className => $strategy) {
            $object = $this->objectManager->get($className);
            ObjectAccess::setProperty($object, 'authenticationStrategy', $strategy, true);
        }
        foreach ($this->originalEntryPoints as [$token, $entryPoint]) {
            ObjectAccess::setProperty($token, 'entryPoint', $entryPoint, true);
        }
        parent::tearDown();
    }

    // ---- authorization -----------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function testNoTokenGives401WithResourceMetadataChallenge(): void
    {
        $response = $this->mcp(null, $this->initializeMessage());

        self::assertSame(401, $response->getStatusCode(), (string)$response->getBody());
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringStartsWith('Bearer ', $challenge);
        // from editorAccess.resourceUrl, never from the Host header (the request went to localhost)
        self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $challenge);
        self::assertStringNotContainsString('localhost', $challenge);
        self::assertStringNotContainsString('error=', $challenge, 'no credentials: a plain challenge (RFC 6750 section 3.1)');
        self::assertFalse($response->hasHeader('Location'));
        self::assertFalse($response->hasHeader('Mcp-Session-Id'));
    }

    /**
     * @test
     */
    public function invalidOrExpiredTokenGives401InvalidTokenChallenge(): void
    {
        $expired = $this->issueToken('editor', 'at-old', '-5 minutes');
        $this->persistAndForget();

        foreach (['garbage.token.value' => 'invalid', $expired => 'expired'] as $token => $reason) {
            $response = $this->mcp($token, $this->initializeMessage());
            self::assertSame(401, $response->getStatusCode(), $reason);
            $challenge = $response->getHeaderLine('WWW-Authenticate');
            self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $challenge, $reason);
            self::assertStringContainsString('error="invalid_token"', $challenge, $reason);
            self::assertStringContainsString('error_description="' . $reason . '"', $challenge, $reason);
        }
    }

    /**
     * @test
     */
    public function nonBearerAuthorizationGives401Challenge(): void
    {
        $response = $this->mcp(null, $this->initializeMessage(), ['Authorization' => 'Basic ' . base64_encode('editor:secret')]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $response->getHeaderLine('WWW-Authenticate'));
    }

    /**
     * @test
     */
    public function developerTokenAndXMcpTokenAreNoEditorAccess(): void
    {
        $response = $this->mcp('functional-test-token', $this->initializeMessage());
        self::assertSame(401, $response->getStatusCode());

        $response = $this->mcp(null, $this->initializeMessage(), ['X-MCP-Token' => 'functional-test-token']);
        self::assertSame(401, $response->getStatusCode());

        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $response = $this->mcp(null, $this->initializeMessage(), ['X-MCP-Token' => $jwt]);
        self::assertSame(401, $response->getStatusCode(), 'no X-MCP-Token fallback for Editor access');
    }

    /**
     * @test
     */
    public function tokenOfAccountWithoutTheRoleGives403(): void
    {
        $jwt = $this->issueToken('plain');
        $this->persistAndForget();

        $response = $this->mcp($jwt, $this->initializeMessage());

        self::assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringContainsString('error="insufficient_scope"', $challenge);
        self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $challenge);
        self::assertStringNotContainsString('serverInfo', (string)$response->getBody());
    }

    /**
     * @test
     */
    public function roleRemovedAfterIssuingGives403(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        self::assertSame(200, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());

        $account = $this->account('editor');
        $account->setRoles([$this->objectManager->get(\Neos\Flow\Security\Policy\PolicyService::class)->getRole('Neos.Neos:Editor')]);
        $this->objectManager->get(\Neos\Flow\Security\AccountRepository::class)->update($account);
        $this->persistAndForget();

        self::assertSame(403, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());
    }

    /**
     * The policy is the outer gate (the endpoint and the SDK check again, so a mistake here would not show above).
     *
     * @test
     */
    public function handleActionIsOnlyInTheEditorAccessTarget(): void
    {
        $policyService = $this->objectManager->get(\Neos\Flow\Security\Policy\PolicyService::class);
        $matcher = static fn (string $target): string => $policyService->getPrivilegeTargetByIdentifier($target)->getMatcher();

        self::assertStringContainsString('McpServerController->handleAction()', $matcher('UpAssist.Neos.Mcp:EditorAccess'));
        self::assertStringNotContainsString('McpServerController', $matcher('UpAssist.Neos.Mcp:EditorAccessLogin'));
        self::assertStringNotContainsString('handle', $matcher('UpAssist.Neos.Mcp:EditorAccessPublic'));
        self::assertStringContainsString('McpServerController->protectedResourceMetadataAction()', $matcher('UpAssist.Neos.Mcp:EditorAccessPublic'));
    }

    // ---- protected resource metadata ---------------------------------------------------------------------------

    /**
     * @test
     */
    public function testProtectedResourceMetadataBothPaths(): void
    {
        foreach (['http://localhost/.well-known/oauth-protected-resource', 'http://localhost/.well-known/oauth-protected-resource/neos/mcp/server'] as $uri) {
            $this->resetTokens();
            $response = $this->browser->request($uri, 'GET');

            self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getBody());
            self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), $uri);
            $metadata = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(self::RESOURCE, $metadata['resource'], $uri);
            self::assertSame(['https://neos.test'], $metadata['authorization_servers'], $uri);
            self::assertSame(['neos:read', 'neos:write', 'neos:publish'], $metadata['scopes_supported'], $uri);
            self::assertSame(['header'], $metadata['bearer_methods_supported'], $uri);
        }
    }

    /**
     * @test
     */
    public function metadataComesFromConfigurationNotFromHost(): void
    {
        $response = $this->browser->request('http://evil.example/.well-known/oauth-protected-resource/neos/mcp/server', 'GET');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::RESOURCE, json_decode((string)$response->getBody(), true)['resource']);
        self::assertStringNotContainsString('evil.example', (string)$response->getBody());
    }

    // ---- MCP -------------------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function testInitializeReturnsServerInfoAndInstructions(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        $response = $this->mcp($jwt, $this->initializeMessage());

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertNotSame('', $response->getHeaderLine('Mcp-Session-Id'));
        $result = $this->jsonRpcResult($response, 1);
        self::assertSame('UpAssist.Neos.Mcp', $result['serverInfo']['name']);
        self::assertNotSame('', $result['serverInfo']['version']);
        self::assertSame(
            "Dit is redacteurtoegang tot Neos voor Editor Tester (rollen: Editor, AI assistant (Editor access)). "
            . "Wijzigingen komen in de AI-workspace '" . $this->workspaceName('editor') . "'. "
            . 'De redacteur bekijkt ze in de Neos UI door naar die workspace te wisselen. '
            . 'Publiceer alleen als de gebruiker daar expliciet om vraagt.',
            $result['instructions']
        );
    }

    /**
     * @test
     */
    public function instructionsFollowTheInterfaceLanguageOfTheUser(): void
    {
        $this->setInterfaceLanguage('editor', 'en');
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        $result = $this->jsonRpcResult($this->mcp($jwt, $this->initializeMessage()), 1);

        self::assertSame(
            "This is editor access to Neos for Editor Tester (roles: Editor, AI assistant (Editor access)). "
            . "Changes go to the AI workspace '" . $this->workspaceName('editor') . "'. "
            . 'The editor reviews them in the Neos UI by switching to that workspace. '
            . 'Only publish when the user explicitly asks for it.',
            $result['instructions']
        );
    }

    /**
     * @test
     */
    public function testToolsListIsEmptyRegistryForNow(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);

        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertSame([], $this->jsonRpcResult($response, 2)['tools']);
    }

    /**
     * @test
     */
    public function testSessionSurvivesAcrossRequests(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);

        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertArrayHasKey('tools', $this->jsonRpcResult($response, 2));

        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->jsonRpcResult($response, 3));

        $unknown = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], ['Mcp-Session-Id' => '3f1b8f4e-1b2c-4d5e-8f90-123456789abc']);
        self::assertSame(404, $unknown->getStatusCode());
    }

    /**
     * @test
     */
    public function sessionCannotBeUsedWithTheTokenOfAnotherAccount(): void
    {
        $editorJwt = $this->issueToken('editor', 'at-editor');
        $otherJwt = $this->issueToken('other', 'at-other');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($editorJwt);

        $response = $this->mcp($otherJwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);

        self::assertSame(404, $response->getStatusCode(), (string)$response->getBody());
        self::assertStringNotContainsString('"tools"', (string)$response->getBody());

        $response = $this->mcp($otherJwt, null, ['Mcp-Session-Id' => $sessionId], 'DELETE');
        self::assertSame(404, $response->getStatusCode(), 'another account cannot end the session either');

        // the session itself is untouched for its own account
        $response = $this->mcp($editorJwt, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @test
     */
    public function deleteEndsTheSession(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);

        self::assertSame(200, $this->mcp($jwt, null, ['Mcp-Session-Id' => $sessionId], 'DELETE')->getStatusCode());
        self::assertSame(404, $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId])->getStatusCode());
    }

    /**
     * @test
     */
    public function getWithoutTokenGets401AndWithTokenIsAnswered(): void
    {
        self::assertSame(401, $this->mcp(null, null, [], 'GET')->getStatusCode());

        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        // no standalone SSE stream: 405, as the SDK answers it
        self::assertSame(405, $this->mcp($jwt, null, [], 'GET')->getStatusCode());
    }

    // ---- availability ------------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function disabledGives404EvenWithAValidToken(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $this->setSetting('enabled', false);

        self::assertSame(404, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());
        self::assertSame(404, $this->mcp(null, $this->initializeMessage())->getStatusCode());
        self::assertSame(404, $this->browser->request('http://localhost/.well-known/oauth-protected-resource', 'GET')->getStatusCode());
    }

    /**
     * @test
     */
    public function misconfiguredGives503Json(): void
    {
        $this->setSetting('resourceUrl', 'http://neos.test/neos/mcp/server');

        foreach ([$this->mcp(null, $this->initializeMessage()), $this->browser->request('http://localhost/.well-known/oauth-protected-resource', 'GET')] as $response) {
            self::assertSame(503, $response->getStatusCode());
            self::assertSame(['error' => 'editor_access_misconfigured', 'missing' => ['resourceUrl']], json_decode((string)$response->getBody(), true));
        }
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function initializeMessage(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'claude-ai', 'version' => '0.1.0'],
            ],
        ];
    }

    private function initializedSession(string $jwt): string
    {
        $response = $this->mcp($jwt, $this->initializeMessage());
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $sessionId = $response->getHeaderLine('Mcp-Session-Id');
        self::assertNotSame('', $sessionId);
        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(202, $response->getStatusCode(), (string)$response->getBody());
        return $sessionId;
    }

    /**
     * @param array<string, mixed>|null $message
     * @param array<string, string> $headers
     */
    private function mcp(?string $bearer, ?array $message, array $headers = [], string $method = 'POST'): ResponseInterface
    {
        $this->resetTokens();
        $request = $this->objectManager->get(ServerRequestFactoryInterface::class)->createServerRequest($method, self::ENDPOINT)
            ->withHeader('Accept', 'application/json, text/event-stream');
        if ($bearer !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $bearer);
        }
        if ($message !== null) {
            $request = $request->withHeader('Content-Type', 'application/json')
                ->withBody(Utils::streamFor(json_encode($message, JSON_THROW_ON_ERROR)));
        }
        if (isset($headers['Mcp-Session-Id'])) {
            $request = $request->withHeader('Mcp-Protocol-Version', self::PROTOCOL_VERSION);
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $this->browser->sendRequest($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonRpcResult(ResponseInterface $response, int $id): array
    {
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $message = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($id, $message['id'] ?? null, (string)$response->getBody());
        self::assertArrayHasKey('result', $message, (string)$response->getBody());
        return $message['result'];
    }

    /**
     * The token objects (and BearerToken's credentials) live in a singleton for the whole test run; in production
     * every request builds them anew.
     */
    private function resetTokens(): void
    {
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            $token->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
            if ($token instanceof BearerToken) {
                ObjectAccess::setProperty($token, 'credentials', ['bearer' => ''], true);
            }
        }
        $this->objectManager->get(SecurityContext::class)->clearContext();
    }

    private function setSetting(string $key, mixed $value): void
    {
        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        $settings = ObjectAccess::getProperty($configuration, 'settings', true);
        $settings[$key] = $value;
        ObjectAccess::setProperty($configuration, 'settings', $settings, true);
    }

    private function setInterfaceLanguage(string $username, string $language): void
    {
        $user = $this->user($username);
        $user->getPreferences()->setInterfaceLanguage($language);
        $this->objectManager->get(\Neos\Party\Domain\Repository\PartyRepository::class)->update($user);
        $this->persistenceManager->persistAll();
    }

    private function user(string $username): User
    {
        $user = $this->objectManager->get(PartyService::class)->getAssignedPartyOfAccount($this->account($username));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    private function workspaceName(string $username): string
    {
        return 'mcp-' . substr(hash('sha256', $this->persistenceManager->getIdentifierByObject($this->user($username))), 0, 24);
    }
}
