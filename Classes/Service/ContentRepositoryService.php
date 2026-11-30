<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferenceToWrite;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateIds;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Command\RemoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeVariation\Command\CreateNodeVariant;
use Neos\ContentRepository\Core\Feature\RootNodeCreation\Command\UpdateRootNodeAggregateDimensions;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateDoesCurrentlyNotCoverDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\UntagSubtree;
use Neos\ContentRepository\Core\Feature\WorkspaceCommandSkipped;
use Neos\ContentRepository\Core\Feature\WorkspacePublication\Command\PublishIndividualNodesFromWorkspace;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindAncestorNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\Nodes;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Link\Link;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Psr\Http\Message\UriInterface;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\Model\Domain;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceRole;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignment;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\SiteNodeUtility;
use Neos\Neos\Domain\Service\WorkspacePublishingService;
use Neos\Flow\Mvc\Routing\Dto\UriConstraints;
use Neos\Neos\FrontendRouting\DimensionResolution\DelegatingResolver;
use Neos\Neos\FrontendRouting\Projection\DocumentNodeInfo;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Shared service encapsulating all Neos 9 ContentRepository interactions.
 * Used by both McpBridgeController (HTTP) and McpCommandController (CLI).
 *
 * @Flow\Scope("singleton")
 */
class ContentRepositoryService
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryRegistry
     */
    protected $contentRepositoryRegistry;

    /**
     * @Flow\Inject
     * @var SiteNodeUtility
     */
    protected $siteNodeUtility;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * @Flow\Inject
     * @var WorkspaceService
     */
    protected $workspaceService;

    /**
     * @Flow\Inject
     * @var WorkspacePublishingService
     */
    protected $workspacePublishingService;

    /**
     * @Flow\Inject
     * @var DelegatingResolver
     */
    protected $dimensionResolver;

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
     * Memoized default site, since it's immutable for the duration of a
     * request and several methods on this singleton resolve it independently.
     */
    private ?Site $defaultSite = null;

    /**
     * Site selected for the current request via selectSite(); null means the default site.
     */
    private ?Site $selectedSite = null;

    /**
     * Dimension space point requested for the current request via selectDimensions();
     * null means the site's default dimension space point.
     */
    private ?DimensionSpacePoint $requestedDimensionSpacePoint = null;

    // -------------------------------------------------------------------------
    // Core accessors
    // -------------------------------------------------------------------------

    public function getDefaultSite(): Site
    {
        if ($this->defaultSite === null) {
            $site = $this->siteRepository->findDefault();
            if ($site === null) {
                throw new \RuntimeException('No default site found', 1712000001);
            }
            $this->defaultSite = $site;
        }
        return $this->defaultSite;
    }

    /**
     * Select the site that site-scoped operations (site node, page tree, content
     * repository, default dimension space point, pending changes, publishing) work on.
     * Null or an empty string selects the default site again.
     */
    public function selectSite(?string $siteNodeName): Site
    {
        if ($siteNodeName === null || trim($siteNodeName) === '') {
            $this->selectedSite = null;
            return $this->getDefaultSite();
        }
        $site = $this->siteRepository->findOneByNodeName(trim($siteNodeName));
        if ($site === null) {
            throw new \RuntimeException('Site not found: ' . $siteNodeName, 1791540201);
        }
        $this->selectedSite = $site;
        return $site;
    }

    /**
     * The site selected via selectSite(), or the default site.
     */
    public function getCurrentSite(): Site
    {
        return $this->selectedSite ?? $this->getDefaultSite();
    }

    /**
     * Whether a site was selected explicitly for this request (as opposed to falling back to the default site).
     */
    public function hasSelectedSite(): bool
    {
        return $this->selectedSite !== null;
    }

    /**
     * All sites of the instance, online and offline, ordered like the Neos site management.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSites(): array
    {
        $defaultNodeName = null;
        try {
            $defaultNodeName = $this->getDefaultSite()->getNodeName()->value;
        } catch (\RuntimeException $e) {
            // no online site: nothing is marked as default
        }

        $result = [];
        foreach ($this->siteRepository->findAll() as $site) {
            $result[] = $this->serializeSite($site, $defaultNodeName);
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeSite(Site $site, ?string $defaultNodeName = null): array
    {
        $domains = [];
        foreach ($site->getDomains() as $domain) {
            $domains[] = [
                'domain' => (string)$domain,
                'active' => (bool)$domain->getActive(),
            ];
        }
        $primaryDomain = $site->getPrimaryDomain();

        $contentRepositoryId = null;
        $defaultDimensionSpacePoint = null;
        try {
            $configuration = $site->getConfiguration();
            $contentRepositoryId = $configuration->contentRepositoryId->value;
            $defaultDimensionSpacePoint = $configuration->defaultDimensionSpacePoint->coordinates;
        } catch (\RuntimeException $e) {
            // missing Neos.Neos.sites configuration: leave the values empty
        }

        return [
            'name' => $site->getName(),
            'nodeName' => $site->getNodeName()->value,
            'online' => (bool)$site->isOnline(),
            'default' => $defaultNodeName !== null && $site->getNodeName()->value === $defaultNodeName,
            'primaryDomain' => $primaryDomain !== null ? (string)$primaryDomain : null,
            'domains' => $domains,
            'contentRepositoryId' => $contentRepositoryId,
            'defaultDimensionSpacePoint' => $defaultDimensionSpacePoint,
        ];
    }

    /**
     * The closest Neos.Neos:Site node of a node (the node itself if it is a site node).
     */
    public function findSiteNodeForNode(Node $node, string $workspace = 'live'): ?Node
    {
        return $this->getSubgraph($workspace)->findClosestNode(
            $node->aggregateId,
            FindClosestNodeFilter::create(nodeTypes: 'Neos.Neos:Site')
        );
    }

    /**
     * The site a node belongs to, resolved via its site node.
     */
    public function findSiteForNode(Node $node, string $workspace = 'live'): ?Site
    {
        $siteNode = $this->findSiteNodeForNode($node, $workspace);
        if ($siteNode === null || $siteNode->name === null) {
            return null;
        }
        return $this->siteRepository->findOneByNodeName($siteNode->name->value);
    }

    /**
     * Base URI (scheme, host, port) for frontend links of a site: its primary domain,
     * falling back to $requestUri when the site has no active domain. Scheme and port
     * that the domain does not define are taken from $requestUri, so a domain
     * "blog.localhost" requested via "http://localhost:8080" becomes "http://blog.localhost:8080".
     * A domain with its own scheme but no port uses the default port of that scheme.
     */
    public function buildSiteBaseUri(?Domain $domain, UriInterface $requestUri): UriInterface
    {
        $base = $requestUri->withPath('')->withQuery('')->withFragment('')->withUserInfo('');
        if ($domain === null || (string)$domain->getHostname() === '') {
            return $base;
        }

        $base = $base->withHost($domain->getHostname());
        $scheme = $domain->getScheme();
        if ($scheme && $scheme !== $base->getScheme()) {
            $base = $base->withScheme($scheme)->withPort(null);
        }
        if ($domain->getPort() !== null) {
            $base = $base->withPort($domain->getPort());
        }
        return $base;
    }

    public function getContentRepositoryId(): ContentRepositoryId
    {
        return $this->getCurrentSite()->getConfiguration()->contentRepositoryId;
    }

    public function getContentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get($this->getContentRepositoryId());
    }

    /**
     * The content repository of the default site, whatever site is selected.
     */
    public function getDefaultSiteContentRepositoryId(): ContentRepositoryId
    {
        return $this->getDefaultSite()->getConfiguration()->contentRepositoryId;
    }

    /**
     * The site's configured default dimension space point (e.g. {language: de}).
     * Sites without content dimensions resolve this to the dimensionless point,
     * so this is safe to use in place of DimensionSpacePoint::createWithoutDimensions()
     * everywhere a node's actual dimension variant is needed.
     */
    public function getDefaultDimensionSpacePoint(): DimensionSpacePoint
    {
        return $this->requestedDimensionSpacePoint
            ?? $this->getCurrentSite()->getConfiguration()->defaultDimensionSpacePoint;
    }

    /**
     * Select the content dimensions all following operations work in, given as dimension
     * name => value (e.g. ["language" => "nl"]). Dimensions that are left out keep the site's
     * default value. Null selects the site's default dimension space point again.
     *
     * @param array<string, string>|null $dimensions
     * @throws \InvalidArgumentException when a dimension or value does not exist
     */
    public function selectDimensions(?array $dimensions): void
    {
        $this->requestedDimensionSpacePoint = $dimensions === null || $dimensions === []
            ? null
            : $this->resolveDimensionSpacePoint($dimensions);
    }

    /**
     * Whether dimensions were requested explicitly for this request.
     */
    public function hasRequestedDimensions(): bool
    {
        return $this->requestedDimensionSpacePoint !== null;
    }

    private function dimensionSelection(): DimensionSelection
    {
        return $this->dimensionSelectionForSite($this->getCurrentSite());
    }

    /**
     * The dimensions and values of the content repository of a site, to parse and validate a "dimensions" argument
     * with. Independent of the site and dimensions selected for the request.
     */
    public function dimensionSelectionForSite(Site $site): DimensionSelection
    {
        $available = [];
        foreach ($this->contentRepositoryRegistry->get($site->getConfiguration()->contentRepositoryId)->getContentDimensionSource()->getContentDimensionsOrderedByPriority() as $dimension) {
            $values = [];
            foreach ($dimension->values as $value) {
                $values[$value->value] = [
                    'label' => $value->getConfigurationValue('label'),
                    'generalization' => $dimension->getGeneralization($value)?->value,
                ];
            }
            $available[$dimension->id->value] = ['values' => $values];
        }
        return new DimensionSelection($available);
    }

    /**
     * @param array<string, string> $dimensions
     * @throws \InvalidArgumentException
     */
    public function resolveDimensionSpacePoint(array $dimensions): DimensionSpacePoint
    {
        $defaults = $this->getCurrentSite()->getConfiguration()->defaultDimensionSpacePoint->coordinates;
        $coordinates = $this->dimensionSelection()->complete($dimensions, $defaults);
        $point = DimensionSpacePoint::fromArray($coordinates);
        if (!$this->getContentRepository()->getVariationGraph()->getDimensionSpacePoints()->contains($point)) {
            throw new InvalidDimensionsException('The dimension combination ' . json_encode($coordinates) . ' is not allowed.', 1791540405);
        }
        return $point;
    }

    /**
     * Available content dimensions: name, default value and the values with the fallback
     * chain (the generalizations they are shown through) of each value.
     *
     * @return array<int, array<string, mixed>>
     */
    public function describeDimensions(): array
    {
        return $this->dimensionSelection()->describe(
            $this->getCurrentSite()->getConfiguration()->defaultDimensionSpacePoint->coordinates
        );
    }

    /**
     * When dimensions were requested explicitly, a node must be stored in exactly those
     * dimensions to be modified. A node that is only visible through a dimension fallback
     * would otherwise be changed in its own (other) dimension.
     *
     * @throws DimensionConflictException
     */
    public function requireNodeInRequestedDimensions(Node $node, string $role = 'Node'): void
    {
        if ($this->requestedDimensionSpacePoint === null) {
            return;
        }
        if ($node->originDimensionSpacePoint->toDimensionSpacePoint()->equals($this->requestedDimensionSpacePoint)) {
            return;
        }
        throw new DimensionConflictException(sprintf(
            '%s %s only exists in %s and is visible in %s through a dimension fallback. '
            . 'Create a variant first with createNodeVariant.',
            $role,
            $node->aggregateId->value,
            json_encode($node->originDimensionSpacePoint->coordinates),
            json_encode($this->requestedDimensionSpacePoint->coordinates)
        ));
    }

    public function getSubgraph(string $workspace = 'live'): ContentSubgraphInterface
    {
        return $this->getContentRepository()->getContentSubgraph(
            WorkspaceName::fromString($workspace),
            $this->getDefaultDimensionSpacePoint()
        );
    }

    public function getSiteNode(string $workspace = 'live'): Node
    {
        return $this->siteNodeUtility->findSiteNodeBySite(
            $this->getCurrentSite(),
            WorkspaceName::fromString($workspace),
            $this->getDefaultDimensionSpacePoint()
        );
    }

    /**
     * The site node in the site's default dimensions, whatever dimensions the request selected.
     */
    public function getSiteNodeInDefaultDimensions(string $workspace = 'live'): Node
    {
        $requested = $this->requestedDimensionSpacePoint;
        $this->requestedDimensionSpacePoint = null;
        try {
            return $this->getSiteNode($workspace);
        } finally {
            $this->requestedDimensionSpacePoint = $requested;
        }
    }

    /**
     * The site node in the active dimensions, or null if the site has no content there yet
     * (for example a dimension combination nothing was translated to).
     */
    public function findSiteNode(string $workspace = 'live'): ?Node
    {
        try {
            return $this->getSiteNode($workspace);
        } catch (\Exception $e) {
            return null;
        }
    }

    // -------------------------------------------------------------------------
    // Read operations
    // -------------------------------------------------------------------------

    public function findNodeById(string $nodeAggregateId, string $workspace = 'live'): ?Node
    {
        return $this->getSubgraph($workspace)->findNodeById(
            NodeAggregateId::fromString($nodeAggregateId)
        );
    }

    public function findChildNodes(NodeAggregateId $parentId, string $workspace = 'live', ?string $nodeTypeFilter = null): Nodes
    {
        $filter = $nodeTypeFilter !== null
            ? FindChildNodesFilter::create(nodeTypes: $nodeTypeFilter)
            : FindChildNodesFilter::create();

        return $this->getSubgraph($workspace)->findChildNodes($parentId, $filter);
    }

    public function findParentNode(NodeAggregateId $childId, string $workspace = 'live'): ?Node
    {
        return $this->getSubgraph($workspace)->findParentNode($childId);
    }

    public function findClosestDocument(NodeAggregateId $nodeId, string $workspace = 'live'): ?Node
    {
        return $this->getSubgraph($workspace)->findClosestNode(
            $nodeId,
            FindClosestNodeFilter::create(nodeTypes: 'Neos.Neos:Document')
        );
    }

    public function findAncestorNodes(NodeAggregateId $nodeId, string $workspace = 'live', ?string $nodeTypeFilter = null): Nodes
    {
        $filter = $nodeTypeFilter !== null
            ? FindAncestorNodesFilter::create(nodeTypes: $nodeTypeFilter)
            : FindAncestorNodesFilter::create();

        return $this->getSubgraph($workspace)->findAncestorNodes($nodeId, $filter);
    }

    // -------------------------------------------------------------------------
    // Workspace operations
    // -------------------------------------------------------------------------

    public function workspaceExists(string $workspaceName): bool
    {
        return $this->getContentRepository()->findWorkspaceByName(
            WorkspaceName::fromString($workspaceName)
        ) !== null;
    }

    /**
     * Whether the workspace exists and has no base workspace (live): there is nothing to publish it to.
     */
    public function isRootWorkspace(string $workspaceName): bool
    {
        $workspace = $this->getContentRepository()->findWorkspaceByName(WorkspaceName::fromString($workspaceName));
        return $workspace !== null && $workspace->baseWorkspaceName === null;
    }

    public function ensureWorkspace(string $workspaceName, string $title, string $description): void
    {
        $wsName = WorkspaceName::fromString($workspaceName);
        $crId = $this->getContentRepositoryId();

        if ($this->getContentRepository()->findWorkspaceByName($wsName) !== null) {
            // Workspace exists — ensure role assignments are in place
            try {
                $this->workspaceService->assignWorkspaceRole(
                    $crId, $wsName,
                    WorkspaceRoleAssignment::createForGroup('Neos.Neos:Administrator', WorkspaceRole::MANAGER)
                );
            } catch (\Exception $e) {
                // Role may already exist
            }
            try {
                $this->workspaceService->assignWorkspaceRole(
                    $crId, $wsName,
                    WorkspaceRoleAssignment::createForGroup('Neos.Neos:Editor', WorkspaceRole::COLLABORATOR)
                );
            } catch (\Exception $e) {
                // Role may already exist
            }
            return;
        }

        $this->workspaceService->createSharedWorkspace(
            $crId,
            $wsName,
            new WorkspaceTitle($title),
            new WorkspaceDescription($description),
            WorkspaceName::forLive(),
            WorkspaceRoleAssignments::create(
                WorkspaceRoleAssignment::createForGroup('Neos.Neos:Administrator', WorkspaceRole::MANAGER),
                WorkspaceRoleAssignment::createForGroup('Neos.Neos:Editor', WorkspaceRole::COLLABORATOR),
            )
        );
    }

    // -------------------------------------------------------------------------
    // Write operations
    // -------------------------------------------------------------------------

    public function createNode(
        string $workspace,
        string $parentNodeAggregateId,
        string $nodeType,
        array $properties = [],
        ?string $nodeName = null,
        ?string $succeedingSiblingId = null,
    ): NodeAggregateId {
        $newNodeId = NodeAggregateId::create();
        $nodeTypeName = NodeTypeName::fromString($nodeType);

        [$regularProperties, $referenceProperties] = $this->resolveCreateProperties($nodeTypeName, $properties, $workspace);

        $command = CreateNodeAggregateWithNode::create(
            WorkspaceName::fromString($workspace),
            $newNodeId,
            $nodeTypeName,
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->getDefaultDimensionSpacePoint()),
            NodeAggregateId::fromString($parentNodeAggregateId),
            $succeedingSiblingId !== null ? NodeAggregateId::fromString($succeedingSiblingId) : null,
            !empty($regularProperties) ? PropertyValuesToWrite::fromArray($regularProperties) : null,
        );

        if ($nodeName !== null) {
            $command = $command->withNodeName(NodeName::fromString($nodeName));
        }

        $this->getContentRepository()->handle($command);

        foreach ($referenceProperties as $referenceName => $targetIds) {
            $this->setNodeReferences($workspace, $newNodeId->value, $referenceName, $targetIds);
        }

        return $newNodeId;
    }

    /**
     * Editor access: creates a node with already resolved and checked property values and references (see
     * Content\WriteValidator) in ONE command, in the selected dimensions. Neos 9 commits every command at once, so
     * the references are part of the creation instead of a SetNodeReferences command afterwards (createNode()).
     *
     * @param array<string, mixed> $values property name => value to write
     * @param array<string, list<string>> $references reference name => node aggregate ids of the targets
     */
    public function createNodeWithResolvedValues(
        string $workspace,
        string $parentNodeAggregateId,
        string $nodeType,
        array $values,
        array $references,
        ?string $nodeName = null,
        ?string $succeedingSiblingId = null,
    ): NodeAggregateId {
        $newNodeId = NodeAggregateId::create();
        $referencesToWrite = [];
        foreach ($references as $referenceName => $targetIds) {
            $referencesToWrite[] = NodeReferencesForName::fromTargets(
                ReferenceName::fromString($referenceName),
                NodeAggregateIds::fromArray(array_map(static fn (string $id) => NodeAggregateId::fromString($id), $targetIds))
            );
        }

        $command = CreateNodeAggregateWithNode::create(
            WorkspaceName::fromString($workspace),
            $newNodeId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->getDefaultDimensionSpacePoint()),
            NodeAggregateId::fromString($parentNodeAggregateId),
            $succeedingSiblingId !== null ? NodeAggregateId::fromString($succeedingSiblingId) : null,
            $values !== [] ? PropertyValuesToWrite::fromArray($values) : null,
            $referencesToWrite !== [] ? NodeReferencesToWrite::create(...$referencesToWrite) : null,
        );
        if ($nodeName !== null) {
            $command = $command->withNodeName(NodeName::fromString($nodeName));
        }

        $this->getContentRepository()->handle($command);

        return $newNodeId;
    }

    /**
     * Resolve raw create-time properties against the target NodeType, and split
     * off reference/references properties — those aren't part of
     * PropertyValuesToWrite and must be set via a separate SetNodeReferences
     * command once the node exists.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string[]>}
     */
    private function resolveCreateProperties(NodeTypeName $nodeTypeName, array $properties, string $workspace): array
    {
        if (empty($properties)) {
            return [[], []];
        }

        $nodeType = $this->getContentRepository()->getNodeTypeManager()->getNodeType($nodeTypeName);
        if ($nodeType === null) {
            return [$properties, []];
        }

        $regularProperties = [];
        $referenceProperties = [];

        foreach ($properties as $propertyName => $rawValue) {
            $referenceKind = $this->getReferenceKind($nodeType, $propertyName);

            if ($referenceKind !== null) {
                $referenceProperties[$propertyName] = $this->resolveReferenceTargets($nodeType, $propertyName, $rawValue, $workspace);
                continue;
            }

            $regularProperties[$propertyName] = $this->resolvePropertyValueForNodeType($nodeType, $propertyName, $rawValue, $workspace);
        }

        return [$regularProperties, $referenceProperties];
    }

    public function setNodeProperties(string $workspace, string $nodeAggregateId, array $properties): void
    {
        $node = $this->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            throw new \RuntimeException('Node not found: ' . $nodeAggregateId, 1712000002);
        }
        $this->requireNodeInRequestedDimensions($node);

        $command = SetNodeProperties::create(
            WorkspaceName::fromString($workspace),
            NodeAggregateId::fromString($nodeAggregateId),
            $node->originDimensionSpacePoint,
            PropertyValuesToWrite::fromArray($properties),
        );

        $this->getContentRepository()->handle($command);
    }

    public function setNodeReferences(string $workspace, string $nodeAggregateId, string $referenceName, array $targetIds): void
    {
        $node = $this->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            throw new \RuntimeException('Node not found: ' . $nodeAggregateId, 1712000003);
        }
        $this->requireNodeInRequestedDimensions($node);

        $targetNodeAggregateIds = NodeAggregateIds::fromArray(
            array_map(fn(string $id) => NodeAggregateId::fromString($id), $targetIds)
        );

        $referencesForName = NodeReferencesForName::fromTargets(
            ReferenceName::fromString($referenceName),
            $targetNodeAggregateIds
        );

        $command = SetNodeReferences::create(
            WorkspaceName::fromString($workspace),
            NodeAggregateId::fromString($nodeAggregateId),
            $node->originDimensionSpacePoint,
            NodeReferencesToWrite::create($referencesForName),
        );

        $this->getContentRepository()->handle($command);
    }

    public function moveNode(
        string $workspace,
        string $nodeAggregateId,
        ?string $newParentId = null,
        ?string $newPrecedingSiblingId = null,
        ?string $newSucceedingSiblingId = null,
    ): void {
        $node = $this->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            throw new \RuntimeException('Node not found: ' . $nodeAggregateId, 1712000007);
        }
        $this->requireNodeInRequestedDimensions($node);

        $command = MoveNodeAggregate::create(
            WorkspaceName::fromString($workspace),
            $node->originDimensionSpacePoint->toDimensionSpacePoint(),
            NodeAggregateId::fromString($nodeAggregateId),
            RelationDistributionStrategy::STRATEGY_GATHER_ALL,
            $newParentId !== null ? NodeAggregateId::fromString($newParentId) : null,
            $newPrecedingSiblingId !== null ? NodeAggregateId::fromString($newPrecedingSiblingId) : null,
            $newSucceedingSiblingId !== null ? NodeAggregateId::fromString($newSucceedingSiblingId) : null,
        );

        $this->getContentRepository()->handle($command);
    }

    public function removeNode(string $workspace, string $nodeAggregateId): void
    {
        $node = $this->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            throw new \RuntimeException('Node not found: ' . $nodeAggregateId, 1712000008);
        }

        // With explicit dimensions the node is removed from exactly those dimensions (and their
        // specializations), even if it is stored in a generalization and shown here through it.
        $command = RemoveNodeAggregate::create(
            WorkspaceName::fromString($workspace),
            NodeAggregateId::fromString($nodeAggregateId),
            $this->requestedDimensionSpacePoint ?? $node->originDimensionSpacePoint->toDimensionSpacePoint(),
            NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
        );

        $this->getContentRepository()->handle($command);
    }

    public function setNodeHidden(string $workspace, string $nodeAggregateId, bool $hidden): void
    {
        $node = $this->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            throw new \RuntimeException('Node not found: ' . $nodeAggregateId, 1712000009);
        }

        $wsName = WorkspaceName::fromString($workspace);
        $nodeId = NodeAggregateId::fromString($nodeAggregateId);
        $dsp = $this->requestedDimensionSpacePoint ?? $node->originDimensionSpacePoint->toDimensionSpacePoint();
        $strategy = NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS;

        if ($hidden) {
            $command = TagSubtree::create($wsName, $nodeId, $dsp, $strategy, NeosSubtreeTag::disabled());
        } else {
            $command = UntagSubtree::create($wsName, $nodeId, $dsp, $strategy, NeosSubtreeTag::disabled());
        }

        $this->getContentRepository()->handle($command);
    }

    // -------------------------------------------------------------------------
    // Node variants
    // -------------------------------------------------------------------------

    /**
     * Create a variant of a node in the requested dimensions, starting from the node as it
     * exists in $sourceDimensions (default: the site's default dimensions).
     *
     * mode "copy": properties and the content below the node (non-document children) are
     * copied. mode "empty": the variant has no properties (except uriPathSegment) and no content.
     *
     * @param array<string, string>|null $sourceDimensions
     * @throws DimensionConflictException
     */
    public function createNodeVariant(string $workspace, string $nodeAggregateId, ?array $sourceDimensions, string $mode = 'copy'): Node
    {
        if ($this->requestedDimensionSpacePoint === null) {
            throw new \InvalidArgumentException('dimensions is required: the dimensions to create the variant in');
        }
        if (!in_array($mode, ['copy', 'empty'], true)) {
            throw new \InvalidArgumentException('mode must be "copy" or "empty"');
        }

        $cr = $this->getContentRepository();
        $workspaceName = WorkspaceName::fromString($workspace);
        $nodeId = NodeAggregateId::fromString($nodeAggregateId);
        $target = $this->requestedDimensionSpacePoint;
        $sourcePoint = $sourceDimensions !== null && $sourceDimensions !== []
            ? $this->resolveDimensionSpacePoint($sourceDimensions)
            : $this->getCurrentSite()->getConfiguration()->defaultDimensionSpacePoint;

        $sourceSubgraph = $cr->getContentSubgraph($workspaceName, $sourcePoint);
        $sourceNode = $sourceSubgraph->findNodeById($nodeId);
        if ($sourceNode === null) {
            throw new DimensionConflictException(
                sprintf('Node %s not found in %s', $nodeAggregateId, json_encode($sourcePoint->coordinates)),
                404
            );
        }

        $existing = $cr->getContentSubgraph($workspaceName, $target)->findNodeById($nodeId);
        if ($existing !== null && $existing->originDimensionSpacePoint->toDimensionSpacePoint()->equals($target)) {
            throw new DimensionConflictException(
                sprintf('Node %s already exists in %s', $nodeAggregateId, json_encode($target->coordinates))
            );
        }

        $this->ensureRootCoversDimensionSpacePoint($workspaceName, $sourceSubgraph, $nodeId, $target);

        $this->handleVariantCommand($workspaceName, $sourceNode, $target);

        if ($mode === 'copy') {
            $this->copyContentVariants($workspaceName, $sourceSubgraph, $sourceNode, $target);
        } else {
            $this->clearVariantProperties($workspaceName, $sourceNode, $target);
        }

        $created = $cr->getContentSubgraph($workspaceName, $target)->findNodeById($nodeId);
        if ($created === null) {
            throw new \RuntimeException('The variant was created but could not be read back: ' . $nodeAggregateId);
        }
        return $created;
    }

    private function handleVariantCommand(WorkspaceName $workspaceName, Node $sourceNode, DimensionSpacePoint $target): void
    {
        try {
            $this->getContentRepository()->handle(CreateNodeVariant::create(
                $workspaceName,
                $sourceNode->aggregateId,
                $sourceNode->originDimensionSpacePoint,
                OriginDimensionSpacePoint::fromDimensionSpacePoint($target)
            ));
        } catch (NodeAggregateDoesCurrentlyNotCoverDimensionSpacePoint $e) {
            throw new DimensionConflictException(
                sprintf(
                    'The parent of node %s does not exist in %s. Create the variant of the parent first.',
                    $sourceNode->aggregateId->value,
                    json_encode($target->coordinates)
                )
            );
        }
    }

    /**
     * Variants of a site node need the Sites root node to cover the target dimension. A dimension
     * that was added after the root node was created is not covered yet.
     */
    private function ensureRootCoversDimensionSpacePoint(
        WorkspaceName $workspaceName,
        ContentSubgraphInterface $sourceSubgraph,
        NodeAggregateId $nodeId,
        DimensionSpacePoint $target
    ): void {
        $parent = $sourceSubgraph->findParentNode($nodeId);
        if ($parent === null || !$parent->classification->isRoot()) {
            return;
        }
        $graph = $this->getContentRepository()->getContentGraph($workspaceName);
        $rootAggregate = $graph->findNodeAggregateById($parent->aggregateId);
        if ($rootAggregate === null || $rootAggregate->coversDimensionSpacePoint($target)) {
            return;
        }
        $this->getContentRepository()->handle(UpdateRootNodeAggregateDimensions::create($workspaceName, $parent->aggregateId));
    }

    /**
     * Copy the content (non-document descendants) of a node into the target dimension.
     * Descendants that were varied together with their parent (tethered children) are skipped.
     */
    private function copyContentVariants(
        WorkspaceName $workspaceName,
        ContentSubgraphInterface $sourceSubgraph,
        Node $sourceNode,
        DimensionSpacePoint $target
    ): void {
        $cr = $this->getContentRepository();
        $nodeTypeManager = $cr->getNodeTypeManager();
        foreach ($sourceSubgraph->findChildNodes($sourceNode->aggregateId, FindChildNodesFilter::create()) as $child) {
            $childType = $nodeTypeManager->getNodeType($child->nodeTypeName);
            if ($childType !== null && $childType->isOfType('Neos.Neos:Document')) {
                continue;
            }
            $inTarget = $cr->getContentSubgraph($workspaceName, $target)->findNodeById($child->aggregateId);
            if ($inTarget === null || !$inTarget->originDimensionSpacePoint->toDimensionSpacePoint()->equals($target)) {
                $this->handleVariantCommand($workspaceName, $child, $target);
            }
            $this->copyContentVariants($workspaceName, $sourceSubgraph, $child, $target);
        }
    }

    /**
     * Unset all declared properties of a freshly created variant, except uriPathSegment.
     */
    private function clearVariantProperties(WorkspaceName $workspaceName, Node $sourceNode, DimensionSpacePoint $target): void
    {
        $nodeType = $this->getContentRepository()->getNodeTypeManager()->getNodeType($sourceNode->nodeTypeName);
        if ($nodeType === null) {
            return;
        }
        $values = [];
        foreach (array_keys($nodeType->getProperties()) as $propertyName) {
            if (str_starts_with($propertyName, '_') || $propertyName === 'uriPathSegment') {
                continue;
            }
            $values[$propertyName] = null;
        }
        if ($values === []) {
            return;
        }
        $this->getContentRepository()->handle(SetNodeProperties::create(
            $workspaceName,
            $sourceNode->aggregateId,
            OriginDimensionSpacePoint::fromDimensionSpacePoint($target),
            PropertyValuesToWrite::fromArray($values)
        ));
    }

    // -------------------------------------------------------------------------
    // Publishing
    // -------------------------------------------------------------------------

    public function getPendingChanges(string $workspace, ?Site $site = null, bool $allDimensions = false): array
    {
        $changes = $this->workspacePublishingService->pendingWorkspaceChanges(
            $this->getContentRepositoryId(),
            WorkspaceName::fromString($workspace)
        );

        $subgraph = $this->getSubgraph($workspace);
        $liveSubgraph = $this->getSubgraph('live');
        $result = [];

        foreach ($changes as $change) {
            // With requested dimensions only the changes made in those dimensions (and aggregate wide changes).
            if (
                !$allDimensions
                && $this->requestedDimensionSpacePoint !== null
                && $change->originDimensionSpacePoint !== null
                && !DimensionSelection::sameCoordinates($change->originDimensionSpacePoint->coordinates, $this->requestedDimensionSpacePoint->coordinates)
            ) {
                continue;
            }
            $node = $subgraph->findNodeById($change->nodeAggregateId);
            $liveNode = $liveSubgraph->findNodeById($change->nodeAggregateId);

            // Removed nodes only exist in live, so resolve their site from there.
            $siteNode = null;
            if ($node !== null) {
                $siteNode = $this->findSiteNodeForNode($node, $workspace);
            } elseif ($liveNode !== null) {
                $siteNode = $this->findSiteNodeForNode($liveNode, 'live');
            }
            $siteNodeName = $siteNode?->name?->value;
            if ($site !== null && $siteNodeName !== $site->getNodeName()->value) {
                continue;
            }

            $changeType = 'modified';
            if ($change->created) {
                $changeType = 'added';
            } elseif ($change->deleted) {
                $changeType = 'removed';
            } elseif ($change->moved) {
                $changeType = 'moved';
            }

            $result[] = [
                'nodeAggregateId' => $change->nodeAggregateId->value,
                'nodeType' => $node?->nodeTypeName->value ?? 'unknown',
                'changeType' => $changeType,
                'site' => $siteNodeName,
                'dimensions' => $change->originDimensionSpacePoint?->coordinates,
            ];
        }

        return $result;
    }

    public function publishWorkspace(string $workspace, ?Site $site = null): int
    {
        if ($site !== null) {
            // Only the changes of this site; changes of other sites stay in the workspace.
            // Neos' publishChangesInSite() can't attribute nodes that were removed via
            // RemoveNodeAggregate (they no longer exist in the workspace), so the changes
            // are attributed here, falling back to live for removed nodes.
            $nodeIds = array_values(array_unique(array_column($this->getPendingChanges($workspace, $site), 'nodeAggregateId')));
            if ($nodeIds === []) {
                return 0;
            }
            try {
                $this->getContentRepository()->handle(
                    PublishIndividualNodesFromWorkspace::create(
                        WorkspaceName::fromString($workspace),
                        NodeAggregateIds::fromArray($nodeIds)
                    )
                );
            } catch (WorkspaceCommandSkipped $e) {
                return 0;
            }
            return count($nodeIds);
        }

        $changes = $this->workspacePublishingService->pendingWorkspaceChanges(
            $this->getContentRepositoryId(),
            WorkspaceName::fromString($workspace)
        );
        $count = count($changes);

        try {
            $this->workspacePublishingService->publishWorkspace(
                $this->getContentRepositoryId(),
                WorkspaceName::fromString($workspace)
            );
        } catch (WorkspaceCommandSkipped $e) {
            // Neos 9 refuses to publish a workspace without publishable changes: nothing published
            if ($e->getCode() !== 1730463156) {
                throw $e;
            }
            return 0;
        }

        return $count;
    }

    /**
     * Publish the changes of the requested dimensions. Neos publishes whole node aggregates, so a
     * node that also has pending changes in another dimension cannot be published without
     * publishing those too: it is skipped and reported instead.
     *
     * @return array{published: int, skipped: array<int, array<string, mixed>>}
     */
    public function publishRequestedDimensions(string $workspace, ?Site $site = null): array
    {
        if ($this->requestedDimensionSpacePoint === null) {
            throw new \LogicException('No dimensions requested', 1791540302);
        }
        $requested = $this->requestedDimensionSpacePoint->coordinates;

        $partition = DimensionSelection::partitionForPublishing(
            $this->getPendingChanges($workspace, $site, true),
            $requested
        );
        $publishable = $partition['publishable'];
        $skipped = $partition['skipped'];

        if ($publishable === []) {
            return ['published' => 0, 'skipped' => $skipped];
        }
        try {
            $this->getContentRepository()->handle(
                PublishIndividualNodesFromWorkspace::create(
                    WorkspaceName::fromString($workspace),
                    NodeAggregateIds::fromArray($publishable)
                )
            );
        } catch (WorkspaceCommandSkipped $e) {
            return ['published' => 0, 'skipped' => $skipped];
        }
        return ['published' => count($publishable), 'skipped' => $skipped];
    }

    // -------------------------------------------------------------------------
    // Serialization helpers
    // -------------------------------------------------------------------------

    public function serializeNode(Node $node, ?ContentSubgraphInterface $subgraph = null): array
    {
        $path = null;
        if ($subgraph !== null) {
            try {
                $path = $this->computeNodePath($node, $subgraph);
            } catch (\Exception $e) {
                $path = null;
            }
        }

        return [
            'nodeAggregateId' => $node->aggregateId->value,
            'nodeType' => $node->nodeTypeName->value,
            'name' => $node->name?->value,
            'path' => $path,
            'dimensions' => $node->originDimensionSpacePoint->coordinates,
            'fallback' => !$node->originDimensionSpacePoint->toDimensionSpacePoint()->equals($this->getDefaultDimensionSpacePoint()),
        ];
    }

    public function serializeNodeProperties(Node $node): array
    {
        $cr = $this->getContentRepository();
        $nodeType = $cr->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($nodeType === null) {
            return [];
        }

        $result = [];
        foreach (array_keys($nodeType->getProperties()) as $propertyName) {
            if (str_starts_with($propertyName, '_')) {
                continue;
            }
            $value = $node->getProperty($propertyName);
            if ($value === null) {
                $result[$propertyName] = null;
                continue;
            }

            $type = $nodeType->getPropertyType($propertyName);
            if (str_contains($type, 'Image') || str_contains($type, 'Asset') || str_contains($type, 'Media')) {
                $result[$propertyName] = is_object($value)
                    ? ['__type' => 'asset', 'identifier' => $this->persistenceManager->getIdentifierByObject($value)]
                    : null;
            } elseif ($value instanceof \DateTimeInterface) {
                $result[$propertyName] = $value->format(\DateTimeInterface::ATOM);
            } elseif ($value instanceof Link) {
                $result[$propertyName] = $value->jsonSerialize();
            } elseif (is_object($value)) {
                try {
                    $result[$propertyName] = [
                        '__type' => get_class($value),
                        'identifier' => $this->persistenceManager->getIdentifierByObject($value),
                    ];
                } catch (\Exception $e) {
                    $result[$propertyName] = null;
                }
            } else {
                $result[$propertyName] = $value;
            }
        }

        return $result;
    }

    /**
     * Serialize node references for a given node.
     * In Neos 9, references are read via the subgraph, not from node properties.
     *
     * Every reference declared on the node type is listed, empty ones included, in the
     * format the write endpoints accept: a single identifier (or null) for 'reference',
     * a list of identifiers for 'references'.
     */
    public function serializeNodeReferences(Node $node, string $workspace = 'live'): array
    {
        $nodeType = $this->getContentRepository()->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($nodeType === null) {
            return [];
        }

        $targets = [];
        $references = $this->getSubgraph($workspace)->findReferences($node->aggregateId, FindReferencesFilter::create());
        foreach ($references as $reference) {
            $targets[$reference->name->value][] = $reference->node->aggregateId->value;
        }

        $result = [];
        foreach (array_keys($this->describeReferences($nodeType)) as $referenceName) {
            $ids = $targets[$referenceName] ?? [];
            $result[$referenceName] = $this->getReferenceKind($nodeType, $referenceName) === 'reference'
                ? ($ids[0] ?? null)
                : $ids;
        }

        return $result;
    }

    public function isNodeHidden(Node $node): bool
    {
        return $node->tags->withoutInherited()->contain(NeosSubtreeTag::disabled());
    }

    /**
     * Compute a human-readable path from the site root to the given node.
     */
    private function computeNodePath(Node $node, ContentSubgraphInterface $subgraph): string
    {
        $segments = [];
        $current = $node;

        while ($current !== null && $current->name !== null) {
            $segments[] = $current->name->value;
            $current = $subgraph->findParentNode($current->aggregateId);
        }

        return '/' . implode('/', array_reverse($segments));
    }

    // -------------------------------------------------------------------------
    // Property value resolution
    // -------------------------------------------------------------------------

    /**
     * Tell whether a name is a reference on the node type, and if so whether it holds
     * one target ('reference') or many ('references'); null for regular properties.
     *
     * In Neos 9 references are no longer properties: legacy `type: reference(s)`
     * property declarations are migrated into the `references` configuration
     * (`reference` becomes maxItems 1), so getPropertyType() throws for them.
     */
    public function getReferenceKind(NodeType $nodeType, string $name): ?string
    {
        if (!$nodeType->hasReference($name)) {
            return null;
        }

        return ($nodeType->getReferences()[$name]['constraints']['maxItems'] ?? null) === 1
            ? 'reference'
            : 'references';
    }

    /**
     * Resolve a raw property value to the correct PHP type based on the node type schema.
     * Handles assets, references, dates, booleans, arrays and links.
     *
     * Pass the target $workspace to validate node:// link targets against it.
     */
    public function resolvePropertyValue(Node $node, string $propertyName, mixed $rawValue, ?string $workspace = null): mixed
    {
        $cr = $this->getContentRepository();
        $nodeType = $cr->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($nodeType === null) {
            return $rawValue;
        }

        return $this->resolvePropertyValueForNodeType($nodeType, $propertyName, $rawValue, $workspace);
    }

    /**
     * Same resolution as resolvePropertyValue(), but keyed off a NodeType directly
     * instead of an existing Node — used on the create path, where the node doesn't
     * exist yet when properties need to be resolved.
     */
    public function resolvePropertyValueForNodeType(NodeType $nodeType, string $propertyName, mixed $rawValue, ?string $workspace = null): mixed
    {
        $propertyType = $nodeType->getPropertyType($propertyName);

        // Asset resolution; an empty value ("", "null" or null) clears the property
        if ($propertyType !== null && (str_contains($propertyType, 'Image') || str_contains($propertyType, 'Asset'))) {
            if ($rawValue === null || (is_string($rawValue) && in_array(strtolower(trim($rawValue)), ['', 'null'], true))) {
                return null;
            }
            $assetIdentifier = $rawValue;
            if (is_string($rawValue) && str_starts_with(trim($rawValue), '{')) {
                $decoded = json_decode($rawValue, true);
                if (is_array($decoded) && isset($decoded['identifier'])) {
                    $assetIdentifier = $decoded['identifier'];
                }
            } elseif (is_array($rawValue) && isset($rawValue['identifier'])) {
                // Create-path properties come from a decoded JSON body, so the
                // {"__type":"asset","identifier":"..."} object arrives as a PHP
                // array already, not a JSON string.
                $assetIdentifier = $rawValue['identifier'];
            }
            $asset = $this->assetRepository->findByIdentifier($assetIdentifier);
            if ($asset === null) {
                throw new \RuntimeException('Asset not found: ' . $assetIdentifier, 1712000004);
            }
            return $asset;
        }

        // Link handling — Neos\Neos\Domain\Link\Link value objects (LinkEditor).
        // Accepts a plain URI string ("node://<id>", "asset://<id>", "https://…"),
        // a JSON object string or an already-decoded array with at least "href".
        // With a $workspace, node:// targets must exist in that workspace.
        if ($propertyType !== null && ltrim($propertyType, '\\') === Link::class) {
            $link = $this->resolveLinkValue($rawValue);
            if ($link !== null && $workspace !== null) {
                $this->assertLinkTargetExists($link, $workspace);
            }
            return $link;
        }

        // Boolean handling — coerce by property type so JSON true/false/0/1/""
        // all end up as a real PHP bool on boolean-typed properties.
        if ($propertyType === 'boolean' || $propertyType === 'bool') {
            if (is_bool($rawValue)) {
                return $rawValue;
            }
            if (is_string($rawValue)) {
                $normalized = strtolower(trim($rawValue));
                return in_array($normalized, ['true', '1', 'yes', 'on'], true);
            }
            return (bool) $rawValue;
        }

        // Numbers: REST values arrive as strings. A string that is not a number stays as it is, so that the content
        // repository refuses it with its own message.
        if (($propertyType === 'integer' || $propertyType === 'int') && is_string($rawValue) && preg_match('/^[+-]?\d+$/', trim($rawValue)) === 1) {
            return (int)trim($rawValue);
        }
        if (($propertyType === 'float' || $propertyType === 'double') && (is_int($rawValue) || (is_string($rawValue) && is_numeric(trim($rawValue))))) {
            return (float)(is_string($rawValue) ? trim($rawValue) : $rawValue);
        }

        // Legacy string coercion for callers that didn't declare a boolean schema
        if (is_string($rawValue) && in_array(strtolower($rawValue), ['true', 'false'], true)) {
            return strtolower($rawValue) === 'true';
        }

        // DateTime handling
        if ($propertyType === 'DateTime' && is_string($rawValue) && $rawValue !== '') {
            try {
                return new \DateTime($rawValue);
            } catch (\Exception $e) {
                throw new \RuntimeException('Invalid date format: ' . $rawValue, 1712000005);
            }
        }

        // Array handling (JSON string → PHP array)
        if ($propertyType === 'array' && is_string($rawValue)) {
            $decoded = json_decode($rawValue, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $rawValue;
    }

    /**
     * Convert a raw MCP value into a Link value object, or null to clear the property.
     */
    private function resolveLinkValue(mixed $rawValue): ?Link
    {
        if ($rawValue === null || $rawValue instanceof Link) {
            return $rawValue;
        }
        if (is_string($rawValue)) {
            $rawValue = trim($rawValue);
            if ($rawValue === '' || $rawValue === 'null') {
                return null;
            }
            if (str_starts_with($rawValue, '{')) {
                $decoded = json_decode($rawValue, true);
                if (!is_array($decoded)) {
                    throw new \RuntimeException('Invalid link JSON: ' . $rawValue, 1791540101);
                }
                $rawValue = $decoded;
            } else {
                return Link::fromString($rawValue);
            }
        }
        if (is_array($rawValue)) {
            if (!isset($rawValue['href']) || !is_string($rawValue['href']) || trim($rawValue['href']) === '') {
                throw new \RuntimeException('Link value requires a non-empty "href"', 1791540102);
            }
            return Link::fromArray($rawValue);
        }
        throw new \RuntimeException('Unsupported link value of type ' . get_debug_type($rawValue), 1791540103);
    }

    /**
     * Reject node:// links whose target node does not exist in the given workspace,
     * so a mistyped or deleted target fails on write instead of rendering a dead link.
     * Other schemes (asset://, https://, mailto:, …) are not checked.
     */
    private function assertLinkTargetExists(Link $link, string $workspace): void
    {
        if ($link->href->getScheme() !== 'node') {
            return;
        }
        $targetId = $link->href->getHost();
        if (!$this->nodeExists($targetId, $workspace)) {
            throw new \RuntimeException(
                sprintf('Link target node not found in workspace "%s": %s', $workspace, $targetId),
                1791540104
            );
        }
    }

    /**
     * Whether a node with the given aggregate id exists in the workspace. Invalid ids count as missing.
     */
    protected function nodeExists(string $nodeAggregateId, string $workspace): bool
    {
        if ($nodeAggregateId === '') {
            return false;
        }
        try {
            return $this->findNodeById($nodeAggregateId, $workspace) !== null;
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * Parse the identifiers of a 'reference' or 'references' value. Accepts a JSON array
     * string, a comma-separated string, or an already-decoded PHP array (create-path
     * properties come from a decoded JSON body). An empty value yields no identifiers.
     *
     * @return string[]
     */
    public function parseReferenceIdentifiers(mixed $rawValue): array
    {
        if (is_string($rawValue)) {
            $decoded = json_decode($rawValue, true);
            $identifiers = is_array($decoded) ? $decoded : explode(',', $rawValue);
        } elseif (is_array($rawValue)) {
            $identifiers = $rawValue;
        } else {
            $identifiers = [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $identifier): string => trim((string)$identifier), $identifiers),
            static fn (string $identifier): bool => $identifier !== ''
        ));
    }

    /**
     * Resolve and validate the targets of a reference on the given node type. Every target
     * must exist in the workspace and, if the reference declares targetNodeTypes, be of one
     * of them; a single 'reference' accepts at most one target. An empty value clears it.
     *
     * @return string[]
     */
    public function resolveReferenceTargets(NodeType $nodeType, string $referenceName, mixed $rawValue, string $workspace): array
    {
        $targetIds = $this->parseReferenceIdentifiers($rawValue);
        if ($this->getReferenceKind($nodeType, $referenceName) === 'reference' && count($targetIds) > 1) {
            throw new \RuntimeException("Reference '{$referenceName}' accepts a single node, got " . count($targetIds), 1791540502);
        }

        $allowedNodeTypes = $this->describeReferences($nodeType)[$referenceName]['targetNodeTypes'] ?? null;
        $missing = [];
        foreach ($targetIds as $targetId) {
            $targetNodeType = $this->findReferenceTargetNodeType($targetId, $workspace);
            if ($targetNodeType === null) {
                $missing[] = $targetId;
                continue;
            }
            if ($allowedNodeTypes !== null && !$this->isOfAnyType($targetNodeType, $allowedNodeTypes)) {
                throw new \RuntimeException(sprintf(
                    "Reference '%s' only accepts %s, but %s is a %s",
                    $referenceName,
                    implode(', ', $allowedNodeTypes),
                    $targetId,
                    $targetNodeType->name->value
                ), 1791540503);
            }
        }

        if ($missing !== []) {
            throw new \RuntimeException('Referenced node not found: ' . implode(', ', $missing), 1791540501);
        }

        return $targetIds;
    }

    /**
     * The node type of a reference target in the workspace, null if the node doesn't exist.
     */
    protected function findReferenceTargetNodeType(string $nodeAggregateId, string $workspace): ?NodeType
    {
        $node = $this->getSubgraph($workspace)->findNodeById(NodeAggregateId::fromString($nodeAggregateId));
        if ($node === null) {
            return null;
        }

        return $this->getContentRepository()->getNodeTypeManager()->getNodeType($node->nodeTypeName);
    }

    /**
     * @param string[] $nodeTypeNames
     */
    private function isOfAnyType(NodeType $nodeType, array $nodeTypeNames): bool
    {
        foreach ($nodeTypeNames as $nodeTypeName) {
            if ($nodeType->isOfType($nodeTypeName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Describe the references declared on a node type: kind, label and the
     * node types the inspector offers as targets.
     */
    public function describeReferences(NodeType $nodeType): array
    {
        $references = [];
        foreach ($nodeType->getReferences() as $name => $config) {
            if (str_starts_with($name, '_')) {
                continue;
            }
            $references[$name] = [
                'type' => $this->getReferenceKind($nodeType, $name),
                'label' => $config['ui']['label'] ?? $name,
                'targetNodeTypes' => $config['ui']['inspector']['editorOptions']['nodeTypes'] ?? null,
            ];
        }

        return $references;
    }

    // -------------------------------------------------------------------------
    // Node type introspection
    // -------------------------------------------------------------------------

    public function getNodeTypes(string $filter = 'content'): array
    {
        $cr = $this->getContentRepository();
        $nodeTypeManager = $cr->getNodeTypeManager();
        $nodeTypes = [];

        foreach ($nodeTypeManager->getNodeTypes(false) as $nodeType) {
            if ($filter === 'content' && !$nodeType->isOfType('Neos.Neos:Content')) {
                continue;
            }
            if ($filter === 'document' && !$nodeType->isOfType('Neos.Neos:Document')) {
                continue;
            }
            if ($filter === 'all' && !$nodeType->isOfType('Neos.Neos:Content') && !$nodeType->isOfType('Neos.Neos:Document')) {
                continue;
            }

            $properties = [];
            foreach ($nodeType->getProperties() as $name => $config) {
                if (str_starts_with($name, '_')) {
                    continue;
                }
                $properties[$name] = [
                    'type' => $nodeType->getPropertyType($name),
                    'label' => $config['ui']['label'] ?? $name,
                ];
            }

            $nodeTypes[] = [
                'name' => $nodeType->name->value,
                'isContent' => $nodeType->isOfType('Neos.Neos:Content'),
                'isDocument' => $nodeType->isOfType('Neos.Neos:Document'),
                'properties' => $properties,
                'references' => $this->describeReferences($nodeType),
            ];
        }

        return $nodeTypes;
    }

    // -------------------------------------------------------------------------
    // Document tree traversal
    // -------------------------------------------------------------------------

    public function collectDocumentNodes(Node $node, string $workspace = 'live', int $depth = 0, bool $includeProperties = true): array
    {
        $subgraph = $this->getSubgraph($workspace);
        $pages = [];

        $entry = array_merge($this->serializeNode($node, $subgraph), [
            'title' => $node->getProperty('title') ?? $node->name?->value ?? '',
            'hidden' => $this->isNodeHidden($node),
            'depth' => $depth,
        ]);

        if ($includeProperties) {
            $entry['properties'] = $this->serializeNodeProperties($node);
            $entry['references'] = $this->serializeNodeReferences($node, $workspace);
        }

        $pages[] = $entry;

        $children = $subgraph->findChildNodes(
            $node->aggregateId,
            FindChildNodesFilter::create(nodeTypes: 'Neos.Neos:Document')
        );

        foreach ($children as $child) {
            foreach ($this->collectDocumentNodes($child, $workspace, $depth + 1, $includeProperties) as $page) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /**
     * Recursively collect all ContentCollection nodes beneath a given node,
     * including those nested inside content nodes (e.g. Column nodes inside a Columns wrapper).
     */
    public function collectContentCollections(Node $node, string $workspace = 'live'): array
    {
        $subgraph = $this->getSubgraph($workspace);
        $cr = $this->getContentRepository();
        $collections = [];

        $children = $subgraph->findChildNodes($node->aggregateId, FindChildNodesFilter::create());
        foreach ($children as $child) {
            $childNodeType = $cr->getNodeTypeManager()->getNodeType($child->nodeTypeName);
            if ($childNodeType === null) {
                continue;
            }
            if ($childNodeType->isOfType('Neos.Neos:ContentCollection')) {
                $collections[] = $this->serializeNode($child, $subgraph);
                // Recurse to find nested collections inside this collection
                foreach ($this->collectContentCollections($child, $workspace) as $nested) {
                    $collections[] = $nested;
                }
            } elseif (!$childNodeType->isOfType('Neos.Neos:Document')) {
                // Recurse into non-document content nodes (e.g. Columns wrapper contains Column collections)
                foreach ($this->collectContentCollections($child, $workspace) as $nested) {
                    $collections[] = $nested;
                }
            }
        }

        return $collections;
    }

    public function collectContentNodes(Node $node, string $workspace = 'live'): array
    {
        $subgraph = $this->getSubgraph($workspace);
        $nodes = [];

        $children = $subgraph->findChildNodes($node->aggregateId, FindChildNodesFilter::create());

        foreach ($children as $child) {
            $cr = $this->getContentRepository();
            $childNodeType = $cr->getNodeTypeManager()->getNodeType($child->nodeTypeName);
            if ($childNodeType !== null && $childNodeType->isOfType('Neos.Neos:Document')) {
                continue;
            }

            $nodes[] = array_merge($this->serializeNode($child, $subgraph), [
                'properties' => $this->serializeNodeProperties($child),
                'references' => $this->serializeNodeReferences($child, $workspace),
            ]);

            foreach ($this->collectContentNodes($child, $workspace) as $nested) {
                $nodes[] = $nested;
            }
        }

        return $nodes;
    }

    // -------------------------------------------------------------------------
    // Preview URL building
    // -------------------------------------------------------------------------

    /**
     * Build the frontend URI path for a document node by traversing ancestors and reading uriPathSegment.
     */
    public function buildFrontendPath(Node $node, string $workspace): string
    {
        $subgraph = $this->getSubgraph($workspace);
        // Stop at the node's own site node, so paths are right for nodes of any site.
        $siteNode = $this->findSiteNodeForNode($node, $workspace) ?? $this->getSiteNode($workspace);
        $segments = [];
        $current = $node;

        while ($current !== null && $current->aggregateId->value !== $siteNode->aggregateId->value) {
            $segment = $current->getProperty('uriPathSegment');
            if ($segment !== null && $segment !== '') {
                array_unshift($segments, $segment);
            }
            $current = $subgraph->findParentNode($current->aggregateId);
        }

        $path = '/' . implode('/', $segments);
        // With explicit dimensions the URL carries the prefix the site's dimension resolver puts there (e.g. /uk).
        $prefix = $this->requestedDimensionSpacePoint !== null ? $this->dimensionUriPathPrefix($siteNode, $node) : '';
        if ($prefix !== '') {
            $path = '/' . $prefix . ($path === '/' ? '' : $path);
        }
        return $path;
    }

    /**
     * The URI path prefix of the requested dimensions as configured by the site's dimension
     * resolver (without slashes), or '' if it adds none.
     */
    private function dimensionUriPathPrefix(Node $siteNode, Node $node): string
    {
        try {
            $site = $this->findSiteForNode($node) ?? $this->getCurrentSite();
            $isHomepage = $node->aggregateId->equals($siteNode->aggregateId);
            $constraints = $this->dimensionResolver->fromDimensionSpacePointToUriConstraints(
                $this->requestedDimensionSpacePoint,
                new DocumentNodeInfo(['uripath' => $isHomepage ? '' : 'page']),
                $site,
                UriConstraints::create()
            );
            return trim($constraints->toUri()->getPath(), '/');
        } catch (\Throwable $e) {
            return '';
        }
    }
}
