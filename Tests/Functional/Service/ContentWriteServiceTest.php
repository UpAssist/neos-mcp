<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\SignalSlot\Dispatcher;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * The write operations take every input explicitly (workspace, dimensions, node references); no request is involved,
 * and no call depends on the site or dimensions an earlier call used.
 */
class ContentWriteServiceTest extends ContentRepositoryTestCase
{
    private const T1 = 't1';

    private const T2 = 't2';

    private ContentWriteService $service;

    private ContentReadService $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->objectManager->get(ContentWriteService::class);
        $this->reader = $this->objectManager->get(ContentReadService::class);

        // Test setup only: two workspaces on top of live.
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function (): void {
            $crService = $this->objectManager->get(ContentRepositoryService::class);
            $crService->ensureWorkspace(self::T1, 'T1', '');
            $crService->ensureWorkspace(self::T2, 'T2', '');
        });
        $this->resetContentRuntimeState();
    }

    /**
     * @test
     */
    public function testUpdateWritesOnlyGivenWorkspace(): void
    {
        $result = $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'Changed', []);
        self::assertSame(['success' => true, 'nodeAggregateId' => self::ABOUT_ID, 'property' => 'title', 'newValue' => 'Changed'], $result);

        self::assertSame('Changed', $this->reader->getDocumentProperties(self::T1, self::ABOUT_ID, [])['title']);
        self::assertSame('About', $this->reader->getDocumentProperties(self::T2, self::ABOUT_ID, [])['title']);
        self::assertSame('About', $this->reader->getDocumentProperties('live', self::ABOUT_ID, [])['title']);
    }

    /**
     * Two sites with different default dimensions in one process, failing calls in between: every call selects its
     * own site and dimensions.
     *
     * @test
     */
    public function siteAndDimensionsDoNotLeakBetweenCallsAlsoAfterAFailingCall(): void
    {
        // A node of the second site is written in the default dimensions of that site (fr/nl).
        $this->service->updateNodeProperty(self::T1, self::BLOG_ID, 'title', 'Blog 2', []);
        $blog = $this->reader->getDocumentProperties(self::T1, self::BLOG_ID, []);
        self::assertSame('Blog 2', $blog['title']);
        self::assertSame(self::SECOND_SITE_DIMENSIONS, $blog['dimensions']);

        // Failing calls: an unknown node, an unknown site, a node only visible through a dimension fallback.
        $this->assertBridgeException(404, 'Node not found: mcp-test-nope', fn () => $this->service->updateNodeProperty(self::T1, 'mcp-test-nope', 'title', 'x', []));
        $this->assertBridgeException(404, 'Site not found: nope', fn () => $this->service->updateNodePropertyInSite('nope', self::T1, self::ABOUT_ID, 'title', 'x', []));
        $this->assertBridgeException(409, null, fn () => $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'x', ['language' => 'de']));

        // Then a node of the default site, without dimensions: the default site and its default dimensions (en/nl).
        $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'About 2', []);
        $about = $this->reader->getDocumentProperties(self::T1, self::ABOUT_ID, []);
        self::assertSame('About 2', $about['title']);
        self::assertSame(self::DEFAULT_DIMENSIONS, $about['dimensions']);
        self::assertFalse($about['fallback']);
        self::assertSame('Blog 2', $this->reader->getDocumentProperties(self::T1, self::BLOG_ID, [])['title']);

        // The REST variant with an explicit site, after a contract call of another site.
        $this->service->updateNodePropertyInSite(null, self::T1, self::CONTACT_ID, 'title', 'Contact 2', []);
        self::assertSame('Contact 2', $this->reader->getDocumentProperties(self::T1, self::CONTACT_ID, [])['title']);
    }

    /**
     * @test
     */
    public function createMoveAndDeleteInAWorkspaceWithNodeReferences(): void
    {
        $created = $this->service->createDocumentNode(self::T1, '/sites/test-site', self::PAGE_TYPE, ['title' => 'News', 'uriPathSegment' => 'news'], 'news', '', self::ABOUT_ID, []);
        self::assertTrue($created['success']);
        $newsId = $created['node']['nodeAggregateId'];
        self::assertSame(['Test Site', 'About', 'News', 'Contact'], array_column($this->reader->listPages(self::T1, null, [])['pages'], 'title'));
        self::assertSame(['Test Site', 'About', 'Contact'], array_column($this->reader->listPages('live', null, [])['pages'], 'title'));

        $content = $this->service->createContentNode(self::T1, self::ABOUT_MAIN_ID, self::CONTENT_TYPE, ['title' => 'Second intro'], []);
        self::assertSame(self::CONTENT_TYPE, $content['node']['nodeType']);

        self::assertSame(['success' => true, 'nodeAggregateId' => $newsId], $this->service->moveNode(self::T1, '/test-site/news', self::ABOUT_ID, '', '', []));
        self::assertSame(['Test Site', 'News', 'About', 'Contact'], array_column($this->reader->listPages(self::T1, null, [])['pages'], 'title'));

        self::assertSame(['success' => true, 'removedNodeAggregateId' => $newsId], $this->service->deleteNode(self::T1, $newsId, []));
        self::assertSame(['Test Site', 'About', 'Contact'], array_column($this->reader->listPages(self::T1, null, [])['pages'], 'title'));

        $variant = $this->service->createNodeVariant(self::T1, self::ABOUT_ID, '', 'copy', ['language' => 'de']);
        self::assertSame('copy', $variant['mode']);
        // Editor access gets the Neos 8 result keys: sourceDimensions (completed with the site's defaults), the REST
        // bridge (createNodeVariantInSite) keeps its own result (snapshots)
        self::assertSame(['success', 'mode', 'sourceDimensions', 'node'], array_keys($variant));
        self::assertSame(['language' => 'en', 'country' => 'nl'], $variant['sourceDimensions']);
        self::assertSame(['language' => 'de', 'country' => 'nl'], $variant['node']['dimensions']);
        // completed with the defaults of the node's own site (second-site: fr/nl), not those of the default site
        $blogVariant = $this->service->createNodeVariant(self::T1, self::BLOG_ID, '', 'copy', ['country' => 'be']);
        self::assertSame(['language' => 'fr', 'country' => 'nl'], $blogVariant['sourceDimensions']);
        self::assertSame(['language' => 'fr', 'country' => 'be'], $blogVariant['node']['dimensions']);
        self::assertFalse($this->reader->getDocumentProperties(self::T1, self::ABOUT_ID, ['language' => 'de'])['fallback']);
        self::assertTrue($this->reader->getDocumentProperties('live', self::ABOUT_ID, ['language' => 'de'])['fallback']);
    }

    /**
     * @test
     */
    public function validationFailuresAreBridgeExceptionsWithTheStatusOfTheRestBridge(): void
    {
        $this->assertBridgeException(400, 'parentNodeAggregateId and nodeType are required', fn () => $this->service->createContentNode(self::T1, '', self::CONTENT_TYPE));
        $this->assertBridgeException(400, 'parentNodeAggregateId and nodeType are required', fn () => $this->service->createDocumentNode(self::T1, self::SITE_ID, ''));
        $this->assertBridgeException(404, 'Parent node not found: /sites/test-site/nope', fn () => $this->service->createDocumentNode(self::T1, '/sites/test-site/nope', self::PAGE_TYPE));
        $this->assertBridgeException(400, 'nodeAggregateId is required', fn () => $this->service->deleteNode(self::T1, ' '));
        $this->assertBridgeException(400, 'Provide exactly one of insertBefore, insertAfter, or newParentId', fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, self::CONTACT_ID, self::CONTACT_ID));
        $this->assertBridgeException(400, 'nodeAggregateId and property are required', fn () => $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, '', 'x'));
        $this->assertBridgeException(404, 'Node not found: Not valid!', fn () => $this->service->deleteNode(self::T1, 'Not valid!'));
        $this->assertBridgeException(400, 'dimensions is required: the dimensions to create the variant in', fn () => $this->service->createNodeVariant(self::T1, self::ABOUT_ID));
        $this->assertBridgeException(409, null, fn () => $this->service->createNodeVariant(self::T1, self::ABOUT_ID, '', 'copy', self::DEFAULT_DIMENSIONS));
        $this->assertBridgeException(400, 'Unknown dimension "planet". Available: language, country', fn () => $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'x', ['planet' => 'mars']));
    }

    /**
     * @test
     */
    public function mutationsEmitTheNodeMutatedSignalOfTheService(): void
    {
        $emitted = [];
        $this->objectManager->get(Dispatcher::class)->connect(
            ContentWriteService::class,
            'nodeMutated',
            static function ($node, string $changeDescription) use (&$emitted): void {
                $emitted[] = [$node?->aggregateId->value, $changeDescription];
            }
        );

        $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'Changed', []);
        $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, '_hidden', 'true', []);
        $this->service->moveNode(self::T1, self::CONTACT_ID, self::ABOUT_ID);
        $this->service->deleteNode(self::T1, self::CONTACT_ID);
        // createContentNode does not emit (as on the REST bridge)
        $this->service->createContentNode(self::T1, self::ABOUT_MAIN_ID, self::CONTENT_TYPE, ['title' => 'x']);

        self::assertSame([
            [self::ABOUT_ID, "Property 'title' changed"],
            [self::ABOUT_ID, "Property '_hidden' changed"],
            [self::CONTACT_ID, 'Element moved'],
            [self::CONTACT_ID, 'Element removed'],
        ], $emitted);
    }

    private function assertBridgeException(int $status, ?string $message, callable $call): void
    {
        try {
            $call();
            self::fail('Expected a BridgeException ' . $status . ($message !== null ? ': ' . $message : ''));
        } catch (BridgeException $e) {
            self::assertSame($status, $e->getStatusCode(), $e->getMessage());
            if ($message !== null) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }
}
