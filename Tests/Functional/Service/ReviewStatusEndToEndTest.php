<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Authentication\Token\BearerToken;
use Neos\Flow\Security\Authentication\TokenAndProviderFactoryInterface;
use Neos\Flow\Security\Authentication\TokenInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Utility\ObjectAccess;
use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * Carried (Tasks 5, 8, 11), REST bridge: a change of a page with UpAssist.Neos.Mcp:Mixin.ReviewStatus marks it "needs
 * review" exactly once (the "nodeMutated" signal of ContentWriteService; ReviewStatusCommandHook does not mark as
 * well). Neos9PrivilegeTest::aToolWriteMarksThePageForReviewOnce checks Editor access.
 */
class ReviewStatusEndToEndTest extends ContentRepositoryTestCase
{
    private const TOKEN = 'functional-test-token';

    private const REVIEWED_ID = 'mcp-test-reviewed';

    protected function setUp(): void
    {
        parent::setUp();
        $this->addNodeTypeForThisTest('UpAssist.Neos.Mcp:Test.ReviewedPage', ['superTypes' => [self::PAGE_TYPE => true, 'UpAssist.Neos.Mcp:Mixin.ReviewStatus' => true]]);
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function (): void {
            $this->contentRepository()->handle(
                CreateNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::REVIEWED_ID), NodeTypeName::fromString('UpAssist.Neos.Mcp:Test.ReviewedPage'), OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS), NodeAggregateId::fromString(self::SITE_ID), null, PropertyValuesToWrite::fromArray(['title' => 'Reviewed', 'uriPathSegment' => 'reviewed']))
                    ->withNodeName(NodeName::fromString('reviewed'))
            );
        });
    }

    /**
     * @test
     */
    public function aRestWriteMarksThePageForReviewOnce(): void
    {
        self::assertSame(200, $this->post('setupWorkspace', [])->getStatusCode());
        $response = $this->post('updateNodeProperty', ['nodeAggregateId' => self::REVIEWED_ID, 'property' => 'title', 'value' => 'Reviewed by REST']);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());

        $page = $this->page('mcp');
        self::assertSame('Reviewed by REST', $page?->getProperty('title'));
        self::assertSame('needsReview', $page->getProperty('reviewStatus'));
        $changelog = json_decode((string)$page->getProperty('reviewChangelog'), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $changelog, 'marked once');
        self::assertSame('title', $changelog[0]['propertyName']);
        self::assertSame('approved', $this->page('live')?->getProperty('reviewStatus'));
    }

    private function page(string $workspace): ?Node
    {
        $node = null;
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($workspace, &$node): void {
            $node = $this->contentRepository()->getContentSubgraph(WorkspaceName::fromString($workspace), DimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS))
                ->findNodeById(NodeAggregateId::fromString(self::REVIEWED_ID));
        });
        return $node;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function post(string $action, array $arguments): ResponseInterface
    {
        // every real request starts with a fresh security context and without memoized site or dimensions
        $service = $this->objectManager->get(ContentRepositoryService::class);
        foreach (['defaultSite', 'selectedSite', 'requestedDimensionSpacePoint'] as $property) {
            ObjectAccess::setProperty($service, $property, null, true);
        }
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            $token->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
            if ($token instanceof BearerToken) {
                ObjectAccess::setProperty($token, 'credentials', ['bearer' => ''], true);
            }
        }
        $this->objectManager->get(SecurityContext::class)->clearContext();
        $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN];
        return $this->browser->request('http://localhost/neos/mcp/' . $action, 'POST', [], [], $headers, json_encode($arguments, JSON_THROW_ON_ERROR));
    }
}
