<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Service\PublishingService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\SiteService;

/**
 * Read operations on sites, pages, content and pending changes. Used by the REST bridge
 * ("Developer access") and by the MCP tools ("Editor access"). Every input is an explicit
 * argument: the workspace name, the site node name (null = default site) and the requested
 * dimensions (dimension name => preset name, [] = default dimensions). Failures are thrown as
 * BridgeException, carrying the HTTP status code of the REST bridge.
 *
 * @Flow\Scope("singleton")
 */
class ContentReadService
{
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
     * @var SiteService
     */
    protected $siteService;

    /**
     * @Flow\Inject
     * @var NodeTypeManager
     */
    protected $nodeTypeManager;

    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    /**
     * @Flow\Inject
     * @var PublishingService
     */
    protected $publishingService;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceName", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceName;

    /**
     * @return array{count: int, sites: array<int, array<string, mixed>>}
     */
    public function listSites(): array
    {
        $sites = $this->siteService->listSites();
        return ['count' => count($sites), 'sites' => $sites];
    }

    /**
     * Site context of the (selected or default) site, read from the live workspace.
     *
     * The wording is that of Developer access (the shared "mcp" workspace, the REST bridge's tools) unless a caller
     * passes its own: $workspaceName replaces "mcpWorkspace", $workflowInstructions the instructions (the multi-site
     * hint is appended to either). Editor access passes the user's AI workspace and its own instructions.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions
     * @throws BridgeException 404 unknown site, 500 no site at all
     */
    public function getSiteContext(?string $site, array $dimensions = [], ?string $workspaceName = null, ?string $workflowInstructions = null): array
    {
        $currentSite = $this->selectSite($site);
        $siteNodePath = $this->siteNodePath($currentSite);
        $context = $this->nodeLocator->createContext('live', $dimensions);
        $siteNode = $context->getNode($siteNodePath);

        $nodeTypes = [];
        foreach ($this->nodeTypeManager->getNodeTypes(false) as $nodeType) {
            if (!$nodeType->isOfType('Neos.Neos:Content') && !$nodeType->isOfType('Neos.Neos:Document')) {
                continue;
            }
            $properties = [];
            foreach ($nodeType->getProperties() as $name => $config) {
                if (str_starts_with($name, '_')) {
                    continue;
                }
                $properties[$name] = [
                    'type' => $nodeType->getPropertyType($name),
                    'defaultValue' => $nodeType->getDefaultValuesForProperties()[$name] ?? null,
                    'label' => $config['ui']['label'] ?? $name,
                ];
            }
            $nodeTypes[] = [
                'name' => $nodeType->getName(),
                'isContent' => $nodeType->isOfType('Neos.Neos:Content'),
                'isDocument' => $nodeType->isOfType('Neos.Neos:Document'),
                'properties' => $properties,
            ];
        }

        $pages = $siteNode ? $this->nodeSerializer->collectDocumentNodes($siteNode) : [];

        $sites = array_map(
            static fn (array $s): array => array_intersect_key($s, array_flip(['name', 'nodeName', 'online', 'default', 'primaryDomain'])),
            $this->siteService->listSites()
        );
        $multiSiteHint = count($sites) > 1
            ? sprintf(
                ' This Neos instance has %d sites; this context is for "%s". ' .
                'Pass "site" (a site node name from "sites") to work on another site.',
                count($sites),
                $currentSite->getNodeName()
            )
            : '';

        return [
            'dimensions' => $this->nodeLocator->dimensionSelection()->describe(),
            'siteName' => $currentSite->getName(),
            'siteNodeName' => $currentSite->getNodeName(),
            'siteNodePath' => $siteNodePath,
            'sites' => $sites,
            'mcpWorkspace' => $workspaceName ?? $this->mcpWorkspaceName,
            'nodeTypes' => $nodeTypes,
            'pages' => $pages,
            'workflowInstructions' => ($workflowInstructions ?? sprintf(
                'Always write content changes to the "%s" workspace. ' .
                'Use neos_list_pending_changes to review staged changes. ' .
                'Use neos_get_preview_url to get a preview link without logging in to Neos. ' .
                'Only call neos_publish_changes after the user explicitly confirms they want to go live.',
                $this->mcpWorkspaceName
            )) . $multiSiteHint,
        ];
    }

    /**
     * The document tree of a site in a workspace.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions
     * @return array{pages: array<int, array<string, mixed>>}
     * @throws BridgeException 400 unknown workspace, 404 unknown site, 500 no site at all
     */
    public function listPages(string $workspaceName, ?string $site, array $dimensions): array
    {
        $currentSite = $this->selectSite($site);
        $this->nodeLocator->requireWorkspace($workspaceName);
        $context = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $siteNode = $context->getNode($this->siteNodePath($currentSite));
        if ($siteNode === null) {
            return ['pages' => []];
        }
        return ['pages' => $this->nodeSerializer->collectDocumentNodes($siteNode)];
    }

    /**
     * A page and the content nodes in its content collections. $nodePath is a node path, a
     * context path or a node identifier.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions
     * @throws BridgeException 400 unknown workspace or no node path, 404 node not found
     */
    public function getPageContent(string $workspaceName, string $nodePath, array $dimensions): array
    {
        $this->nodeLocator->requireWorkspace($workspaceName);
        $pageNode = $this->requireNode($workspaceName, $nodePath, $dimensions);
        $contentNodes = [];
        foreach ($pageNode->getChildNodes() as $child) {
            if ($child->getNodeType()->isOfType('Neos.Neos:ContentCollection')) {
                foreach ($this->nodeSerializer->collectContentNodes($child) as $node) {
                    $contentNodes[] = $node;
                }
            }
        }
        return [
            'page' => array_merge($this->nodeSerializer->serializeNode($pageNode), [
                'title' => $pageNode->getProperty('title') ?? $pageNode->getName(),
                'properties' => $this->nodeSerializer->serializeNodeProperties($pageNode),
            ]),
            'contentNodes' => $contentNodes,
        ];
    }

    /**
     * Properties of one (document) node.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions
     * @throws BridgeException 400 unknown workspace or no node path, 404 node not found
     */
    public function getDocumentProperties(string $workspaceName, string $nodePath, array $dimensions): array
    {
        $this->nodeLocator->requireWorkspace($workspaceName);
        $node = $this->requireNode($workspaceName, $nodePath, $dimensions);
        return array_merge($this->nodeSerializer->serializeNode($node), [
            'title' => $node->getProperty('title') ?? $node->getName(),
            'hidden' => $node->isHidden(),
            'properties' => $this->nodeSerializer->serializeNodeProperties($node),
        ]);
    }

    /**
     * @param string $filter "content" (default), "document" or anything else for all node types
     * @return array{nodeTypes: array<int, array<string, mixed>>}
     */
    public function listNodeTypes(string $filter = 'content'): array
    {
        $nodeTypes = [];
        foreach ($this->nodeTypeManager->getNodeTypes(false) as $nodeType) {
            if ($filter === 'content' && !$nodeType->isOfType('Neos.Neos:Content')) {
                continue;
            }
            if ($filter === 'document' && !$nodeType->isOfType('Neos.Neos:Document')) {
                continue;
            }
            $properties = [];
            foreach ($nodeType->getProperties() as $name => $config) {
                if (str_starts_with($name, '_')) {
                    continue;
                }
                $properties[$name] = [
                    'type' => $nodeType->getPropertyType($name),
                    'defaultValue' => $nodeType->getDefaultValuesForProperties()[$name] ?? null,
                    'label' => $config['ui']['label'] ?? $name,
                ];
            }
            $nodeTypes[] = [
                'name' => $nodeType->getName(),
                'properties' => $properties,
            ];
        }
        return ['nodeTypes' => $nodeTypes];
    }

    /**
     * Unpublished changes of a workspace. Without $site all sites are listed; the REST bridge
     * passes the site only when the request selected one.
     *
     * @param array<string, string> $dimensions only changes stored in these dimensions, [] for all
     * @throws BridgeException 404 unknown site
     */
    public function listPendingChanges(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        $selectedSite = $this->selectSiteOrNull($site);
        $workspace = $this->workspaceRepository->findByIdentifier($workspaceName);
        if ($workspace === null) {
            return ['pendingChanges' => [], 'workspace' => $workspaceName];
        }
        $unpublished = $this->unpublishedNodesOfSite($workspace, $selectedSite, $dimensions);
        $changes = [];
        foreach ($unpublished as $node) {
            $shadowNode = null;
            try {
                $liveContext = $this->nodeLocator->createContext('live', $dimensions);
                $shadowNode = $liveContext->getNodeByIdentifier($node->getIdentifier());
            } catch (\Exception $e) {
                // node is new
            }
            $changes[] = [
                'identifier' => $node->getIdentifier(),
                'contextPath' => $node->getContextPath(),
                'path' => $node->getPath(),
                'nodeType' => $node->getNodeType()->getName(),
                'changeType' => $shadowNode === null ? 'added' : ($node->isRemoved() ? 'removed' : 'modified'),
                'site' => $this->siteService->siteNodeNameForPath($node->getPath()),
                'dimensions' => $this->nodeLocator->nodeDimensionInfo($node)['dimensions'],
            ];
        }
        return [
            'workspace' => $workspaceName,
            'site' => $selectedSite?->getNodeName(),
            'dimensions' => $dimensions === [] ? null : $dimensions,
            'count' => count($changes),
            'pendingChanges' => $changes,
        ];
    }

    /**
     * Unpublished nodes of a workspace, optionally limited to one site (attributed via the
     * /sites/<node name> prefix of the node path) and to the nodes stored in the given dimensions.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for all
     * @return NodeInterface[]
     */
    public function unpublishedNodesOfSite(Workspace $workspace, ?Site $site, array $dimensions = []): array
    {
        $unpublished = $this->publishingService->getUnpublishedNodes($workspace);
        if ($dimensions !== []) {
            $selection = $this->nodeLocator->dimensionSelection();
            $unpublished = array_values(array_filter(
                $unpublished,
                fn (NodeInterface $node): bool => $selection->isStoredIn($this->nodeLocator->nodeDimensionInfo($node)['dimensions'], $dimensions)
            ));
        }
        if ($site === null) {
            return $unpublished;
        }
        $siteNodeName = (string)$site->getNodeName();
        return array_values(array_filter(
            $unpublished,
            fn (NodeInterface $node): bool => $this->siteService->siteNodeNameForPath($node->getPath()) === $siteNodeName
        ));
    }

    /**
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    private function requireNode(string $workspaceName, string $nodePath, array $dimensions): NodeInterface
    {
        if ($nodePath === '') {
            throw new BridgeException(400, 'nodePath is required', [], 'Bad Request');
        }
        // Accepts a node path, a context path or a node identifier; the context comes from workspace and dimensions.
        $node = $this->nodeLocator->findNode($this->nodeLocator->createContext($workspaceName, $dimensions), $nodePath);
        if ($node === null) {
            throw new BridgeException(404, 'Node not found: ' . $nodePath, [], 'Not Found');
        }
        return $node;
    }

    /**
     * Selects the site for this call (null or blank selects the default site) and returns it.
     *
     * @throws BridgeException 404 unknown site
     */
    private function selectSite(?string $site): ?Site
    {
        try {
            return $this->siteService->selectSite($site);
        } catch (\RuntimeException $e) {
            throw new BridgeException(404, $e->getMessage(), [], 'Not Found');
        }
    }

    /**
     * The explicitly selected site, or null when none is given (default site).
     */
    private function selectSiteOrNull(?string $site): ?Site
    {
        $this->selectSite($site);
        return $this->siteService->hasSelectedSite() ? $this->siteService->getCurrentSite() : null;
    }

    /**
     * @throws BridgeException 500 when there is no site
     */
    private function siteNodePath(?Site $site): string
    {
        if ($site === null) {
            throw new BridgeException(500, 'No default site found', [], 'No site found');
        }
        return '/sites/' . $site->getNodeName();
    }
}
