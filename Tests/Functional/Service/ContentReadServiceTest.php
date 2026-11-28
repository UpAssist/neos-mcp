<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeCreation\Dto\NodeAggregateIdsByNodePaths;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Context as SecurityContext;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\NodeLocator;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * The read operations take every input explicitly (workspace, site, dimensions); no request is involved, and no
 * call depends on the site or dimensions an earlier call used.
 */
class ContentReadServiceTest extends ContentRepositoryTestCase
{
    private const WORKSPACE = 't1';

    private const DRAFT_ID = 'mcp-test-draft';

    private ContentReadService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->objectManager->get(ContentReadService::class);

        // Test setup only: a workspace with a page that does not exist in live.
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function (): void {
            $this->objectManager->get(ContentRepositoryService::class)->ensureWorkspace(self::WORKSPACE, 'T1', '');
            $this->contentRepository()->handle(
                CreateNodeAggregateWithNode::create(
                    WorkspaceName::fromString(self::WORKSPACE),
                    NodeAggregateId::fromString(self::DRAFT_ID),
                    NodeTypeName::fromString(self::PAGE_TYPE),
                    OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS),
                    NodeAggregateId::fromString(self::SITE_ID),
                    null,
                    PropertyValuesToWrite::fromArray(['title' => 'Draft', 'uriPathSegment' => 'draft'])
                )
                    ->withNodeName(NodeName::fromString('draft'))
                    ->withTetheredDescendantNodeAggregateIds(NodeAggregateIdsByNodePaths::fromArray(['main' => 'mcp-test-draft-main']))
            );
        });
        $this->resetContentRuntimeState();
    }

    /**
     * @test
     */
    public function testGetPageContentReadsGivenWorkspace(): void
    {
        $result = $this->service->getPageContent(self::WORKSPACE, self::DRAFT_ID, []);
        self::assertSame('Draft', $result['page']['title']);
        self::assertSame(self::DRAFT_ID, $result['page']['nodeAggregateId']);

        try {
            $this->service->getPageContent('live', self::DRAFT_ID, []);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $e) {
            self::assertSame(404, $e->getStatusCode());
            self::assertSame('Node not found: ' . self::DRAFT_ID, $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function testSiteSelectionDoesNotLeakBetweenCalls(): void
    {
        $second = $this->service->listPages('live', 'second-site', []);
        self::assertSame(['Zulu Site', 'Blog', 'Archive'], array_column($second['pages'], 'title'));
        self::assertSame(self::SECOND_SITE_DIMENSIONS, $second['pages'][0]['dimensions']);

        // No site given: the default site and its default dimensions, whatever the earlier call selected.
        $default = $this->service->listPages('live', null, []);
        self::assertSame(['Test Site', 'About', 'Contact'], array_column($default['pages'], 'title'));
        self::assertSame(self::DEFAULT_DIMENSIONS, $default['pages'][0]['dimensions']);

        self::assertSame('second-site', $this->service->getSiteContext('second-site')['siteNodeName']);
        self::assertSame('test-site', $this->service->getSiteContext(null)['siteNodeName']);

        self::assertSame('second-site', $this->service->listPendingChanges(self::WORKSPACE, 'second-site')['site']);
        self::assertNull($this->service->listPendingChanges(self::WORKSPACE, null)['site']);

        // Requested dimensions do not leak either: they are completed with the defaults of the site of each call.
        self::assertSame(['language' => 'de', 'country' => 'nl'], $this->service->listPendingChanges(self::WORKSPACE, null, ['language' => 'de'])['dimensions']);
        self::assertNull($this->service->listPendingChanges(self::WORKSPACE, null)['dimensions']);
        self::assertTrue($this->service->getDocumentProperties('live', self::ABOUT_ID, ['language' => 'de'])['fallback']);
        self::assertFalse($this->service->getDocumentProperties('live', self::ABOUT_ID, [])['fallback']);
    }

    /**
     * @test
     */
    public function aNodeOfAnotherSiteIsReadInTheDefaultDimensionsOfItsSite(): void
    {
        $blog = $this->service->getDocumentProperties('live', self::BLOG_ID, []);
        self::assertSame('Blog', $blog['title']);
        self::assertSame(self::SECOND_SITE_DIMENSIONS, $blog['dimensions']);

        $about = $this->service->getDocumentProperties('live', self::ABOUT_ID, []);
        self::assertSame('About', $about['title']);
        self::assertSame(self::DEFAULT_DIMENSIONS, $about['dimensions']);
    }

    /**
     * @test
     */
    public function aNeosEightContextPathIsAcceptedAndItsContextPartIgnored(): void
    {
        $byPath = $this->service->getPageContent(self::WORKSPACE, '/sites/test-site/draft@user-admin;language=en', []);
        self::assertSame(self::DRAFT_ID, $byPath['page']['nodeAggregateId']);

        $byPathOfOtherSite = $this->service->getDocumentProperties('live', '/sites/second-site/blog', []);
        self::assertSame(self::BLOG_ID, $byPathOfOtherSite['nodeAggregateId']);

        // The path format of the Neos 9 results ("/<site node name>/...") works too.
        self::assertSame(self::ABOUT_ID, $this->service->getDocumentProperties('live', '/test-site/about', [])['nodeAggregateId']);

        // An aggregate id with a context part.
        self::assertSame(self::ABOUT_ID, $this->service->getDocumentProperties('live', self::ABOUT_ID . '@live;language=en', [])['nodeAggregateId']);

        // Last segment as node aggregate id when the path does not resolve.
        self::assertSame(self::ABOUT_ID, $this->service->getDocumentProperties('live', '/sites/nope/' . self::ABOUT_ID, [])['nodeAggregateId']);
    }

    /**
     * @test
     */
    public function errorsAreBridgeExceptionsWithTheStatusOfTheRestBridge(): void
    {
        $cases = [
            'unknown workspace' => [400, "Workspace 'nope' does not exist. Call setupWorkspace first.", fn () => $this->service->listPages('nope', null, [])],
            'unknown site' => [404, 'Site not found: nope', fn () => $this->service->listPages('live', 'nope', [])],
            'no node' => [400, 'nodeAggregateId is required', fn () => $this->service->getPageContent('live', '', [])],
            'unknown node' => [404, 'Node not found: mcp-test-nope', fn () => $this->service->getDocumentProperties('live', 'mcp-test-nope', [])],
            'invalid node id' => [404, 'Node not found: Not valid!', fn () => $this->service->getDocumentProperties('live', 'Not valid!', [])],
            'unknown dimension' => [400, 'Unknown dimension "planet". Available: language, country', fn () => $this->service->getPageContent('live', self::ABOUT_ID, ['planet' => 'mars'])],
        ];
        foreach ($cases as $name => [$status, $message, $call]) {
            try {
                $call();
                self::fail('Expected a BridgeException: ' . $name);
            } catch (BridgeException $e) {
                self::assertSame($status, $e->getStatusCode(), $name);
                self::assertSame($message, $e->getMessage(), $name);
            }
        }
    }

    /**
     * @test
     */
    public function listSitesListNodeTypesAndPendingChanges(): void
    {
        $sites = $this->service->listSites();
        self::assertSame(2, $sites['count']);
        self::assertSame(['test-site', 'second-site'], array_column($sites['sites'], 'nodeName'));

        $nodeTypes = array_column($this->service->listNodeTypes('document')['nodeTypes'], 'name');
        self::assertContains(self::PAGE_TYPE, $nodeTypes);
        self::assertNotContains(self::CONTENT_TYPE, $nodeTypes);

        $changes = $this->service->listPendingChanges(self::WORKSPACE, null);
        // the draft and its tethered content collection
        $ids = array_column($changes['pendingChanges'], 'nodeAggregateId');
        self::assertSame(count($ids), $changes['count']);
        self::assertContains(self::DRAFT_ID, $ids);
        self::assertSame('added', $changes['pendingChanges'][array_search(self::DRAFT_ID, $ids, true)]['changeType']);
        self::assertSame(0, $this->service->listPendingChanges('nope', null)['count']);
    }

    /**
     * @test
     */
    public function dimensionSelectionParsesAndValidatesWithoutCompleting(): void
    {
        $selection = $this->objectManager->get(NodeLocator::class)->dimensionSelection();
        self::assertSame(['language' => 'de'], $selection->parse(['language' => 'de']));
        self::assertNull($selection->parse(''));
    }
}
