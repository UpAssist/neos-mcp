<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Tests\FunctionalTestCase;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\AssetService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\UploadSource;

/**
 * The write operations take every input explicitly (workspace, dimensions); no request is involved.
 */
class ContentWriteServiceTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private ContentWriteService $service;

    public function setUp(): void
    {
        parent::setUp();
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        $this->service = $this->objectManager->get(ContentWriteService::class);

        $workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        $live = $workspaceRepository->findByIdentifier('live');
        if ($live === null) {
            $live = new Workspace('live');
            $workspaceRepository->add($live);
        }
        $workspaceRepository->add(new Workspace('t1', $live));
        $workspaceRepository->add(new Workspace('t2', $live));
        $this->persistenceManager->persistAll();

        $nodeTypes = $this->objectManager->get(NodeTypeManager::class);
        $factory = $this->objectManager->get(ContextFactoryInterface::class);
        $sites = $factory->create(['workspaceName' => 'live'])->getRootNode()->createNode('sites', $nodeTypes->getNodeType('Neos.Neos:Sites'));
        $siteNode = $sites->createNode('test-site', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Site'));
        $siteNode->setProperty('title', 'Test Site');
        $siteNode->createNode('about', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Page'))->setProperty('title', 'About');
        $this->persistenceManager->persistAll();
    }

    public function tearDown(): void
    {
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        parent::tearDown();
    }

    private function titleIn(string $workspace, string $path): ?string
    {
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        $context = $this->objectManager->get(ContextFactoryInterface::class)->create(['workspaceName' => $workspace]);
        return $context->getNode($path)?->getProperty('title');
    }

    /**
     * @test
     */
    public function testUpdateWritesOnlyGivenWorkspace(): void
    {
        $result = $this->service->updateNodeProperty('t1', '/sites/test-site/about', 'title', 'Changed', []);

        self::assertTrue($result['success']);
        self::assertSame('Changed', $result['newValue']);
        self::assertSame('Changed', $this->titleIn('t1', '/sites/test-site/about'));
        self::assertSame('About', $this->titleIn('live', '/sites/test-site/about'));
        self::assertSame('About', $this->titleIn('t2', '/sites/test-site/about'));
    }

    /**
     * @test
     */
    public function createMoveAndDeleteWorkInTheGivenWorkspace(): void
    {
        $created = $this->service->createDocumentNode('t1', '/sites/test-site', 'UpAssist.Neos.Mcp:Test.Page', ['title' => 'Draft'], 'draft');
        self::assertSame('Draft', $this->titleIn('t1', '/sites/test-site/draft'));
        self::assertNull($this->titleIn('live', '/sites/test-site/draft'));

        $moved = $this->service->moveNode('t1', '/sites/test-site/draft', '', '/sites/test-site/about', '');
        self::assertTrue($moved['success']);

        $deleted = $this->service->deleteNode('t1', $created['node']['contextPath'] ?? '/sites/test-site/draft');
        self::assertTrue($deleted['success']);
        self::assertNull($this->titleIn('t1', '/sites/test-site/draft'));
    }

    /**
     * @test
     */
    public function validationErrorsAreBridgeExceptionsWithTheRestStatus(): void
    {
        $cases = [
            [400, fn () => $this->service->updateNodeProperty('t1', '', 'title', 'x')],
            [404, fn () => $this->service->updateNodeProperty('t1', '/sites/test-site/nope', 'title', 'x')],
            [400, fn () => $this->service->createContentNode('t1', '', '')],
            [404, fn () => $this->service->createContentNode('t1', '/sites/test-site/nope', 'UpAssist.Neos.Mcp:Test.Page')],
            [400, fn () => $this->service->moveNode('t1', '/sites/test-site/about')],
            [400, fn () => $this->service->createNodeVariant('t1', '/sites/test-site/about')],
            [400, fn () => $this->service->createNodeVariant('t1', '/sites/test-site/about', '', 'weird', ['language' => 'en_US'])],
        ];
        foreach ($cases as $i => [$status, $call]) {
            try {
                $call();
                self::fail('Expected a BridgeException for case ' . $i);
            } catch (BridgeException $e) {
                self::assertSame($status, $e->getStatusCode(), 'case ' . $i . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * @test
     */
    public function theReviewStatusHookRunsForServiceWrites(): void
    {
        $signals = [];
        $dispatcher = $this->objectManager->get(\Neos\Flow\SignalSlot\Dispatcher::class);
        $dispatcher->connect(ContentWriteService::class, 'nodeMutated', function ($node, $description) use (&$signals) {
            $signals[] = $description;
        });
        $this->service->updateNodeProperty('t1', '/sites/test-site/about', 'title', 'Changed');
        self::assertSame(["Property 'title' changed"], $signals);
    }

    /**
     * @test
     */
    public function assetServiceUploadsFromBase64AndFindsDuplicates(): void
    {
        $assets = $this->objectManager->get(AssetService::class);
        $first = $assets->uploadAsset(UploadSource::fromBase64(self::PNG_BASE64, 'pixel.png'), ['title' => 'Pixel', 'tags' => ['svc-tag']]);
        self::assertFalse($first['duplicate']);
        self::assertSame(['svc-tag'], $first['asset']['tags']);

        $second = $assets->uploadAsset(UploadSource::fromBase64(self::PNG_BASE64, 'pixel.png'));
        self::assertTrue($second['duplicate']);
        self::assertSame($first['asset']['identifier'], $second['asset']['identifier']);

        self::assertContains('svc-tag', array_column($assets->listAssetTags()['tags'], 'label'));
        self::assertSame(1, $assets->listAssets('image', 'svc-tag')['total']);
    }

    /**
     * @test
     */
    public function assetServiceUploadsFromALocalPath(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mcp') . '.png';
        file_put_contents($path, base64_decode(self::PNG_BASE64));
        try {
            $result = $this->objectManager->get(AssetService::class)->uploadAsset(UploadSource::fromLocalPath($path));
            self::assertSame(basename($path), $result['asset']['filename']);
        } finally {
            unlink($path);
        }
    }

    /**
     * @test
     */
    public function invalidUploadSourcesAreBadRequests(): void
    {
        $assets = $this->objectManager->get(AssetService::class);
        $sources = [
            UploadSource::fromBase64('', 'a.png'),
            UploadSource::fromBase64('***', 'a.png'),
            UploadSource::fromLocalPath('/nonexistent/file.png'),
            UploadSource::fromUrl('file:///etc/passwd'),
            UploadSource::fromUrl('http://127.0.0.1/x.png'),
        ];
        foreach ($sources as $i => $source) {
            try {
                $assets->uploadAsset($source);
                self::fail('Expected a BridgeException for source ' . $i);
            } catch (BridgeException $e) {
                self::assertSame(400, $e->getStatusCode(), 'source ' . $i);
            }
        }
    }

    /**
     * Documents (does not endorse) the behaviour of the REST bridge: the service does not check the
     * workspace, Neos 8's ContextFactory creates an unknown one implicitly. Callers pass an existing one.
     *
     * @test
     */
    public function anUnknownWorkspaceIsCreatedImplicitlyByTheContextFactory(): void
    {
        $repository = $this->objectManager->get(WorkspaceRepository::class);
        self::assertNull($repository->findByIdentifier('not-yet'));

        $this->service->updateNodeProperty('not-yet', '/sites/test-site/about', 'title', 'Changed');
        $this->persistenceManager->persistAll();

        self::assertNotNull($repository->findByIdentifier('not-yet'));
        self::assertSame('Changed', $this->titleIn('not-yet', '/sites/test-site/about'));
        self::assertSame('About', $this->titleIn('live', '/sites/test-site/about'));
    }
}
