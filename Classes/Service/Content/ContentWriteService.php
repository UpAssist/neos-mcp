<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSucceedingSiblingNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Psr\Log\LoggerInterface;
use Neos\Media\Domain\Model\AssetInterface;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;
use UpAssist\Neos\Mcp\Service\DimensionConflictException;
use UpAssist\Neos\Mcp\Service\DimensionSelection;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;

/**
 * Write operations on content nodes. Used by the REST bridge ("Developer access") and by the MCP tools ("Editor
 * access"). Every input is an explicit argument: the workspace name and the requested dimensions (dimension name =>
 * value, [] = the default dimensions of the site; dimensions that are left out are completed with the defaults of
 * the site). Every method selects site and dimensions of ContentRepositoryService itself, so that nothing depends on
 * an earlier call.
 *
 * The contract methods take node references (see NodeLocator::locate()): a node aggregate id, or a node path / Neos 8
 * context path whose "@…" part is ignored. They work in the site of the node. The REST bridge uses the "…InSite"
 * methods, which take node aggregate ids and the site the request selected.
 *
 * The results are those of the REST bridge. Failures are thrown as BridgeException, carrying the HTTP status code and
 * message of the REST bridge; deleteNode() and createNodeVariant() let unexpected failures of the content repository
 * through, as the REST bridge always did.
 *
 * Editor access (the contract methods): the content repository commits every command at once, so each operation
 * checks all its input before its first command (WriteValidator: node type and its constraints, property values and
 * reference targets, siblings and parents in the same site, node names; the dimensions through select()) and refuses
 * with a 4xx BridgeException without writing anything, 422 for a node type constraint as on Neos 8. insertAfter and
 * the references of a new node are part of the one creation command. A privilege Neos refuses is Flow's
 * AccessDeniedException (EditorAccessGuard), which the tools answer with their privilege message. The REST bridge keeps
 * its own (older) checks and results; its failures get the status of their cause (WriteFailure).
 *
 * The commands go to the content repository of the site, with the security context of the current request: the
 * workspace and node privileges of Neos apply. Callers must pass an existing workspace (the REST bridge ensures its
 * "mcp" workspace before the call).
 *
 * Each mutation (except createContentNode, as on the REST bridge) emits the "nodeMutated" signal, which marks the page
 * for review (ReviewStatusService).
 *
 * @Flow\Scope("singleton")
 */
class ContentWriteService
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
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var WriteValidator
     */
    protected $validator;

    /**
     * @Flow\Inject
     * @var EditorAccessGuard
     */
    protected $guard;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger")
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @return array{success: bool, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createContentNode(string $workspaceName, string $parentPath, string $nodeType, array $properties = [], array $dimensions = []): array
    {
        self::requireParentAndNodeType(trim($parentPath), $nodeType);
        return $this->editorAccess(function () use ($workspaceName, $parentPath, $nodeType, $properties, $dimensions): array {
            $located = $this->nodeLocator->locate($workspaceName, $parentPath, $dimensions);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            $this->nodeLocator->select($located['site'], $dimensions);
            $parent = $this->requireNode($workspaceName, $located['nodeAggregateId'], trim($parentPath), 'Parent node not found: ');

            $nodeTypeObject = $this->validator->creatableNodeType($nodeType);
            $this->validator->requireAllowedBelow($parent, $nodeTypeObject, $workspaceName);
            $resolved = $this->validator->properties($nodeTypeObject, $properties, $workspaceName);

            $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeTypeObject->name->value));
            $newNodeId = $this->crService->createNodeWithResolvedValues($workspaceName, $parent->aggregateId->value, $nodeTypeObject->name->value, $resolved['values'], $resolved['references'], $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6));

            return ['success' => true, 'node' => $this->serializeCreated($newNodeId, $workspaceName)];
        });
    }

    /**
     * createContentNode() with the node aggregate id of the parent, in a given site (null = default site).
     *
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function createContentNodeInSite(?string $site, string $workspaceName, string $parentNodeAggregateId, string $nodeType, array $properties = [], array $dimensions = []): array
    {
        return $this->doCreateContentNode($site, $workspaceName, $parentNodeAggregateId, $nodeType, $properties, $dimensions, null);
    }

    /**
     * $insertBefore / $insertAfter: node references of the sibling the new node is put before / after.
     *
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @return array{success: bool, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createDocumentNode(string $workspaceName, string $parentPath, string $nodeType, array $properties = [], string $nodeName = '', string $insertBefore = '', string $insertAfter = '', array $dimensions = []): array
    {
        self::requireParentAndNodeType(trim($parentPath), $nodeType);
        return $this->editorAccess(function () use ($workspaceName, $parentPath, $nodeType, $properties, $nodeName, $insertBefore, $insertAfter, $dimensions): array {
            // As on the REST bridge, insertBefore wins when both are given.
            [$siblingParameter, $siblingReference] = trim($insertBefore) !== '' ? ['insertBefore', $insertBefore] : (trim($insertAfter) !== '' ? ['insertAfter', $insertAfter] : [null, '']);
            // locate() selects the site of a path reference, so every reference is located before the site of the call is selected
            $located = $this->nodeLocator->locate($workspaceName, $parentPath, $dimensions);
            $siblingLocated = $siblingParameter !== null ? $this->nodeLocator->locate($workspaceName, $siblingReference, $dimensions) : null;
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            $site = $this->nodeLocator->select($located['site'], $dimensions);
            $parent = $this->requireNode($workspaceName, $located['nodeAggregateId'], trim($parentPath), 'Parent node not found: ');

            // the new node goes in front of $succeedingSiblingId (null: at the end), in one command
            $succeedingSiblingId = null;
            if ($siblingParameter !== null) {
                $sibling = $this->requireTargetInSite($workspaceName, $siblingLocated, $siblingReference, $siblingParameter, $site->getNodeName()->value, 'of the parent');
                if (!$this->crService->findParentNode($sibling->aggregateId, $workspaceName)?->aggregateId->equals($parent->aggregateId)) {
                    throw new BridgeException(400, sprintf('%s node %s is not a child of the parent node %s.', $siblingParameter, trim($siblingReference), trim($parentPath)), [], 'Bad Request');
                }
                $succeedingSiblingId = $siblingParameter === 'insertBefore'
                    ? $sibling->aggregateId->value
                    : $this->crService->getSubgraph($workspaceName)->findSucceedingSiblingNodes($sibling->aggregateId, FindSucceedingSiblingNodesFilter::create(pagination: ['limit' => 1]))->first()?->aggregateId->value;
            }

            $nodeTypeObject = $this->validator->creatableNodeType($nodeType);
            $this->validator->requireAllowedBelow($parent, $nodeTypeObject, $workspaceName);
            if ($nodeName !== '') {
                $safeName = strtolower(preg_replace('/[^a-z0-9-]/i', '-', $nodeName));
                try {
                    $name = NodeName::fromString($safeName);
                } catch (\InvalidArgumentException $e) {
                    throw new BridgeException(400, 'Invalid node name: ' . $nodeName, [], 'Bad Request');
                }
                $this->validator->requireNameFree($parent, $name, $workspaceName);
            } else {
                $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeTypeObject->name->value)) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            }
            $resolved = $this->validator->properties($nodeTypeObject, $properties, $workspaceName);

            $newNodeId = $this->crService->createNodeWithResolvedValues($workspaceName, $parent->aggregateId->value, $nodeTypeObject->name->value, $resolved['values'], $resolved['references'], $safeName, $succeedingSiblingId);

            $this->emitAfterEditorAccessWrite($this->crService->findNodeById($newNodeId->value, $workspaceName), 'New element added');
            return ['success' => true, 'node' => $this->serializeCreated($newNodeId, $workspaceName)];
        });
    }

    /**
     * createDocumentNode() with node aggregate ids, in a given site (null = default site).
     *
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function createDocumentNodeInSite(?string $site, string $workspaceName, string $parentNodeAggregateId, string $nodeType, array $properties = [], string $nodeName = '', string $insertBefore = '', string $insertAfter = '', array $dimensions = []): array
    {
        return $this->doCreateDocumentNode($site, $workspaceName, $parentNodeAggregateId, $nodeType, $properties, $nodeName, $insertBefore, $insertAfter, $dimensions, null);
    }

    /**
     * Creates a variant of a node in $dimensions (required), starting from the node as it exists in $sourceDimensions
     * (a JSON object string such as {"language":"en"}, empty for the default dimensions of the site). mode "copy"
     * copies properties and content; mode "empty" creates the variant without properties and content.
     *
     * @param array<string, string> $dimensions the dimensions to create the variant in
     * @return array{success: bool, mode: string, sourceDimensions: array<string, string>, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createNodeVariant(string $workspaceName, string $contextPath, string $sourceDimensions = '', string $mode = 'copy', array $dimensions = []): array
    {
        self::requireNodeReference(trim($contextPath));
        $source = self::parseSourceDimensions($sourceDimensions);
        // As on the REST bridge, failures of the content repository other than a refused privilege are let through.
        return $this->editorAccess(function () use ($workspaceName, $contextPath, $sourceDimensions, $source, $mode, $dimensions): array {
            // The node exists in the source dimensions, not (yet) in the target dimensions.
            $located = $this->nodeLocator->locate($workspaceName, $contextPath, $source ?? []);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            $this->requireEditPermissionForVariant($located['site'], $workspaceName, $located['nodeAggregateId'], $source ?? [], $mode);
            $result = $this->doCreateNodeVariant($located['site'], $workspaceName, $located['nodeAggregateId'], $sourceDimensions, $mode, $dimensions, trim($contextPath));
            // Editor access: the result keys of Neos 8, which also names the dimensions the variant was made from
            // (completed with the defaults of the node's site, which doCreateNodeVariant() selected)
            return [
                'success' => $result['success'],
                'mode' => $result['mode'],
                'sourceDimensions' => $this->crService->resolveDimensionSpacePoint($source ?? [])->coordinates,
                'node' => $result['node'],
            ];
        }, false);
    }

    /**
     * createNodeVariant() with the node aggregate id of a node in a given site (null = default site).
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function createNodeVariantInSite(?string $site, string $workspaceName, string $nodeAggregateId, string $sourceDimensions = '', string $mode = 'copy', array $dimensions = []): array
    {
        return $this->doCreateNodeVariant($site, $workspaceName, $nodeAggregateId, $sourceDimensions, $mode, $dimensions, null);
    }

    /**
     * @param array<string, string> $dimensions
     * @return array{success: bool, removedNodeAggregateId: string, removedFromDimensions?: array<string, string>, storedInDimensions?: array<string, string>}
     * @throws BridgeException
     */
    public function deleteNode(string $workspaceName, string $contextPath, array $dimensions = []): array
    {
        self::requireNodeReference(trim($contextPath));
        // As on the REST bridge, failures of the content repository other than a refused privilege are let through.
        return $this->editorAccess(function () use ($workspaceName, $contextPath, $dimensions): array {
            $located = $this->nodeLocator->locate($workspaceName, $contextPath, $dimensions);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            $this->nodeLocator->select($located['site'], $dimensions);
            $node = $this->requireNode($workspaceName, $located['nodeAggregateId'], trim($contextPath));
            $this->requireUntetheredNonSiteNode($node, trim($contextPath), 'removed', 'remove its parent instead');
            // before the review status of the page is written (the signal), so that a refused removal changes nothing
            $this->guard->requireEditPermission($node);

            $this->emitAfterEditorAccessWrite($node, 'Element removed');
            $this->crService->removeNode($workspaceName, $node->aggregateId->value);

            $result = [
                'success' => true,
                'removedNodeAggregateId' => $node->aggregateId->value,
            ];
            if ($this->crService->hasRequestedDimensions()) {
                $result['removedFromDimensions'] = $this->crService->getDefaultDimensionSpacePoint()->coordinates;
                $result['storedInDimensions'] = $node->originDimensionSpacePoint->coordinates;
            }
            return $result;
        }, false);
    }

    /**
     * deleteNode() with the node aggregate id of a node in a given site (null = default site).
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function deleteNodeInSite(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions = []): array
    {
        return $this->doDeleteNode($site, $workspaceName, $nodeAggregateId, $dimensions, null);
    }

    /**
     * Exactly one of $insertBefore, $insertAfter (node references of a sibling) and $newParentPath (node reference of
     * the new parent).
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, nodeAggregateId: string}
     * @throws BridgeException
     */
    public function moveNode(string $workspaceName, string $contextPath, string $insertBefore = '', string $insertAfter = '', string $newParentPath = '', array $dimensions = []): array
    {
        self::requireNodeReference(trim($contextPath));
        self::requireOneTarget($insertBefore, $insertAfter, $newParentPath);
        return $this->editorAccess(function () use ($workspaceName, $contextPath, $insertBefore, $insertAfter, $newParentPath, $dimensions): array {
            [$targetParameter, $targetReference] = $insertBefore !== '' ? ['insertBefore', $insertBefore] : ($insertAfter !== '' ? ['insertAfter', $insertAfter] : ['newParent', $newParentPath]);
            // locate() selects the site of a path reference, so every reference is located before the site of the call is selected
            $located = $this->nodeLocator->locate($workspaceName, $contextPath, $dimensions);
            $targetLocated = $this->nodeLocator->locate($workspaceName, $targetReference, $dimensions);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            $site = $this->nodeLocator->select($located['site'], $dimensions);
            $node = $this->requireNode($workspaceName, $located['nodeAggregateId'], trim($contextPath));
            $this->crService->requireNodeInRequestedDimensions($node);
            $this->requireUntetheredNonSiteNode($node, trim($contextPath), 'moved', 'move its parent instead');

            $target = $this->requireTargetInSite($workspaceName, $targetLocated, $targetReference, $targetParameter, $site->getNodeName()->value, 'of node ' . trim($contextPath));
            if ($targetParameter === 'newParent') {
                $newParent = $target;
                $sibling = null;
            } else {
                if ($target->aggregateId->equals($node->aggregateId)) {
                    throw new BridgeException(400, sprintf('A node cannot be moved next to itself: %s.', trim($contextPath)), [], 'Bad Request');
                }
                $newParent = $this->crService->findParentNode($target->aggregateId, $workspaceName);
                $sibling = $target;
                if ($newParent === null) {
                    throw new BridgeException(422, sprintf('%s node %s has no parent to move into.', $targetParameter, trim($targetReference)), [], 'Unprocessable Entity');
                }
            }
            $currentParent = $this->crService->findParentNode($node->aggregateId, $workspaceName);
            $parentChanges = $currentParent === null || !$currentParent->aggregateId->equals($newParent->aggregateId);
            if ($parentChanges) {
                $this->requireMoveInto($node, $newParent, $workspaceName, trim($contextPath));
            }

            $this->crService->moveNode(
                $workspaceName,
                $node->aggregateId->value,
                newParentId: $parentChanges || $sibling === null ? $newParent->aggregateId->value : null,
                newPrecedingSiblingId: $targetParameter === 'insertAfter' ? $sibling?->aggregateId->value : null,
                newSucceedingSiblingId: $targetParameter === 'insertBefore' ? $sibling?->aggregateId->value : null,
            );

            $this->emitAfterEditorAccessWrite($node, 'Element moved');
            return [
                'success' => true,
                'nodeAggregateId' => $node->aggregateId->value,
            ];
        });
    }

    /**
     * moveNode() with node aggregate ids, in a given site (null = default site).
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function moveNodeInSite(?string $site, string $workspaceName, string $nodeAggregateId, string $insertBefore = '', string $insertAfter = '', string $newParentId = '', array $dimensions = []): array
    {
        return $this->doMoveNode($site, $workspaceName, $nodeAggregateId, $insertBefore, $insertAfter, $newParentId, $dimensions, null);
    }

    /**
     * Sets one property. "_hidden" hides or shows the node; reference properties take node aggregate ids (a JSON
     * array for "references"); other values are converted to the type of the property.
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, nodeAggregateId: string, property: string, newValue: mixed}
     * @throws BridgeException
     */
    public function updateNodeProperty(string $workspaceName, string $contextPath, string $property, string $value, array $dimensions = []): array
    {
        self::requireNodeAndProperty(trim($contextPath), $property);
        return $this->editorAccess(function () use ($workspaceName, $contextPath, $property, $value, $dimensions): array {
            $located = $this->nodeLocator->locate($workspaceName, $contextPath, $dimensions);
            $this->nodeLocator->requireEditorAccessSite($located['site']);
            $this->nodeLocator->select($located['site'], $dimensions);
            $node = $this->requireNode($workspaceName, $located['nodeAggregateId'], trim($contextPath));
            $nodeAggregateId = $node->aggregateId->value;

            if ($property === '_hidden') {
                $hidden = strtolower($value) === 'true' || $value === '1';
                $this->crService->setNodeHidden($workspaceName, $nodeAggregateId, $hidden);
                $this->emitAfterEditorAccessWrite($node, "Property '_hidden' changed");
                return ['success' => true, 'nodeAggregateId' => $nodeAggregateId, 'property' => $property, 'newValue' => $hidden];
            }

            $this->crService->requireNodeInRequestedDimensions($node);
            $nodeType = $this->crService->getContentRepository()->getNodeTypeManager()->getNodeType($node->nodeTypeName);
            if ($nodeType === null) {
                throw new BridgeException(422, sprintf('The node type %s of node %s is unknown.', $node->nodeTypeName->value, trim($contextPath)), [], 'Unprocessable Entity');
            }

            $referenceKind = $this->crService->getReferenceKind($nodeType, $property);
            if ($referenceKind !== null) {
                $targetIds = $this->validator->referenceTargets($nodeType, $property, $value, $workspaceName);
                $this->crService->setNodeReferences($workspaceName, $nodeAggregateId, $property, $targetIds);
                $this->emitAfterEditorAccessWrite($node, "Property '{$property}' changed");
                return ['success' => true, 'nodeAggregateId' => $nodeAggregateId, 'property' => $property, 'newValue' => $referenceKind === 'reference' ? ($targetIds[0] ?? null) : $targetIds];
            }

            $resolvedValue = $this->validator->value($nodeType, $property, $value, $workspaceName);
            $this->crService->setNodeProperties($workspaceName, $nodeAggregateId, [$property => $resolvedValue]);
            $this->emitAfterEditorAccessWrite($node, "Property '{$property}' changed");
            return [
                'success' => true,
                'nodeAggregateId' => $nodeAggregateId,
                'property' => $property,
                'newValue' => $resolvedValue instanceof AssetInterface
                    ? 'asset,' . $this->persistenceManager->getIdentifierByObject($resolvedValue)
                    : $value,
            ];
        });
    }

    /**
     * updateNodeProperty() with the node aggregate id of a node in a given site (null = default site).
     *
     * @param array<string, string> $dimensions
     * @throws BridgeException
     */
    public function updateNodePropertyInSite(?string $site, string $workspaceName, string $nodeAggregateId, string $property, string $value, array $dimensions = []): array
    {
        return $this->doUpdateNodeProperty($site, $workspaceName, $nodeAggregateId, $property, $value, $dimensions, null);
    }

    // -------------------------------------------------------------------------
    // Operations
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     */
    private function doCreateContentNode(?string $site, string $workspaceName, string $parentId, string $nodeType, array $properties, array $dimensions, ?string $reference): array
    {
        self::requireParentAndNodeType($parentId, $nodeType);
        $this->nodeLocator->select($site, $dimensions);
        return $this->guarded(function () use ($workspaceName, $parentId, $nodeType, $properties, $reference): array {
            $parent = $this->requireNode($workspaceName, $parentId, $reference, 'Parent node not found: ');
            // the new node would be created in the requested dimensions below a parent that is only visible there
            // through a dimension fallback
            $this->crService->requireNodeInRequestedDimensions($parent, 'Parent node');

            $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
            $nodeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

            $newNodeId = $this->crService->createNode($workspaceName, $parentId, $nodeType, $properties, $nodeName);

            $newNode = $this->crService->findNodeById($newNodeId->value, $workspaceName);
            $subgraph = $this->crService->getSubgraph($workspaceName);

            return [
                'success' => true,
                'node' => $newNode !== null ? $this->crService->serializeNode($newNode, $subgraph) : ['nodeAggregateId' => $newNodeId->value],
            ];
        });
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     */
    private function doCreateDocumentNode(?string $site, string $workspaceName, string $parentId, string $nodeType, array $properties, string $nodeName, string $insertBefore, string $insertAfter, array $dimensions, ?string $reference): array
    {
        self::requireParentAndNodeType($parentId, $nodeType);
        $this->nodeLocator->select($site, $dimensions);
        return $this->guarded(function () use ($workspaceName, $parentId, $nodeType, $properties, $nodeName, $insertBefore, $insertAfter, $reference): array {
            $this->requireNode($workspaceName, $parentId, $reference, 'Parent node not found: ');

            if ($nodeName !== '') {
                $safeName = strtolower(preg_replace('/[^a-z0-9-]/i', '-', $nodeName));
            } else {
                $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
                $safeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
            }

            // For insertBefore, pass the target as succeedingSibling
            $succeedingSiblingId = $insertBefore !== '' ? $insertBefore : null;

            $newNodeId = $this->crService->createNode($workspaceName, $parentId, $nodeType, $properties, $safeName, $succeedingSiblingId);

            // For insertAfter, move the node after creation: $insertAfter becomes the preceding sibling
            if ($insertAfter !== '') {
                $this->crService->moveNode($workspaceName, $newNodeId->value, newPrecedingSiblingId: $insertAfter);
            }

            $newNode = $this->crService->findNodeById($newNodeId->value, $workspaceName);
            $subgraph = $this->crService->getSubgraph($workspaceName);

            $this->emitNodeMutated($newNode, 'New element added');

            return [
                'success' => true,
                'node' => $newNode !== null ? $this->crService->serializeNode($newNode, $subgraph) : ['nodeAggregateId' => $newNodeId->value],
            ];
        });
    }

    /**
     * @param array<string, string> $dimensions
     */
    private function doMoveNode(?string $site, string $workspaceName, string $nodeAggregateId, string $insertBefore, string $insertAfter, string $newParentId, array $dimensions, ?string $reference): array
    {
        self::requireNodeReference($nodeAggregateId);
        self::requireOneTarget($insertBefore, $insertAfter, $newParentId);
        $this->nodeLocator->select($site, $dimensions);
        return $this->guarded(function () use ($workspaceName, $nodeAggregateId, $insertBefore, $insertAfter, $newParentId, $reference): array {
            $node = $this->requireNode($workspaceName, $nodeAggregateId, $reference);

            if ($insertBefore !== '') {
                // insertBefore: the target becomes the succeeding sibling
                $this->crService->moveNode($workspaceName, $nodeAggregateId, newSucceedingSiblingId: $insertBefore);
            } elseif ($insertAfter !== '') {
                // insertAfter: the target becomes the preceding sibling
                $this->crService->moveNode($workspaceName, $nodeAggregateId, newPrecedingSiblingId: $insertAfter);
            } else {
                $this->crService->moveNode($workspaceName, $nodeAggregateId, newParentId: $newParentId);
            }

            $this->emitNodeMutated($node, 'Element moved');

            return [
                'success' => true,
                'nodeAggregateId' => $nodeAggregateId,
            ];
        });
    }

    /**
     * @param array<string, string> $dimensions
     */
    private function doUpdateNodeProperty(?string $site, string $workspaceName, string $nodeAggregateId, string $property, string $value, array $dimensions, ?string $reference): array
    {
        self::requireNodeAndProperty($nodeAggregateId, $property);
        $this->nodeLocator->select($site, $dimensions);
        return $this->guarded(function () use ($workspaceName, $nodeAggregateId, $property, $value, $reference): array {
            $node = $this->requireNode($workspaceName, $nodeAggregateId, $reference);

            // System properties with dedicated handlers
            if ($property === '_hidden') {
                $hidden = strtolower($value) === 'true' || $value === '1';
                $this->crService->setNodeHidden($workspaceName, $nodeAggregateId, $hidden);
                $this->emitNodeMutated($node, "Property '_hidden' changed");
                return [
                    'success' => true,
                    'nodeAggregateId' => $nodeAggregateId,
                    'property' => $property,
                    'newValue' => $hidden,
                ];
            }

            $nodeType = $this->crService->getContentRepository()->getNodeTypeManager()->getNodeType($node->nodeTypeName);
            $referenceKind = $nodeType !== null ? $this->crService->getReferenceKind($nodeType, $property) : null;

            // Reference types via SetNodeReferences
            if ($referenceKind !== null) {
                $targetIds = $this->crService->resolveReferenceTargets($nodeType, $property, $value, $workspaceName);
                $this->crService->setNodeReferences($workspaceName, $nodeAggregateId, $property, $targetIds);
                $this->emitNodeMutated($node, "Property '{$property}' changed");
                return [
                    'success' => true,
                    'nodeAggregateId' => $nodeAggregateId,
                    'property' => $property,
                    'newValue' => $referenceKind === 'reference' ? ($targetIds[0] ?? null) : $targetIds,
                ];
            }

            // Regular property: resolve the value type and set it
            $resolvedValue = $this->crService->resolvePropertyValue($node, $property, $value, $workspaceName);
            $this->crService->setNodeProperties($workspaceName, $nodeAggregateId, [$property => $resolvedValue]);

            $this->emitNodeMutated($node, "Property '{$property}' changed");

            return [
                'success' => true,
                'nodeAggregateId' => $nodeAggregateId,
                'property' => $property,
                'newValue' => $resolvedValue instanceof AssetInterface
                    ? 'asset,' . $this->persistenceManager->getIdentifierByObject($resolvedValue)
                    : $value,
            ];
        });
    }

    /**
     * Not guarded: failures of the content repository are not turned into a 500 BridgeException (REST bridge). A node
     * that is only visible in the requested dimensions through a dimension fallback is a 409, as for the other writes.
     *
     * @param array<string, string> $dimensions
     */
    private function doDeleteNode(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions, ?string $reference): array
    {
        self::requireNodeReference($nodeAggregateId);
        $this->nodeLocator->select($site, $dimensions);
        $node = $this->requireNode($workspaceName, $nodeAggregateId, $reference);
        try {
            $this->crService->requireNodeInRequestedDimensions($node);
        } catch (DimensionConflictException $e) {
            throw WriteFailure::toBridgeException($e);
        }

        $this->emitNodeMutated($node, 'Element removed');
        $this->crService->removeNode($workspaceName, $nodeAggregateId);

        $result = [
            'success' => true,
            'removedNodeAggregateId' => $nodeAggregateId,
        ];
        if ($this->crService->hasRequestedDimensions()) {
            $result['removedFromDimensions'] = $this->crService->getDefaultDimensionSpacePoint()->coordinates;
            $result['storedInDimensions'] = $node->originDimensionSpacePoint->coordinates;
        }
        return $result;
    }

    /**
     * Only dimension conflicts (their status) and invalid arguments (400) are turned into a BridgeException, other
     * failures of the content repository are let through (REST bridge).
     *
     * @param array<string, string> $dimensions
     */
    private function doCreateNodeVariant(?string $site, string $workspaceName, string $nodeAggregateId, string $sourceDimensions, string $mode, array $dimensions, ?string $reference): array
    {
        self::requireNodeReference($nodeAggregateId);
        $source = self::parseSourceDimensions($sourceDimensions);
        $this->nodeLocator->select($site, $dimensions);
        if ($reference !== null && !self::isValidNodeAggregateId($nodeAggregateId)) {
            throw new BridgeException(404, 'Node not found: ' . $reference, [], 'Not Found');
        }
        try {
            $node = $this->crService->createNodeVariant($workspaceName, $nodeAggregateId, $source, $mode);
            $this->emitNodeMutated($node, 'Variant created');

            return [
                'success' => true,
                'mode' => $mode,
                'node' => $this->crService->serializeNode($node, $this->crService->getSubgraph($workspaceName)),
            ];
        } catch (DimensionConflictException $e) {
            throw new BridgeException($e->getStatusCode(), $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            throw new BridgeException(400, $e->getMessage(), [], 'Bad Request');
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Runs a write of the REST bridge: a BridgeException passes, any other failure becomes the BridgeException that
     * fits its cause (see WriteFailure: 400 invalid input, 404 a target that does not exist, 409 a structure or
     * constraint violation or a dimension conflict, 500 anything else), with its message.
     *
     * @param callable(): array<string, mixed> $operation
     * @return array<string, mixed>
     * @throws BridgeException
     */
    private function guarded(callable $operation): array
    {
        try {
            return $operation();
        } catch (\Exception $e) {
            throw WriteFailure::toBridgeException($e);
        }
    }

    /**
     * The node in the selected site and dimensions. $reference is the node reference the caller passed (Editor
     * access): a node aggregate id that is not valid is then a node that is not found, and the 404 names the
     * reference. Without it (REST bridge) the id is used as given.
     *
     * @throws BridgeException 404
     */
    private function requireNode(string $workspaceName, string $nodeAggregateId, ?string $reference, string $notFoundPrefix = 'Node not found: '): Node
    {
        $notFound = new BridgeException(404, $notFoundPrefix . ($reference ?? $nodeAggregateId), [], 'Not Found');
        if ($reference !== null && !self::isValidNodeAggregateId($nodeAggregateId)) {
            throw $notFound;
        }
        $node = $this->crService->findNodeById($nodeAggregateId, $workspaceName);
        if ($node === null) {
            throw $notFound;
        }
        return $node;
    }

    private static function isValidNodeAggregateId(string $nodeAggregateId): bool
    {
        try {
            NodeAggregateId::fromString($nodeAggregateId);
            return true;
        } catch (\InvalidArgumentException $e) {
            return false;
        }
    }

    /**
     * @return array<string, string>|null
     * @throws BridgeException 400
     */
    private static function parseSourceDimensions(string $sourceDimensions): ?array
    {
        try {
            return DimensionSelection::parseArgument($sourceDimensions);
        } catch (InvalidDimensionsException $e) {
            throw new BridgeException(400, $e->getMessage(), [], 'Bad Request');
        }
    }

    /**
     * @throws BridgeException 400
     */
    private static function requireParentAndNodeType(string $parent, string $nodeType): void
    {
        if ($parent === '' || $nodeType === '') {
            throw new BridgeException(400, 'parentNodeAggregateId and nodeType are required', [], 'Bad Request');
        }
    }

    /**
     * @throws BridgeException 400
     */
    private static function requireNodeReference(string $node): void
    {
        if ($node === '') {
            throw new BridgeException(400, 'nodeAggregateId is required', [], 'Bad Request');
        }
    }

    /**
     * @throws BridgeException 400
     */
    private static function requireNodeAndProperty(string $node, string $property): void
    {
        if ($node === '' || $property === '') {
            throw new BridgeException(400, 'nodeAggregateId and property are required', [], 'Bad Request');
        }
    }

    /**
     * @throws BridgeException 400
     */
    private static function requireOneTarget(string $insertBefore, string $insertAfter, string $newParent): void
    {
        $provided = array_filter([$insertBefore, $insertAfter, $newParent], static fn (string $v): bool => $v !== '');
        if (count($provided) !== 1) {
            throw new BridgeException(400, 'Provide exactly one of insertBefore, insertAfter, or newParentId', [], 'Bad Request');
        }
    }

    // -------------------------------------------------------------------------
    // Editor access (contract methods)
    // -------------------------------------------------------------------------

    /**
     * Runs an operation of Editor access. A refused privilege of the content repository becomes Flow's
     * AccessDeniedException (EditorAccessGuard), a dimension conflict a BridgeException with its status, and (with
     * $wrapUnexpected, as guarded() does on the REST bridge) any other failure a 500 BridgeException.
     *
     * Every operation validates its input before its first command (see WriteValidator): the content repository
     * commits each command at once, so an operation never commits part of its commands and then fails a check.
     *
     * @param callable(): array<string, mixed> $operation
     * @return array<string, mixed>
     * @throws BridgeException|AccessDeniedException
     */
    private function editorAccess(callable $operation, bool $wrapUnexpected = true): array
    {
        return $this->guard->run(function () use ($operation, $wrapUnexpected): array {
            try {
                return $operation();
            } catch (BridgeException|AccessDenied|AccessDeniedException $e) {
                throw $e;
            } catch (DimensionConflictException $e) {
                throw new BridgeException($e->getStatusCode(), $e->getMessage());
            } catch (\Exception $e) {
                if (!$wrapUnexpected) {
                    throw $e;
                }
                throw new BridgeException(500, $e->getMessage(), [], 'Internal Server Error');
            }
        });
    }

    /**
     * The node a sibling or new-parent reference stands for, in the site of the call: a node of another site (by its
     * path, or found below another site node) is refused, it would move or create a node into that site.
     *
     * @param array{site: string|null, nodeAggregateId: string} $located
     * @throws BridgeException 400 other site, 404 not found
     */
    private function requireTargetInSite(string $workspaceName, array $located, string $reference, string $parameter, string $siteNodeName, string $whose): Node
    {
        $otherSite = fn (string $site): BridgeException => new BridgeException(400, sprintf(
            "%s node %s is in site '%s', not in site '%s' %s. Nodes cannot be placed in another site.",
            $parameter,
            trim($reference),
            $site,
            $siteNodeName,
            $whose
        ), [], 'Bad Request');
        if ($located['site'] !== null && $located['site'] !== $siteNodeName) {
            throw $otherSite($located['site']);
        }
        $target = $this->requireNode($workspaceName, $located['nodeAggregateId'], trim($reference), $parameter . ' node not found: ');
        $targetSite = $this->crService->getSubgraph($workspaceName)->findClosestNode($target->aggregateId, FindClosestNodeFilter::create(nodeTypes: 'Neos.Neos:Site'));
        if ($targetSite !== null && $targetSite->name?->value !== $siteNodeName) {
            throw $otherSite((string)$targetSite->name?->value);
        }
        return $target;
    }

    /**
     * @throws BridgeException 422 for a tethered node or a site node
     */
    private function requireUntetheredNonSiteNode(Node $node, string $reference, string $what, string $instead): void
    {
        if ($node->classification->isTethered()) {
            throw new BridgeException(422, sprintf('Node %s is a tethered node (created together with its parent) and cannot be %s; %s.', $reference, $what, $instead), [], 'Unprocessable Entity');
        }
        $nodeType = $this->crService->getContentRepository()->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($node->classification->isRoot() || $nodeType?->isOfType('Neos.Neos:Site')) {
            throw new BridgeException(422, sprintf('Node %s is a site node and cannot be %s.', $reference, $what), [], 'Unprocessable Entity');
        }
    }

    /**
     * What moving $node into another parent requires: not below itself, the node type constraints of the new parent,
     * a free node name there, the new parent in all dimensions of the node, and the editor's permission to edit the
     * new parent (Neos itself only checks the moved node).
     *
     * @throws BridgeException|AccessDeniedException
     */
    private function requireMoveInto(Node $node, Node $newParent, string $workspaceName, string $reference): void
    {
        $isBelowItself = $newParent->aggregateId->equals($node->aggregateId);
        foreach ($this->crService->findAncestorNodes($newParent->aggregateId, $workspaceName) as $ancestor) {
            $isBelowItself = $isBelowItself || $ancestor->aggregateId->equals($node->aggregateId);
        }
        if ($isBelowItself) {
            throw new BridgeException(422, sprintf('Node %s cannot be moved into itself or below itself.', $reference), [], 'Unprocessable Entity');
        }
        $nodeType = $this->crService->getContentRepository()->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($nodeType !== null) {
            $this->validator->requireAllowedBelow($newParent, $nodeType, $workspaceName);
        }
        if ($node->name !== null) {
            $this->validator->requireNameFree($newParent, $node->name, $workspaceName, $node->aggregateId);
        }
        $contentGraph = $this->crService->getContentRepository()->getContentGraph(WorkspaceName::fromString($workspaceName));
        $nodeAggregate = $contentGraph->findNodeAggregateById($node->aggregateId);
        $parentAggregate = $contentGraph->findNodeAggregateById($newParent->aggregateId);
        foreach ($nodeAggregate?->coveredDimensionSpacePoints ?? [] as $dimensionSpacePoint) {
            if ($parentAggregate === null || !$parentAggregate->coversDimensionSpacePoint($dimensionSpacePoint)) {
                throw new BridgeException(409, sprintf(
                    'Node %s exists in %s, where the new parent %s does not exist. Create the variant of the new parent first.',
                    $reference,
                    json_encode($dimensionSpacePoint->coordinates),
                    $this->validator->path($newParent, $workspaceName)
                ), [], 'Conflict');
            }
        }
        $this->guard->requireEditPermission($newParent);
    }

    /**
     * Mode "copy" makes a variant of the node and of the content below it, one command each: the editor must be
     * allowed to edit all of them, checked before the first command. The rest is left to doCreateNodeVariant(), whose
     * checks come before its first command.
     *
     * @param array<string, string> $sourceDimensions
     * @throws AccessDeniedException|BridgeException
     */
    private function requireEditPermissionForVariant(?string $site, string $workspaceName, string $nodeAggregateId, array $sourceDimensions, string $mode): void
    {
        if (!self::isValidNodeAggregateId($nodeAggregateId)) {
            return;
        }
        $this->nodeLocator->select($site, $sourceDimensions);
        $node = $this->crService->findNodeById($nodeAggregateId, $workspaceName);
        if ($node === null) {
            return;
        }
        $this->guard->requireEditPermission($node);
        if ($mode !== 'copy') {
            return;
        }
        $nodeTypeManager = $this->crService->getContentRepository()->getNodeTypeManager();
        $pending = [$node];
        while (($current = array_shift($pending)) !== null) {
            foreach ($this->crService->findChildNodes($current->aggregateId, $workspaceName) as $child) {
                if ($nodeTypeManager->getNodeType($child->nodeTypeName)?->isOfType('Neos.Neos:Document')) {
                    continue;
                }
                $this->guard->requireEditPermission($child);
                $pending[] = $child;
            }
        }
    }

    /**
     * Editor access: the change itself is complete when the signal is emitted. A failure of a slot (the review status
     * of the page is a command of its own) does not turn the completed change into a failed call; it is logged.
     */
    private function emitAfterEditorAccessWrite(?Node $node, string $changeDescription): void
    {
        try {
            $this->emitNodeMutated($node, $changeDescription);
        } catch (\Throwable $exception) {
            $this->logger->warning(sprintf('Editor access: the change "%s" of node %s was made, but a slot of nodeMutated failed: %s', $changeDescription, $node?->aggregateId->value ?? '?', $exception->getMessage()), ['exception' => $exception]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCreated(NodeAggregateId $newNodeId, string $workspaceName): array
    {
        $newNode = $this->crService->findNodeById($newNodeId->value, $workspaceName);
        return $newNode !== null ? $this->crService->serializeNode($newNode, $this->crService->getSubgraph($workspaceName)) : ['nodeAggregateId' => $newNodeId->value];
    }

    // -------------------------------------------------------------------------
    // Signals
    // -------------------------------------------------------------------------

    /**
     * Signal emitted after a content node is mutated through the REST bridge or Editor access.
     *
     * @Flow\Signal
     */
    protected function emitNodeMutated(?Node $node, string $changeDescription): void
    {
    }
}
