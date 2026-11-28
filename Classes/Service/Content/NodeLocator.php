<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\NodePath;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Service\DimensionSelection;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;

/**
 * Resolves node references and the "dimensions" argument for the content services.
 *
 * A node reference is what the MCP tools pass as "node_id": a Neos 9 node aggregate id, a node path as the results
 * show it ("/<site node name>/<node name>/…"), or a Neos 8 node path or context path ("/sites/<site node name>/…",
 * optionally followed by "@<workspace>;<dimensions>"). The context part after "@" is ignored: workspace and
 * dimensions are arguments of their own.
 *
 * All reads go through the content repository with the security context of the current request (getContentGraph()
 * and getContentSubgraph() check the read privileges of the workspace and apply the visibility constraints).
 *
 * @Flow\Scope("singleton")
 */
class NodeLocator
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $crService;

    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * The dimensions and values of the content repository of the default site, to parse a "dimensions" argument
     * with. parse() checks the dimensions and values but does not complete the dimensions that are left out: the
     * defaults depend on the site, so the content services complete them with the defaults of the site they work on.
     *
     * @throws BridgeException 500 when there is no site
     */
    public function dimensionSelection(): DimensionSelection
    {
        try {
            $site = $this->crService->getDefaultSite();
        } catch (\RuntimeException $e) {
            throw new BridgeException(500, $e->getMessage(), [], 'No site found');
        }
        return $this->crService->dimensionSelectionForSite($site);
    }

    /**
     * Editor access only: the site (node name, null or blank: the default site) must be in the content repository of
     * the default site, the one AiWorkspaceService::ensureNameFor() verified the AI workspace in. A workspace of the
     * same name in another content repository is never verified (it could be one somebody set up by hand), so the
     * contract methods of the content services call this after locating or selecting the site and before they read,
     * write or publish anything. The REST bridge (*InSite methods) does not. An unknown site is left to select() (404).
     *
     * @throws BridgeException 400 for a site in another content repository
     */
    public function requireEditorAccessSite(?string $siteNodeName): void
    {
        if ($siteNodeName === null || trim($siteNodeName) === '') {
            return;
        }
        $site = $this->siteRepository->findOneByNodeName(trim($siteNodeName));
        if (!$site instanceof Site) {
            return;
        }
        try {
            $default = $this->crService->getDefaultSiteContentRepositoryId();
        } catch (\RuntimeException $e) {
            throw new BridgeException(500, $e->getMessage(), [], 'No site found');
        }
        $contentRepositoryId = $site->getConfiguration()->contentRepositoryId;
        if (!$contentRepositoryId->equals($default)) {
            throw new BridgeException(400, sprintf(
                "Editor access works only on the sites of content repository '%s'; site '%s' is in '%s'.",
                $default->value,
                $site->getNodeName()->value,
                $contentRepositoryId->value
            ), [], 'Bad Request');
        }
    }

    /**
     * Selects the site (null or blank: the default site) and the dimensions (completed with the defaults of that
     * site, [] for its defaults) of ContentRepositoryService for one call of a content service. Every service method
     * calls this first, so that nothing depends on the site or dimensions an earlier call selected.
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException 404 unknown site, 500 no site at all, 400 invalid dimensions
     */
    public function select(?string $site, array $dimensions): Site
    {
        try {
            $currentSite = $this->crService->selectSite($site);
        } catch (\RuntimeException $e) {
            if ($site === null || trim($site) === '') {
                throw new BridgeException(500, $e->getMessage(), [], 'No site found');
            }
            throw new BridgeException(404, $e->getMessage(), [], 'Not Found');
        }
        try {
            $this->crService->selectDimensions($dimensions === [] ? null : $dimensions);
        } catch (InvalidDimensionsException $e) {
            throw new BridgeException(400, $e->getMessage(), [], 'Bad Request');
        }
        return $currentSite;
    }

    /**
     * The node aggregate id a node reference stands for, and the node name of the site the node belongs to (null
     * when that cannot be told: the default site is used then). Does not check that the node exists in the given
     * dimensions: the caller reads it and answers 404 when it is not there.
     *
     * - "<aggregate id>" (optionally with "@…"): the site is the one whose site node is the closest site ancestor of
     *   the node aggregate in the workspace.
     * - "/sites/<site>/<names…>" or "/<site>/<names…>" (optionally with "@…"): the node at that path below the site
     *   node, in the workspace and the given dimensions (completed with the defaults of that site). When the path
     *   does not resolve, its last segment is taken as the node aggregate id (and the site of the path, if it exists).
     *
     * Leaves the site and dimensions of ContentRepositoryService selected as they were used; every service method
     * selects them again itself.
     *
     * @param array<string, string> $dimensions requested dimensions, [] for the defaults of the site
     * @return array{site: string|null, nodeAggregateId: string}
     */
    public function locate(string $workspaceName, string $reference, array $dimensions = []): array
    {
        $reference = trim($reference);
        $atPosition = strpos($reference, '@');
        if ($atPosition !== false) {
            $reference = substr($reference, 0, $atPosition);
        }
        if (!str_contains($reference, '/')) {
            return ['site' => $this->siteNodeNameOfAggregate($workspaceName, $reference), 'nodeAggregateId' => $reference];
        }

        $segments = array_values(array_filter(explode('/', $reference), static fn (string $segment): bool => $segment !== ''));
        if ($segments === []) {
            return ['site' => null, 'nodeAggregateId' => ''];
        }
        $lastSegment = $segments[count($segments) - 1];
        if ($segments[0] === 'sites' && count($segments) > 1) {
            array_shift($segments);
        }
        $site = $this->siteRepository->findOneByNodeName($segments[0]);
        if (!$site instanceof Site) {
            return ['site' => $this->siteNodeNameOfAggregate($workspaceName, $lastSegment), 'nodeAggregateId' => $lastSegment];
        }
        $siteNodeName = $site->getNodeName()->value;
        $names = array_slice($segments, 1);
        if (!$this->isInDefaultContentRepository($site)) {
            // Editor access refuses such a site (requireEditorAccessSite()); nothing is read in its workspace
            return ['site' => $siteNodeName, 'nodeAggregateId' => $lastSegment];
        }
        try {
            $this->crService->selectSite($siteNodeName);
            $this->crService->selectDimensions($dimensions === [] ? null : $dimensions);
            $siteNode = $this->crService->findSiteNode($workspaceName);
            if ($siteNode === null) {
                return ['site' => $siteNodeName, 'nodeAggregateId' => $lastSegment];
            }
            $node = $names === []
                ? $siteNode
                : $this->crService->getSubgraph($workspaceName)->findNodeByPath(NodePath::fromPathSegments($names), $siteNode->aggregateId);
        } catch (\Exception $e) {
            // unknown workspace, dimensions or a segment that is no node name: the read that follows reports it
            $node = null;
        }
        return ['site' => $siteNodeName, 'nodeAggregateId' => $node?->aggregateId->value ?? $lastSegment];
    }

    private function isInDefaultContentRepository(Site $site): bool
    {
        try {
            return $site->getConfiguration()->contentRepositoryId->equals($this->crService->getDefaultSiteContentRepositoryId());
        } catch (\RuntimeException $e) {
            return true;
        }
    }

    /**
     * Node name of the site whose site node is the closest site ancestor (or the node itself) of a node aggregate
     * in a workspace, looked up in every content repository that has a site, that of the default site first. Null when
     * the aggregate is not found (or not readable) there.
     */
    private function siteNodeNameOfAggregate(string $workspaceName, string $nodeAggregateId): ?string
    {
        try {
            $aggregateId = NodeAggregateId::fromString($nodeAggregateId);
            $workspace = WorkspaceName::fromString($workspaceName);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        $contentRepositoryIds = [];
        try {
            $default = $this->crService->getDefaultSiteContentRepositoryId();
            $contentRepositoryIds[$default->value] = $default;
        } catch (\RuntimeException $e) {
            // no default site
        }
        foreach ($this->siteRepository->findAll() as $site) {
            try {
                $contentRepositoryIds[$site->getConfiguration()->contentRepositoryId->value] = $site->getConfiguration()->contentRepositoryId;
            } catch (\RuntimeException $e) {
                // missing Neos.Neos.sites configuration
            }
        }
        foreach ($contentRepositoryIds as $contentRepositoryId) {
            try {
                $contentRepository = $this->contentRepositoryRegistry->get($contentRepositoryId);
                if ($contentRepository->findWorkspaceByName($workspace) === null) {
                    continue;
                }
                $aggregate = $contentRepository->getContentGraph($workspace)->findNodeAggregateById($aggregateId);
                if ($aggregate === null) {
                    continue;
                }
                foreach ($aggregate->coveredDimensionSpacePoints as $dimensionSpacePoint) {
                    $siteNode = $contentRepository->getContentSubgraph($workspace, $dimensionSpacePoint)
                        ->findClosestNode($aggregateId, FindClosestNodeFilter::create(nodeTypes: 'Neos.Neos:Site'));
                    if ($siteNode?->name !== null) {
                        // only a site node with a site of its own; otherwise the default site is used
                        return $this->siteRepository->findOneByNodeName($siteNode->name->value) !== null ? $siteNode->name->value : null;
                    }
                }
            } catch (\Exception $e) {
                // no read access to the workspace: the read that follows reports it
                continue;
            }
        }
        return null;
    }
}
