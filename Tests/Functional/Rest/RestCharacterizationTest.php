<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Rest;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\DomainRepository;
use Neos\Neos\Domain\Repository\SiteRepository;

/**
 * Characterization of the REST responses of McpBridgeController and EntityCrudController
 * ("Developer access"). Every case is compared with a JSON snapshot (status code and decoded body);
 * the snapshots are the safety net for moving the controller logic into services.
 *
 * A missing snapshot is written and the test fails once, so that the new snapshot is reviewed
 * before it is committed. Volatile values (identifiers, dates, preview tokens, random node name
 * suffixes) are replaced by <id>, <date> and <token> before comparing.
 */
class RestCharacterizationTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    protected $testableHttpEnabled = true;

    private const TOKEN = 'functional-test-token';

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const SITE = '/sites/test-site';

    private const PAGE = '/sites/test-site/about';

    private const CONTENT = '/sites/test-site/about/main/intro';

    private const CONTENT_TYPE = 'UpAssist.Neos.Mcp:Test.ContentWithImage';

    private const PAGE_TYPE = 'UpAssist.Neos.Mcp:Test.Page';

    private const SEO_PROPERTIES = [
        'titleOverride', 'metaDescription', 'metaKeywords', 'metaRobotsNoindex', 'metaRobotsNofollow',
        'twitterCardType', 'twitterCardCreator', 'twitterCardTitle', 'twitterCardDescription', 'twitterCardImage',
        'canonicalLink', 'openGraphType', 'openGraphTitle', 'openGraphDescription', 'openGraphImage',
        'xmlSitemapChangeFrequency', 'xmlSitemapPriority',
    ];

    public function setUp(): void
    {
        parent::setUp();
        // The database is dropped after every test; cached contexts would still hold the previous test's workspace.
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        $this->createFixture();
    }

    public function tearDown(): void
    {
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        parent::tearDown();
    }

    /**
     * Live workspace with the site "test-site" (primary domain test-site.localhost), the pages "about"
     * and "contact" and one content node "intro" on "about". The "mcp" workspace is created by the
     * cases that need it, so that setupWorkspace can be characterized as well.
     */
    private function createFixture(): void
    {
        $workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        $live = $workspaceRepository->findByIdentifier('live');
        if ($live === null) {
            $live = new Workspace('live');
            $workspaceRepository->add($live);
            $this->persistenceManager->persistAll();
        }

        $context = $this->objectManager->get(ContextFactoryInterface::class)->create(['workspaceName' => 'live']);
        $nodeTypes = $this->objectManager->get(NodeTypeManager::class);
        $sites = $context->getRootNode()->createNode('sites', $nodeTypes->getNodeType('Neos.Neos:Sites'));
        $siteNode = $sites->createNode('test-site', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Site'));
        $siteNode->setProperty('title', 'Test Site');
        $siteNode->setProperty('uriPathSegment', 'test-site');
        $about = $siteNode->createNode('about', $nodeTypes->getNodeType(self::PAGE_TYPE));
        $about->setProperty('title', 'About');
        $about->setProperty('uriPathSegment', 'about');
        $contact = $siteNode->createNode('contact', $nodeTypes->getNodeType(self::PAGE_TYPE));
        $contact->setProperty('title', 'Contact');
        $contact->setProperty('uriPathSegment', 'contact');
        $intro = $about->getNode('main')->createNode('intro', $nodeTypes->getNodeType(self::CONTENT_TYPE));
        $intro->setProperty('title', 'Intro');

        $site = new Site('test-site');
        $site->setName('Test Site');
        $site->setState(Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
        $this->objectManager->get(SiteRepository::class)->add($site);
        $this->persistenceManager->persistAll();

        $domain = new Domain();
        $domain->setHostname('test-site.localhost');
        $domain->setSite($site);
        $domain->setActive(true);
        $this->objectManager->get(DomainRepository::class)->add($domain);
        $site->setPrimaryDomain($domain);
        $this->objectManager->get(SiteRepository::class)->update($site);
        $this->persistenceManager->persistAll();
    }

    private function createMcpWorkspace(): void
    {
        $workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        if ($workspaceRepository->findByIdentifier('mcp') === null) {
            $workspaceRepository->add(new Workspace('mcp', $workspaceRepository->findByIdentifier('live')));
            $this->persistenceManager->persistAll();
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     *     case name => [HTTP method, action path, arguments, setup]
     */
    public static function caseProvider(): array
    {
        $cases = [
            // --- McpBridgeController ---------------------------------------------------------------------------
            'listSites' => ['GET', 'listSites', [], 'mcp'],
            'listSites-unauthorized' => ['GET', 'listSites', [], 'unauthorized'],
            'getSiteContext' => ['GET', 'getSiteContext', [], 'mcp'],
            'setupWorkspace' => ['POST', 'setupWorkspace', [], 'none'],
            'setupWorkspace-existing' => ['POST', 'setupWorkspace', [], 'mcp'],
            'listPages' => ['GET', 'listPages', [], 'mcp'],
            'listPages-workspace-missing' => ['GET', 'listPages', [], 'none'],
            'getPageContent' => ['GET', 'getPageContent', ['nodePath' => self::PAGE], 'mcp'],
            'getPageContent-missing-argument' => ['GET', 'getPageContent', [], 'mcp'],
            'getPageContent-unknown-node' => ['GET', 'getPageContent', ['nodePath' => '/sites/test-site/nope'], 'mcp'],
            'getDocumentProperties' => ['GET', 'getDocumentProperties', ['nodePath' => self::PAGE], 'mcp'],
            'getDocumentProperties-missing-argument' => ['GET', 'getDocumentProperties', [], 'mcp'],
            'getDocumentProperties-unknown-node' => ['GET', 'getDocumentProperties', ['nodePath' => '/sites/test-site/nope'], 'mcp'],
            'listNodeTypes' => ['GET', 'listNodeTypes', [], 'mcp'],
            'listNodeTypes-document' => ['GET', 'listNodeTypes', ['filter' => 'document'], 'mcp'],
            'listPendingChanges' => ['GET', 'listPendingChanges', [], 'mcp'],
            'listPendingChanges-with-changes' => ['GET', 'listPendingChanges', [], 'pending-change'],
            'listPendingChanges-unknown-workspace' => ['GET', 'listPendingChanges', ['workspace' => 'nope'], 'mcp'],
            'getPreviewUrl' => ['GET', 'getPreviewUrl', ['nodePath' => self::PAGE], 'mcp'],
            'getPreviewUrl-missing-argument' => ['GET', 'getPreviewUrl', [], 'mcp'],
            'getPreviewUrl-unknown-node' => ['GET', 'getPreviewUrl', ['nodePath' => '/sites/test-site/nope'], 'mcp'],
            'createContentNode' => ['POST', 'createContentNode', ['parentPath' => self::PAGE . '/main', 'nodeType' => self::CONTENT_TYPE, 'properties' => ['title' => 'New content']], 'mcp'],
            'createContentNode-missing-argument' => ['POST', 'createContentNode', ['parentPath' => self::PAGE . '/main'], 'mcp'],
            'createContentNode-unknown-parent' => ['POST', 'createContentNode', ['parentPath' => '/sites/test-site/nope', 'nodeType' => self::CONTENT_TYPE], 'mcp'],
            'createDocumentNode' => ['POST', 'createDocumentNode', ['parentPath' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'news', 'properties' => ['title' => 'News', 'uriPathSegment' => 'news']], 'mcp'],
            'createDocumentNode-insert-after' => ['POST', 'createDocumentNode', ['parentPath' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'team', 'insertAfter' => self::PAGE, 'properties' => ['title' => 'Team', 'uriPathSegment' => 'team']], 'mcp'],
            'createDocumentNode-missing-argument' => ['POST', 'createDocumentNode', ['parentPath' => self::SITE], 'mcp'],
            'createDocumentNode-unknown-parent' => ['POST', 'createDocumentNode', ['parentPath' => '/sites/test-site/nope', 'nodeType' => self::PAGE_TYPE], 'mcp'],
            'moveNode-insert-before' => ['POST', 'moveNode', ['contextPath' => self::PAGE, 'insertBefore' => '/sites/test-site/contact'], 'mcp'],
            'moveNode-new-parent' => ['POST', 'moveNode', ['contextPath' => '/sites/test-site/contact', 'newParentPath' => self::PAGE], 'mcp'],
            'moveNode-missing-argument' => ['POST', 'moveNode', [], 'mcp'],
            'moveNode-unknown-node' => ['POST', 'moveNode', ['contextPath' => '/sites/test-site/nope', 'insertBefore' => self::PAGE], 'mcp'],
            'updateNodeProperty' => ['POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'About us'], 'mcp'],
            'updateNodeProperty-missing-argument' => ['POST', 'updateNodeProperty', ['contextPath' => self::PAGE], 'mcp'],
            'updateNodeProperty-unknown-node' => ['POST', 'updateNodeProperty', ['contextPath' => '/sites/test-site/nope', 'property' => 'title', 'value' => 'x'], 'mcp'],
            'deleteNode' => ['POST', 'deleteNode', ['contextPath' => self::CONTENT], 'mcp'],
            'deleteNode-missing-argument' => ['POST', 'deleteNode', [], 'mcp'],
            'deleteNode-unknown-node' => ['POST', 'deleteNode', ['contextPath' => '/sites/test-site/nope'], 'mcp'],
            'createNodeVariant-missing-argument' => ['POST', 'createNodeVariant', [], 'mcp'],
            'createNodeVariant-missing-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE], 'mcp'],
            'createNodeVariant' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'de'], 'mode' => 'copy'], 'mcp'],
            'createNodeVariant-invalid-mode' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'de'], 'mode' => 'nope'], 'mcp'],
            'createNodeVariant-invalid-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'xx']], 'mcp'],
            'publishChanges' => ['POST', 'publishChanges', [], 'pending-change'],
            'publishChanges-nothing-to-publish' => ['POST', 'publishChanges', [], 'mcp'],
            'publishChanges-unknown-workspace' => ['POST', 'publishChanges', ['workspace' => 'nope'], 'mcp'],
            'listAssets' => ['GET', 'listAssets', ['mediaType' => ''], 'asset'],
            'listAssets-unknown-tag' => ['GET', 'listAssets', ['tag' => 'no-such-tag'], 'asset'],
            'listAssetTags' => ['GET', 'listAssetTags', [], 'asset'],
            'uploadAsset' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'title' => 'Pixel', 'tags' => ['rest-tag'], 'assetCollections' => ['rest-collection']], 'none'],
            'uploadAsset-duplicate' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64], 'asset'],
            'uploadAsset-missing-argument' => ['POST', 'uploadAsset', ['filename' => 'pixel.png'], 'none'],
            'uploadAsset-invalid-base64' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => '***not base64***'], 'none'],

            // --- EntityCrudController (no entity is configured in the Testing context) -------------------------
            'entity-listEntities' => ['GET', 'entity/listEntities', [], 'none'],
            'entity-listEntities-unauthorized' => ['GET', 'entity/listEntities', [], 'unauthorized'],
            'entity-list' => ['GET', 'entity/list', ['entity' => 'unknown'], 'none'],
            'entity-list-missing-argument' => ['GET', 'entity/list', [], 'none'],
            'entity-show' => ['GET', 'entity/show', ['entity' => 'unknown', 'identifier' => 'x'], 'none'],
            'entity-show-missing-argument' => ['GET', 'entity/show', [], 'none'],
            'entity-create' => ['POST', 'entity/create', ['entity' => 'unknown', 'properties' => '{"a":"b"}'], 'none'],
            'entity-create-missing-argument' => ['POST', 'entity/create', [], 'none'],
            'entity-update' => ['POST', 'entity/update', ['entity' => 'unknown', 'identifier' => 'x', 'properties' => '{"a":"b"}'], 'none'],
            'entity-update-missing-argument' => ['POST', 'entity/update', [], 'none'],
            'entity-delete' => ['POST', 'entity/delete', ['entity' => 'unknown', 'identifier' => 'x'], 'none'],
            'entity-delete-missing-argument' => ['POST', 'entity/delete', [], 'none'],
            'entity-execute' => ['POST', 'entity/execute', ['entity' => 'unknown', 'action' => 'a'], 'none'],
            'entity-execute-missing-argument' => ['POST', 'entity/execute', [], 'none'],
        ];

        $dataSet = [];
        foreach ($cases as $name => $case) {
            $dataSet[$name] = [$name, ...$case];
        }
        return $dataSet;
    }

    /**
     * @test
     * @dataProvider caseProvider
     * @param array<string, mixed> $arguments
     */
    public function testActionMatchesSnapshot(string $name, string $method, string $action, array $arguments, string $setup): void
    {
        $this->prepare($setup);

        $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json'];
        if ($setup !== 'unauthorized') {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
        }
        $url = 'http://localhost/neos/mcp/' . $action;
        if ($method === 'GET') {
            $response = $this->browser->request($url . ($arguments !== [] ? '?' . http_build_query($arguments) : ''), 'GET', [], [], $headers);
        } else {
            $response = $this->browser->request($url, 'POST', [], [], $headers, json_encode($arguments, JSON_THROW_ON_ERROR));
        }

        $body = (string)$response->getBody();
        $decoded = json_decode($body, true);
        $actual = [
            'status' => $response->getStatusCode(),
            'body' => json_last_error() === JSON_ERROR_NONE ? $this->normalize($decoded, $name) : '(not JSON) ' . $this->normalizeString(substr($body, 0, 300)),
        ];
        $this->assertMatchesSnapshot($name, $actual);
    }

    private function prepare(string $setup): void
    {
        if ($setup === 'mcp' || $setup === 'pending-change' || $setup === 'asset') {
            $this->createMcpWorkspace();
        }
        if ($setup === 'pending-change') {
            $this->request('POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'Changed']);
        }
        if ($setup === 'asset') {
            $this->request('POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'title' => 'Pixel', 'tags' => ['rest-tag'], 'assetCollections' => ['rest-collection']]);
        }
    }

    /** @param array<string, mixed> $arguments */
    private function request(string $method, string $action, array $arguments): void
    {
        $response = $this->browser->request(
            'http://localhost/neos/mcp/' . $action,
            $method,
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json'],
            json_encode($arguments, JSON_THROW_ON_ERROR)
        );
        self::assertSame(200, $response->getStatusCode(), 'setup request ' . $action . ' failed: ' . $response->getBody());
    }

    /**
     * The REST responses depend on the node types and content dimensions of the installation the tests run in.
     * Node type lists are therefore limited to the node types of this package's test configuration.
     */
    private function normalize(mixed $value, string $name, ?string $key = null): mixed
    {
        if ($name === 'entity-listEntities' && $key === null && is_array($value)) {
            // The configured entities come from whichever packages are installed next to this one.
            return '<entity configurations of the installation: ' . (array_is_list($value) ? 'list' : 'object keyed by entity') . '>';
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $this->normalize($v, $name, is_string($k) ? $k : $key);
            }
            if ($key === 'properties' && !array_is_list($result)) {
                // Properties that only exist when Neos.Seo is installed.
                $result = array_diff_key($result, array_flip(self::SEO_PROPERTIES));
            }
            if ($key === 'nodeTypes' && array_is_list($result)) {
                $result = array_values(array_filter($result, static fn ($t) => is_array($t) && str_starts_with((string)($t['name'] ?? ''), 'UpAssist.Neos.Mcp:Test.')));
            }
            return $result;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (in_array($key, ['expiresAt', 'lastModified'], true)) {
            return '<date>';
        }
        if ($key === 'token') {
            return '<token>';
        }
        return $this->normalizeString($value);
    }

    private function normalizeString(string $value): string
    {
        // node and asset identifiers
        $value = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '<id>', $value);
        // preview tokens inside URLs
        $value = preg_replace('/(_mcpPreview=)[0-9a-f]{64}/', '$1<token>', $value);
        // ISO 8601 timestamps
        $value = preg_replace('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})/', '<date>', $value);
        // random suffix of generated node names (createContentNode)
        $value = preg_replace('/(upassist-neos-mcp-test-contentwithimage-)[0-9a-f]{6}/', '$1<id>', $value);
        // resource SHA1s and public resource URIs
        $value = preg_replace('/[0-9a-f]{40}/', '<sha1>', $value);
        return $value;
    }

    /** @param array<string, mixed> $actual */
    private function assertMatchesSnapshot(string $name, array $actual): void
    {
        $file = __DIR__ . '/Snapshots/' . $name . '.json';
        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (!file_exists($file)) {
            file_put_contents($file, $json);
            self::fail('Snapshot ' . $name . ' did not exist and was written to ' . $file . '. Review it and run the test again.');
        }
        self::assertSame(file_get_contents($file), $json, 'REST response of case "' . $name . '" differs from its snapshot');
    }
}
