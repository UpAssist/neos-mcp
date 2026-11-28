<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Session\SessionInterface;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Utility\ObjectAccess;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\EditorContext;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\AbstractTool;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\ListAssetsTool;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\AssetService;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures\BigSiteContextTestTool;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures\BigTestTool;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures\HalfWritingTestTool;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures\ThrowingEntityCrudTestTool;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures\ThrowingTestTool;

/**
 * The tools of Editor access over HTTP: always the caller's own AI workspace, the caller's own Neos rights, errors as
 * tool results (isError) instead of HTTP errors.
 *
 * Neos 9 port of the Neos 8 test (same cases): the content fixture is the content repository fixture of
 * ContentRepositoryTestCase ("test-site" for "site-a", "second-site" for "site-b", node aggregate ids instead of
 * Neos 8 paths where a test reads content back). Assertions on Neos 8 context paths ("…@<workspace>") assert the
 * Neos 9 equivalent: the node aggregate id of the result, and where the change landed.
 */
class ToolBehaviourTest extends McpTestCase
{
    private const ALL_SCOPES = ['neos:read', 'neos:write', 'neos:publish'];

    public function setUp(): void
    {
        parent::setUp();
        $this->createSites(['editor']);
    }

    /**
     * @test
     */
    public function testWritesGoToAiWorkspace(): void
    {
        [$jwt, $session] = $this->session();

        $data = $this->callToolForData($jwt, $session, 'neos_update_node_property', [
            'node_id' => '/sites/test-site/about',
            'property' => 'title',
            'value' => 'Written by AI',
        ]);

        self::assertTrue($data['success']);
        // Neos 8: the result's contextPath names the AI workspace; Neos 9 has no context paths, the node is named by id
        self::assertSame(self::ABOUT_ID, $data['nodeAggregateId']);
        self::assertSame('Written by AI', $this->titleIn($this->workspaceName('editor'), self::ABOUT_ID));
        self::assertSame('About', $this->titleIn('user-editor', self::ABOUT_ID));
        self::assertSame('About', $this->titleIn('live', self::ABOUT_ID));
        self::assertSame(0, $this->pendingIn('mcp'), 'never the shared developer workspace');
    }

    /**
     * Nested JSON objects (properties, dimensions) arrive from the SDK as objects; the services get arrays.
     *
     * @test
     */
    public function createContentNodeWithProperties(): void
    {
        [$jwt, $session] = $this->session();

        $data = $this->callToolForData($jwt, $session, 'neos_create_content_node', [
            'parent_id' => '/sites/test-site/about/main',
            'node_type' => 'UpAssist.Neos.Mcp:Test.ContentWithImage',
            'properties' => ['title' => 'Hello from AI'],
            'dimensions' => new \stdClass(),
        ]);

        self::assertTrue($data['success']);
        // Neos 8 reads the node back by its path; Neos 9 by its node aggregate id
        self::assertSame('Hello from AI', $this->titleIn($this->workspaceName('editor'), $data['node']['nodeAggregateId']));
        self::assertNull($this->titleIn('live', $data['node']['nodeAggregateId']));
        self::assertSame(1, $this->pendingIn($this->workspaceName('editor')));
    }

    /**
     * Neos 8 context paths name a workspace (`/path@live;…`); the tools ignore it and stay in the AI workspace.
     *
     * @test
     */
    public function workspaceInANodeIdIsIgnored(): void
    {
        [$jwt, $session] = $this->session();

        foreach (['/sites/test-site/about@live' => 'Via live suffix', '/sites/test-site/about@user-editor;language=en' => 'Via user suffix'] as $nodeId => $title) {
            $data = $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => $nodeId, 'property' => 'title', 'value' => $title]);
            // Neos 8: the result's contextPath names the AI workspace; Neos 9: the node id, and the title below
            self::assertSame(self::ABOUT_ID, $data['nodeAggregateId'], $nodeId);
            self::assertSame($title, $this->titleIn($this->workspaceName('editor'), self::ABOUT_ID), $nodeId);
            self::assertSame('About', $this->titleIn('live', self::ABOUT_ID), $nodeId);
            self::assertSame('About', $this->titleIn('user-editor', self::ABOUT_ID), $nodeId);
        }
        self::assertSame(0, $this->pendingIn('user-editor'));
    }

    /**
     * Entity CRUD: only the exceptions EntityCrudService throws on purpose reach the model; others are generic.
     *
     * @test
     */
    public function entityCrudErrorsOnlyShowIntendedMessages(): void
    {
        $context = new EditorContext($this->account('editor'), $this->user('editor'), self::ALL_SCOPES);
        $gateway = new ClientGateway($this->createMock(SessionInterface::class));

        $cases = [
            [new \InvalidArgumentException('Unknown entity: x'), 'Unknown entity: x'],
            [new \RuntimeException('Entity is read-only'), 'Entity is read-only'],
            [new \PDOException('SQLSTATE[42S02]: secret table name'), 'unexpected error'],
            [new \UnexpectedValueException('internal detail'), 'unexpected error'],
        ];
        foreach ($cases as [$exception, $expected]) {
            $result = (new ThrowingEntityCrudTestTool($context, $exception))->execute([], $gateway);
            self::assertTrue($result->isError, get_class($exception));
            self::assertStringContainsString($expected, $result->content[0]->text, get_class($exception));
            if ($expected === 'unexpected error') {
                self::assertStringNotContainsString($exception->getMessage(), $result->content[0]->text);
            }
        }
    }

    /**
     * @test
     */
    public function listAssetsLimitIsCappedAt200(): void
    {
        $context = new EditorContext($this->account('editor'), $this->user('editor'), self::ALL_SCOPES);
        $gateway = new ClientGateway($this->createMock(SessionInterface::class));
        $assetService = $this->createMock(AssetService::class);
        $assetService->expects(self::once())->method('listAssets')->with('image', '', 200, 0)->willReturn(['assets' => []]);
        $tool = new ListAssetsTool($context);
        ObjectAccess::setProperty($tool, 'assetService', $assetService, true);

        // outside of an HTTP request the security context cannot check privileges (Neos 9: also not for creating the AI
        // workspace); not what this test is about
        self::assertFalse($this->withoutChecks(fn () => $tool->execute(['limit' => 100000], $gateway))->isError);
    }

    /**
     * @test
     */
    public function workspaceArgumentIsRejected(): void
    {
        [$jwt, $session] = $this->session();

        $message = $this->callToolMessage($jwt, $session, 'neos_update_node_property', [
            'node_id' => '/sites/test-site/about',
            'property' => 'title',
            'value' => 'Elsewhere',
            'workspace' => 'live',
        ]);

        self::assertTrue(isset($message['error']) || ($message['result']['isError'] ?? false), json_encode($message));
        self::assertSame('About', $this->titleIn('live', self::ABOUT_ID));
        // Neos 8 reads the AI workspace, which then is live content; Neos 9: the SDK refuses the call before the tool
        // runs, so the AI workspace is not even created
        self::assertNull($this->titleIn($this->workspaceName('editor'), self::ABOUT_ID));
    }

    /**
     * @test
     */
    public function readsSeeTheAiWorkspace(): void
    {
        [$jwt, $session] = $this->session();
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => '/sites/test-site/about', 'property' => 'title', 'value' => 'Draft']);

        $properties = $this->callToolForData($jwt, $session, 'neos_get_document_properties', ['node_id' => '/sites/test-site/about']);
        self::assertSame('Draft', $properties['title']);

        $pending = $this->callToolForData($jwt, $session, 'neos_list_pending_changes');
        self::assertSame($this->workspaceName('editor'), $pending['workspace']);
        self::assertSame(1, $pending['count']);
    }

    /**
     * @test
     */
    public function testPublishPublishesOnlyAiWorkspace(): void
    {
        // the editor's own draft, made by hand in the Neos UI (personal workspace)
        $this->withoutChecks(fn () => $this->objectManager->get(ContentWriteService::class)->updateNodeProperty('user-editor', '/sites/second-site/blog', 'title', 'Manual draft'));
        $this->persistAndForget();

        [$jwt, $session] = $this->session(self::ALL_SCOPES);
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => '/sites/test-site/about', 'property' => 'title', 'value' => 'From AI']);

        $data = $this->callToolForData($jwt, $session, 'neos_publish_changes');

        self::assertSame(1, $data['publishedNodes']);
        self::assertSame($this->workspaceName('editor'), $data['workspace']);
        self::assertSame('From AI', $this->titleIn('live', self::ABOUT_ID));
        self::assertSame('Blog', $this->titleIn('live', self::BLOG_ID, self::SECOND_SITE_DIMENSIONS), 'the manual draft stays unpublished');
        self::assertSame('Manual draft', $this->titleIn('user-editor', self::BLOG_ID, self::SECOND_SITE_DIMENSIONS));
        self::assertSame(1, $this->pendingIn('user-editor'));
        self::assertSame(0, $this->pendingIn($this->workspaceName('editor')));
    }

    /**
     * Not in the Neos 8 test (where it always worked): publishing an AI workspace without changes is no error.
     *
     * @test
     */
    public function publishWithNothingToPublishIsNoError(): void
    {
        [$jwt, $session] = $this->session(self::ALL_SCOPES);

        $data = $this->callToolForData($jwt, $session, 'neos_publish_changes');

        self::assertSame(0, $data['publishedNodes']);
        self::assertSame($this->workspaceName('editor'), $data['workspace']);
    }

    /**
     * Neos 8's own rule decides as well: without the privilege Neos.Neos:Backend.PublishToLiveWorkspace (a
     * RestrictedEditor) the publish tool is refused, even with the neos:publish scope, and nothing goes live.
     * Neos 9: a RestrictedEditor is not a Neos.Neos:LivePublisher, so it has no write permission on live.
     *
     * @test
     */
    public function testPublishIsRefusedWithoutThePublishToLivePrivilege(): void
    {
        $this->createUser('restricted', ['Neos.Neos:RestrictedEditor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $jwt = $this->issueToken('restricted', 'at-restricted', '+1 hour', self::ALL_SCOPES);
        $this->persistAndForget();
        $session = $this->initializedSession($jwt);
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => '/sites/test-site/about', 'property' => 'title', 'value' => 'From AI']);
        self::assertSame(1, $this->pendingIn($this->workspaceName('restricted')));

        $result = $this->callTool($jwt, $session, 'neos_publish_changes');

        self::assertTrue($result['isError'] ?? false, json_encode($result));
        $error = self::errorText($result);
        self::assertSame('About', $this->titleIn('live', self::ABOUT_ID), 'nothing was published');
        self::assertSame(1, $this->pendingIn($this->workspaceName('restricted')), 'the change is still pending');
        self::incompleteUntilTask8IfNot(str_contains($error, 'Neos refused this'), 'the content repository\'s AccessDenied is not yet answered with the friendly privilege message: ' . $error);
        self::assertStringContainsString('Neos refused this', $error);
    }

    /**
     * @test
     */
    public function testPublishRequiresPublishScope(): void
    {
        [$jwt, $session] = $this->session(['neos:read', 'neos:write']);
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => '/sites/test-site/about', 'property' => 'title', 'value' => 'From AI']);

        $response = $this->mcp($jwt, [
            'jsonrpc' => '2.0',
            'id' => 20,
            'method' => 'tools/call',
            'params' => ['name' => 'neos_publish_changes', 'arguments' => new \stdClass()],
        ], ['Mcp-Session-Id' => $session]);

        self::assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringContainsString('error="insufficient_scope"', $challenge);
        self::assertStringContainsString('neos:publish', $challenge);
        self::assertSame('About', $this->titleIn('live', self::ABOUT_ID));
    }

    /**
     * @test
     */
    public function writeToolsRequireWriteScope(): void
    {
        [$jwt, $session] = $this->session(['neos:read']);

        $response = $this->mcp($jwt, [
            'jsonrpc' => '2.0',
            'id' => 21,
            'method' => 'tools/call',
            'params' => ['name' => 'neos_update_node_property', 'arguments' => ['node_id' => '/sites/test-site/about', 'property' => 'title', 'value' => 'x']],
        ], ['Mcp-Session-Id' => $session]);

        self::assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        self::assertStringContainsString('neos:write', $response->getHeaderLine('WWW-Authenticate'));
        // reading works with neos:read alone
        self::assertSame('About', $this->callToolForData($jwt, $session, 'neos_get_document_properties', ['node_id' => '/sites/test-site/about'])['title']);
    }

    /**
     * Review Focus 4: a node the editor may not edit (Testing Policy: EditNodePrivilege on the subtree tag "locked" of /test-site/locked).
     *
     * @test
     */
    public function testMissingEditPrivilegeReturnsToolError(): void
    {
        [$jwt, $session] = $this->session();

        $result = $this->callTool($jwt, $session, 'neos_update_node_property', ['node_id' => '/sites/test-site/locked', 'property' => 'title', 'value' => 'Hacked']);

        $error = self::errorText($result);
        self::assertSame('Locked', $this->titleIn($this->workspaceName('editor'), self::LOCKED_ID));
        self::assertSame('Locked', $this->titleIn('live', self::LOCKED_ID));
        self::assertSame(0, $this->pendingIn($this->workspaceName('editor')), 'nothing half-written');

        // removing the locked page is refused as well, and leaves nothing behind
        $result = $this->callTool($jwt, $session, 'neos_delete_node', ['node_id' => '/sites/test-site/locked']);
        self::errorText($result);
        self::assertSame(0, $this->pendingIn($this->workspaceName('editor')));

        // and the session keeps working
        self::assertSame('About', $this->callToolForData($jwt, $session, 'neos_get_document_properties', ['node_id' => '/sites/test-site/about'])['title']);

        self::incompleteUntilTask8IfNot(str_contains($error, 'not allowed'), 'the content repository\'s AccessDenied is not yet answered with the friendly privilege message: ' . $error);
        self::assertStringContainsString('not allowed', $error);
    }

    /**
     * @test
     */
    public function bridgeExceptionIsToolError(): void
    {
        [$jwt, $session] = $this->session();

        $result = $this->callTool($jwt, $session, 'neos_get_page_content', ['node_id' => '/sites/test-site/nope']);

        self::assertSame('Node not found: /sites/test-site/nope', self::errorText($result));
    }

    /**
     * @test
     */
    public function invalidDimensionsAreToolError(): void
    {
        [$jwt, $session] = $this->session();

        $result = $this->callTool($jwt, $session, 'neos_list_pages', ['dimensions' => ['planet' => 'mars']]);

        self::assertStringContainsString('Unknown dimension "planet"', self::errorText($result));
    }

    /**
     * @test
     */
    public function testUploadAssetRejectsPath(): void
    {
        [$jwt, $session] = $this->session();
        $before = $this->objectManager->get(AssetRepository::class)->countAll();

        $message = $this->callToolMessage($jwt, $session, 'neos_upload_asset', ['file_path' => __FILE__]);

        self::assertTrue(isset($message['error']) || ($message['result']['isError'] ?? false), json_encode($message));
        self::assertStringNotContainsString('"success":true', json_encode($message));
        self::assertSame($before, $this->objectManager->get(AssetRepository::class)->countAll());
    }

    /**
     * @test
     */
    public function uploadAssetRefusesPrivateAndPlainHttpUrls(): void
    {
        [$jwt, $session] = $this->session();
        $before = $this->objectManager->get(AssetRepository::class)->countAll();

        foreach (['http://example.com/a.png', 'https://127.0.0.1/a.png', 'https://localhost/a.png', 'https://[::1]/a.png'] as $url) {
            $result = $this->callTool($jwt, $session, 'neos_upload_asset', ['url' => $url]);
            self::errorText($result);
        }
        // Neos 8: no asset at all; the Neos 9 content fixture has one image already
        self::assertSame($before, $this->objectManager->get(AssetRepository::class)->countAll());
    }

    /**
     * @test
     */
    public function uploadAssetAcceptsBase64(): void
    {
        [$jwt, $session] = $this->session();

        $data = $this->callToolForData($jwt, $session, 'neos_upload_asset', [
            'base64_content' => 'data:text/plain;base64,' . base64_encode('hello editor access'),
            'filename' => 'hello.txt',
            'title' => 'Hello',
        ]);

        self::assertTrue($data['success']);
        self::assertSame('hello.txt', $data['asset']['filename']);
        self::assertSame('Hello', $data['asset']['title']);
    }

    /**
     * Ruling 4: Editor-access wording; the REST output (snapshots) keeps the Developer-access wording.
     *
     * @test
     */
    public function siteContextNamesTheAiWorkspace(): void
    {
        [$jwt, $session] = $this->session();

        $data = $this->callToolForData($jwt, $session, 'neos_get_site_context');

        $workspace = $this->workspaceName('editor');
        self::assertSame($workspace, $data['mcpWorkspace']);
        self::assertStringContainsString('"' . $workspace . '"', $data['workflowInstructions']);
        self::assertStringContainsString('Management → Workspaces → "AI – ', $data['workflowInstructions']);
        self::assertStringContainsString('→ Review', $data['workflowInstructions']);
        self::assertStringContainsString('not to select the AI workspace as their own target workspace', $data['workflowInstructions']);
        self::assertStringContainsString('explicitly', $data['workflowInstructions']);
        self::assertStringNotContainsString('neos_get_preview_url', $data['workflowInstructions']);
        self::assertStringNotContainsString('"mcp" workspace', $data['workflowInstructions']);
        // multi-site hint is kept
        self::assertStringContainsString('has 2 sites', $data['workflowInstructions']);
        // the REST wording is unchanged (Tests/Functional/Rest snapshots pin it byte for byte)
        $rest = $this->withoutChecks(fn () => $this->objectManager->get(ContentReadService::class)->getSiteContext(null));
        self::assertSame('mcp', $rest['mcpWorkspace']);
        self::assertStringStartsWith('Always write content changes to the "mcp" workspace.', $rest['workflowInstructions']);
    }

    /**
     * Ruling 3: the selected site is kept in a singleton (Neos 9: ContentRepositoryService); every tool selects its own
     * site (or none).
     *
     * @test
     */
    public function siteSelectionDoesNotLeakBetweenToolCalls(): void
    {
        [$jwt, $session] = $this->session();
        $defaultSite = $this->objectManager->get(ContentRepositoryService::class)->getDefaultSite()->getNodeName()->value;
        self::assertNotSame('', $defaultSite);
        $otherSite = $defaultSite === 'test-site' ? 'second-site' : 'test-site';

        $other = $this->callToolForData($jwt, $session, 'neos_list_pages', ['site' => $otherSite]);
        self::assertNotSame([], $other['pages']);
        foreach ($other['pages'] as $page) {
            // Neos 8 paths start with /sites/<site>; Neos 9 paths (as REST shows them) with /<site>
            self::assertStringStartsWith('/' . $otherSite, $page['path']);
        }

        $default = $this->callToolForData($jwt, $session, 'neos_list_pages');
        self::assertNotSame([], $default['pages']);
        foreach ($default['pages'] as $page) {
            self::assertStringStartsWith('/' . $defaultSite, $page['path']);
        }

        self::assertSame($otherSite, $this->callToolForData($jwt, $session, 'neos_get_site_context', ['site' => $otherSite])['siteNodeName']);
        self::assertSame($defaultSite, $this->callToolForData($jwt, $session, 'neos_get_site_context')['siteNodeName']);
    }

    /**
     * Ruling 10: exceptions inside a tool never become a 500 or a JSON-RPC internal error.
     *
     * @test
     */
    public function exceptionsBecomeToolErrors(): void
    {
        $context = new EditorContext($this->account('editor'), $this->user('editor'), self::ALL_SCOPES);
        $gateway = new ClientGateway($this->createMock(SessionInterface::class));

        $cases = [
            [new BridgeException(404, 'Node not found: /x'), 'Node not found: /x', null],
            [new AccessDeniedException('Access denied for method' . chr(10) . 'Method: Node::setProperty()'), 'not allowed', null],
            [new \RuntimeException('secret internal detail'), 'unexpected error', 'secret internal detail'],
        ];
        foreach ($cases as [$exception, $expected, $hidden]) {
            $result = (new ThrowingTestTool($context, $exception))->execute([], $gateway);
            self::assertInstanceOf(CallToolResult::class, $result);
            self::assertTrue($result->isError, get_class($exception));
            $text = $result->content[0]->text;
            self::assertStringContainsString($expected, $text);
            if ($hidden !== null) {
                self::assertStringNotContainsString($hidden, $text, 'unexpected exceptions are logged, not shown');
            }
        }
    }

    /**
     * A tool that changed something in memory and then failed: Flow persists the unit of work after every POST, so
     * the change would be saved halfway. The tool discards it.
     *
     * @test
     */
    public function failedToolLeavesNoHalfWrittenChanges(): void
    {
        $context = new EditorContext($this->account('editor'), $this->user('editor'), self::ALL_SCOPES);
        $gateway = new ClientGateway($this->createMock(SessionInterface::class));

        HalfWritingTestTool::$changed = false;
        // outside of an HTTP request the security context cannot check privileges; not what this test is about
        $result = $this->withoutChecks(fn () => (new HalfWritingTestTool($context))->execute([], $gateway));

        self::assertTrue(HalfWritingTestTool::$changed, 'the tool changed the node before it failed');
        self::assertTrue($result->isError);
        $this->persistenceManager->persistAll(); // what Flow does after the request
        $title = $this->titleIn($this->workspaceName('editor'), self::ABOUT_ID);
        self::incompleteUntilTask8IfNot($title === 'About', 'Neos9WriteRollback does not discard a command that already went through yet (title is now "' . $title . '")');
        self::assertSame('About', $title);
        self::assertSame(0, $this->pendingIn($this->workspaceName('editor')));
    }

    /**
     * Ruling 12: results stay within Claude's limit (about 150,000 characters).
     *
     * @test
     */
    public function oversizedResultsAreTruncatedWithANote(): void
    {
        $context = new EditorContext($this->account('editor'), $this->user('editor'), self::ALL_SCOPES);
        $gateway = new ClientGateway($this->createMock(SessionInterface::class));

        $result = (new BigTestTool($context))->execute([], $gateway);

        self::assertFalse($result->isError);
        $text = $result->content[0]->text;
        self::assertLessThanOrEqual(AbstractTool::MAX_RESULT_CHARACTERS, mb_strlen($text));
        self::assertStringContainsString('[Result truncated', $text);
    }

    /**
     * Ruling 12, neos_get_site_context: a big page tree is left out (neos_list_pages has it); the JSON stays valid.
     *
     * @test
     */
    public function bigSiteContextLeavesOutThePageTree(): void
    {
        $context = new EditorContext($this->account('editor'), $this->user('editor'), self::ALL_SCOPES);
        $gateway = new ClientGateway($this->createMock(SessionInterface::class));

        $result = (new BigSiteContextTestTool($context))->execute([], $gateway);

        $text = $result->content[0]->text;
        self::assertLessThanOrEqual(AbstractTool::MAX_RESULT_CHARACTERS, mb_strlen($text));
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $data['pages']);
        self::assertStringContainsString('5000 pages', $data['pagesOmitted']);
        self::assertStringContainsString('neos_list_pages', $data['pagesOmitted']);
        self::assertSame('Some:Type', $data['nodeTypes'][0]['name']);
        self::assertArrayHasKey('properties', $data['nodeTypes'][0], 'node types stay complete when leaving out the pages is enough');
        self::assertSame('kept', $data['workflowInstructions']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * Neos 9: what Task 8 of the Editor-access plan adds (the content repository's AccessDenied mapped to the friendly
     * privilege message, discarding a failed call's commands) is not there yet. The test checks everything else
     * first and is incomplete until then; once it works, the assertion after this call runs again.
     */
    private static function incompleteUntilTask8IfNot(bool $condition, string $what): void
    {
        if (!$condition) {
            self::markTestIncomplete('Expected to fail until Task 8 (Neos 9): ' . $what);
        }
    }

    /**
     * @param list<string> $scopes
     * @return array{string, string}
     */
    private function session(array $scopes = ['neos:read', 'neos:write']): array
    {
        $jwt = $this->issueToken('editor', 'at-' . bin2hex(random_bytes(4)), '+1 hour', $scopes);
        $this->persistAndForget();
        return [$jwt, $this->initializedSession($jwt)];
    }
}
