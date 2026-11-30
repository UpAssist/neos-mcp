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
 * Every case can be followed by read requests that snapshot the resulting state. A missing snapshot is written and the test fails once, so that the new snapshot is reviewed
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

    private const BLOG = '/sites/second-site/blog';

    private const DE = ['language' => 'de'];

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
     * and "contact" one content node "intro" on "about" and a second site "second-site" (page "blog"). The "mcp" workspace is created by the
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

        $secondSiteNode = $sites->createNode('second-site', $nodeTypes->getNodeType('UpAssist.Neos.Mcp:Test.Site'));
        $secondSiteNode->setProperty('title', 'Zulu Site');
        $secondSiteNode->setProperty('uriPathSegment', 'second-site');
        $blog = $secondSiteNode->createNode('blog', $nodeTypes->getNodeType(self::PAGE_TYPE));
        $blog->setProperty('title', 'Blog');
        $blog->setProperty('uriPathSegment', 'blog');

        $this->createSite('test-site', 'Test Site');
        $this->createSite('second-site', 'Zulu Site');
    }

    private function createSite(string $nodeName, string $name): void
    {
        $site = new Site($nodeName);
        $site->setName($name);
        $site->setState(Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
        $this->objectManager->get(SiteRepository::class)->add($site);
        $this->persistenceManager->persistAll();

        $domain = new Domain();
        $domain->setHostname($nodeName . '.localhost');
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
            'listSites-site-argument' => ['GET', 'listSites', ['site' => 'second-site'], 'mcp'],
            'getSiteContext-site' => ['GET', 'getSiteContext', ['site' => 'second-site'], 'mcp'],
            'getSiteContext-unknown-site' => ['GET', 'getSiteContext', ['site' => 'nope'], 'mcp'],
            'getSiteContext-empty-site' => ['GET', 'getSiteContext', ['site' => ''], 'mcp'],
            'getSiteContext-non-string-site' => ['GET', 'getSiteContext', ['site' => ['second-site']], 'mcp'],
            'listPages-site' => ['GET', 'listPages', ['site' => 'second-site'], 'mcp'],
            'listPages-unknown-site' => ['GET', 'listPages', ['site' => 'nope'], 'mcp'],
            'listPages-unknown-site-unauthorized' => ['GET', 'listPages', ['site' => 'nope'], 'unauthorized'],
            'getPreviewUrl-site' => ['GET', 'getPreviewUrl', ['nodePath' => self::BLOG, 'site' => 'second-site'], 'mcp'],
            'getPageContent-dimensions' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => self::DE], 'variant'],
            'getPageContent-dimensions-json-string' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => '{"language":"de"}'], 'variant'],
            'getPageContent-dimensions-fallback' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => self::DE], 'mcp'],
            'getPageContent-unknown-dimension-value' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => ['language' => 'xx']], 'mcp'],
            'getPageContent-unknown-dimension' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => ['planet' => 'mars']], 'mcp'],
            'getPageContent-invalid-dimensions-json' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => 'not json'], 'mcp'],
            'getPageContent-dimensions-unauthorized' => ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => self::DE], 'unauthorized'],
            'getPreviewUrl-dimensions' => ['GET', 'getPreviewUrl', ['nodePath' => self::PAGE, 'dimensions' => self::DE], 'variant'],
            'getPreviewUrl-dimensions-multiple' => ['GET', 'getPreviewUrl', ['nodePath' => self::PAGE, 'dimensions' => ['language' => 'de', 'country' => 'be']], 'mcp'],
            'updateNodeProperty-dimensions' => ['POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'Über uns', 'dimensions' => self::DE], 'variant', [['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'dimensions' => self::DE]], ['GET', 'getDocumentProperties', ['nodePath' => self::PAGE]]]],
            'updateNodeProperty-not-in-requested-dimensions' => ['POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'x', 'dimensions' => self::DE], 'mcp'],
            'deleteNode-not-in-requested-dimensions' => ['POST', 'deleteNode', ['contextPath' => self::PAGE, 'dimensions' => self::DE], 'mcp'],
            'moveNode-not-in-requested-dimensions' => ['POST', 'moveNode', ['contextPath' => self::PAGE, 'insertBefore' => '/sites/test-site/contact', 'dimensions' => self::DE], 'mcp'],
            'createContentNode-parent-not-in-requested-dimensions' => ['POST', 'createContentNode', ['parentPath' => self::PAGE . '/main', 'nodeType' => self::CONTENT_TYPE, 'dimensions' => self::DE], 'mcp'],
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
            'listPendingChanges-two-sites' => ['GET', 'listPendingChanges', [], 'two-site-changes'],
            'listPendingChanges-site' => ['GET', 'listPendingChanges', ['site' => 'second-site'], 'two-site-changes'],
            'listPendingChanges-site-default' => ['GET', 'listPendingChanges', ['site' => 'test-site'], 'two-site-changes'],
            'listPendingChanges-dimensions' => ['GET', 'listPendingChanges', ['dimensions' => self::DE], 'variant-and-change'],
            'listPendingChanges-unknown-workspace' => ['GET', 'listPendingChanges', ['workspace' => 'nope'], 'mcp'],
            'getPreviewUrl' => ['GET', 'getPreviewUrl', ['nodePath' => self::PAGE], 'mcp'],
            'getPreviewUrl-missing-argument' => ['GET', 'getPreviewUrl', [], 'mcp'],
            'getPreviewUrl-unknown-node' => ['GET', 'getPreviewUrl', ['nodePath' => '/sites/test-site/nope'], 'mcp'],
            'createContentNode' => ['POST', 'createContentNode', ['parentPath' => self::PAGE . '/main', 'nodeType' => self::CONTENT_TYPE, 'properties' => ['title' => 'New content']], 'mcp', [['GET', 'getPageContent', ['nodePath' => self::PAGE]]]],
            'createContentNode-missing-argument' => ['POST', 'createContentNode', ['parentPath' => self::PAGE . '/main'], 'mcp'],
            'createContentNode-unknown-parent' => ['POST', 'createContentNode', ['parentPath' => '/sites/test-site/nope', 'nodeType' => self::CONTENT_TYPE], 'mcp'],
            'createDocumentNode' => ['POST', 'createDocumentNode', ['parentPath' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'news', 'properties' => ['title' => 'News', 'uriPathSegment' => 'news']], 'mcp', [['GET', 'listPages', []]]],
            'createDocumentNode-insert-after' => ['POST', 'createDocumentNode', ['parentPath' => self::SITE, 'nodeType' => self::PAGE_TYPE, 'nodeName' => 'team', 'insertAfter' => self::PAGE, 'properties' => ['title' => 'Team', 'uriPathSegment' => 'team']], 'mcp', [['GET', 'listPages', []]]],
            'createDocumentNode-missing-argument' => ['POST', 'createDocumentNode', ['parentPath' => self::SITE], 'mcp'],
            'createDocumentNode-unknown-parent' => ['POST', 'createDocumentNode', ['parentPath' => '/sites/test-site/nope', 'nodeType' => self::PAGE_TYPE], 'mcp'],
            'moveNode-insert-before' => ['POST', 'moveNode', ['contextPath' => self::PAGE, 'insertBefore' => '/sites/test-site/contact'], 'mcp', [['GET', 'listPages', []]]],
            'moveNode-new-parent' => ['POST', 'moveNode', ['contextPath' => '/sites/test-site/contact', 'newParentPath' => self::PAGE], 'mcp', [['GET', 'listPages', []]]],
            'moveNode-missing-argument' => ['POST', 'moveNode', [], 'mcp'],
            'moveNode-unknown-node' => ['POST', 'moveNode', ['contextPath' => '/sites/test-site/nope', 'insertBefore' => self::PAGE], 'mcp'],
            'updateNodeProperty' => ['POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'About us'], 'mcp', [['GET', 'getDocumentProperties', ['nodePath' => self::PAGE]]]],
            'updateNodeProperty-missing-argument' => ['POST', 'updateNodeProperty', ['contextPath' => self::PAGE], 'mcp'],
            'updateNodeProperty-unknown-node' => ['POST', 'updateNodeProperty', ['contextPath' => '/sites/test-site/nope', 'property' => 'title', 'value' => 'x'], 'mcp'],
            'deleteNode' => ['POST', 'deleteNode', ['contextPath' => self::CONTENT], 'mcp', [['GET', 'getPageContent', ['nodePath' => self::PAGE]], ['GET', 'listPendingChanges', []]]],
            'deleteNode-missing-argument' => ['POST', 'deleteNode', [], 'mcp'],
            'deleteNode-unknown-node' => ['POST', 'deleteNode', ['contextPath' => '/sites/test-site/nope'], 'mcp'],
            'createNodeVariant-missing-argument' => ['POST', 'createNodeVariant', [], 'mcp'],
            'createNodeVariant-missing-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE], 'mcp'],
            'createNodeVariant' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => self::DE, 'mode' => 'copy'], 'mcp', [['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'dimensions' => self::DE]], ['GET', 'listPendingChanges', ['dimensions' => self::DE]]]],
            'createNodeVariant-empty' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => self::DE, 'mode' => 'empty'], 'mcp', [['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'dimensions' => self::DE]], ['GET', 'getPageContent', ['nodePath' => self::PAGE, 'dimensions' => self::DE]]]],
            'createNodeVariant-multiple-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'de', 'country' => 'be']], 'mcp', [['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'dimensions' => ['language' => 'de', 'country' => 'be']]]]],
            'createNodeVariant-country-only' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['country' => 'be']], 'mcp', [['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'dimensions' => ['country' => 'be']]]]],
            'createNodeVariant-json-string-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => '{"language":"de"}'], 'mcp'],
            'createNodeVariant-source-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'fr'], 'sourceDimensions' => '{"language":"de"}'], 'variant'],
            'createNodeVariant-conflict' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => self::DE], 'variant'],
            'createNodeVariant-invalid-mode' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'de'], 'mode' => 'nope'], 'mcp'],
            'createNodeVariant-invalid-dimensions' => ['POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => ['language' => 'xx']], 'mcp'],
            'publishChanges' => ['POST', 'publishChanges', [], 'pending-change', [['GET', 'listPendingChanges', []], ['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'workspace' => 'live']]]],
            'publishChanges-site' => ['POST', 'publishChanges', ['site' => 'second-site'], 'two-site-changes', [['GET', 'listPendingChanges', []], ['GET', 'getDocumentProperties', ['nodePath' => self::BLOG, 'workspace' => 'live']], ['GET', 'getDocumentProperties', ['nodePath' => self::PAGE, 'workspace' => 'live']]]],
            'publishChanges-both-sites' => ['POST', 'publishChanges', [], 'two-site-changes', [['GET', 'listPendingChanges', []]]],
            'publishChanges-dimensions' => ['POST', 'publishChanges', ['dimensions' => self::DE], 'variant-and-change', [['GET', 'listPendingChanges', []]]],
            'publishChanges-nothing-to-publish' => ['POST', 'publishChanges', [], 'mcp'],
            'publishChanges-unknown-workspace' => ['POST', 'publishChanges', ['workspace' => 'nope'], 'mcp'],
            'listAssets' => ['GET', 'listAssets', ['mediaType' => ''], 'asset'],
            'listAssets-unknown-tag' => ['GET', 'listAssets', ['tag' => 'no-such-tag'], 'asset'],
            'listAssetTags' => ['GET', 'listAssetTags', [], 'asset'],
            'uploadAsset' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'title' => 'Pixel', 'tags' => ['rest-tag'], 'assetCollections' => ['rest-collection']], 'none', [['GET', 'listAssets', ['mediaType' => '']]]],
            'uploadAsset-duplicate' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64], 'asset'],
            'uploadAsset-missing-argument' => ['POST', 'uploadAsset', ['filename' => 'pixel.png'], 'none'],
            'uploadAsset-invalid-base64' => ['POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => '***not base64***'], 'none'],

            // --- EntityCrudController (no entity is configured in the Testing context) -------------------------
            'entity-listEntities' => ['GET', 'entity/listEntities', [], 'none'],
            'entity-listEntities-unauthorized' => ['GET', 'entity/listEntities', [], 'unauthorized'],
            'entity-listEntities-x-mcp-token' => ['GET', 'entity/listEntities', [], 'x-mcp-token'],
            'listSites-x-mcp-token' => ['GET', 'listSites', [], 'x-mcp-token'],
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
     * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $after read requests that follow the case, to snapshot the resulting state
     */
    public function testActionMatchesSnapshot(string $name, string $method, string $action, array $arguments, string $setup, array $after = []): void
    {
        $this->prepare($setup);

        $actual = $this->snapshotOf($this->send($method, $action, $arguments, $setup), $name);
        foreach ($after as [$afterMethod, $afterAction, $afterArguments]) {
            $actual['after'][] = ['request' => $afterMethod . ' ' . $afterAction . ' ' . json_encode($afterArguments, JSON_UNESCAPED_SLASHES)]
                + $this->snapshotOf($this->send($afterMethod, $afterAction, $afterArguments, 'bearer'), $name);
        }
        $this->assertMatchesSnapshot($name, $actual);
    }

    private function prepare(string $setup): void
    {
        if (in_array($setup, ['mcp', 'pending-change', 'asset', 'variant', 'variant-and-change', 'two-site-changes'], true)) {
            $this->createMcpWorkspace();
        }
        if ($setup === 'pending-change') {
            $this->mustSucceed('POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'Changed']);
        }
        if ($setup === 'two-site-changes') {
            $this->mustSucceed('POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'Changed']);
            $this->mustSucceed('POST', 'updateNodeProperty', ['contextPath' => self::BLOG, 'property' => 'title', 'value' => 'Changed blog']);
        }
        if ($setup === 'variant' || $setup === 'variant-and-change') {
            $this->mustSucceed('POST', 'createNodeVariant', ['contextPath' => self::PAGE, 'dimensions' => self::DE, 'mode' => 'copy']);
        }
        if ($setup === 'variant-and-change') {
            $this->mustSucceed('POST', 'updateNodeProperty', ['contextPath' => self::PAGE, 'property' => 'title', 'value' => 'Über', 'dimensions' => self::DE]);
        }
        if ($setup === 'asset') {
            $this->mustSucceed('POST', 'uploadAsset', ['filename' => 'pixel.png', 'content' => self::PNG_BASE64, 'title' => 'Pixel', 'tags' => ['rest-tag'], 'assetCollections' => ['rest-collection']]);
        }
    }

    /** @param array<string, mixed> $arguments */
    /** @param string $auth "unauthorized" (no token), "x-mcp-token" (token in the X-MCP-Token header) or anything else (Bearer token) */
    private function send(string $method, string $action, array $arguments, string $auth): \Psr\Http\Message\ResponseInterface
    {
        // Every real request runs in a fresh process; do not let a context cached by the previous request leak into this one.
        $this->objectManager->get(ContextFactoryInterface::class)->reset();
        $this->resetSecurityBetweenRequests();
        $headers = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json'];
        unset($_SERVER['HTTP_X_MCP_TOKEN']);
        if ($auth === 'x-mcp-token') {
            // the controllers read the fallback header from $_SERVER, as nginx/PHP-FPM pass it
            $headers['HTTP_X_MCP_TOKEN'] = self::TOKEN;
            $_SERVER['HTTP_X_MCP_TOKEN'] = self::TOKEN;
        } elseif ($auth !== 'unauthorized') {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
        }
        $url = 'http://localhost/neos/mcp/' . $action;
        if ($method === 'GET') {
            return $this->browser->request($url . ($arguments !== [] ? '?' . http_build_query($arguments) : ''), 'GET', [], [], $headers);
        }
        return $this->browser->request($url, 'POST', [], [], $headers, json_encode($arguments, JSON_THROW_ON_ERROR));
    }

    /**
     * Every real request authenticates with fresh token objects. In a functional test the tokens are singletons
     * that keep the state of the previous request, also of the previous test: BearerToken::updateCredentials()
     * returns early without an Authorization header and keeps the previous bearer, so a request without a token
     * would be authenticated with the token of an earlier request (and reach the controller's own 401 instead of
     * Flow's 403, depending on the order of the tests).
     */
    private function resetSecurityBetweenRequests(): void
    {
        foreach ($this->objectManager->get(\Neos\Flow\Security\Authentication\TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            $token->setAuthenticationStatus(\Neos\Flow\Security\Authentication\TokenInterface::NO_CREDENTIALS_GIVEN);
            if ($token instanceof \Neos\Flow\Security\Authentication\Token\BearerToken) {
                \Neos\Utility\ObjectAccess::setProperty($token, 'credentials', ['bearer' => ''], true);
            }
        }
        $this->objectManager->get(\Neos\Flow\Security\Context::class)->clearContext();
    }

    /** @param array<string, mixed> $arguments */
    private function mustSucceed(string $method, string $action, array $arguments): void
    {
        $response = $this->send($method, $action, $arguments, 'bearer');
        self::assertSame(200, $response->getStatusCode(), 'setup request ' . $action . ' failed: ' . $response->getBody());
    }

    /**
     * Status, Content-Type and the body. The body is decoded without associative arrays, so that an
     * empty object ({}) and an empty array ([]) stay distinguishable in the snapshot.
     *
     * @return array<string, mixed>
     */
    private function snapshotOf(\Psr\Http\Message\ResponseInterface $response, string $name): array
    {
        $body = (string)$response->getBody();
        $decoded = json_decode($body, false);
        return [
            'status' => $response->getStatusCode(),
            'contentType' => $response->getHeaderLine('Content-Type'),
            'body' => json_last_error() === JSON_ERROR_NONE ? $this->normalize($decoded, $name) : '(not JSON) ' . $this->normalizeString(substr($body, 0, 300)),
        ];
    }

    /**
     * The REST responses depend on the node types and content dimensions of the installation the tests run in.
     * Node type lists are therefore limited to the node types of this package's test configuration.
     * Only known volatile values are replaced, and only when they have the expected format: a value in an
     * unexpected format (or a token where none is expected) stays visible in the snapshot.
     */
    private function normalize(mixed $value, string $name, ?string $key = null): mixed
    {
        if ($name === 'entity-listEntities' && $key === null && (is_array($value) || is_object($value))) {
            // The configured entities come from whichever packages are installed next to this one.
            return '<entity configurations of the installation: ' . (is_array($value) ? 'list' : 'object keyed by entity') . '>';
        }
        if (is_object($value)) {
            $result = new \stdClass();
            foreach (get_object_vars($value) as $k => $v) {
                // Properties that only exist when Neos.Seo is installed.
                if ($key === 'properties' && in_array((string)$k, self::SEO_PROPERTIES, true)) {
                    continue;
                }
                $result->{$k} = $this->normalize($v, $name, (string)$k);
            }
            return $result;
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $v) {
                $result[] = $this->normalize($v, $name, $key);
            }
            if ($key === 'nodeTypes') {
                $result = array_values(array_filter($result, static fn ($t) => is_object($t) && str_starts_with((string)($t->name ?? ''), 'UpAssist.Neos.Mcp:Test.')));
            }
            return $result;
        }
        if (!is_string($value)) {
            return $value;
        }
        if (in_array($key, ['expiresAt', 'lastModified'], true) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) === 1) {
            return '<date>';
        }
        if ($key === 'token' && preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
            return '<token>';
        }
        return $this->normalizeString($value);
    }

    private function normalizeString(string $value): string
    {
        // node and asset identifiers
        $value = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '<id>', $value);
        // preview token in the preview URL
        $value = preg_replace('/([?&]_mcpPreview=)[0-9a-f]{64}$/', '$1<token>', $value);
        // random suffix of generated node names (createContentNode)
        $value = preg_replace('/(upassist-neos-mcp-test-contentwithimage-)[0-9a-f]{6}/', '$1<id>', $value);
        // resource SHA1 in the public resource URI
        $value = preg_replace('#(/_Resources/Testing/Persistent/)[0-9a-f]{40}/#', '$1<sha1>/', $value);
        return $value;
    }

    /** @param array<string, mixed> $actual */
    private function assertMatchesSnapshot(string $name, array $actual): void
    {
        $file = __DIR__ . '/Snapshots/' . $name . '.json';
        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (!file_exists($file)) {
            file_put_contents($file, $json);
            self::fail('Snapshot ' . $name . ' did not exist and was written to ' . $file . '. Review it and run the test again.');
        }
        self::assertSame(file_get_contents($file), $json, 'REST response of case "' . $name . '" differs from its snapshot');
    }
}
