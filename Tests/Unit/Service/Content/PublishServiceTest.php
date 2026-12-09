<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Service\Content;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Fusion\Cache\ContentCacheFlusher;
use Neos\Neos\Service\PublishingService;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\PublishService;
use UpAssist\Neos\Mcp\Service\SiteService;

/**
 * Publishing a document together with its content: Neos emits nodePublished only for the document, so the
 * service registers every published node with the content cache flusher itself.
 */
class PublishServiceTest extends UnitTestCase
{
    /**
     * @test
     */
    public function publishRegistersEveryPublishedNodeWithTheContentCacheFlusher(): void
    {
        $live = $this->createMock(Workspace::class);
        $workspace = $this->createMock(Workspace::class);
        $workspace->method('getBaseWorkspace')->willReturn($live);

        $document = $this->createMock(NodeInterface::class);
        $content = $this->createMock(NodeInterface::class);

        $flusher = $this->createMock(ContentCacheFlusher::class);
        $registered = [];
        $flusher->expects(self::exactly(2))->method('registerNodeChange')->willReturnCallback(
            function (NodeInterface $node, ?Workspace $target) use (&$registered, $live): void {
                self::assertSame($live, $target);
                $registered[] = $node;
            }
        );

        $service = $this->createService($workspace, [$document, $content], $flusher);
        $result = $service->publish('mcp', null);

        self::assertSame(2, $result['publishedNodes']);
        self::assertSame([$document, $content], $registered);
    }

    /**
     * @test
     */
    public function publishWithNothingToPublishFlushesNothing(): void
    {
        $workspace = $this->createMock(Workspace::class);
        $workspace->method('getBaseWorkspace')->willReturn($this->createMock(Workspace::class));

        $flusher = $this->createMock(ContentCacheFlusher::class);
        $flusher->expects(self::never())->method('registerNodeChange');

        $result = $this->createService($workspace, [], $flusher)->publish('mcp', null);

        self::assertSame(0, $result['publishedNodes']);
    }

    /**
     * @param NodeInterface[] $unpublished
     */
    private function createService(Workspace $workspace, array $unpublished, ContentCacheFlusher $flusher): PublishService
    {
        $workspaceRepository = $this->createMock(WorkspaceRepository::class);
        $workspaceRepository->method('findByIdentifier')->with('mcp')->willReturn($workspace);

        $siteService = $this->createMock(SiteService::class);
        $siteService->method('hasSelectedSite')->willReturn(false);

        $contentReadService = $this->createMock(ContentReadService::class);
        $contentReadService->method('unpublishedNodesOfSite')->willReturn($unpublished);

        $publishingService = $this->createMock(PublishingService::class);
        $publishingService->expects($unpublished === [] ? self::never() : self::once())
            ->method('publishNodes')->with($unpublished);

        $service = new PublishService();
        $this->inject($service, 'workspaceRepository', $workspaceRepository);
        $this->inject($service, 'siteService', $siteService);
        $this->inject($service, 'contentReadService', $contentReadService);
        $this->inject($service, 'publishingService', $publishingService);
        $this->inject($service, 'persistenceManager', $this->createMock(PersistenceManagerInterface::class));
        $this->inject($service, 'contentCacheFlusher', $flusher);

        return $service;
    }
}
