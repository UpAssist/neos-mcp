<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeCreation\Dto\NodeAggregateIdsByNodePaths;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\WorkspaceCreation\Command\CreateWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\Service\WorkspaceService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\PublishService;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * Editor access (the contract methods the tools call) works only on the sites of the default site's content
 * repository: AiWorkspaceService::ensureNameFor() verifies the AI workspace there, never a workspace of the same name
 * in another content repository. The REST bridge (*InSite methods) is not restricted.
 *
 * The other content repository ("mcp_test_other", no dimensions) has the site "other-cr-site" with one page, and a
 * workspace with the AI workspace's name that has a pending change (as a squatter could set it up). Every contract
 * method answers 400 for it, and no event is written to either content repository.
 */
class EditorAccessContentRepositoryGuardTest extends ContentRepositoryTestCase
{
    private const OTHER_CONTENT_REPOSITORY_ID = 'mcp_test_other';
    private const OTHER_SITE = 'other-cr-site';
    private const OTHER_SITES_ROOT_ID = 'other-sites';
    private const OTHER_SITE_ID = 'other-site';
    private const OTHER_SITE_MAIN_ID = 'other-site-main';
    private const OTHER_PAGE_ID = 'other-page';
    private const OTHER_PAGE_MAIN_ID = 'other-page-main';

    /** An AI workspace name (mcp- and 24 hex characters); which user it belongs to does not matter here. */
    private const AI_WORKSPACE = 'mcp-0123456789abcdef01234567';

    private const MESSAGE = "Editor access works only on the sites of content repository 'mcp_test'; site 'other-cr-site' is in 'mcp_test_other'.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOtherContentRepository();
        $this->resetContentRuntimeState();
    }

    protected function tearDown(): void
    {
        $this->objectManager->get(ContentRepositoryRegistry::class)->resetFactoryInstance(ContentRepositoryId::fromString(self::OTHER_CONTENT_REPOSITORY_ID));
        parent::tearDown();
    }

    /**
     * @test
     */
    public function contractReadMethodsRefuseASiteOfAnotherContentRepository(): void
    {
        $reader = $this->objectManager->get(ContentReadService::class);
        $events = $this->eventCounts();

        $this->assertRefused(fn () => $reader->getSiteContext(self::OTHER_SITE, [], self::AI_WORKSPACE, 'x'));
        $this->assertRefused(fn () => $reader->listPages(self::AI_WORKSPACE, self::OTHER_SITE, []));
        $this->assertRefused(fn () => $reader->listPendingChanges(self::AI_WORKSPACE, self::OTHER_SITE));
        foreach ([self::OTHER_PAGE_ID, '/sites/other-cr-site/page', '/other-cr-site/page@' . self::AI_WORKSPACE] as $reference) {
            $this->assertRefused(fn () => $reader->getPageContent(self::AI_WORKSPACE, $reference, []), $reference);
            $this->assertRefused(fn () => $reader->getDocumentProperties(self::AI_WORKSPACE, $reference, []), $reference);
        }

        self::assertSame($events, $this->eventCounts());
        // the default site's content repository still works, also after the refusals
        self::assertSame('About', $reader->getDocumentProperties(self::AI_WORKSPACE, self::ABOUT_ID, [])['title']);
        self::assertSame('test-site', $reader->getSiteContext(null)['siteNodeName']);
    }

    /**
     * @test
     */
    public function contractWriteMethodsRefuseASiteOfAnotherContentRepository(): void
    {
        $writer = $this->objectManager->get(ContentWriteService::class);
        $events = $this->eventCounts();

        foreach ([self::OTHER_PAGE_ID, '/sites/other-cr-site/page'] as $reference) {
            $this->assertRefused(fn () => $writer->updateNodeProperty(self::AI_WORKSPACE, $reference, 'title', 'Hijacked'), $reference);
            $this->assertRefused(fn () => $writer->deleteNode(self::AI_WORKSPACE, $reference), $reference);
            $this->assertRefused(fn () => $writer->moveNode(self::AI_WORKSPACE, $reference, '', '', self::OTHER_SITE_ID), $reference);
            $this->assertRefused(fn () => $writer->createNodeVariant(self::AI_WORKSPACE, $reference, '', 'copy', ['language' => 'de']), $reference);
        }
        foreach ([self::OTHER_PAGE_MAIN_ID, '/sites/other-cr-site/page/main'] as $reference) {
            $this->assertRefused(fn () => $writer->createContentNode(self::AI_WORKSPACE, $reference, self::CONTENT_TYPE, ['title' => 'x']), $reference);
        }
        foreach ([self::OTHER_SITE_ID, '/sites/other-cr-site'] as $reference) {
            $this->assertRefused(fn () => $writer->createDocumentNode(self::AI_WORKSPACE, $reference, self::PAGE_TYPE, ['title' => 'x']), $reference);
        }

        self::assertSame($events, $this->eventCounts(), 'nothing written to either content repository');
        self::assertSame('Squatted', $this->otherPageTitle(self::AI_WORKSPACE));
    }

    /**
     * @test
     */
    public function contractPublishRefusesASiteOfAnotherContentRepository(): void
    {
        $events = $this->eventCounts();

        $this->assertRefused(fn () => $this->objectManager->get(PublishService::class)->publish(self::AI_WORKSPACE, self::OTHER_SITE, []));

        self::assertSame($events, $this->eventCounts(), 'nothing published');
        self::assertSame('Other page', $this->otherPageTitle('live'));
    }

    /**
     * The REST bridge (Developer access) keeps working on every site.
     *
     * @test
     */
    public function restVariantsAreNotRestricted(): void
    {
        $reader = $this->objectManager->get(ContentReadService::class);

        self::assertSame(['Other CR site', 'Other page'], array_column($reader->listPagesInSite(self::OTHER_SITE, 'live', [])['pages'], 'title'));
        self::assertSame('other-cr-site', $reader->getSiteContextInSite(self::OTHER_SITE)['siteNodeName']);
        self::assertSame('Squatted', $reader->getDocumentPropertiesInSite(self::OTHER_SITE, self::AI_WORKSPACE, self::OTHER_PAGE_ID, [])['title']);
        self::assertSame(1, $reader->listPendingChangesInSite(self::OTHER_SITE, self::AI_WORKSPACE)['count']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function assertRefused(\Closure $call, string $case = ''): void
    {
        try {
            $call();
            self::fail('Expected a BridgeException 400 ' . $case);
        } catch (BridgeException $exception) {
            self::assertSame(400, $exception->getStatusCode(), $case . ': ' . $exception->getMessage());
            self::assertSame(self::MESSAGE, $exception->getMessage(), $case);
        }
    }

    /**
     * @return array<string, int> number of events per content repository
     */
    private function eventCounts(): array
    {
        $connection = $this->objectManager->get(EntityManagerInterface::class)->getConnection();
        $counts = [];
        foreach ([self::CONTENT_REPOSITORY_ID, self::OTHER_CONTENT_REPOSITORY_ID] as $id) {
            $counts[$id] = (int)$connection->fetchOne('SELECT COUNT(*) FROM cr_' . $id . '_events');
        }
        return $counts;
    }

    private function otherPageTitle(string $workspace): ?string
    {
        $title = null;
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($workspace, &$title): void {
            $title = $this->otherContentRepository()
                ->getContentSubgraph(WorkspaceName::fromString($workspace), OriginDimensionSpacePoint::fromArray([])->toDimensionSpacePoint())
                ->findNodeById(NodeAggregateId::fromString(self::OTHER_PAGE_ID))
                ?->getProperty('title');
        });
        return $title;
    }

    private function otherContentRepository(): \Neos\ContentRepository\Core\ContentRepository
    {
        return $this->objectManager->get(ContentRepositoryRegistry::class)->get(ContentRepositoryId::fromString(self::OTHER_CONTENT_REPOSITORY_ID));
    }

    private function setUpOtherContentRepository(): void
    {
        $id = ContentRepositoryId::fromString(self::OTHER_CONTENT_REPOSITORY_ID);
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $registry->resetFactoryInstance($id);
        $error = $registry->buildService($id, new ContentRepositoryMaintainerFactory())->setUp();
        if ($error !== null) {
            throw new \RuntimeException('Setting up the other content repository failed: ' . $error->render(), 1795000701);
        }

        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($id): void {
            $this->objectManager->get(WorkspaceService::class)->createRootWorkspace(
                $id,
                WorkspaceName::forLive(),
                WorkspaceTitle::fromString('Public live workspace'),
                WorkspaceDescription::createEmpty(),
                WorkspaceRoleAssignments::createForLiveWorkspace()
            );
            $cr = $this->otherContentRepository();
            $origin = OriginDimensionSpacePoint::fromArray([]);
            $cr->handle(CreateRootNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::OTHER_SITES_ROOT_ID), NodeTypeNameFactory::forSites()));
            $cr->handle(
                CreateNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::OTHER_SITE_ID), NodeTypeName::fromString(self::SITE_TYPE), $origin, NodeAggregateId::fromString(self::OTHER_SITES_ROOT_ID), null, PropertyValuesToWrite::fromArray(['title' => 'Other CR site', 'uriPathSegment' => self::OTHER_SITE]))
                    ->withNodeName(NodeName::fromString(self::OTHER_SITE))
                    ->withTetheredDescendantNodeAggregateIds(NodeAggregateIdsByNodePaths::fromArray(['main' => self::OTHER_SITE_MAIN_ID]))
            );
            $cr->handle(
                CreateNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::OTHER_PAGE_ID), NodeTypeName::fromString(self::PAGE_TYPE), $origin, NodeAggregateId::fromString(self::OTHER_SITE_ID), null, PropertyValuesToWrite::fromArray(['title' => 'Other page', 'uriPathSegment' => 'page']))
                    ->withNodeName(NodeName::fromString('page'))
                    ->withTetheredDescendantNodeAggregateIds(NodeAggregateIdsByNodePaths::fromArray(['main' => self::OTHER_PAGE_MAIN_ID]))
            );
            // the "squatted" workspace: the AI workspace's name, with a pending change
            $cr->handle(CreateWorkspace::create(WorkspaceName::fromString(self::AI_WORKSPACE), WorkspaceName::forLive(), ContentStreamId::create()));
            $cr->handle(SetNodeProperties::create(WorkspaceName::fromString(self::AI_WORKSPACE), NodeAggregateId::fromString(self::OTHER_PAGE_ID), $origin, PropertyValuesToWrite::fromArray(['title' => 'Squatted'])));

            // the AI workspace in the default site's content repository (as ensureNameFor() leaves it)
            $this->objectManager->get(ContentRepositoryService::class)->ensureWorkspace(self::AI_WORKSPACE, 'AI', '');
        });

        // "Zzz …" sorts after "Test Site", which stays the default site
        $site = new Site(self::OTHER_SITE);
        $site->setName('Zzz Other CR');
        $site->setState(Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
        $this->objectManager->get(SiteRepository::class)->add($site);
        $this->persistenceManager->persistAll();
    }
}
