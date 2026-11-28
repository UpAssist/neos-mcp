<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\Flow\Security\Context as SecurityContext;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\PublishService;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * Publishing takes the workspace, site and dimensions explicitly and publishes only the given workspace.
 */
class PublishServiceTest extends ContentRepositoryTestCase
{
    private const T1 = 't1';

    private const T2 = 't2';

    private PublishService $service;

    private ContentWriteService $writer;

    private ContentReadService $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->objectManager->get(PublishService::class);
        $this->writer = $this->objectManager->get(ContentWriteService::class);
        $this->reader = $this->objectManager->get(ContentReadService::class);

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
    public function testPublishesOnlyGivenWorkspace(): void
    {
        $this->writer->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'About from t1', []);
        $this->writer->updateNodeProperty(self::T2, self::CONTACT_ID, 'title', 'Contact from t2', []);

        $result = $this->service->publish(self::T1, null, []);
        self::assertSame(['success' => true, 'publishedNodes' => 1, 'workspace' => self::T1, 'site' => null, 'targetWorkspace' => 'live'], $result);

        self::assertSame('About from t1', $this->reader->getDocumentProperties('live', self::ABOUT_ID, [])['title']);
        self::assertSame('Contact', $this->reader->getDocumentProperties('live', self::CONTACT_ID, [])['title']);
        self::assertSame(0, $this->reader->listPendingChanges(self::T1, null)['count']);
        self::assertSame([self::CONTACT_ID], array_column($this->reader->listPendingChanges(self::T2, null)['pendingChanges'], 'nodeAggregateId'));
    }

    /**
     * Editor access (the contract method) answers like Neos 8: nothing to publish is 0 published nodes. The REST
     * bridge (publishInSite) keeps letting the content repository's refusal through (snapshot
     * publishChanges-nothing-to-publish).
     *
     * @test
     */
    public function nothingToPublishIsZeroPublishedNodesForEditorAccessOnly(): void
    {
        self::assertSame(['success' => true, 'publishedNodes' => 0, 'workspace' => self::T1, 'site' => null, 'targetWorkspace' => 'live'], $this->service->publish(self::T1, null, []));
        self::assertSame(0, $this->service->publish(self::T1, 'second-site', [])['publishedNodes']);
        self::assertSame(0, $this->service->publish(self::T1, null, ['language' => 'de'])['publishedNodes']);

        try {
            $this->service->publishInSite(null, self::T1, []);
            self::fail('Expected the content repository to refuse publishing nothing');
        } catch (\Neos\ContentRepository\Core\Feature\WorkspaceCommandSkipped $exception) {
            self::assertSame(1730463156, $exception->getCode());
        }

        // and a real publish afterwards still works
        $this->writer->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'About from t1', []);
        self::assertSame(1, $this->service->publish(self::T1, null, [])['publishedNodes']);
    }

    /**
     * @test
     */
    public function siteAndDimensionsDoNotLeakBetweenCallsAlsoAfterAFailingCall(): void
    {
        $this->writer->updateNodeProperty(self::T1, self::BLOG_ID, 'title', 'Blog from t1', []);
        $this->writer->updateNodeProperty(self::T1, self::ABOUT_ID, 'title', 'About from t1', []);

        // Only the second site; its node is in the default dimensions of that site.
        $second = $this->service->publish(self::T1, 'second-site', []);
        self::assertSame(1, $second['publishedNodes']);
        self::assertSame('second-site', $second['site']);
        self::assertSame('Blog from t1', $this->reader->getDocumentProperties('live', self::BLOG_ID, [])['title']);
        self::assertSame('About', $this->reader->getDocumentProperties('live', self::ABOUT_ID, [])['title']);

        // Failing calls in between.
        $this->assertBridgeException(404, 'Site not found: nope', fn () => $this->service->publish(self::T1, 'nope', []));
        $this->assertBridgeException(404, 'Workspace not found: nope', fn () => $this->service->publish('nope', null, []));
        $this->assertBridgeException(400, null, fn () => $this->service->publish(self::T1, null, ['planet' => 'mars']));

        // Requested dimensions are completed with the defaults of the site of the call: nothing in de/nl.
        $de = $this->service->publish(self::T1, null, ['language' => 'de']);
        self::assertSame(0, $de['publishedNodes']);
        self::assertNull($de['site']);
        self::assertSame(['language' => 'de', 'country' => 'nl'], $de['dimensions']);
        self::assertSame([], $de['skippedNodes']);

        // No site: whatever the earlier calls selected, the remaining change of the default site is published.
        $all = $this->service->publish(self::T1, null, []);
        self::assertSame(1, $all['publishedNodes']);
        self::assertNull($all['site']);
        self::assertArrayNotHasKey('dimensions', $all);
        self::assertSame('About from t1', $this->reader->getDocumentProperties('live', self::ABOUT_ID, [])['title']);
    }

    /**
     * @test
     */
    public function syncIsSupportedOnNeosNine(): void
    {
        self::assertTrue($this->service->supportsSync());
    }

    private function assertBridgeException(int $status, ?string $message, callable $call): void
    {
        try {
            $call();
            self::fail('Expected a BridgeException ' . $status);
        } catch (BridgeException $e) {
            self::assertSame($status, $e->getStatusCode(), $e->getMessage());
            if ($message !== null) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }
}
