<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Media\Domain\Model\ImageInterface;
use Neos\Neos\Domain\Link\Link;
use Neos\Neos\Domain\Repository\SiteRepository;

/**
 * Smoke test of the content fixture: a content repository with two sites, pages, content, references and a second
 * dimension, set up within 30 s and gone again after the test.
 */
class ContentRepositoryTestCaseTest extends ContentRepositoryTestCase
{
    private const LEFTOVER_ID = 'mcp-test-leftover';

    /** @param array<string, string> $dimensions */
    private function node(string $id, array $dimensions): ?Node
    {
        return $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(
            fn () => $this->contentRepository()
                ->getContentSubgraph(WorkspaceName::forLive(), DimensionSpacePoint::fromArray($dimensions))
                ->findNodeById(NodeAggregateId::fromString($id))
        );
    }

    /** @param array<string, string> $dimensions */
    private function nodeExists(string $id, array $dimensions): bool
    {
        return $this->node($id, $dimensions) !== null;
    }

    /**
     * @param array<string, string> $dimensions
     * @return list<string>
     */
    private function referenceTargets(string $id, string $name, array $dimensions): array
    {
        $references = $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(
            fn () => $this->contentRepository()
                ->getContentSubgraph(WorkspaceName::forLive(), DimensionSpacePoint::fromArray($dimensions))
                ->findReferences(NodeAggregateId::fromString($id), FindReferencesFilter::create(referenceName: $name))
        );
        $targets = [];
        foreach ($references as $reference) {
            $targets[] = $reference->node->aggregateId->value;
        }
        return $targets;
    }

    /**
     * @test
     */
    public function fixtureIsSetUpWithinTheTimeLimit(): void
    {
        self::assertLessThan(30.0, $this->contentSetupSeconds, sprintf('content setup took %.1f s', $this->contentSetupSeconds));

        $sites = $this->objectManager->get(SiteRepository::class);
        self::assertSame('test-site', $sites->findDefault()?->getNodeName()->value);
        $second = $sites->findOneByNodeName('second-site');
        self::assertNotNull($second);
        self::assertSame(self::CONTENT_REPOSITORY_ID, $second->getConfiguration()->contentRepositoryId->value);
        self::assertSame(self::SECOND_SITE_DIMENSIONS, $second->getConfiguration()->defaultDimensionSpacePoint->coordinates);

        foreach ([self::SITE_ID, self::ABOUT_ID, self::INTRO_ID, self::CONTACT_ID] as $id) {
            self::assertTrue($this->nodeExists($id, self::DEFAULT_DIMENSIONS), $id . ' in the default dimensions of test-site');
        }
        foreach ([self::SECOND_SITE_ID, self::BLOG_ID, self::ARCHIVE_ID, self::POST_ID] as $id) {
            self::assertTrue($this->nodeExists($id, self::SECOND_SITE_DIMENSIONS), $id . ' in the default dimensions of second-site');
        }
        // the content of second-site is not visible in test-site's defaults: a wrong site default finds nothing
        self::assertFalse($this->nodeExists(self::BLOG_ID, self::DEFAULT_DIMENSIONS));
    }

    /**
     * @test
     */
    public function fixtureHasReferencesLinkAndImage(): void
    {
        self::assertSame([self::CONTACT_ID], $this->referenceTargets(self::ABOUT_ID, 'relatedPage', self::DEFAULT_DIMENSIONS));
        self::assertSame([self::CONTACT_ID], $this->referenceTargets(self::ABOUT_ID, 'relatedPages', self::DEFAULT_DIMENSIONS));
        self::assertSame([self::CONTACT_ID], $this->referenceTargets(self::INTRO_ID, 'author', self::DEFAULT_DIMENSIONS));
        self::assertSame([self::ABOUT_ID, self::CONTACT_ID], $this->referenceTargets(self::INTRO_ID, 'pages', self::DEFAULT_DIMENSIONS));

        $intro = $this->node(self::INTRO_ID, self::DEFAULT_DIMENSIONS);
        self::assertNotNull($intro);
        $image = $intro->getProperty('image');
        self::assertInstanceOf(ImageInterface::class, $image);
        self::assertSame($this->fixtureImageId, $this->persistenceManager->getIdentifierByObject($image));
        $link = $intro->getProperty('link');
        self::assertInstanceOf(Link::class, $link);
        self::assertSame('node://' . self::CONTACT_ID, (string)$link->href);
    }

    /**
     * @test
     */
    public function secondDimensionAndFallbackAreConfigured(): void
    {
        $dimensions = array_keys($this->contentRepository()->getContentDimensionSource()->getContentDimensionsOrderedByPriority());
        self::assertSame(['language', 'country'], $dimensions);
        // de falls back to en, fr has no fallback; site nodes exist in every root dimension space point
        self::assertTrue($this->nodeExists(self::ABOUT_ID, ['language' => 'de', 'country' => 'nl']));
        self::assertFalse($this->nodeExists(self::ABOUT_ID, ['language' => 'fr', 'country' => 'nl']));
        self::assertFalse($this->nodeExists(self::ABOUT_ID, ['language' => 'en', 'country' => 'be']));
        self::assertTrue($this->nodeExists(self::SITE_ID, ['language' => 'fr', 'country' => 'be']));
    }

    /**
     * Adds a node; the next test checks that it is gone.
     *
     * @test
     */
    public function aNodeAddedInOneTest(): void
    {
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(fn () => $this->contentRepository()->handle(
            CreateNodeAggregateWithNode::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString(self::LEFTOVER_ID),
                NodeTypeName::fromString(self::PAGE_TYPE),
                OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS),
                NodeAggregateId::fromString(self::SITE_ID)
            )
        ));
        self::assertTrue($this->nodeExists(self::LEFTOVER_ID, self::DEFAULT_DIMENSIONS));
    }

    /**
     * Each test gets a fresh fixture: what one test adds is gone in the next one.
     *
     * @test
     * @depends aNodeAddedInOneTest
     */
    public function isGoneInTheNextOne(): void
    {
        self::assertLessThan(30.0, $this->contentSetupSeconds);
        self::assertFalse($this->nodeExists(self::LEFTOVER_ID, self::DEFAULT_DIMENSIONS), 'a node of the previous test survived');
        self::assertTrue($this->nodeExists(self::ABOUT_ID, self::DEFAULT_DIMENSIONS));
    }
}
