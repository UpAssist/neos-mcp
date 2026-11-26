<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Controller;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\NodeTemplate;
use Neos\ContentRepository\Domain\Model\NodeType;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Mvc\View\JsonView;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Service\PublishingService;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Model\Tag;
use Neos\Media\Domain\Repository\AssetCollectionRepository;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Strategy\AssetModelMappingStrategyInterface;
use Neos\Media\Domain\Repository\TagRepository;
use Neos\Media\Domain\Model\AssetCollection;
use Neos\Media\Domain\Model\ImageInterface;
use Neos\Cache\Frontend\StringFrontend;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\NodeLocator;
use UpAssist\Neos\Mcp\Service\Content\NodeSerializer;
use UpAssist\Neos\Mcp\Service\DimensionSelection;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;
use UpAssist\Neos\Mcp\Service\NodePropertyResolutionException;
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
     * @var NodeSerializer
     */
    protected $nodeSerializer;

    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    /**
     * @Flow\Inject
     * @var NodeTypeManager
     */
    protected $nodeTypeManager;

    /**
     * @Flow\Inject
     * @var PublishingService
     */
    protected $publishingService;

    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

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
     * @var AssetRepository
     */
    protected $assetRepository;

    /**
     * @Flow\Inject
     * @var TagRepository
     */
    protected $tagRepository;

    /**
     * @Flow\Inject
     * @var AssetCollectionRepository
     */
    protected $assetCollectionRepository;

    /**
     * @Flow\Inject
     * @var ResourceManager
     */
    protected $resourceManager;

    /**
     * @Flow\Inject
     * @var AssetModelMappingStrategyInterface
     */
    protected $assetModelMappingStrategy;

    /**
     * @Flow\Inject
     * @var \UpAssist\Neos\Mcp\Service\NodePropertyResolver
     */
    protected $nodePropertyResolver;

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

    private function serializeAsset(\Neos\Media\Domain\Model\AssetInterface $asset): array
    {
        $resource = $asset->getResource();
        $tags = [];
        foreach ($asset->getTags() as $assetTag) {
            $tags[] = $assetTag->getLabel();
        }
        $collections = [];
        foreach ($asset->getAssetCollections() as $collection) {
            $collections[] = $collection->getTitle();
        }

        return [
            'identifier' => $this->persistenceManager->getIdentifierByObject($asset),
            'title' => $asset->getTitle() ?: '',
            'caption' => $asset->getCaption() ?: '',
            'filename' => $resource ? $resource->getFilename() : '',
            'mediaType' => $resource ? $resource->getMediaType() : '',
            'fileSize' => $resource ? (int) $resource->getFileSize() : 0,
            'assetType' => (new \ReflectionClass($asset))->getShortName(),
            'publicUri' => $resource ? $this->resourceManager->getPublicPersistentResourceUri($resource) : null,
            'tags' => $tags,
            'collections' => $collections,
        ];
    }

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

    /**
     * Context for an explicit dimension => preset map (independent of the request's dimensions).
     */
    private function createContextForDimensions(string $workspace, array $presets): \Neos\ContentRepository\Domain\Service\Context
    {
        return $this->nodeLocator->createContext($workspace, $presets);
    }

    private function findNode(\Neos\ContentRepository\Domain\Service\Context $context, string $reference): ?NodeInterface
    {
        return $this->nodeLocator->findNode($context, $reference);
    }

    private function nodeDimensionInfo(NodeInterface $node): array
    {
        return $this->nodeLocator->nodeDimensionInfo($node);
    }

    private function requireNodeInRequestedDimensions(NodeInterface $node, string $role = 'Node'): void
    {
        try {
            $this->nodeLocator->requireNodeInRequestedDimensions($node, $this->dimensionsForServices(), $role);
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

    /**
     * Neos 8 does not check the node type constraints in createNodeFromTemplate() and the
     * move methods, the Neos UI does it before. The bridge has to do the same, otherwise
     * nodes end up where an editor could never put them (e.g. a page type that is only
     * allowed inside of a certain collection).
     */
    private function requireNodeTypeAllowedIn(NodeInterface $parentNode, NodeType $nodeType): void
    {
        if ($parentNode->isNodeTypeAllowedAsChildNode($nodeType)) {
            return;
        }
        $this->throwStatus(422, 'Unprocessable Entity', json_encode([
            'error' => sprintf(
                'Node type %s is not allowed in %s (%s), see the constraints of the node types.',
                $nodeType->getName(),
                $parentNode->getPath(),
                $parentNode->getNodeType()->getName()
            ),
        ]));
    }

    /**
     * Reordering inside of the same parent stays possible, even for nodes that were created
     * before a constraint was added.
     */
    private function requireNodeTypeAllowedInNewParent(NodeInterface $node, NodeInterface $newParentNode): void
    {
        if ($newParentNode->getPath() === $node->getParentPath()) {
            return;
        }
        $this->requireNodeTypeAllowedIn($newParentNode, $node->getNodeType());
    }

    /**
     * @return array<string, string> default preset per dimension
     */
    private function defaultDimensions(): array
    {
        return $this->dimensionSelection()->defaults();
    }

    private function requireWorkspace(string $workspaceName): void
    {
        try {
            $this->nodeLocator->requireWorkspace($workspaceName);
        } catch (BridgeException $e) {
            $this->throwBridgeException($e);
        }
    }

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

    private function serializeNode(NodeInterface $node): array
    {
        return $this->nodeSerializer->serializeNode($node);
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
        if ($parentPath === '' || $nodeType === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'parentPath and nodeType are required']));
        }

        $this->ensureMcpWorkspace();
        $context = $this->createContext($workspace);
        $parentNode = $this->findNode($context, $parentPath);

        if ($parentNode === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Parent node not found: ' . $parentPath]));
        }
        $this->requireNodeInRequestedDimensions($parentNode, 'Parent node');

        $nodeTypeObject = $this->nodeTypeManager->getNodeType($nodeType);
        $this->requireNodeTypeAllowedIn($parentNode, $nodeTypeObject);
        $template = new NodeTemplate();
        $template->setNodeType($nodeTypeObject);

        $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
        $nodeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $template->setName($nodeName);

        foreach ($properties as $key => $value) {
            $propertyType = $nodeTypeObject->getPropertyType($key);
            try {
                $resolvedValue = $this->nodePropertyResolver->resolve($context, $propertyType, $value);
            } catch (NodePropertyResolutionException $e) {
                $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
            }
            $template->setProperty($key, $resolvedValue);
        }

        $newNode = $parentNode->createNodeFromTemplate($template);
        $this->persistenceManager->persistAll();

        $this->view->assign('value', [
            'success' => true,
            'node' => $this->serializeNode($newNode),
        ]);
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
        if ($parentPath === '' || $nodeType === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'parentPath and nodeType are required']));
        }

        $this->ensureMcpWorkspace();
        $context = $this->createContext($workspace);
        $parentNode = $this->findNode($context, $parentPath);

        if ($parentNode === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Parent node not found: ' . $parentPath]));
        }
        $this->requireNodeInRequestedDimensions($parentNode, 'Parent node');

        // The sibling decides where the new node ends up, so it is resolved before anything is created
        $sibling = null;
        if ($insertBefore !== '' || $insertAfter !== '') {
            $siblingParameter = $insertBefore !== '' ? 'insertBefore' : 'insertAfter';
            $siblingContextPath = $insertBefore !== '' ? $insertBefore : $insertAfter;
            $sibling = $this->findNode($context, $siblingContextPath);
            if ($sibling === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => $siblingParameter . ' node not found: ' . $siblingContextPath]));
            }
            $this->requireNodeInRequestedDimensions($sibling, 'Sibling node');
        }

        $nodeTypeObject = $this->nodeTypeManager->getNodeType($nodeType);
        $this->requireNodeTypeAllowedIn($parentNode, $nodeTypeObject);
        if ($sibling !== null) {
            $this->requireNodeTypeAllowedIn($sibling->getParent(), $nodeTypeObject);
        }
        $template = new NodeTemplate();
        $template->setNodeType($nodeTypeObject);

        if ($nodeName !== '') {
            $safeName = strtolower(preg_replace('/[^a-z0-9-]/i', '-', $nodeName));
        } else {
            $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
            $safeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        $template->setName($safeName);

        foreach ($properties as $key => $value) {
            $propertyType = $nodeTypeObject->getPropertyType($key);
            try {
                $resolvedValue = $this->nodePropertyResolver->resolve($context, $propertyType, $value);
            } catch (NodePropertyResolutionException $e) {
                $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
            }
            $template->setProperty($key, $resolvedValue);
        }

        $newNode = $parentNode->createNodeFromTemplate($template);

        if ($sibling !== null && $insertBefore !== '') {
            $newNode->moveBefore($sibling);
        } elseif ($sibling !== null) {
            $newNode->moveAfter($sibling);
        }

        $this->emitNodeMutated($newNode, 'New element added');
        $this->persistenceManager->persistAll();

        $this->view->assign('value', [
            'success' => true,
            'node' => $this->serializeNode($newNode),
        ]);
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
        if ($contextPath === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'contextPath is required']));
        }
        $provided = array_filter([$insertBefore, $insertAfter, $newParentPath], fn($v) => $v !== '');
        if (count($provided) !== 1) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'Provide exactly one of insertBefore, insertAfter, or newParentPath']));
        }

        $this->ensureMcpWorkspace();
        $nodePath = preg_replace('/@.*$/', '', $contextPath);
        $context = $this->createContext($workspace);
        $node = $this->findNode($context, $contextPath);

        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodePath]));
        }
        $this->requireNodeInRequestedDimensions($node);

        if ($insertBefore !== '') {
            $ref = $this->findNode($context, $insertBefore);
            if ($ref === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'insertBefore node not found: ' . $insertBefore]));
            }
            $this->requireNodeInRequestedDimensions($ref, 'Reference node');
            $this->requireNodeTypeAllowedInNewParent($node, $ref->getParent());
            $node->moveBefore($ref);
        } elseif ($insertAfter !== '') {
            $ref = $this->findNode($context, $insertAfter);
            if ($ref === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'insertAfter node not found: ' . $insertAfter]));
            }
            $this->requireNodeInRequestedDimensions($ref, 'Reference node');
            $this->requireNodeTypeAllowedInNewParent($node, $ref->getParent());
            $node->moveAfter($ref);
        } else {
            $ref = $this->findNode($context, $newParentPath);
            if ($ref === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'newParentPath node not found: ' . $newParentPath]));
            }
            $this->requireNodeInRequestedDimensions($ref, 'Target parent');
            $this->requireNodeTypeAllowedInNewParent($node, $ref);
            $node->moveInto($ref);
        }

        $this->emitNodeMutated($node, 'Element moved');
        $this->persistenceManager->persistAll();

        $this->view->assign('value', [
            'success' => true,
            'contextPath' => $node->getContextPath(),
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function updateNodePropertyAction(
        string $contextPath = '',
        string $property = '',
        string $value = '',
        string $workspace = 'mcp'
    ): void {
        $this->checkAuth();
        if ($contextPath === '' || $property === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'contextPath and property are required']));
        }

        $this->ensureMcpWorkspace();
        // Extract node path from context path (strip @workspace)
        $nodePath = preg_replace('/@.*$/', '', $contextPath);
        $context = $this->createContext($workspace);
        $node = $this->findNode($context, $contextPath);

        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodePath]));
        }

        $this->requireNodeInRequestedDimensions($node);

        $nodeType = $node->getNodeType();
        $propertyType = $nodeType->getPropertyType($property);
        try {
            $resolvedValue = $this->nodePropertyResolver->resolve($context, $propertyType, $value);
        } catch (NodePropertyResolutionException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        }

        // System properties (prefixed with _) need dedicated setters
        if ($property === '_hidden') {
            $node->setHidden((bool)$resolvedValue);
        } elseif ($property === '_hiddenInIndex') {
            $node->setHiddenInIndex((bool)$resolvedValue);
        } else {
            $node->setProperty($property, $resolvedValue);
        }
        $this->emitNodeMutated($node, "Property '{$property}' changed");
        $this->persistenceManager->persistAll();

        $displayValue = $resolvedValue instanceof \Neos\Media\Domain\Model\AssetInterface
            ? 'asset,' . $this->persistenceManager->getIdentifierByObject($resolvedValue)
            : $value;

        $this->view->assign('value', [
            'success' => true,
            'contextPath' => $node->getContextPath(),
            'property' => $property,
            'newValue' => $displayValue,
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function deleteNodeAction(string $contextPath = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        if ($contextPath === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'contextPath is required']));
        }

        $this->ensureMcpWorkspace();
        $nodePath = preg_replace('/@.*$/', '', $contextPath);
        $context = $this->createContext($workspace);
        $node = $this->findNode($context, $contextPath);

        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodePath]));
        }

        $this->requireNodeInRequestedDimensions($node);

        $this->emitNodeMutated($node, 'Element removed');
        $node->remove();
        $this->persistenceManager->persistAll();

        $this->view->assign('value', [
            'success' => true,
            'removedContextPath' => $contextPath,
        ]);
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
        if ($contextPath === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'contextPath is required']));
        }
        if ($this->requestedDimensions === null) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'dimensions is required: the dimensions to create the variant in']));
        }
        if (!in_array($mode, ['copy', 'empty'], true)) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'mode must be "copy" or "empty"']));
        }

        $source = $this->parseDimensionsArgument($sourceDimensions) ?? $this->defaultDimensions();
        $this->ensureMcpWorkspace();
        $nodePath = preg_replace('/@.*$/', '', $contextPath);

        $sourceNode = $this->findNode($this->createContextForDimensions($workspace, $source), $contextPath);
        if ($sourceNode === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => sprintf('Node %s not found in %s', $nodePath, json_encode($source))]));
        }
        $nodePath = $sourceNode->getPath();

        $targetContext = $this->createContext($workspace);
        $existing = $targetContext->getNode($nodePath);
        if ($existing !== null && !$this->nodeDimensionInfo($existing)['fallback']) {
            $this->throwStatus(409, 'Conflict', json_encode(['error' => sprintf('Node %s already exists in %s', $nodePath, json_encode($this->requestedDimensions))]));
        }
        $parent = $sourceNode->getParent();
        if ($parent !== null && $targetContext->getNode($parent->getPath()) === null) {
            $this->throwStatus(409, 'Conflict', json_encode(['error' => sprintf(
                'Parent %s does not exist in %s. Create the variant of the parent first.',
                $parent->getPath(),
                json_encode($this->requestedDimensions)
            )]));
        }

        $newNode = $targetContext->adoptNode($sourceNode);
        if ($mode === 'copy') {
            foreach ($sourceNode->getChildNodes() as $child) {
                if (!$child->getNodeType()->isOfType('Neos.Neos:Document')) {
                    $targetContext->adoptNode($child, true);
                }
            }
        } else {
            foreach ($newNode->getPropertyNames() as $propertyName) {
                if ($propertyName !== 'uriPathSegment') {
                    $newNode->removeProperty($propertyName);
                }
            }
            $autoCreated = array_keys($sourceNode->getNodeType()->getAutoCreatedChildNodes());
            foreach ($sourceNode->getChildNodes() as $child) {
                if (in_array($child->getName(), $autoCreated, true)) {
                    $targetContext->adoptNode($child);
                }
            }
        }

        $this->emitNodeMutated($newNode, 'Variant created');
        $this->persistenceManager->persistAll();

        $this->view->assign('value', [
            'success' => true,
            'mode' => $mode,
            'sourceDimensions' => $source,
            'node' => $this->serializeNode($newNode),
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function publishChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $workspaceObject = $this->workspaceRepository->findByIdentifier($workspace);
        if ($workspaceObject === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Workspace not found: ' . $workspace]));
        }

        // With a selected site only that site's changes are published; the changes
        // of other sites stay in the workspace.
        $site = $this->siteService->hasSelectedSite() ? $this->siteService->getCurrentSite() : null;
        $unpublished = $this->contentReadService->unpublishedNodesOfSite($workspaceObject, $site, $this->dimensionsForServices());
        $count = count($unpublished);

        if ($count > 0) {
            $this->publishingService->publishNodes($unpublished);
            $this->persistenceManager->persistAll();
        }

        $this->view->assign('value', [
            'success' => true,
            'publishedNodes' => $count,
            'workspace' => $workspace,
            'site' => $site?->getNodeName(),
            'dimensions' => $this->requestedDimensions,
            'targetWorkspace' => 'live',
        ]);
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

        $query = $this->assetRepository->createQuery();
        $constraints = [];

        if ($mediaType !== '') {
            $constraints[] = $query->like('resource.mediaType', $mediaType . '/%');
        }

        if ($tag !== '') {
            // Filter in the query (not afterwards), so total, limit and offset describe the filtered set.
            $tagObject = $this->tagRepository->findOneByLabel($tag);
            if ($tagObject === null) {
                $this->view->assign('value', [
                    'assets' => [],
                    'total' => 0,
                    'limit' => $limit,
                    'offset' => $offset,
                    'mediaTypeFilter' => $mediaType,
                    'tagFilter' => $tag,
                ]);
                return;
            }
            $constraints[] = $query->contains('tags', $tagObject);
        }

        if (!empty($constraints)) {
            $query->matching($query->logicalAnd($constraints));
        }

        // Count before limit/offset are applied: count() honours them, which would cap total at the page size.
        $total = $query->count();

        $query->setOrderings(['lastModified' => \Neos\Flow\Persistence\QueryInterface::ORDER_DESCENDING]);
        $query->setLimit($limit);
        $query->setOffset($offset);

        $assets = $query->execute();

        $result = [];
        foreach ($assets as $asset) {
            $resource = $asset->getResource();
            $tags = [];
            foreach ($asset->getTags() as $assetTag) {
                $tags[] = $assetTag->getLabel();
            }

            $collections = [];
            foreach ($asset->getAssetCollections() as $collection) {
                $collections[] = $collection->getTitle();
            }

            $result[] = [
                'identifier' => $this->persistenceManager->getIdentifierByObject($asset),
                'title' => $asset->getTitle() ?: '',
                'caption' => $asset->getCaption() ?: '',
                'filename' => $resource ? $resource->getFilename() : '',
                'mediaType' => $resource ? $resource->getMediaType() : '',
                'fileSize' => $resource ? $resource->getFileSize() : 0,
                'tags' => $tags,
                'collections' => $collections,
                'lastModified' => $asset->getLastModified() ? $asset->getLastModified()->format('c') : null,
            ];
        }

        $this->view->assign('value', [
            'assets' => $result,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'mediaTypeFilter' => $mediaType,
            'tagFilter' => $tag,
        ]);
    }

    /**
     * List all available tags in the Media Manager.
     *
     * @Flow\SkipCsrfProtection
     */
    public function listAssetTagsAction(): void
    {
        $this->checkAuth();

        $tags = $this->tagRepository->findAll();
        $result = [];
        foreach ($tags as $tag) {
            $result[] = [
                'identifier' => $this->persistenceManager->getIdentifierByObject($tag),
                'label' => $tag->getLabel(),
            ];
        }

        $this->view->assign('value', ['tags' => $result]);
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
        if ($filename === '' || $content === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'filename and content (base64) are required']));
        }

        $filename = basename(str_replace('\\', '/', $filename));
        $binary = base64_decode($content, true);
        if ($binary === false || $binary === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'content is not valid base64']));
        }

        try {
            if (!$allowDuplicate) {
                $existing = $this->assetRepository->findOneByResourceSha1(sha1($binary));
                if ($existing !== null) {
                    $this->view->assign('value', [
                        'success' => true,
                        'duplicate' => true,
                        'asset' => $this->serializeAsset($existing),
                    ]);
                    return;
                }
            }

            $resource = $this->resourceManager->importResourceFromContent($binary, $filename);
            $assetClassName = $this->assetModelMappingStrategy->map($resource);
            /** @var Asset $asset */
            $asset = new $assetClassName($resource);

            if ($title !== '') {
                $asset->setTitle($title);
            }
            if ($caption !== '') {
                $asset->setCaption($caption);
            }
            if ($copyrightNotice !== '') {
                $asset->setCopyrightNotice($copyrightNotice);
            }

            foreach (array_unique(array_filter(array_map('trim', $tags))) as $label) {
                $tag = $this->tagRepository->findOneByLabel($label);
                if ($tag === null) {
                    $tag = new Tag($label);
                    $this->tagRepository->add($tag);
                }
                $asset->addTag($tag);
            }

            $this->assetRepository->add($asset);

            foreach (array_unique(array_filter(array_map('trim', $assetCollections))) as $collectionTitle) {
                $collection = $this->assetCollectionRepository->findOneByTitle($collectionTitle);
                if ($collection === null) {
                    $collection = new AssetCollection($collectionTitle);
                    $this->assetCollectionRepository->add($collection);
                }
                if ($collection->addAsset($asset)) {
                    $asset->getAssetCollections()->add($collection);
                }
                $this->assetCollectionRepository->update($collection);
            }

            $this->persistenceManager->persistAll();

            $this->view->assign('value', [
                'success' => true,
                'duplicate' => false,
                'asset' => $this->serializeAsset($asset),
            ]);
        } catch (\Neos\Flow\Mvc\Exception\StopActionException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
    }

    // -------------------------------------------------------------------------
    // Signals
    // -------------------------------------------------------------------------

    /**
     * Signal emitted after a content node is mutated via MCP.
     *
     * @Flow\Signal
     */
    protected function emitNodeMutated(NodeInterface $node, string $changeDescription): void
    {
    }
}
