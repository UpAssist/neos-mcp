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
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\PublishService;

class PublishServiceTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    private PublishService $publish;
    private ContentWriteService $write;

    public function setUp(): void
    {
        parent::setUp();
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        $this->publish = $this->objectManager->get(PublishService::class);
        $this->write = $this->objectManager->get(ContentWriteService::class);

        $workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        $live = $workspaceRepository->findByIdentifier('live');
        if ($live === null) {
            $live = new Workspace('live');
            $workspaceRepository->add($live);
        }
        $workspaceRepository->add(new Workspace('t1', $live));
        $workspaceRepository->add(new Workspace('t2', $live));
        $this->persistenceManager->persistAll();

        $nodeTypes = $this->objectManager->get(NodeTypeManager::class);
        $factory = $this->objectManager->get(ContextFactoryInterface::class);
        $sites = $factory->create(['workspaceName' => 'live'])->getRootNode()->createNode('sites', $nodeTypes->getNodeType('Neos.Neos:Sites'));
        foreach (['site-a', 'site-b'] as $name) {
            $siteNode = $sites->createNode($name, $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Site'));
            $siteNode->setProperty('title', $name);
            $siteNode->createNode('about', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Page'))->setProperty('title', 'About');

            $site = new Site($name);
            $site->setName($name);
            $site->setState(Site::STATE_ONLINE);
            $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
            $this->objectManager->get(SiteRepository::class)->add($site);
        }
        $this->persistenceManager->persistAll();
    }

    public function tearDown(): void
    {
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        parent::tearDown();
    }

    private function titleIn(string $workspace, string $path): ?string
    {
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        return $this->objectManager->get(ContextFactoryInterface::class)->create(['workspaceName' => $workspace])->getNode($path)?->getProperty('title');
    }

    /**
     * @test
     */
    public function testPublishesOnlyGivenWorkspace(): void
    {
        $this->write->updateNodeProperty('t1', '/sites/site-a/about', 'title', 'From t1');
        $this->write->updateNodeProperty('t2', '/sites/site-b/about', 'title', 'From t2');

        $result = $this->publish->publish('t1', null);

        self::assertSame(1, $result['publishedNodes']);
        self::assertSame('t1', $result['workspace']);
        self::assertSame('From t1', $this->titleIn('live', '/sites/site-a/about'));
        self::assertSame('About', $this->titleIn('live', '/sites/site-b/about'));

        $read = $this->objectManager->get(ContentReadService::class);
        self::assertSame(0, $read->listPendingChanges('t1', null)['count']);
        self::assertSame(1, $read->listPendingChanges('t2', null)['count']);
    }

    /**
     * @test
     */
    public function siteSelectionDoesNotLeakBetweenCalls(): void
    {
        $this->write->updateNodeProperty('t1', '/sites/site-a/about', 'title', 'A');
        $this->write->updateNodeProperty('t1', '/sites/site-b/about', 'title', 'B');

        $first = $this->publish->publish('t1', 'site-a');
        self::assertSame('site-a', $first['site']);
        self::assertSame(1, $first['publishedNodes']);
        self::assertSame('About', $this->titleIn('live', '/sites/site-b/about'));

        // No site given: all remaining changes, not site-a from the call before.
        $second = $this->publish->publish('t1', null);
        self::assertNull($second['site']);
        self::assertSame(1, $second['publishedNodes']);
        self::assertSame('B', $this->titleIn('live', '/sites/site-b/about'));
    }

    /**
     * @test
     */
    public function unknownWorkspaceAndSiteAre404(): void
    {
        foreach ([['nope', null], ['t1', 'nope']] as [$workspace, $site]) {
            try {
                $this->publish->publish($workspace, $site);
                self::fail('Expected a BridgeException');
            } catch (BridgeException $e) {
                self::assertSame(404, $e->getStatusCode());
            }
        }
    }
}
