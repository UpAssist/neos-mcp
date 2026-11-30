<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Controller;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Mvc\View\JsonView;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Cache\Frontend\StringFrontend;
use Neos\Flow\ResourceManagement\ResourceManager;
use Neos\Media\Domain\Model\Asset;
use Neos\Media\Domain\Model\AssetCollection;
use Neos\Media\Domain\Model\Tag;
use Neos\Media\Domain\Repository\AssetCollectionRepository;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Media\Domain\Repository\TagRepository;
use Neos\Media\Domain\Strategy\AssetModelMappingStrategyInterface;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Service\DimensionConflictException;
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
     * Every endpoint accepts an optional "site" argument (site node name) that selects
     * the site for site-scoped operations: site context, page tree, content repository
     * and dimensions, pending changes and publishing. Without it the default site is used.
     */
    protected function initializeAction(): void
    {
        parent::initializeAction();
        $this->crService->selectSite(null);
        $this->crService->selectDimensions(null);

        if ($this->request->hasArgument('site')) {
            $site = $this->request->getArgument('site');
            if (is_string($site) && trim($site) !== '') {
                $this->checkAuth();
                try {
                    $this->crService->selectSite($site);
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
        $sites = $this->crService->listSites();
        $this->view->assign('value', ['count' => count($sites), 'sites' => $sites]);
    }

    /** @Flow\SkipCsrfProtection */
    public function getSiteContextAction(): void
    {
        $this->checkAuth();

        $site = $this->crService->getCurrentSite();
        // Without content in the requested dimensions the page tree is empty; the site node id is the default one.
        $siteNodeInDimensions = $this->crService->findSiteNode('live');
        $siteNode = $siteNodeInDimensions ?? $this->crService->getSiteNodeInDefaultDimensions('live');
        $nodeTypes = $this->crService->getNodeTypes('all');
        $pages = $siteNodeInDimensions !== null
            ? $this->crService->collectDocumentNodes($siteNode, 'live', includeProperties: false)
            : [];

        $sites = array_map(
            static fn (array $s): array => array_intersect_key($s, array_flip(['name', 'nodeName', 'online', 'default', 'primaryDomain'])),
            $this->crService->listSites()
        );
        $multiSiteHint = count($sites) > 1
            ? sprintf(
                ' This Neos instance has %d sites; this context is for "%s". ' .
                'Pass "site" (a site node name from "sites") to work on another site.',
                count($sites),
                $site->getNodeName()->value
            )
            : '';

        $this->view->assign('value', [
            'apiVersion' => 2,
            'dimensions' => $this->crService->describeDimensions(),
            'siteName' => $site->getName(),
            'siteNodeName' => $site->getNodeName()->value,
            'siteNodeAggregateId' => $siteNode->aggregateId->value,
            'sites' => $sites,
            'mcpWorkspace' => $this->mcpWorkspaceName,
            'nodeTypes' => $nodeTypes,
            'pages' => $pages,
            'workflowInstructions' => sprintf(
                'Always write content changes to the "%s" workspace. ' .
                'Use neos_list_pending_changes to review staged changes. ' .
                'Use neos_get_preview_url to get a preview link without logging in to Neos. ' .
                'Only call neos_publish_changes after the user explicitly confirms they want to go live.',
                $this->mcpWorkspaceName
            ) . $multiSiteHint,
        ]);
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
        $this->requireWorkspace($workspace);
        $siteNode = $this->crService->findSiteNode($workspace);
        if ($siteNode === null) {
            $this->view->assign('value', [
                'pages' => [],
                'hint' => 'The site has no content in these dimensions yet. Create variants top-down, starting with the site node (neos_create_node_variant).',
            ]);
            return;
        }
        $this->view->assign('value', ['pages' => $this->crService->collectDocumentNodes($siteNode, $workspace)]);
    }

    /** @Flow\SkipCsrfProtection */
    public function getPageContentAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->requireWorkspace($workspace);
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }

        $pageNode = $this->crService->findNodeById($nodeAggregateId, $workspace);
        if ($pageNode === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodeAggregateId]));
        }

        $subgraph = $this->crService->getSubgraph($workspace);

        // Collect all ContentCollections recursively (including nested ones, e.g. Columns → Column)
        $contentCollections = $this->crService->collectContentCollections($pageNode, $workspace);

        // Collect all content nodes (flat list of everything on the page)
        $contentNodes = [];
        foreach ($this->crService->collectContentNodes($pageNode, $workspace) as $node) {
            $contentNodes[] = $node;
        }

        $this->view->assign('value', [
            'page' => array_merge($this->crService->serializeNode($pageNode, $subgraph), [
                'title' => $pageNode->getProperty('title') ?? $pageNode->name?->value ?? '',
                'properties' => $this->crService->serializeNodeProperties($pageNode),
                'references' => $this->crService->serializeNodeReferences($pageNode, $workspace),
            ]),
            'contentCollections' => $contentCollections,
            'contentNodes' => $contentNodes,
        ]);
    }

    /** @Flow\SkipCsrfProtection */
    public function getDocumentPropertiesAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        $this->requireWorkspace($workspace);
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }

        $node = $this->crService->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodeAggregateId]));
        }

        $subgraph = $this->crService->getSubgraph($workspace);
        $this->view->assign('value', array_merge($this->crService->serializeNode($node, $subgraph), [
            'title' => $node->getProperty('title') ?? $node->name?->value ?? '',
            'hidden' => $this->crService->isNodeHidden($node),
            'properties' => $this->crService->serializeNodeProperties($node),
            'references' => $this->crService->serializeNodeReferences($node, $workspace),
        ]));
    }

    /** @Flow\SkipCsrfProtection */
    public function listNodeTypesAction(string $filter = 'content'): void
    {
        $this->checkAuth();
        $this->view->assign('value', ['nodeTypes' => $this->crService->getNodeTypes($filter)]);
    }

    /** @Flow\SkipCsrfProtection */
    public function listPendingChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        if (!$this->crService->workspaceExists($workspace)) {
            $this->view->assign('value', ['pendingChanges' => [], 'workspace' => $workspace, 'count' => 0]);
            return;
        }

        $site = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $changes = $this->crService->getPendingChanges($workspace, $site);
        $this->view->assign('value', [
            'workspace' => $workspace,
            'site' => $site?->getNodeName()->value,
            'dimensions' => $this->crService->hasRequestedDimensions() ? $this->crService->getDefaultDimensionSpacePoint()->coordinates : null,
            'count' => count($changes),
            'pendingChanges' => $changes,
        ]);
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

        try {
            $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

            $parentNode = $this->crService->findNodeById($parentNodeAggregateId, $workspace);
            if ($parentNode === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Parent node not found: ' . $parentNodeAggregateId]));
            }

            $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
            $nodeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

            $newNodeId = $this->crService->createNode(
                $workspace,
                $parentNodeAggregateId,
                $nodeType,
                $properties,
                $nodeName,
            );

            $newNode = $this->crService->findNodeById($newNodeId->value, $workspace);
            $subgraph = $this->crService->getSubgraph($workspace);

            $this->view->assign('value', [
                'success' => true,
                'node' => $newNode !== null ? $this->crService->serializeNode($newNode, $subgraph) : ['nodeAggregateId' => $newNodeId->value],
            ]);
        } catch (DimensionConflictException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        } catch (\Neos\Flow\Mvc\Exception\StopActionException $e) {
            // throwStatus() inside the try block (404 etc.) must not be turned into a 500
            throw $e;
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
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

        try {
            $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

            $parentNode = $this->crService->findNodeById($parentNodeAggregateId, $workspace);
            if ($parentNode === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Parent node not found: ' . $parentNodeAggregateId]));
            }

            if ($nodeName !== '') {
                $safeName = strtolower(preg_replace('/[^a-z0-9-]/i', '-', $nodeName));
            } else {
                $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
                $safeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            }

            // For insertBefore, pass the target as succeedingSibling
            $succeedingSiblingId = $insertBefore !== '' ? $insertBefore : null;

            $newNodeId = $this->crService->createNode(
                $workspace,
                $parentNodeAggregateId,
                $nodeType,
                $properties,
                $safeName,
                $succeedingSiblingId,
            );

            // For insertAfter, move the node after creation
            if ($insertAfter !== '') {
                // insertAfter means the new node should come after $insertAfter,
                // so $insertAfter becomes the preceding sibling
                $this->crService->moveNode(
                    $workspace,
                    $newNodeId->value,
                    newPrecedingSiblingId: $insertAfter,
                );
            }

            $newNode = $this->crService->findNodeById($newNodeId->value, $workspace);
            $subgraph = $this->crService->getSubgraph($workspace);

            $this->emitNodeMutated($newNode, 'New element added');

            $this->view->assign('value', [
                'success' => true,
                'node' => $newNode !== null ? $this->crService->serializeNode($newNode, $subgraph) : ['nodeAggregateId' => $newNodeId->value],
            ]);
        } catch (DimensionConflictException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        } catch (\Neos\Flow\Mvc\Exception\StopActionException $e) {
            // throwStatus() inside the try block (404 etc.) must not be turned into a 500
            throw $e;
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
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

        try {
            $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

            $node = $this->crService->findNodeById($nodeAggregateId, $workspace);
            if ($node === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodeAggregateId]));
            }

            if ($insertBefore !== '') {
                // insertBefore: the target becomes the succeeding sibling
                $this->crService->moveNode($workspace, $nodeAggregateId, newSucceedingSiblingId: $insertBefore);
            } elseif ($insertAfter !== '') {
                // insertAfter: the target becomes the preceding sibling
                $this->crService->moveNode($workspace, $nodeAggregateId, newPrecedingSiblingId: $insertAfter);
            } else {
                // Move into new parent
                $this->crService->moveNode($workspace, $nodeAggregateId, newParentId: $newParentId);
            }

            $this->emitNodeMutated($node, 'Element moved');

            $this->view->assign('value', [
                'success' => true,
                'nodeAggregateId' => $nodeAggregateId,
            ]);
        } catch (DimensionConflictException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        } catch (\Neos\Flow\Mvc\Exception\StopActionException $e) {
            // throwStatus() inside the try block (404 etc.) must not be turned into a 500
            throw $e;
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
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

        try {
            $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

            $node = $this->crService->findNodeById($nodeAggregateId, $workspace);
            if ($node === null) {
                $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodeAggregateId]));
            }

            // System properties with dedicated handlers
            if ($property === '_hidden') {
                $hidden = is_string($value) ? strtolower($value) === 'true' || $value === '1' : (bool) $value;
                $this->crService->setNodeHidden($workspace, $nodeAggregateId, $hidden);
                $this->emitNodeMutated($node, "Property '_hidden' changed");
                $this->view->assign('value', [
                    'success' => true,
                    'nodeAggregateId' => $nodeAggregateId,
                    'property' => $property,
                    'newValue' => $hidden,
                ]);
                return;
            }

            // Check property type for references
            $cr = $this->crService->getContentRepository();
            $nodeType = $cr->getNodeTypeManager()->getNodeType($node->nodeTypeName);
            $referenceKind = $nodeType !== null ? $this->crService->getReferenceKind($nodeType, $property) : null;

            // Handle reference types via SetNodeReferences command
            if ($referenceKind !== null) {
                $targetIds = $this->crService->resolveReferenceTargets($nodeType, $property, $value, $workspace);
                $this->crService->setNodeReferences($workspace, $nodeAggregateId, $property, $targetIds);
                $this->emitNodeMutated($node, "Property '{$property}' changed");
                $this->view->assign('value', [
                    'success' => true,
                    'nodeAggregateId' => $nodeAggregateId,
                    'property' => $property,
                    'newValue' => $referenceKind === 'reference' ? ($targetIds[0] ?? null) : $targetIds,
                ]);
                return;
            }

            // Regular property — resolve value type and set
            $resolvedValue = $this->crService->resolvePropertyValue($node, $property, $value, $workspace);
            $this->crService->setNodeProperties($workspace, $nodeAggregateId, [$property => $resolvedValue]);

            $this->emitNodeMutated($node, "Property '{$property}' changed");

            $displayValue = $resolvedValue instanceof \Neos\Media\Domain\Model\AssetInterface
                ? 'asset,' . $this->persistenceManager->getIdentifierByObject($resolvedValue)
                : $value;

            $this->view->assign('value', [
                'success' => true,
                'nodeAggregateId' => $nodeAggregateId,
                'property' => $property,
                'newValue' => $displayValue,
            ]);
        } catch (DimensionConflictException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        } catch (\Neos\Flow\Mvc\Exception\StopActionException $e) {
            // throwStatus() inside the try block (404 etc.) must not be turned into a 500
            throw $e;
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function deleteNodeAction(string $nodeAggregateId = '', string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        if ($nodeAggregateId === '') {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => 'nodeAggregateId is required']));
        }

        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

        $node = $this->crService->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Node not found: ' . $nodeAggregateId]));
        }

        $this->emitNodeMutated($node, 'Element removed');
        $this->crService->removeNode($workspace, $nodeAggregateId);

        $value = [
            'success' => true,
            'removedNodeAggregateId' => $nodeAggregateId,
        ];
        if ($this->crService->hasRequestedDimensions()) {
            $value['removedFromDimensions'] = $this->crService->getDefaultDimensionSpacePoint()->coordinates;
            $value['storedInDimensions'] = $node->originDimensionSpacePoint->coordinates;
        }
        $this->view->assign('value', $value);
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
        $source = $this->parseDimensionsArgument($sourceDimensions);

        try {
            $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);
            $node = $this->crService->createNodeVariant($workspace, $nodeAggregateId, $source, $mode);
            $this->emitNodeMutated($node, 'Variant created');

            $this->view->assign('value', [
                'success' => true,
                'mode' => $mode,
                'node' => $this->crService->serializeNode($node, $this->crService->getSubgraph($workspace)),
            ]);
        } catch (DimensionConflictException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        } catch (\InvalidArgumentException $e) {
            $this->throwStatus(400, 'Bad Request', json_encode(['error' => $e->getMessage()]));
        }
    }

    /** @Flow\SkipCsrfProtection */
    public function publishChangesAction(string $workspace = 'mcp'): void
    {
        $this->checkAuth();
        if (!$this->crService->workspaceExists($workspace)) {
            $this->throwStatus(404, 'Not Found', json_encode(['error' => 'Workspace not found: ' . $workspace]));
        }

        $site = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $skipped = [];
        if ($this->crService->hasRequestedDimensions()) {
            $result = $this->crService->publishRequestedDimensions($workspace, $site);
            $count = $result['published'];
            $skipped = $result['skipped'];
        } else {
            $count = $this->crService->publishWorkspace($workspace, $site);
        }

        $value = [
            'success' => true,
            'publishedNodes' => $count,
            'workspace' => $workspace,
            'site' => $site?->getNodeName()->value,
            'targetWorkspace' => 'live',
        ];
        if ($this->crService->hasRequestedDimensions()) {
            $value['dimensions'] = $this->crService->getDefaultDimensionSpacePoint()->coordinates;
            $value['skippedNodes'] = $skipped;
        }
        $this->view->assign('value', $value);
    }

    // -------------------------------------------------------------------------
    // Assets / Media (unchanged — Neos Media API is stable)
    // -------------------------------------------------------------------------

    /** @Flow\SkipCsrfProtection */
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

    /** @Flow\SkipCsrfProtection */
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
        } catch (DimensionConflictException $e) {
            $this->throwStatus($e->getStatusCode(), null, json_encode(['error' => $e->getMessage()]));
        } catch (\Neos\Flow\Mvc\Exception\StopActionException $e) {
            // throwStatus() inside the try block (404 etc.) must not be turned into a 500
            throw $e;
        } catch (\Exception $e) {
            $this->throwStatus(500, 'Internal Server Error', json_encode(['error' => $e->getMessage()]));
        }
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

    private function requireWorkspace(string $workspaceName): void
    {
        if ($workspaceName !== 'live' && !$this->crService->workspaceExists($workspaceName)) {
            $this->throwStatus(400, 'Workspace not found', json_encode(['error' => "Workspace '{$workspaceName}' does not exist. Call setupWorkspace first."]));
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
    protected function emitNodeMutated(?Node $node, string $changeDescription): void
    {
    }
}
