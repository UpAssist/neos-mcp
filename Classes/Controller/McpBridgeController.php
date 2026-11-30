<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Controller;

use Neos\Cache\Frontend\StringFrontend;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Mvc\View\JsonView;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\AssetService;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Service\Content\PublishService;
use UpAssist\Neos\Mcp\Service\Content\UploadSource;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Service\DimensionSelection;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;

class McpBridgeController extends ActionController
{
    protected $defaultViewObjectName = JsonView::class;

    protected $supportedMediaTypes = ['application/json', 'text/html'];

    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $crService;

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
     * @var PublishService
     */
    protected $publishService;

    /**
     * @Flow\Inject
     * @var AssetService
     */
    protected $assetService;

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

    /**
     * The site node name the request selected with "site", null for the default site (set by initializeAction()).
     */
    private ?string $requestedSite = null;

    /**
     * The dimensions the request selected with "dimensions", [] for the defaults (set by initializeAction()).
     *
     * @var array<string, string>
     */
    private array $requestedDimensions = [];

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
     * Every endpoint accepts an optional "site" argument (site node name) that selects
     * the site for site-scoped operations: site context, page tree, content repository
     * and dimensions, pending changes and publishing. Without it the default site is used.
     */
    protected function initializeAction(): void
    {
        parent::initializeAction();
        $this->crService->selectSite(null);
        $this->crService->selectDimensions(null);
        $this->requestedSite = null;
        $this->requestedDimensions = [];

        if ($this->request->hasArgument('site')) {
            $site = $this->request->getArgument('site');
            if (is_string($site) && trim($site) !== '') {
                $this->checkAuth();
                try {
                    $this->requestedSite = $this->crService->selectSite($site)->getNodeName()->value;
                } catch (\RuntimeException $e) {
                    $this->throwStatus(404, 'Not Found', json_encode(['error' => $e->getMessage()]));
                }
            }
        }

        if ($this->request->hasArgument('dimensions')) {
            $this->checkAuth();
            $dimensions = $this->parseDimensionsArgument($this->request->getArgument('dimensions'));
            try {
                $this->crService->selectDimensions($dimensions);
                $this->requestedDimensions = $dimensions ?? [];
            } catch (InvalidDimensionsException $e) {
                $this->throwStatus(400, 'Bad Request', json_encode(['error' => $e->getMessage()]));
            }
        }
    }

    /**
     * The "dimensions" argument as dimension name => value: an array, or a JSON object string
     * such as {"language":"nl"}. Null when empty.
     *
     * @return array<string, string>|null
     */
    private function parseDimensionsArgument(mixed $raw): ?array
    {
        try {
            return DimensionSelection::parseArgument($raw);
        } catch (InvalidDimensionsException $e) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => $e->getMessage()]));
        }
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    /** @Flow\SkipCsrfProtection */
    public function listSitesAction(): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->listSites());
    }

    /** @Flow\SkipCsrfProtection */
    public function getSiteContextAction(): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->getSiteContextInSite($this->requestedSite, $this->requestedDimensions));
    }

    /** @Flow\SkipCsrfProtection */
    public function setupWorkspaceAction(): void
    {
        $this->checkAuth();
        $this->crService->ensureWorkspace(
            $this->mcpWorkspaceName,
            $this->mcpWorkspaceTitle,
            $this->mcpWorkspaceDescription
        );

        $this->view->assign('value', [
            'success' => true,
            'workspace' => [
                'name' => $this->mcpWorkspaceName,
                'title' => $this->mcpWorkspaceTitle,
            ],
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function listPagesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->listPagesInSite($this->requestedSite, $workspace, $this->requestedDimensions));
    }

    /** @Flow\SkipCsrfProtection */
    public function getPageContentAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->getPageContentInSite($this->requestedSite, $workspace, $nodeAggregateId, $this->requestedDimensions));
    }

    /** @Flow\SkipCsrfProtection */
    public function getDocumentPropertiesAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->getDocumentPropertiesInSite($this->requestedSite, $workspace, $nodeAggregateId, $this->requestedDimensions));
    }

    /** @Flow\SkipCsrfProtection */
    public function listNodeTypesAction(string $filter = 'content'): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->listNodeTypesInSite($filter, $this->requestedSite));
    }

    /** @Flow\SkipCsrfProtection */
    public function listPendingChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->contentReadService->listPendingChangesInSite($this->requestedSite, $workspace, $this->requestedDimensions));
    }

    /** @Flow\SkipCsrfProtection */
    public function getPreviewUrlAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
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
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }

        $node = $this->crService->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodeAggregateId]));
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = (new \DateTimeImmutable())->modify('+24 hours');

        $payload = json_encode([
            'workspace' => $workspace,
            'nodeAggregateId' => $nodeAggregateId,
            'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
        ]);
        $this->previewTokensCache->set($token, $payload);

        // Use the domain of the node's own site, not the host the bridge was called on.
        $site = $this->crService->findSiteForNode($node, $workspace);
        $baseUrl = rtrim((string) $this->crService->buildSiteBaseUri(
            $site?->getPrimaryDomain(),
            $this->request->getHttpRequest()->getUri()
        ), '/');
        $frontendPath = $this->crService->buildFrontendPath($node, $workspace);
        $previewUrl = $baseUrl . $frontendPath . '?_mcpPreview=' . $token;

        $this->view->assign('value', [
            'previewUrl' => $previewUrl,
            'site' => $site?->getNodeName()->value,
            'token' => $token,
            'workspace' => $workspace,
            'nodeAggregateId' => $nodeAggregateId,
            'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function createContentNodeAction(
        string $parentNodeAggregateId = '',
        string $nodeType = '',
        array $properties = [],
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        if ($parentNodeAggregateId === '' || $nodeType === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'parentNodeAggregateId and nodeType are required']));
        }
        $this->ensureMcpWorkspaceOr500();
        $this->requireWorkspace($workspace);
        $this->assignFromService(fn () => $this->contentWriteService->createContentNodeInSite(
            $this->requestedSite,
            $workspace,
            $parentNodeAggregateId,
            $nodeType,
            $properties,
            $this->requestedDimensions
        ));
    }

    /** @Flow\SkipCsrfProtection */
    public function createDocumentNodeAction(
        string $parentNodeAggregateId = '',
        string $nodeType = '',
        array $properties = [],
        string $workspace = 'mcp',
        string $nodeName = '',
        string $insertBefore = '',
        string $insertAfter = ''
    ): void {
        $this->checkAuth();
        if ($parentNodeAggregateId === '' || $nodeType === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'parentNodeAggregateId and nodeType are required']));
        }
        $this->ensureMcpWorkspaceOr500();
        $this->requireWorkspace($workspace);
        $this->assignFromService(fn () => $this->contentWriteService->createDocumentNodeInSite(
            $this->requestedSite,
            $workspace,
            $parentNodeAggregateId,
            $nodeType,
            $properties,
            $nodeName,
            $insertBefore,
            $insertAfter,
            $this->requestedDimensions
        ));
    }

    /** @Flow\SkipCsrfProtection */
    public function moveNodeAction(
        string $nodeAggregateId = '',
        string $insertBefore = '',
        string $insertAfter = '',
        string $newParentId = '',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }
        $provided = array_filter([$insertBefore, $insertAfter, $newParentId], fn($v) => $v !== '');
        if (count($provided) !== 1) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'Provide exactly one of insertBefore, insertAfter, or newParentId']));
        }
        $this->ensureMcpWorkspaceOr500();
        $this->requireWorkspace($workspace);
        $this->assignFromService(fn () => $this->contentWriteService->moveNodeInSite(
            $this->requestedSite,
            $workspace,
            $nodeAggregateId,
            $insertBefore,
            $insertAfter,
            $newParentId,
            $this->requestedDimensions
        ));
    }

    /**
     * Object values (e.g. links: {"href": "node://…", "title": "…"}) arrive as
     * arrays from the JSON body. Flow's string type converter would implode them,
     * so re-encode them as JSON before argument mapping.
     */
    protected function initializeUpdateNodePropertyAction(): void
    {
        if ($this->request->hasArgument('value')) {
            $value = $this->request->getArgument('value');
            if (is_array($value)) {
                $this->request->setArgument('value', json_encode($value));
            }
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function updateNodePropertyAction(
        string $nodeAggregateId = '',
        string $property = '',
        string $value = '',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        if ($nodeAggregateId === '' || $property === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId and property are required']));
        }
        $this->ensureMcpWorkspaceOr500();
        $this->requireWorkspace($workspace);
        $this->assignFromService(fn () => $this->contentWriteService->updateNodePropertyInSite(
            $this->requestedSite,
            $workspace,
            $nodeAggregateId,
            $property,
            $value,
            $this->requestedDimensions
        ));
    }

    /** @Flow\SkipCsrfProtection */
    public function deleteNodeAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }
        $this->ensureMcpWorkspace();
        $this->requireWorkspace($workspace);
        $this->assignFromService(fn () => $this->contentWriteService->deleteNodeInSite(
            $this->requestedSite,
            $workspace,
            $nodeAggregateId,
            $this->requestedDimensions
        ));
    }

    /**
     * Creates a variant of a node in the dimensions given by the "dimensions" argument, starting
     * from the node as it exists in "sourceDimensions" (default: the default dimensions).
     * mode "copy" copies properties and content; mode "empty" creates the variant without
     * properties and content.
     *
     * @Flow\SkipCsrfProtection
     */
    public function createNodeVariantAction(
        string $nodeAggregateId = '',
        string $sourceDimensions = '',
        string $mode = 'copy',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }
        // Validated before the workspace is ensured, as before; the service parses it again.
        $this->parseDimensionsArgument($sourceDimensions);
        $this->ensureMcpWorkspace();
        $this->requireWorkspace($workspace);
        $this->assignFromService(fn () => $this->contentWriteService->createNodeVariantInSite(
            $this->requestedSite,
            $workspace,
            $nodeAggregateId,
            $sourceDimensions,
            $mode,
            $this->requestedDimensions
        ));
    }

    /** @Flow\SkipCsrfProtection */
    public function publishChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->publishService->publishInSite($this->requestedSite, $workspace, $this->requestedDimensions));
    }

    // -------------------------------------------------------------------------
    // Assets / Media
    // -------------------------------------------------------------------------

    /** @Flow\SkipCsrfProtection */
    public function listAssetsAction(string $mediaType = 'image', string $tag = '', int $limit = 50, int $offset = 0): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->assetService->listAssets($mediaType, $tag, $limit, $offset));
    }

    /** @Flow\SkipCsrfProtection */
    public function listAssetTagsAction(): void
    {
        $this->checkAuth();
        $this->assignFromService(fn () => $this->assetService->listAssetTags());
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
        $this->assignFromService(fn () => $this->assetService->uploadAsset(
            UploadSource::fromBase64($content, $filename),
            [
                'title' => $title,
                'caption' => $caption,
                'copyrightNotice' => $copyrightNotice,
                'tags' => $tags,
                'assetCollections' => $assetCollections,
                'allowDuplicate' => $allowDuplicate,
            ]
        ));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Ensures the shared "mcp" workspace of Developer access (and its role assignments) before a write.
     */
    private function ensureMcpWorkspace(): void
    {
        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);
    }

    /**
     * ensureMcpWorkspace() for the writes that answered every failure with a 500 and its message.
     */
    private function ensureMcpWorkspaceOr500(): void
    {
        try {
            $this->ensureMcpWorkspace();
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
    }

    /**
     * Assigns the result of a content service operation; a BridgeException becomes the error response of the bridge
     * (its status, status text and {"error": message, ...details}).
     *
     * @param callable(): array<mixed> $operation
     */
    private function assignFromService(callable $operation): void
    {
        try {
            $result = $operation();
        } catch (BridgeException $e) {
            $this->throwStatus(
                $e->getStatusCode(),
                $e->getStatusText(),
                json_encode(array_merge(['error' => $e->getMessage()], $e->getDetails()))
            );
        }
        $this->view->assign('value', $result);
    }

    private function requireWorkspace(string $workspaceName): void
    {
        if ($workspaceName !== 'live' && !$this->crService->workspaceExists($workspaceName)) {
            $this->throwStatus(400, 'Workspace not found', json_encode(['error' => "Workspace '{$workspaceName}' does not exist. Call setupWorkspace first."]));
        }
    }
}
