<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Controller;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Mvc\View\JsonView;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Cache\Frontend\StringFrontend;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\AssetService;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\NodeLocator;
use UpAssist\Neos\Mcp\Service\Content\PublishService;
use UpAssist\Neos\Mcp\Service\Content\UploadSource;
use UpAssist\Neos\Mcp\Service\DimensionSelection;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;
use UpAssist\Neos\Mcp\Service\SiteService;

class McpBridgeController extends ActionController
{
    protected $defaultViewObjectName = JsonView::class;

    protected $supportedMediaTypes = ['application/json', 'text/html'];

    /**
     * @Flow\Inject
     * @var NodeLocator
     */
    protected $nodeLocator;

    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    /**
     * @Flow\Inject
     * @var AssetService
     */
    protected $assetService;

    /**
     * @Flow\Inject
     * @var PublishService
     */
    protected $publishService;

    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    /**
     * @Flow\Inject
     * @var SiteService
     */
    protected $siteService;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var StringFrontend
     */
    protected $previewTokensCache;

    /**
     * @Flow\InjectConfiguration(path="apiToken", package="UpAssist.Neos.Mcp")
     * @var string|null
     */
    protected $apiToken;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceName", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceName;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceTitle", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceTitle;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceDescription", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceDescription;

    // -------------------------------------------------------------------------
    // Auth
    // -------------------------------------------------------------------------

    private function checkAuth(): void
    {
        $authHeader = $this->request->getHttpRequest()->getHeaderLine('Authorization');
        $token = str_replace('Bearer ', '', $authHeader);

        // Fallback: nginx/PHP-FPM strips the Authorization header before PHP sees it.
        // Read token from X-MCP-Token header which nginx passes through unchanged.
        if (empty($token)) {
            $token = $_SERVER['HTTP_X_MCP_TOKEN'] ?? '';
        }

        if (empty($this->apiToken) || !hash_equals((string) $this->apiToken, $token)) {
            $this->throwStatus(401, 'Unauthorized', json_encode(['error' => 'Unauthorized']));
        }
    }

    /**
     * Content dimensions requested for this request as dimension name => preset name,
     * or null when the "dimensions" argument was not given (the default dimensions apply).
     *
     * @var array<string, string>|null
     */
    private ?array $requestedDimensions = null;

    /**
     * Site node name of the "site" argument, or null when it was not given (the default site applies).
     */
    private ?string $requestedSite = null;

    /**
     * Every endpoint accepts an optional "site" argument (site node name) that selects
     * the site for site-scoped operations: site context, page tree, pending changes and
     * publishing. Without it the default site is used.
     */
    protected function initializeAction(): void
    {
        parent::initializeAction();
        $this->siteService->selectSite(null);
        $this->requestedDimensions = null;
        $this->requestedSite = null;

        if ($this->request->hasArgument('dimensions')) {
            $this->checkAuth();
            $this->requestedDimensions = $this->parseDimensionsArgument($this->request->getArgument('dimensions'));
        }

        if (!$this->request->hasArgument('site')) {
            return;
        }
        $site = $this->request->getArgument('site');
        if (!is_string($site) || trim($site) === '') {
            return;
        }

        $this->checkAuth();
        try {
            $this->siteService->selectSite($site);
        } catch (\RuntimeException $e) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => $e->getMessage()]));
        }
        $this->requestedSite = $site;
    }

    private function dimensionSelection(): DimensionSelection
    {
        return $this->nodeLocator->dimensionSelection();
    }

    /**
     * Resolves the optional "dimensions" argument (an array, or a JSON object string such as
     * {"language":"nl"}) to dimension name => preset name. Dimensions that are left out get their
     * default preset. Returns null when nothing was requested.
     *
     * @return array<string, string>|null
     */
    private function parseDimensionsArgument(mixed $raw): ?array
    {
        try {
            return $this->dimensionSelection()->parse($raw);
        } catch (InvalidDimensionsException $e) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => $e->getMessage()]));
        }
    }

    /**
     * Answers a failed service call the way the REST bridge always did.
     */
    private function throwBridgeException(BridgeException $e): never
    {
        $this->throwStatus($e->getStatusCode(), $e->getStatusText(), json_encode(['error' => $e->getMessage()] + $e->getDetails()));
    }

    /**
     * The requested dimensions as the services take them: [] when none were requested.
     *
     * @return array<string, string>
     */
    private function dimensionsForServices(): array
    {
        return $this->requestedDimensions ?? [];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function getSiteNodePath(): string
    {
        $site = $this->siteService->getCurrentSite();
        if ($site === null) {
            $this->throwStatus(500, 'No site found', json_encode(['error' => 'No default site found']));
        }
        return '/sites/' . $site->getNodeName();
    }

    /**
     * The URI path segment of the requested dimensions (e.g. "uk", or "uk_b2b" for several
     * dimensions), or '' when none was requested or the presets have no URI segment.
     */
    private function requestedDimensionsUriSegment(): string
    {
        if ($this->requestedDimensions === null) {
            return '';
        }
        return $this->dimensionSelection()->uriSegment($this->requestedDimensions);
    }

    private function createContext(string $workspace = 'live'): \Neos\ContentRepository\Domain\Service\Context
    {
        return $this->nodeLocator->createContext($workspace, $this->dimensionsForServices());
    }

    private function findNode(\Neos\ContentRepository\Domain\Service\Context $context, string $reference): ?NodeInterface
    {
        return $this->nodeLocator->findNode($context, $reference);
    }

    private function requireWorkspace(string $workspaceName): void
    {
        try {
            $this->nodeLocator->requireWorkspace($workspaceName);
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /**
     * Note: the write actions call this before the services validate their arguments, so a 400
     * for a missing argument can also create the `mcp` workspace (the responses are unchanged).
     */
    private function ensureMcpWorkspace(): Workspace
    {
        $workspace = $this->workspaceRepository->findByIdentifier($this->mcpWorkspaceName);
        if ($workspace === null) {
            $liveWorkspace = $this->workspaceRepository->findByIdentifier('live');
            $workspace = new Workspace($this->mcpWorkspaceName, $liveWorkspace);
            $workspace->setTitle($this->mcpWorkspaceTitle);
            $workspace->setDescription($this->mcpWorkspaceDescription);
            $this->workspaceRepository->add($workspace);
            $this->persistenceManager->persistAll();
        }
        return $workspace;
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    /** @Flow\SkipCsrfProtection */
    public function listSitesAction(): void
    {
        $this->checkAuth();
        $this->view->assign('value', $this->contentReadService->listSites());
    }

    /** @Flow\SkipCsrfProtection */
    public function getSiteContextAction(): void
    {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->contentReadService->getSiteContext($this->requestedSite, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function setupWorkspaceAction(): void
    {
        $this->checkAuth();
        $workspace = $this->ensureMcpWorkspace();
        $this->view->assign('value', [
            'success' => true,
            'workspace' => [
                'name' => $workspace->getName(),
                'title' => $workspace->getTitle(),
            ],
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function listPagesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->contentReadService->listPages($workspace, $this->requestedSite, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function getPageContentAction(string $nodePath = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->contentReadService->getPageContent($workspace, $nodePath, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function getDocumentPropertiesAction(string $nodePath = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->contentReadService->getDocumentProperties($workspace, $nodePath, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function listNodeTypesAction(string $filter = 'content'): void
    {
        $this->checkAuth();
        $this->view->assign('value', $this->contentReadService->listNodeTypes($filter));
    }

    /** @Flow\SkipCsrfProtection */
    public function listPendingChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->contentReadService->listPendingChanges($workspace, $this->requestedSite, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function getPreviewUrlAction(string $nodePath = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        // A preview link lets anyone who has it read the workspace for 24 hours: only for the MCP workspace,
        // never for live, a personal or another shared workspace.
        if ($workspace !== $this->mcpWorkspaceName) {
            $this->throwStatus(400, 'Bad Request', json_encode([
                'error' => sprintf('Preview links are only available for the MCP workspace "%s".', $this->mcpWorkspaceName),
            ]));
        }
        $this->requireWorkspace($workspace);
        if ($nodePath === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodePath is required']));
        }
        $context = $this->createContext($workspace);
        $node = $this->findNode($context, $nodePath);
        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodePath]));
        }
        $nodePath = $node->getPath();

        $token = bin2hex(random_bytes(32));
        $expiresAt = (new \DateTimeImmutable())->modify('+24 hours');

        $payload = json_encode([
            'workspace' => $workspace,
            'nodePath' => $nodePath,
            'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
        ]);
        $this->previewTokensCache->set($token, $payload);

        // Use the domain of the node's own site, not the host the bridge was called on.
        $site = $this->siteService->findSiteForPath($nodePath);
        $baseUrl = rtrim((string) $this->siteService->buildSiteBaseUri(
            $site?->getPrimaryDomain(),
            $this->request->getHttpRequest()->getUri()
        ), '/');

        // Build the frontend URL using uriPathSegment properties (not node names)
        $siteNodePath = $site !== null ? '/sites/' . $site->getNodeName() : $this->getSiteNodePath();
        $segments = [];
        $current = $node;
        while ($current !== null && $current->getPath() !== $siteNodePath) {
            $segment = $current->getProperty('uriPathSegment');
            if ($segment !== null && $segment !== '') {
                array_unshift($segments, $segment);
            }
            $current = $current->getParent();
        }
        $frontendPath = '/' . implode('/', $segments);
        // With explicit dimensions the URL carries their segment (e.g. /uk/page); without, Neos resolves the default.
        $dimensionSegment = $this->requestedDimensionsUriSegment();
        if ($dimensionSegment !== '') {
            $frontendPath = '/' . $dimensionSegment . ($frontendPath === '/' ? '' : $frontendPath);
        }

        $previewUrl = $baseUrl . $frontendPath . '?_mcpPreview=' . $token;

        $this->view->assign('value', [
            'previewUrl' => $previewUrl,
            'site' => $site !== null ? (string)$site->getNodeName() : null,
            'token' => $token,
            'workspace' => $workspace,
            'nodePath' => $nodePath,
            'dimensions' => $this->requestedDimensions,
            'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function createContentNodeAction(
        string $parentPath = '',
        string $nodeType = '',
        array $properties = [],
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        $this->ensureMcpWorkspace();
        try {
            $this->view->assign('value', $this->contentWriteService->createContentNode(
                $workspace,
                $parentPath,
                $nodeType,
                $properties,
                $this->dimensionsForServices()
            ));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function createDocumentNodeAction(
        string $parentPath = '',
        string $nodeType = '',
        array $properties = [],
        string $workspace = 'mcp',
        string $nodeName = '',
        string $insertBefore = '',
        string $insertAfter = ''
    ): void {
        $this->checkAuth();
        $this->ensureMcpWorkspace();
        try {
            $this->view->assign('value', $this->contentWriteService->createDocumentNode(
                $workspace,
                $parentPath,
                $nodeType,
                $properties,
                $nodeName,
                $insertBefore,
                $insertAfter,
                $this->dimensionsForServices()
            ));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function moveNodeAction(
        string $contextPath = '',
        string $insertBefore = '',
        string $insertAfter = '',
        string $newParentPath = '',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        $this->ensureMcpWorkspace();
        try {
            $this->view->assign('value', $this->contentWriteService->moveNode(
                $workspace,
                $contextPath,
                $insertBefore,
                $insertAfter,
                $newParentPath,
                $this->dimensionsForServices()
            ));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function updateNodePropertyAction(
        string $contextPath = '',
        string $property = '',
        string $value = '',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        $this->ensureMcpWorkspace();
        try {
            $this->view->assign('value', $this->contentWriteService->updateNodeProperty(
                $workspace,
                $contextPath,
                $property,
                $value,
                $this->dimensionsForServices()
            ));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function deleteNodeAction(string $contextPath = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->ensureMcpWorkspace();
        try {
            $this->view->assign('value', $this->contentWriteService->deleteNode($workspace, $contextPath, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /**
     * Creates a variant of a node in the dimensions given by the "dimensions" argument,
     * starting from the node as it exists in "sourceDimensions" (default: the default dimensions).
     * mode "copy" copies properties and content; mode "empty" creates the variant without
     * properties and content (auto-created child nodes are kept, empty).
     *
     * @Flow\SkipCsrfProtection
     */
    public function createNodeVariantAction(
        string $contextPath = '',
        string $sourceDimensions = '',
        string $mode = 'copy',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        $this->ensureMcpWorkspace();
        try {
            $this->view->assign('value', $this->contentWriteService->createNodeVariant(
                $workspace,
                $contextPath,
                $sourceDimensions,
                $mode,
                $this->dimensionsForServices()
            ));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function publishChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->publishService->publish($workspace, $this->requestedSite, $this->dimensionsForServices()));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    // -------------------------------------------------------------------------
    // Assets / Media
    // -------------------------------------------------------------------------

    /**
     * List assets from the Neos Media Manager.
     * Supports filtering by mediaType prefix (e.g. "image") and tag name.
     * Returns identifier, title, filename, mediaType, fileSize, and tags.
     *
     * @Flow\SkipCsrfProtection
     */
    public function listAssetsAction(string $mediaType = 'image', string $tag = '', int $limit = 50, int $offset = 0): void
    {
        $this->checkAuth();
        $this->view->assign('value', $this->assetService->listAssets($mediaType, $tag, $limit, $offset));
    }

    /**
     * List all available tags in the Media Manager.
     *
     * @Flow\SkipCsrfProtection
     */
    public function listAssetTagsAction(): void
    {
        $this->checkAuth();
        $this->view->assign('value', $this->assetService->listAssetTags());
    }

    /**
     * Upload a file (base64 encoded) into the Neos Media Manager.
     *
     * If an asset with identical file content already exists, that asset is returned
     * instead of creating a duplicate (unless allowDuplicate is set).
     *
     * @param array $tags Tag labels; missing tags are created
     * @param array $assetCollections Asset collection titles; missing collections are created
     * @Flow\SkipCsrfProtection
     */
    public function uploadAssetAction(
        string $filename = '',
        string $content = '',
        string $title = '',
        string $caption = '',
        string $copyrightNotice = '',
        array $tags = [],
        array $assetCollections = [],
        bool $allowDuplicate = false
    ): void {
        $this->checkAuth();
        try {
            $this->view->assign('value', $this->assetService->uploadAsset(UploadSource::fromBase64($content, $filename), [
                'title' => $title,
                'caption' => $caption,
                'copyrightNotice' => $copyrightNotice,
                'tags' => $tags,
                'assetCollections' => $assetCollections,
                'allowDuplicate' => $allowDuplicate,
            ]));
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }
}
