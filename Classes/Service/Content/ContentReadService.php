<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\Site;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * Read operations on sites, pages, content and pending changes. Used by the REST bridge ("Developer access") and by
 * the MCP tools ("Editor access"). Every input is an explicit argument: the workspace name, the site node name (null
 * = default site) and the requested dimensions (dimension name => value, [] = the default dimensions of the site;
 * dimensions that are left out are completed with the defaults of the site). Every method selects site and
 * dimensions of ContentRepositoryService itself, so that nothing depends on an earlier call.
 *
 * The results are those of the REST bridge. Failures are thrown as BridgeException, carrying the HTTP status code and
 * message of the REST bridge.
 *
 * Reads go through the content repository with the security context of the current request, so the read privileges
 * of Neos apply. On the contract methods (Editor access) a workspace the user may not read is Flow's
 * AccessDeniedException (EditorAccessGuard); the REST bridge ("…InSite") lets the content repository's AccessDenied
 * through as before.
 *
 * @Flow\Scope("singleton")
 */
class ContentReadService
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $crService;

    /**
     * @Flow\Inject
     * @var NodeLocator
     */
    protected $nodeLocator;

    /**
     * @Flow\Inject
     * @var EditorAccessGuard
     */
    protected $guard;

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
        $sites = $this->crService->listSites();
        return ['count' => count($sites), 'sites' => $sites];
    }

    /**
     * Site context of a site (null = default site), read from the live workspace.
     *
     * The wording is that of Developer access (the shared "mcp" workspace, the REST bridge's tools) unless a caller
     * passes its own: $workspaceName replaces "mcpWorkspace", $workflowInstructions the instructions (the multi-site
     * hint is appended to either). Editor access passes the user's AI workspace and its own instructions.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions of the site
     * @throws BridgeException 404 unknown site, 400 invalid dimensions, 500 no site at all
     */
    public function getSiteContext(?string $site, array $dimensions = [], ?string $workspaceName = null, ?string $workflowInstructions = null): array
    {
        return $this->guard->run(function () use ($site, $dimensions, $workspaceName, $workflowInstructions): array {
            $this->nodeLocator->requireEditorAccessSite($site);
            return $this->getSiteContextInSite($site, $dimensions, $workspaceName, $workflowInstructions);
        });
    }

    /**
     * getSiteContext() as the REST bridge reads it: any site (no Editor-access content repository check).
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException 404 unknown site, 400 invalid dimensions, 500 no site at all
     */
    public function getSiteContextInSite(?string $site, array $dimensions = [], ?string $workspaceName = null, ?string $workflowInstructions = null): array
    {
        $currentSite = $this->select($site, $dimensions);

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
                $currentSite->getNodeName()->value
            )
            : '';

        return [
            'apiVersion' => 2,
            'dimensions' => $this->crService->describeDimensions(),
            'siteName' => $currentSite->getName(),
            'siteNodeName' => $currentSite->getNodeName()->value,
            'siteNodeAggregateId' => $siteNode->aggregateId->value,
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
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions of the site
     * @return array{pages: array<int, array<string, mixed>>, hint?: string}
     * @throws BridgeException 400 unknown workspace or invalid dimensions, 404 unknown site, 500 no site at all
     */
    public function listPages(string $workspaceName, ?string $site, array $dimensions): array
    {
        return $this->guard->run(function () use ($workspaceName, $site, $dimensions): array {
            $this->nodeLocator->requireEditorAccessSite($site);
            return $this->listPagesInSite($site, $workspaceName, $dimensions);
        });
    }

    /**
     * listPages() as the REST bridge reads it: any site (no Editor-access content repository check).
     *
     * @param array<string, string> $dimensions
     * @return array{pages: array<int, array<string, mixed>>, hint?: string}
     * @throws BridgeException
     */
    public function listPagesInSite(?string $site, string $workspaceName, array $dimensions): array
    {
        $this->select($site, $dimensions);
        $this->requireWorkspace($workspaceName);
        $siteNode = $this->crService->findSiteNode($workspaceName);
        if ($siteNode === null) {
            return [
                'pages' => [],
                'hint' => 'The site has no content in these dimensions yet. Create variants top-down, starting with the site node (neos_create_node_variant).',
            ];
        }
        return ['pages' => $this->crService->collectDocumentNodes($siteNode, $workspaceName)];
    }

    /**
     * A page, its content collections and the content nodes on it.
     *
     * $nodePath is a node reference (see NodeLocator::locate()): a node aggregate id or a node path / Neos 8 context
     * path, whose "@…" part is ignored. The site is the one the node belongs to; its default dimensions complete
     * $dimensions.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions of the site
     * @throws BridgeException 400 unknown workspace, invalid dimensions or no node reference, 404 node not found
     */
    public function getPageContent(string $workspaceName, string $nodePath, array $dimensions): array
    {
        return $this->guard->run(function () use ($workspaceName, $nodePath, $dimensions): array {
            $located = $this->nodeLocator->locate($workspaceName, $nodePath, $dimensions);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            return $this->pageContent($located['site'], $workspaceName, $located['nodeAggregateId'], $dimensions, trim($nodePath));
        });
    }

    /**
     * getPageContent() with the node aggregate id of a node in a given site (null = default site), as the REST
     * bridge reads it: the node is looked up in the dimensions of that site.
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function getPageContentInSite(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions): array
    {
        return $this->pageContent($site, $workspaceName, $nodeAggregateId, $dimensions, null);
    }

    /**
     * Properties and references of one (document) node. $nodePath as in getPageContent().
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions of the site
     * @throws BridgeException 400 unknown workspace, invalid dimensions or no node reference, 404 node not found
     */
    public function getDocumentProperties(string $workspaceName, string $nodePath, array $dimensions): array
    {
        return $this->guard->run(function () use ($workspaceName, $nodePath, $dimensions): array {
            $located = $this->nodeLocator->locate($workspaceName, $nodePath, $dimensions);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            return $this->documentProperties($located['site'], $workspaceName, $located['nodeAggregateId'], $dimensions, trim($nodePath));
        });
    }

    /**
     * getDocumentProperties() with the node aggregate id of a node in a given site (null = default site), as the
     * REST bridge reads it.
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function getDocumentPropertiesInSite(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions): array
    {
        return $this->documentProperties($site, $workspaceName, $nodeAggregateId, $dimensions, null);
    }

    /**
     * Node types of the content repository of the default site.
     *
     * @param string $filter "content" (default), "document", "all" (content and document) or anything else for all node types
     * @return array{nodeTypes: array<int, array<string, mixed>>}
     */
    public function listNodeTypes(string $filter = 'content'): array
    {
        return $this->listNodeTypesInSite($filter, null);
    }

    /**
     * listNodeTypes() for the content repository of a given site (null = default site).
     *
     * @return array{nodeTypes: array<int, array<string, mixed>>}
     * @throws BridgeException 404 unknown site
     */
    public function listNodeTypesInSite(string $filter, ?string $site): array
    {
        $this->select($site, []);
        return ['nodeTypes' => $this->crService->getNodeTypes($filter)];
    }

    /**
     * Unpublished changes of a workspace. Without $site the changes of all sites are listed (the REST bridge passes
     * the site only when the request selected one).
     *
     * @param array<string, string> $dimensions only the changes made in these dimensions (completed with the defaults
     *     of the site) and aggregate wide changes, [] for all
     * @throws BridgeException 404 unknown site, 400 invalid dimensions
     */
    public function listPendingChanges(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        return $this->guard->run(function () use ($workspaceName, $site, $dimensions): array {
            $this->nodeLocator->requireEditorAccessSite($site);
            return $this->listPendingChangesInSite($site, $workspaceName, $dimensions);
        });
    }

    /**
     * listPendingChanges() as the REST bridge reads it: any site (no Editor-access content repository check).
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function listPendingChangesInSite(?string $site, string $workspaceName, array $dimensions = []): array
    {
        $this->select($site, $dimensions);
        if (!$this->crService->workspaceExists($workspaceName)) {
            return ['pendingChanges' => [], 'workspace' => $workspaceName, 'count' => 0];
        }

        $selectedSite = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $changes = $this->crService->getPendingChanges($workspaceName, $selectedSite);
        return [
            'workspace' => $workspaceName,
            'site' => $selectedSite?->getNodeName()->value,
            'dimensions' => $this->crService->hasRequestedDimensions() ? $this->crService->getDefaultDimensionSpacePoint()->coordinates : null,
            'count' => count($changes),
            'pendingChanges' => $changes,
        ];
    }

    /**
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    private function pageContent(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions, ?string $reference): array
    {
        $pageNode = $this->requireNode($site, $workspaceName, $nodeAggregateId, $dimensions, $reference);
        $subgraph = $this->crService->getSubgraph($workspaceName);

        // All ContentCollections, also nested ones (e.g. Columns → Column), and a flat list of all content nodes
        $contentCollections = $this->crService->collectContentCollections($pageNode, $workspaceName);
        $contentNodes = [];
        foreach ($this->crService->collectContentNodes($pageNode, $workspaceName) as $node) {
            $contentNodes[] = $node;
        }

        return [
            'page' => array_merge($this->crService->serializeNode($pageNode, $subgraph), [
                'title' => $pageNode->getProperty('title') ?? $pageNode->name?->value ?? '',
                'properties' => $this->crService->serializeNodeProperties($pageNode),
                'references' => $this->crService->serializeNodeReferences($pageNode, $workspaceName),
            ]),
            'contentCollections' => $contentCollections,
            'contentNodes' => $contentNodes,
        ];
    }

    /**
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    private function documentProperties(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions, ?string $reference): array
    {
        $node = $this->requireNode($site, $workspaceName, $nodeAggregateId, $dimensions, $reference);
        $subgraph = $this->crService->getSubgraph($workspaceName);
        return array_merge($this->crService->serializeNode($node, $subgraph), [
            'title' => $node->getProperty('title') ?? $node->name?->value ?? '',
            'hidden' => $this->crService->isNodeHidden($node),
            'properties' => $this->crService->serializeNodeProperties($node),
            'references' => $this->crService->serializeNodeReferences($node, $workspaceName),
        ]);
    }

    /**
     * Selects site and dimensions, checks the workspace and finds the node. $reference is the node reference the
     * caller passed (Editor access): a node aggregate id that is not valid is then a node that is not found, and the
     * 404 names the reference. Without it (REST bridge) the id is used as given.
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    private function requireNode(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions, ?string $reference): Node
    {
        $this->select($site, $dimensions);
        $this->requireWorkspace($workspaceName);
        if ($nodeAggregateId === '') {
            throw new BridgeException(400, 'nodeAggregateId is required', [], 'Bad Request');
        }
        $notFound = new BridgeException(404, 'Node not found: ' . ($reference ?? $nodeAggregateId), [], 'Not Found');
        if ($reference !== null) {
            try {
                NodeAggregateId::fromString($nodeAggregateId);
            } catch (\InvalidArgumentException $e) {
                throw $notFound;
            }
        }
        $node = $this->crService->findNodeById($nodeAggregateId, $workspaceName);
        if ($node === null) {
            throw $notFound;
        }
        return $node;
    }

    /**
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    private function select(?string $site, array $dimensions): Site
    {
        return $this->nodeLocator->select($site, $dimensions);
    }

    /**
     * @throws BridgeException 400
     */
    private function requireWorkspace(string $workspaceName): void
    {
        if ($workspaceName !== 'live' && !$this->crService->workspaceExists($workspaceName)) {
            throw new BridgeException(400, "Workspace '{$workspaceName}' does not exist. Call setupWorkspace first.", [], 'Workspace not found');
        }
    }
}
