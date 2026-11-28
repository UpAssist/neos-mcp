<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Context as SecurityContext;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * Editor access (the contract methods of ContentWriteService): Neos 9 commits every command at once, so an operation
 * validates all its input before the first command. A failing validation is a BridgeException with a 4xx status and
 * nothing written: the number of events of the content repository is the same before and after.
 */
class ContentWriteServiceAtomicityTest extends ContentRepositoryTestCase
{
    private const T1 = 't1';

    private ContentWriteService $service;

    private ContentReadService $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->objectManager->get(ContentWriteService::class);
        $this->reader = $this->objectManager->get(ContentReadService::class);
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function (): void {
            $this->objectManager->get(ContentRepositoryService::class)->ensureWorkspace(self::T1, 'T1', '');
        });
        $this->resetContentRuntimeState();
    }

    /**
     * Review Focus 3: a reference the content repository refuses (here: the root node, which cannot be referenced)
     * used to be set by a second command, after the node was created.
     *
     * @test
     */
    public function testCreateWithInvalidReferenceLeavesNoNode(): void
    {
        $cases = [
            'unknown target' => [404, ['title' => 'News', 'relatedPage' => 'mcp-test-nope']],
            'root node as target' => [422, ['title' => 'News', 'relatedPage' => self::SITES_ROOT_ID]],
            // a content node whose "author" only takes pages
            'target of the wrong node type' => [422, [], self::CONTENT_TYPE, self::ABOUT_MAIN_ID, ['title' => 'News', 'author' => self::INTRO_ID]],
            'two targets for a single reference' => [422, ['title' => 'News', 'relatedPage' => [self::ABOUT_ID, self::CONTACT_ID]]],
        ];
        foreach ($cases as $case => $definition) {
            [$status, $properties] = $definition;
            $events = $this->eventCount();
            if (isset($definition[2])) {
                $this->assertRefused($status, null, fn () => $this->service->createContentNode(self::T1, $definition[3], $definition[2], $definition[4]), $case);
            } else {
                $this->assertRefused($status, null, fn () => $this->service->createDocumentNode(self::T1, '/sites/test-site', self::PAGE_TYPE, $properties, 'news'), $case);
            }
            self::assertSame($events, $this->eventCount(), $case . ': nothing written');
        }
        self::assertSame(['Test Site', 'About', 'Contact'], $this->pageTitles());
    }

    /**
     * @test
     */
    public function testCreateWithInvalidPropertyLeavesNoNode(): void
    {
        $cases = [
            'integer expected' => [400, "Property 'priority' of UpAssist.Neos.Mcp:Test.Page expects an integer", ['title' => 'News', 'priority' => 'high']],
            'unknown property' => [400, "UpAssist.Neos.Mcp:Test.Page has no property 'colour'", ['title' => 'News', 'colour' => 'red']],
            'invalid date' => [400, 'Invalid date format: someday', ['title' => 'News', 'publishedAt' => 'someday']],
            'string expected' => [400, "Property 'title' of UpAssist.Neos.Mcp:Test.Page expects a string", ['title' => ['an' => 'object']]],
            'unknown node type' => [400, 'Unknown node type: UpAssist.Neos.Mcp:Test.Nope', ['title' => 'News'], 'UpAssist.Neos.Mcp:Test.Nope'],
            'abstract node type' => [422, 'Node type Neos.Neos:Document is abstract and cannot be created', ['title' => 'News'], 'Neos.Neos:Document'],
            'name taken' => [409, "A node named 'about' already exists below /test-site", ['title' => 'News'], self::PAGE_TYPE, 'about'],
            'name of a tethered node' => [409, "A node named 'main' already exists below /test-site", ['title' => 'News'], self::PAGE_TYPE, 'main'],
        ];
        foreach ($cases as $case => $definition) {
            [$status, $message, $properties] = $definition;
            $events = $this->eventCount();
            $this->assertRefused($status, $message, fn () => $this->service->createDocumentNode(self::T1, '/sites/test-site', $definition[3] ?? self::PAGE_TYPE, $properties, $definition[4] ?? 'news'), $case);
            self::assertSame($events, $this->eventCount(), $case . ': nothing written');
        }
        // the content node of an image property: an asset that does not exist
        $events = $this->eventCount();
        $this->assertRefused(404, 'Asset not found: nope', fn () => $this->service->createContentNode(self::T1, self::ABOUT_MAIN_ID, self::CONTENT_TYPE, ['title' => 'x', 'image' => 'nope']), 'asset');
        self::assertSame($events, $this->eventCount(), 'asset: nothing written');
        self::assertSame(['Test Site', 'About', 'Contact'], $this->pageTitles());
    }

    /**
     * Node type constraints, also those of a tethered collection: 422 as on Neos 8, before the content repository
     * refuses the command.
     *
     * @test
     */
    public function testCreateUnderDisallowedParentLeavesNoNode(): void
    {
        $events = $this->eventCount();
        $this->assertRefused(422, 'Node type UpAssist.Neos.Mcp:Test.ContentWithImage is not allowed in /test-site (UpAssist.Neos.Mcp:Test.Site), see the constraints of the node types.', fn () => $this->service->createContentNode(self::T1, self::SITE_ID, self::CONTENT_TYPE, ['title' => 'x']));
        $this->assertRefused(422, null, fn () => $this->service->createDocumentNode(self::T1, self::ABOUT_MAIN_ID, self::PAGE_TYPE, ['title' => 'Page in content'], 'page-in-content'), 'page in a content collection');
        $this->assertRefused(422, null, fn () => $this->service->createContentNode(self::T1, self::INTRO_ID, self::CONTENT_TYPE, ['title' => 'x']), 'content in content');
        self::assertSame($events, $this->eventCount(), 'nothing written');

        // and where it is allowed, it works
        $created = $this->service->createContentNode(self::T1, self::ABOUT_MAIN_ID, self::CONTENT_TYPE, ['title' => 'Allowed']);
        self::assertTrue($created['success']);
    }

    /**
     * insertBefore / insertAfter: the sibling must exist and be a child of the parent; insertAfter is a single
     * command (no create followed by a move that could fail).
     *
     * @test
     */
    public function testCreateWithASiblingOutsideOfTheParentLeavesNoNode(): void
    {
        $events = $this->eventCount();
        $this->assertRefused(404, 'insertAfter node not found: mcp-test-nope', fn () => $this->service->createDocumentNode(self::T1, self::SITE_ID, self::PAGE_TYPE, ['title' => 'News'], 'news', '', 'mcp-test-nope'));
        $this->assertRefused(400, null, fn () => $this->service->createDocumentNode(self::T1, self::SITE_ID, self::PAGE_TYPE, ['title' => 'News'], 'news', '', self::INTRO_ID), 'sibling below another parent');
        $this->assertRefused(400, null, fn () => $this->service->createDocumentNode(self::T1, self::SITE_ID, self::PAGE_TYPE, ['title' => 'News'], 'news', '/sites/second-site/blog'), 'sibling in another site');
        self::assertSame($events, $this->eventCount(), 'nothing written');

        $this->service->createDocumentNode(self::T1, self::SITE_ID, self::PAGE_TYPE, ['title' => 'Last'], 'last', '', self::CONTACT_ID);
        $this->service->createDocumentNode(self::T1, self::SITE_ID, self::PAGE_TYPE, ['title' => 'Second'], 'second', '', self::ABOUT_ID);
        self::assertSame(['Test Site', 'About', 'Second', 'Contact', 'Last'], $this->pageTitles());
    }

    /**
     * Carried: a new parent or sibling of another site (here a path reference of second-site) was resolved to its id
     * and the node was moved into the other site.
     *
     * @test
     */
    public function testMoveToOtherSiteParentRefused(): void
    {
        $events = $this->eventCount();
        foreach (['/sites/second-site', self::SECOND_SITE_ID, '/second-site/blog/main'] as $newParent) {
            $this->assertRefused(400, null, fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, '', '', $newParent), 'new parent ' . $newParent);
        }
        $this->assertRefused(400, null, fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, '/sites/second-site/blog'), 'insertBefore of another site');
        $this->assertRefused(400, null, fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, '', self::ARCHIVE_ID), 'insertAfter of another site');
        self::assertSame($events, $this->eventCount(), 'nothing written');
        self::assertSame(['Test Site', 'About', 'Contact'], $this->pageTitles());
    }

    /**
     * moveNode: the target must exist, the node type must be allowed in the new parent, a node cannot go below
     * itself, tethered and site nodes stay where they are, a name may not be taken in the new parent.
     *
     * @test
     */
    public function testInvalidMovesLeaveNothing(): void
    {
        $events = $this->eventCount();
        $this->assertRefused(404, 'newParent node not found: mcp-test-nope', fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, '', '', 'mcp-test-nope'));
        $this->assertRefused(422, null, fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, '', '', self::ABOUT_MAIN_ID), 'page into a content collection');
        $this->assertRefused(422, null, fn () => $this->service->moveNode(self::T1, self::ABOUT_ID, '', '', self::ABOUT_ID), 'into itself');
        $this->assertRefused(422, null, fn () => $this->service->moveNode(self::T1, self::ABOUT_MAIN_ID, '', '', self::CONTACT_ID), 'a tethered node');
        $this->assertRefused(422, null, fn () => $this->service->moveNode(self::T1, self::SITE_ID, '', '', self::ABOUT_ID), 'the site node');
        $this->assertRefused(422, null, fn () => $this->service->deleteNode(self::T1, self::ABOUT_MAIN_ID), 'removing a tethered node');
        $this->assertRefused(422, null, fn () => $this->service->deleteNode(self::T1, self::SITE_ID), 'removing the site node');
        self::assertSame($events, $this->eventCount(), 'nothing written');

        // moving next to a node below another parent moves into that parent
        $this->service->moveNode(self::T1, self::CONTACT_ID, '', '', self::ABOUT_ID);
        self::assertSame(['Test Site', 'About', 'Contact'], $this->pageTitles());
        $this->service->moveNode(self::T1, self::CONTACT_ID, self::ABOUT_ID);
        self::assertSame(['Test Site', 'Contact', 'About'], $this->pageTitles());
    }

    /**
     * Ruling 6: on the tool path an integer property takes a number (the tools pass every value as a string), and an
     * empty value clears an image. The REST bridge keeps its behaviour (snapshots).
     *
     * @test
     */
    public function testToolPathSetsIntegersAndClearsImages(): void
    {
        $result = $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'priority', '5');
        self::assertSame('5', $result['newValue']);
        self::assertSame(5, $this->property(self::ABOUT_ID, 'priority'));

        $this->service->updateNodeProperty(self::T1, self::INTRO_ID, 'image', '');
        self::assertNull($this->property(self::INTRO_ID, 'image'));

        $events = $this->eventCount();
        $this->assertRefused(400, null, fn () => $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'priority', '5.5'), 'not an integer');
        $this->assertRefused(400, null, fn () => $this->service->updateNodeProperty(self::T1, self::ABOUT_ID, 'colour', 'red'), 'unknown property');
        $this->assertRefused(404, null, fn () => $this->service->updateNodeProperty(self::T1, self::INTRO_ID, 'author', 'mcp-test-nope'), 'unknown reference target');
        $this->assertRefused(422, null, fn () => $this->service->updateNodeProperty(self::T1, self::INTRO_ID, 'author', self::INTRO_ID), 'reference target of the wrong type');
        self::assertSame($events, $this->eventCount(), 'nothing written');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function assertRefused(int $status, ?string $message, \Closure $call, string $case = ''): void
    {
        try {
            $call();
            self::fail('Expected a BridgeException ' . $status . ' ' . $case);
        } catch (BridgeException $exception) {
            self::assertSame($status, $exception->getStatusCode(), $case . ': ' . $exception->getMessage());
            if ($message !== null) {
                self::assertStringStartsWith($message, $exception->getMessage(), $case);
            }
        }
    }

    private function eventCount(): int
    {
        return (int)$this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events');
    }

    /**
     * @return list<string>
     */
    private function pageTitles(): array
    {
        return array_values(array_column($this->reader->listPages(self::T1, 'test-site', [])['pages'], 'title'));
    }

    private function property(string $nodeAggregateId, string $property): mixed
    {
        $value = null;
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($nodeAggregateId, $property, &$value): void {
            $value = $this->contentRepository()
                ->getContentSubgraph(WorkspaceName::fromString(self::T1), DimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS))
                ->findNodeById(NodeAggregateId::fromString($nodeAggregateId))
                ?->getProperty($property);
        });
        return $value;
    }
}
