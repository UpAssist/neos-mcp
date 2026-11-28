<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Support;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Domain\Repository\SiteRepository;

/**
 * Smoke test of the content fixture: a content repository with two sites, pages, content and a second dimension,
 * set up within 30 s and gone again after the test.
 */
class ContentRepositoryTestCaseTest extends ContentRepositoryTestCase
{
    private function nodeExists(string $id, array $dimensions): bool
    {
        return $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(
            fn () => $this->contentRepository()
                ->getContentSubgraph(WorkspaceName::forLive(), DimensionSpacePoint::fromArray($dimensions))
                ->findNodeById(NodeAggregateId::fromString($id)) !== null
        );
    }

    /**
     * @test
     */
    public function fixtureIsSetUpWithinTheTimeLimit(): void
    {
        self::assertLessThan(30.0, $this->contentSetupSeconds, sprintf('content setup took %.1f s', $this->contentSetupSeconds));

        $sites = $this->objectManager->get(SiteRepository::class);
        self::assertSame('test-site', $sites->findDefault()?->getNodeName()->value);
        self::assertNotNull($sites->findOneByNodeName('second-site'));
        self::assertSame(self::CONTENT_REPOSITORY_ID, $sites->findOneByNodeName('second-site')->getConfiguration()->contentRepositoryId->value);

        foreach ([self::SITE_ID, self::ABOUT_ID, self::INTRO_ID, self::CONTACT_ID, self::SECOND_SITE_ID, self::BLOG_ID] as $id) {
            self::assertTrue($this->nodeExists($id, self::DEFAULT_DIMENSIONS), $id . ' in the default dimensions');
        }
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
     * Each test gets a fresh fixture: what one test adds is gone in the next one.
     *
     * @test
     */
    public function setupIsRepeatable(): void
    {
        self::assertLessThan(30.0, $this->contentSetupSeconds);
        $this->resetContentRuntimeState();
        $this->setUpContentRepository();
        self::assertTrue($this->nodeExists(self::ABOUT_ID, self::DEFAULT_DIMENSIONS), 'setUp() of the content repository keeps existing content');
    }
}
