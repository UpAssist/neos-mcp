<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Package\PackageManager;
use Neos\Neos\Security\ContentRepositoryAuthProvider\ContentRepositoryAuthProvider;
use Neos\Utility\ObjectAccess;
use UpAssist\Neos\Mcp\Security\PreviewAuthProvider;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\NodeLocator;
use UpAssist\Neos\Mcp\Service\Content\PublishService;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * The tools of Editor access with Neos 9's own privileges: a refused privilege is the friendly tool error of
 * AbstractTool (the content repository's AccessDenied is mapped to Flow's AccessDeniedException on the tool path), and
 * a refused call changes nothing (the number of events of the content repository stays the same).
 */
class Neos9PrivilegeTest extends McpTestCase
{
    private const ALL_SCOPES = ['neos:read', 'neos:write', 'neos:publish'];

    private const SECRET_ID = 'mcp-test-secret';

    private const REVIEWED_ID = 'mcp-test-reviewed';

    public function setUp(): void
    {
        parent::setUp();
        $this->createSites(['editor']);
    }

    /**
     * Review Focus 4: every write tool on the page with the subtree tag "locked" (Testing Policy: EditNodePrivilege
     * granted to nobody), and moving another page into it.
     *
     * @test
     */
    public function testMissingEditPrivilegeReturnsToolErrorAndChangesNothing(): void
    {
        [$jwt, $session] = $this->session('editor');
        // the first call creates the AI workspace (events of its own)
        self::assertSame('About', $this->callToolForData($jwt, $session, 'neos_get_document_properties', ['node_id' => self::ABOUT_ID])['title']);
        $events = $this->eventCount();

        $calls = [
            'update' => ['neos_update_node_property', ['node_id' => '/sites/test-site/locked', 'property' => 'title', 'value' => 'Hacked']],
            'hide' => ['neos_update_node_property', ['node_id' => self::LOCKED_ID, 'property' => '_hidden', 'value' => 'true']],
            'delete' => ['neos_delete_node', ['node_id' => self::LOCKED_ID]],
            'content into it' => ['neos_create_content_node', ['parent_id' => self::LOCKED_MAIN_ID, 'node_type' => self::CONTENT_TYPE, 'properties' => ['title' => 'x']]],
            'page into it' => ['neos_create_document_node', ['parent_id' => self::LOCKED_ID, 'node_type' => self::PAGE_TYPE, 'properties' => ['title' => 'x']]],
            'move it' => ['neos_move_node', ['node_id' => self::LOCKED_ID, 'new_parent_id' => self::ABOUT_ID]],
            'move another page into it' => ['neos_move_node', ['node_id' => self::CONTACT_ID, 'new_parent_id' => self::LOCKED_ID]],
            'variant' => ['neos_create_node_variant', ['node_id' => self::LOCKED_ID, 'dimensions' => ['language' => 'fr']]],
        ];
        foreach ($calls as $case => [$tool, $arguments]) {
            $error = self::errorText($this->callTool($jwt, $session, $tool, $arguments));
            self::assertStringContainsString('not allowed', $error, $case);
            self::assertStringContainsString('Nothing was changed', $error, $case);
            foreach (['denied', 'Command', 'privilege', 'Neos\\', 'mcp-'] as $raw) {
                self::assertStringNotContainsString($raw, $error, $case . ': no text of the content repository');
            }
            self::assertSame($events, $this->eventCount(), $case . ': nothing written');
        }
        self::assertSame('Locked', $this->titleIn($this->workspaceName('editor'), self::LOCKED_ID));
        self::assertSame(0, $this->pendingIn($this->workspaceName('editor')));

        // the session keeps working
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => self::ABOUT_ID, 'property' => 'title', 'value' => 'Fine']);
        self::assertSame('Fine', $this->titleIn($this->workspaceName('editor'), self::ABOUT_ID));
    }

    /**
     * No authorization check is skipped: the services send their commands to the content repository of the registry,
     * whose auth provider is Neos' (the security context of the editor), and nothing in Classes/ disables the checks
     * except the preview token middleware (Developer access, read-only previews).
     *
     * @test
     */
    public function testServiceUsesAuthorizedContentRepository(): void
    {
        $classes = $this->objectManager->get(PackageManager::class)->getPackage('UpAssist.Neos.Mcp')->getPackagePath() . 'Classes';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($classes, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php' && str_contains((string)file_get_contents($file->getPathname()), 'withoutAuthorizationChecks')) {
                $found[] = substr($file->getPathname(), strlen($classes) + 1);
            }
        }
        // since 2.5.1 not even the preview switches authorization off
        self::assertSame([], $found);

        $crService = $this->objectManager->get(ContentRepositoryService::class);
        foreach ([ContentWriteService::class, ContentReadService::class, PublishService::class, NodeLocator::class] as $serviceClass) {
            self::assertSame($crService, ObjectAccess::getProperty($this->objectManager->get($serviceClass), 'crService', true), $serviceClass);
        }
        $crService->selectSite('test-site');
        $contentRepository = $crService->getContentRepository();
        self::assertSame($this->objectManager->get(ContentRepositoryRegistry::class)->get($this->contentRepositoryId()), $contentRepository);
        $authProvider = ObjectAccess::getProperty($contentRepository, 'authProvider', true);
        self::assertInstanceOf(PreviewAuthProvider::class, $authProvider);
        self::assertInstanceOf(ContentRepositoryAuthProvider::class, ObjectAccess::getProperty($authProvider, 'wrapped', true));
    }

    /**
     * Carried from Task 4, over the tools: a RestrictedEditor does not see a node only editors may read.
     *
     * @test
     */
    public function restrictedEditorCannotReadAHiddenNodeThroughTheTools(): void
    {
        $this->withoutChecks(function (): void {
            $origin = OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS);
            $this->contentRepository()->handle(
                CreateNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::SECRET_ID), NodeTypeName::fromString(self::PAGE_TYPE), $origin, NodeAggregateId::fromString(self::SITE_ID), null, PropertyValuesToWrite::fromArray(['title' => 'Secret', 'uriPathSegment' => 'secret']))
                    ->withNodeName(NodeName::fromString('secret'))
            );
            $this->contentRepository()->handle(TagSubtree::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::SECRET_ID), $origin->toDimensionSpacePoint(), NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS, SubtreeTag::fromString('secret')));
        });
        $this->createUser('restricted', ['Neos.Neos:RestrictedEditor', 'UpAssist.Neos.Mcp:EditorAccess']);
        [$jwt, $session] = $this->session('restricted');

        foreach (['neos_get_page_content', 'neos_get_document_properties'] as $tool) {
            foreach ([self::SECRET_ID, '/sites/test-site/secret'] as $reference) {
                $error = self::errorText($this->callTool($jwt, $session, $tool, ['node_id' => $reference]));
                self::assertStringContainsString('Node not found', $error, $tool . ' ' . $reference);
            }
        }
        self::assertNotContains('Secret', array_column($this->callToolForData($jwt, $session, 'neos_list_pages')['pages'], 'title'));

        // an editor sees it
        [$jwt, $session] = $this->session('editor');
        self::assertSame('Secret', $this->callToolForData($jwt, $session, 'neos_get_document_properties', ['node_id' => '/sites/test-site/secret'])['title']);
    }

    /**
     * Carried (Tasks 5, 8, 11): a page with UpAssist.Neos.Mcp:Mixin.ReviewStatus is marked "needs review" exactly once
     * per change through a tool (the "nodeMutated" signal of ContentWriteService; ReviewStatusCommandHook does not
     * mark as well). ReviewStatusEndToEndTest checks the REST bridge.
     *
     * @test
     */
    public function aToolWriteMarksThePageForReviewOnce(): void
    {
        $this->addNodeTypeForThisTest('UpAssist.Neos.Mcp:Test.ReviewedPage', ['superTypes' => [self::PAGE_TYPE => true, 'UpAssist.Neos.Mcp:Mixin.ReviewStatus' => true]]);
        $this->withoutChecks(function (): void {
            $this->contentRepository()->handle(
                CreateNodeAggregateWithNode::create(WorkspaceName::forLive(), NodeAggregateId::fromString(self::REVIEWED_ID), NodeTypeName::fromString('UpAssist.Neos.Mcp:Test.ReviewedPage'), OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS), NodeAggregateId::fromString(self::SITE_ID), null, PropertyValuesToWrite::fromArray(['title' => 'Reviewed', 'uriPathSegment' => 'reviewed']))
                    ->withNodeName(NodeName::fromString('reviewed'))
            );
        });
        [$jwt, $session] = $this->session('editor');

        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => self::REVIEWED_ID, 'property' => 'title', 'value' => 'Reviewed by AI']);

        $page = $this->withoutChecks(fn () => $this->contentRepository()->getContentSubgraph(WorkspaceName::fromString($this->workspaceName('editor')), DimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS))->findNodeById(NodeAggregateId::fromString(self::REVIEWED_ID)));
        self::assertSame('Reviewed by AI', $page?->getProperty('title'));
        self::assertSame('needsReview', $page->getProperty('reviewStatus'));
        $changelog = json_decode((string)$page->getProperty('reviewChangelog'), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $changelog, 'marked once');
        self::assertSame('propertyChanged', $changelog[0]['type']);
        self::assertSame('title', $changelog[0]['propertyName']);
        self::assertSame('approved', $this->withoutChecks(fn () => $this->contentRepository()->getContentSubgraph(WorkspaceName::forLive(), DimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS))->findNodeById(NodeAggregateId::fromString(self::REVIEWED_ID))?->getProperty('reviewStatus')));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @return array{string, string}
     */
    private function session(string $username): array
    {
        $jwt = $this->issueToken($username, 'at-' . bin2hex(random_bytes(4)), '+1 hour', self::ALL_SCOPES);
        $this->persistAndForget();
        return [$jwt, $this->initializedSession($jwt)];
    }

    private function eventCount(): int
    {
        return (int)$this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events');
    }
}
