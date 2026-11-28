<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use GuzzleHttp\Psr7\Utils;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Cache\CacheManager;
use Neos\Flow\Security\Authentication\AuthenticationProviderManager;
use Neos\Flow\Security\Authentication\Token\BearerToken;
use Neos\Flow\Security\Authentication\TokenAndProviderFactoryInterface;
use Neos\Flow\Security\Authentication\TokenInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Party\Domain\Service\PartyService;
use Neos\Utility\ObjectAccess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security\EditorAccessTestCase;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryFixture;
use UpAssist\Neos\Mcp\Tests\Functional\Support\TestingDatabaseGuard;

/**
 * Calls the MCP endpoint of Editor access over HTTP, as Claude does: Streamable HTTP with a Bearer access token.
 *
 * Security is real during a request: every request starts with a cleared security context (authorization checks on),
 * and the Flow provider authenticates the token. Test code that sets up or inspects content outside of a request uses
 * withoutChecks().
 *
 * Tests that need content call createSites() (Neos 9: the content repository fixture of ContentRepositoryTestCase,
 * which needs the MySQL/MariaDB Testing database).
 */
abstract class McpTestCase extends EditorAccessTestCase
{
    use ContentRepositoryFixture;

    /** A page of test-site nobody may edit (Testing Policy: EditNodePrivilege on the subtree tag "locked"). */
    public const LOCKED_ID = 'mcp-test-locked';
    public const LOCKED_MAIN_ID = 'mcp-test-locked-main';
    public const LOCKED_TAG = 'locked';

    private bool $contentWasSetUp = false;
    protected $testableHttpEnabled = true;

    protected const ENDPOINT = 'http://localhost/neos/mcp/server';
    protected const RESOURCE = 'https://neos.test/neos/mcp/server';
    protected const RESOURCE_HOST = 'neos.test';
    protected const METADATA_URL = 'https://neos.test/.well-known/oauth-protected-resource/neos/mcp/server';
    protected const PROTOCOL_VERSION = '2025-06-18';

    /** @var array<string, mixed>|null */
    private ?array $originalSettings = null;

    /** @var list<array{object, mixed}> */
    private array $originalEntryPoints = [];

    /** @var array<class-string, int> */
    private array $originalStrategies = [];

    public function setUp(): void
    {
        parent::setUp();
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
        if ($this->contentWasSetUp) {
            $this->resetContentRuntimeState();
        }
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

    // ---- MCP over HTTP -----------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    protected function initializeMessage(): array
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

    protected function initializedSession(string $jwt): string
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
    protected function mcp(?string $bearer, ?array $message, array $headers = [], string $method = 'POST', string $scheme = 'Bearer'): ResponseInterface
    {
        $this->resetTokens();
        $request = $this->objectManager->get(ServerRequestFactoryInterface::class)->createServerRequest($method, self::ENDPOINT)
            ->withHeader('Accept', 'application/json, text/event-stream');
        if ($bearer !== null) {
            $request = $request->withHeader('Authorization', $scheme . ' ' . $bearer);
        }
        if ($message !== null) {
            $request = $request->withHeader('Content-Type', 'application/json')
                ->withBody(Utils::streamFor(json_encode($message, JSON_THROW_ON_ERROR)));
        }
        if (isset($headers['Mcp-Session-Id'])) {
            $request = $request->withHeader('Mcp-Protocol-Version', self::PROTOCOL_VERSION);
        }
        // the host of editorAccess.resourceUrl, as behind the site's own domain (the URI stays localhost for routing)
        $request = $request->withHeader('Host', self::RESOURCE_HOST);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $this->browser->sendRequest($request);
        $this->resetTokens();
        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    protected function jsonRpcResult(ResponseInterface $response, int $id): array
    {
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), (string)$response->getBody());
        $message = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($id, $message['id'] ?? null, (string)$response->getBody());
        self::assertArrayHasKey('result', $message, (string)$response->getBody());
        return $message['result'];
    }

    /**
     * The whole JSON-RPC message of a tools/call (result or error), after asserting HTTP 200.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function callToolMessage(string $jwt, string $sessionId, string $name, array $arguments = [], int $id = 10): array
    {
        $response = $this->mcp($jwt, [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments],
        ], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode(), $name . ': ' . $response->getBody());
        $message = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($id, $message['id'] ?? null, (string)$response->getBody());
        return $message;
    }

    /**
     * The CallToolResult of a tools/call: ['content' => [...], 'isError' => bool].
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function callTool(string $jwt, string $sessionId, string $name, array $arguments = [], int $id = 10): array
    {
        $message = $this->callToolMessage($jwt, $sessionId, $name, $arguments, $id);
        self::assertArrayHasKey('result', $message, json_encode($message));
        return $message['result'];
    }

    /**
     * The JSON a successful tool call answered with.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    protected function callToolForData(string $jwt, string $sessionId, string $name, array $arguments = []): array
    {
        $result = $this->callTool($jwt, $sessionId, $name, $arguments);
        self::assertFalse($result['isError'] ?? false, $name . ': ' . json_encode($result));
        return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $result
     */
    protected static function errorText(array $result): string
    {
        self::assertTrue($result['isError'] ?? false, 'expected a tool error: ' . json_encode($result));
        return (string)$result['content'][0]['text'];
    }

    /**
     * The token objects (and BearerToken's credentials) live in a singleton for the whole test run; in production
     * every request builds them anew.
     */
    protected function resetTokens(): void
    {
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            $token->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
            if ($token instanceof BearerToken) {
                ObjectAccess::setProperty($token, 'credentials', ['bearer' => ''], true);
            }
        }
        $this->objectManager->get(SecurityContext::class)->clearContext();
    }

    protected function setSetting(string $key, mixed $value): void
    {
        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        $settings = ObjectAccess::getProperty($configuration, 'settings', true);
        $settings[$key] = $value;
        ObjectAccess::setProperty($configuration, 'settings', $settings, true);
    }

    // ---- users and content ------------------------------------------------------------------------------------

    protected function setInterfaceLanguage(string $username, string $language): void
    {
        $user = $this->user($username);
        $user->getPreferences()->setInterfaceLanguage($language);
        $this->objectManager->get(\Neos\Party\Domain\Repository\PartyRepository::class)->update($user);
        $this->persistenceManager->persistAll();
    }

    protected function user(string $username): User
    {
        $user = $this->objectManager->get(PartyService::class)->getAssignedPartyOfAccount($this->account($username));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    protected function workspaceName(string $username): string
    {
        return 'mcp-' . substr(hash('sha256', $this->persistenceManager->getIdentifierByObject($this->user($username))), 0, 24);
    }

    /**
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    protected function withoutChecks(\Closure $callback): mixed
    {
        $result = null;
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($callback, &$result) {
            $result = $callback();
        });
        return $result;
    }

    /**
     * The content repository fixture (ContentRepositoryFixture): sites "test-site" (default) and "second-site", in
     * the live workspace. Neos 9 version of the Neos 8 fixture with "site-a" and "site-b": test-site also has a page
     * "locked" (subtree tag "locked", see the Testing Policy: nobody may edit it). A personal workspace user-<name>
     * (owned by that user, base live) for each given user.
     *
     * @param list<string> $personalWorkspacesFor
     */
    protected function createSites(array $personalWorkspacesFor = []): void
    {
        TestingDatabaseGuard::assertSafe();
        $this->contentWasSetUp = true;
        $this->setUpContentFixture();
        $this->withoutChecks(function () use ($personalWorkspacesFor): void {
            $origin = OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS);
            $this->createDocument(self::LOCKED_ID, self::SITE_ID, 'locked', 'Locked', self::LOCKED_MAIN_ID, $origin);
            $this->contentRepository()->handle(TagSubtree::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString(self::LOCKED_ID),
                $origin->toDimensionSpacePoint(),
                NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
                SubtreeTag::fromString(self::LOCKED_TAG)
            ));
            foreach ($personalWorkspacesFor as $username) {
                $this->objectManager->get(WorkspaceService::class)->createPersonalWorkspace(
                    $this->contentRepositoryId(),
                    WorkspaceName::fromString('user-' . $username),
                    WorkspaceTitle::fromString('user-' . $username),
                    WorkspaceDescription::createEmpty(),
                    WorkspaceName::forLive(),
                    $this->user($username)->getId()
                );
            }
        });
        $this->persistAndForget();
    }

    /**
     * The title of a node in a workspace, read in the given dimensions (default: those of test-site); null when the
     * node does not exist there.
     *
     * @param array<string, string> $dimensions
     */
    protected function titleIn(string $workspace, string $nodeAggregateId, array $dimensions = self::DEFAULT_DIMENSIONS): ?string
    {
        return $this->withoutChecks(function () use ($workspace, $nodeAggregateId, $dimensions): ?string {
            $contentRepository = $this->contentRepository();
            if ($contentRepository->findWorkspaceByName(WorkspaceName::fromString($workspace)) === null) {
                return null;
            }
            $title = $contentRepository->getContentSubgraph(WorkspaceName::fromString($workspace), DimensionSpacePoint::fromArray($dimensions))
                ->findNodeById(NodeAggregateId::fromString($nodeAggregateId))
                ?->getProperty('title');
            return is_string($title) ? $title : null;
        });
    }

    /**
     * The number of pending changes of a workspace (all sites, all dimensions).
     */
    protected function pendingIn(string $workspace): int
    {
        return $this->withoutChecks(fn (): int => $this->objectManager->get(ContentReadService::class)->listPendingChanges($workspace, null)['count'] ?? 0);
    }
}
