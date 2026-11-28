<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\CreateRootNodeAggregateWithNode;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Service\ContentRepositoryMaintainerFactory;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\Feature\NodeCreation\Dto\NodeAggregateIdsByNodePaths;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Utility\ObjectAccess;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * Content fixture for functional tests that need Neos 9 content (see ContentRepositoryTestCase): a content
 * repository of its own ("mcp_test", see Configuration/Testing/Settings.yaml) with the dimensions language (en, de
 * falling back to en, fr) and country (nl, be), and two sites in the live workspace:
 *
 *   test-site (default, "Test Site", domain test-site.localhost)
 *     main (content collection)
 *     about ("About")        main → intro ("Intro", UpAssist.Neos.Mcp:Test.ContentWithImage)
 *     contact ("Contact")
 *   second-site ("Zulu Site", domain second-site.localhost)
 *     blog ("Blog")
 *
 * All content is created in {language: en, country: nl}; the site nodes also exist in the other root dimension
 * space points (as Neos creates them). Node aggregate ids are fixed (see the constants), so that tests and
 * snapshots can name them.
 *
 * Requires a MySQL/MariaDB Testing database (the Neos 9 content repository does not run on SQLite). Flow drops
 * every table of that database after each test (PersistenceManager::tearDown()), the content repository tables
 * included, so the content repository and the fixture are set up again before every test.
 */
trait ContentRepositoryFixture
{
    public const CONTENT_REPOSITORY_ID = 'mcp_test';

    public const SITES_ROOT_ID = 'mcp-test-sites';
    public const SITE_ID = 'mcp-test-site';
    public const SITE_MAIN_ID = 'mcp-test-site-main';
    public const ABOUT_ID = 'mcp-test-about';
    public const ABOUT_MAIN_ID = 'mcp-test-about-main';
    public const INTRO_ID = 'mcp-test-intro';
    public const CONTACT_ID = 'mcp-test-contact';
    public const CONTACT_MAIN_ID = 'mcp-test-contact-main';
    public const SECOND_SITE_ID = 'mcp-second-site';
    public const SECOND_SITE_MAIN_ID = 'mcp-second-site-main';
    public const BLOG_ID = 'mcp-second-blog';
    public const BLOG_MAIN_ID = 'mcp-second-blog-main';

    public const SITE_TYPE = 'UpAssist.Neos.Mcp:Test.Site';
    public const PAGE_TYPE = 'UpAssist.Neos.Mcp:Test.Page';
    public const CONTENT_TYPE = 'UpAssist.Neos.Mcp:Test.ContentWithImage';

    /** The dimension space point all fixture content is created in (the sites' default). */
    public const DEFAULT_DIMENSIONS = ['language' => 'en', 'country' => 'nl'];

    private const NEOS_TABLES_OUTSIDE_OF_THE_ORM = [
        // Neos.Neos Version20240906102606
        "CREATE TABLE IF NOT EXISTS `neos_asset_usage` (
            `contentrepositoryid` char(16) DEFAULT NULL, `assetid` varchar(40) NOT NULL DEFAULT '', `originalassetid` varchar(40) DEFAULT NULL,
            `workspacename` char(36) NOT NULL, `nodeaggregateid` varchar(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
            `origindimensionspacepoint` json DEFAULT (JSON_OBJECT()), `origindimensionspacepointhash` varbinary(32) NOT NULL DEFAULT '',
            `propertyname` varchar(255) NOT NULL DEFAULT '',
            UNIQUE KEY `IDX_14C94F11044B499EB28F27DAEAC5D4BB` (`contentrepositoryid`, `assetid`, `originalassetid`, `workspacename`, `nodeaggregateid`, `origindimensionspacepointhash`, `propertyname`),
            KEY `IDX_55757035ADC144B7ED5AC6744F7D18CF` (`contentrepositoryid`, `workspacename`, `nodeaggregateid`, `origindimensionspacepointhash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS `neos_neos_workspace_metadata` (
            `content_repository_id` varchar(16) NOT NULL, `workspace_name` varchar(255) NOT NULL, `title` varchar(255) NOT NULL,
            `description` longtext NOT NULL, `classification` varchar(255) NOT NULL, `owner_user_id` varchar(255) DEFAULT NULL,
            PRIMARY KEY (`content_repository_id`, `workspace_name`), UNIQUE KEY `owner` (`content_repository_id`, `owner_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS `neos_neos_workspace_role` (
            `content_repository_id` varchar(16) NOT NULL, `workspace_name` varchar(255) NOT NULL, `subject_type` varchar(20) NOT NULL,
            `subject` varchar(255) NOT NULL, `role` varchar(20) NOT NULL,
            PRIMARY KEY (`content_repository_id`, `workspace_name`, `subject_type`, `subject`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS `neos_neos_impending_hard_removal_conflict` (
            `content_repository_id` varchar(16) NOT NULL, `workspace_name` varchar(255) NOT NULL, `node_aggregate_id` varchar(64) NOT NULL,
            `dimension_space_points` json NOT NULL,
            PRIMARY KEY (`content_repository_id`, `workspace_name`, `node_aggregate_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    /** Seconds the last setUpContentRepository() + createContentFixture() took. */
    protected float $contentSetupSeconds = 0.0;

    /**
     * Sets up the content repository and the fixture; call it after FunctionalTestCase::setUp() (persistence enabled).
     */
    protected function setUpContentFixture(): void
    {
        $start = microtime(true);
        $this->resetContentRuntimeState();
        $this->setUpContentRepository();
        $this->createContentFixture();
        $this->contentSetupSeconds = microtime(true) - $start;
    }

    protected function contentRepositoryId(): ContentRepositoryId
    {
        return ContentRepositoryId::fromString(self::CONTENT_REPOSITORY_ID);
    }

    protected function contentRepository(): ContentRepository
    {
        return $this->objectManager->get(ContentRepositoryRegistry::class)->get($this->contentRepositoryId());
    }

    /**
     * Fresh content repository instance and its tables (events, subscriptions, projections) in the test database.
     */
    protected function setUpContentRepository(): void
    {
        $this->createNeosTablesOutsideOfTheOrm();
        $registry = $this->objectManager->get(ContentRepositoryRegistry::class);
        $registry->resetFactoryInstance($this->contentRepositoryId());
        $error = $registry->buildService($this->contentRepositoryId(), new ContentRepositoryMaintainerFactory())->setUp();
        if ($error !== null) {
            throw new \RuntimeException('Setting up the test content repository failed: ' . $error->render(), 1795000301);
        }
    }

    /**
     * Neos 9 tables that Doctrine migrations create, not the ORM schema Flow sets up for functional tests (their
     * structure as after the Neos 9.2 migrations, MySQL/MariaDB).
     */
    protected function createNeosTablesOutsideOfTheOrm(): void
    {
        $connection = $this->objectManager->get(EntityManagerInterface::class)->getConnection();
        foreach (self::NEOS_TABLES_OUTSIDE_OF_THE_ORM as $sql) {
            $connection->executeStatement($sql);
        }
    }

    /**
     * Singletons that keep state about sites or content between requests and would outlive the database of the
     * previous test: the memoized (default) site of the bridge service, and the content repository instance.
     */
    protected function resetContentRuntimeState(): void
    {
        $service = $this->objectManager->get(ContentRepositoryService::class);
        foreach (['defaultSite', 'selectedSite', 'requestedDimensionSpacePoint'] as $property) {
            ObjectAccess::setProperty($service, $property, null, true);
        }
        $this->objectManager->get(ContentRepositoryRegistry::class)->resetFactoryInstance($this->contentRepositoryId());
    }

    protected function createContentFixture(): void
    {
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function (): void {
            $this->objectManager->get(WorkspaceService::class)->createRootWorkspace(
                $this->contentRepositoryId(),
                WorkspaceName::forLive(),
                WorkspaceTitle::fromString('Public live workspace'),
                WorkspaceDescription::createEmpty(),
                WorkspaceRoleAssignments::createForLiveWorkspace()
            );

            $cr = $this->contentRepository();
            $cr->handle(CreateRootNodeAggregateWithNode::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString(self::SITES_ROOT_ID),
                NodeTypeNameFactory::forSites()
            ));

            $this->createSiteNode(self::SITE_ID, 'test-site', 'Test Site', self::SITE_MAIN_ID);
            $this->createDocument(self::ABOUT_ID, self::SITE_ID, 'about', 'About', self::ABOUT_MAIN_ID);
            $this->createDocument(self::CONTACT_ID, self::SITE_ID, 'contact', 'Contact', self::CONTACT_MAIN_ID);
            $this->createContent(self::INTRO_ID, self::ABOUT_MAIN_ID, 'intro', ['title' => 'Intro']);

            $this->createSiteNode(self::SECOND_SITE_ID, 'second-site', 'Zulu Site', self::SECOND_SITE_MAIN_ID);
            $this->createDocument(self::BLOG_ID, self::SECOND_SITE_ID, 'blog', 'Blog', self::BLOG_MAIN_ID);
        });

        // "Zulu Site" sorts after "Test Site", so that test-site is the default (first online) site.
        $this->createSite('test-site', 'Test Site');
        $this->createSite('second-site', 'Zulu Site');
    }

    private function defaultOrigin(): OriginDimensionSpacePoint
    {
        return OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS);
    }

    /**
     * Like SiteServiceInternals::createSiteNodeIfNotExists(): the site node in the default dimensions and peer
     * variants in the other root dimension space points.
     */
    private function createSiteNode(string $id, string $nodeName, string $title, string $mainId): void
    {
        $cr = $this->contentRepository();
        $cr->handle(
            CreateNodeAggregateWithNode::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString($id),
                NodeTypeName::fromString(self::SITE_TYPE),
                $this->defaultOrigin(),
                NodeAggregateId::fromString(self::SITES_ROOT_ID),
                null,
                PropertyValuesToWrite::fromArray(['title' => $title, 'uriPathSegment' => $nodeName])
            )
                ->withNodeName(NodeName::fromString($nodeName))
                ->withTetheredDescendantNodeAggregateIds(NodeAggregateIdsByNodePaths::fromArray(['main' => $mainId]))
        );
        foreach ($cr->getVariationGraph()->getRootGeneralizations() as $rootPoint) {
            $origin = OriginDimensionSpacePoint::fromDimensionSpacePoint($rootPoint);
            if ($origin->equals($this->defaultOrigin())) {
                continue;
            }
            $cr->handle(CreateNodeVariant::create(WorkspaceName::forLive(), NodeAggregateId::fromString($id), $this->defaultOrigin(), $origin));
        }
    }

    private function createDocument(string $id, string $parentId, string $nodeName, string $title, string $mainId): void
    {
        $this->contentRepository()->handle(
            CreateNodeAggregateWithNode::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString($id),
                NodeTypeName::fromString(self::PAGE_TYPE),
                $this->defaultOrigin(),
                NodeAggregateId::fromString($parentId),
                null,
                PropertyValuesToWrite::fromArray(['title' => $title, 'uriPathSegment' => $nodeName])
            )
                ->withNodeName(NodeName::fromString($nodeName))
                ->withTetheredDescendantNodeAggregateIds(NodeAggregateIdsByNodePaths::fromArray(['main' => $mainId]))
        );
    }

    /** @param array<string, mixed> $properties */
    private function createContent(string $id, string $parentId, string $nodeName, array $properties): void
    {
        $this->contentRepository()->handle(
            CreateNodeAggregateWithNode::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString($id),
                NodeTypeName::fromString(self::CONTENT_TYPE),
                $this->defaultOrigin(),
                NodeAggregateId::fromString($parentId),
                null,
                PropertyValuesToWrite::fromArray($properties)
            )->withNodeName(NodeName::fromString($nodeName))
        );
    }

    private function createSite(string $nodeName, string $name): void
    {
        $site = new Site($nodeName);
        $site->setName($name);
        $site->setState(Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
        $siteRepository = $this->objectManager->get(SiteRepository::class);
        $siteRepository->add($site);
        $this->persistenceManager->persistAll();

        $domain = new Domain();
        $domain->setHostname($nodeName . '.localhost');
        $domain->setSite($site);
        $domain->setActive(true);
        $this->objectManager->get(DomainRepository::class)->add($domain);
        $site->setPrimaryDomain($domain);
        $siteRepository->update($site);
        $this->persistenceManager->persistAll();
    }
}
