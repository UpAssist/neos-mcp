<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;

/**
 * The read operations take every input explicitly (workspace, site, dimensions); no request is involved.
 */
class ContentReadServiceTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    private ContentReadService $service;

    public function setUp(): void
    {
        parent::setUp();
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        $this->service = $this->objectManager->get(ContentReadService::class);

        $workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        $live = $workspaceRepository->findByIdentifier('live');
        if ($live === null) {
            $live = new Workspace('live');
            $workspaceRepository->add($live);
        }
        $workspaceRepository->add(new Workspace('t1', $live));
        $this->persistenceManager->persistAll();

        $nodeTypes = $this->objectManager->get(NodeTypeManager::class);
        $factory = $this->objectManager->get(ContextFactoryInterface::class);
        $sites = $factory->create(['workspaceName' => 'live'])->getRootNode()->createNode('sites', $nodeTypes->getNodeType('Neos.Neos:Sites'));
        $siteNode = $sites->createNode('test-site', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Site'));
        $siteNode->setProperty('title', 'Test Site');
        $siteNode->createNode('about', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Page'))->setProperty('title', 'About');
        // Only exists in workspace t1.
        $t1Root = $factory->create(['workspaceName' => 't1'])->getNode('/sites/test-site');
        $t1Root->createNode('draft', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Page'))->setProperty('title', 'Draft');

        $site = new Site('test-site');
        $site->setName('Test Site');
        $site->setState(Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
        $this->objectManager->get(SiteRepository::class)->add($site);
        $this->persistenceManager->persistAll();
    }

    public function tearDown(): void
    {
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        parent::tearDown();
    }

    /**
     * @test
     */
    public function testGetPageContentReadsGivenWorkspace(): void
    {
        $result = $this->service->getPageContent('t1', '/sites/test-site/draft', []);
        self::assertSame('Draft', $result['page']['title']);

        $this->expectException(BridgeException::class);
        $this->expectExceptionMessage('Node not found: /sites/test-site/draft');
        $this->service->getPageContent('live', '/sites/test-site/draft', []);
    }

    /**
     * @test
     */
    public function missingNodeIsA404BridgeException(): void
    {
        try {
            $this->service->getDocumentProperties('live', '/sites/test-site/nope', []);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    /**
     * @test
     */
    public function unknownWorkspaceIsA400BridgeException(): void
    {
        try {
            $this->service->listPages('nope', null, []);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $e) {
            self::assertSame(400, $e->getStatusCode());
        }
    }

    /**
     * @test
     */
    public function unknownSiteIsA404AndSiteSelectionDoesNotLeakBetweenCalls(): void
    {
        try {
            $this->service->listPages('live', 'nope', []);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $e) {
            self::assertSame(404, $e->getStatusCode());
            self::assertSame('Site not found: nope', $e->getMessage());
        }
        // No site given: the default site, whatever an earlier call selected.
        self::assertNull($this->service->listPendingChanges('t1', null)['site']);
        self::assertSame('test-site', $this->service->listPendingChanges('t1', 'test-site')['site']);
        self::assertNull($this->service->listPendingChanges('t1', null)['site']);
    }

    /**
     * @test
     */
    public function listPendingChangesFindsTheDraftInItsWorkspace(): void
    {
        $result = $this->service->listPendingChanges('t1', null);
        $paths = array_column($result['pendingChanges'], 'path');
        self::assertContains('/sites/test-site/draft', $paths);
        self::assertSame('added', $result['pendingChanges'][array_search('/sites/test-site/draft', $paths, true)]['changeType']);
        self::assertSame(0, $this->service->listPendingChanges('live', null)['count']);
    }
}
