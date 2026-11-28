<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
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
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @return array{success: bool, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createContentNode(string $workspaceName, string $parentPath, string $nodeType, array $properties = [], array $dimensions = []): array
    {
        self::requireParentAndNodeType(trim($parentPath), $nodeType);
        $parent = $this->nodeLocator->locate($workspaceName, $parentPath, $dimensions);
        $this->nodeLocator->requireEditorAccessSite($parent['site']);
        return $this->doCreateContentNode($parent['site'], $workspaceName, $parent['nodeAggregateId'], $nodeType, $properties, $dimensions, trim($parentPath));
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
        $parent = $this->nodeLocator->locate($workspaceName, $parentPath, $dimensions);
        $this->nodeLocator->requireEditorAccessSite($parent['site']);
        return $this->doCreateDocumentNode(
            $parent['site'],
            $workspaceName,
            $parent['nodeAggregateId'],
            $nodeType,
            $properties,
            $nodeName,
            $this->locateId($workspaceName, $insertBefore, $dimensions),
            $this->locateId($workspaceName, $insertAfter, $dimensions),
            $dimensions,
            trim($parentPath)
        );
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
        // The node exists in the source dimensions, not (yet) in the target dimensions.
        $located = $this->nodeLocator->locate($workspaceName, $contextPath, $source ?? []);
        $this->nodeLocator->requireEditorAccessSite($located['site']);
        $result = $this->doCreateNodeVariant($located['site'], $workspaceName, $located['nodeAggregateId'], $sourceDimensions, $mode, $dimensions, trim($contextPath));
        // Editor access: the result keys of Neos 8, which also names the dimensions the variant was made from (completed
        // with the defaults of the node's site, which doCreateNodeVariant() selected)
        return [
            'success' => $result['success'],
            'mode' => $result['mode'],
            'sourceDimensions' => $this->crService->resolveDimensionSpacePoint($source ?? [])->coordinates,
            'node' => $result['node'],
        ];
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
        $located = $this->nodeLocator->locate($workspaceName, $contextPath, $dimensions);
        $this->nodeLocator->requireEditorAccessSite($located['site']);
        return $this->doDeleteNode($located['site'], $workspaceName, $located['nodeAggregateId'], $dimensions, trim($contextPath));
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
        $located = $this->nodeLocator->locate($workspaceName, $contextPath, $dimensions);
        $this->nodeLocator->requireEditorAccessSite($located['site']);
        return $this->doMoveNode(
            $located['site'],
            $workspaceName,
            $located['nodeAggregateId'],
            $this->locateId($workspaceName, $insertBefore, $dimensions),
            $this->locateId($workspaceName, $insertAfter, $dimensions),
            $this->locateId($workspaceName, $newParentPath, $dimensions),
            $dimensions,
            trim($contextPath)
        );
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
        $located = $this->nodeLocator->locate($workspaceName, $contextPath, $dimensions);
        $this->nodeLocator->requireEditorAccessSite($located['site']);
        return $this->doUpdateNodeProperty($located['site'], $workspaceName, $located['nodeAggregateId'], $property, $value, $dimensions, trim($contextPath));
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
            $this->requireNode($workspaceName, $parentId, $reference, 'Parent node not found: ');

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
     * Not guarded: failures of the content repository are not turned into a 500 BridgeException (REST bridge).
     *
     * @param array<string, string> $dimensions
     */
    private function doDeleteNode(?string $site, string $workspaceName, string $nodeAggregateId, array $dimensions, ?string $reference): array
    {
        self::requireNodeReference($nodeAggregateId);
        $this->nodeLocator->select($site, $dimensions);
        $node = $this->requireNode($workspaceName, $nodeAggregateId, $reference);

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
     * Runs a write as the REST bridge did: a dimension conflict answers with its status, a BridgeException passes,
     * any other failure is a 500 with its message.
     *
     * @param callable(): array<string, mixed> $operation
     * @return array<string, mixed>
     * @throws BridgeException
     */
    private function guarded(callable $operation): array
    {
        try {
            return $operation();
        } catch (BridgeException $e) {
            throw $e;
        } catch (DimensionConflictException $e) {
            throw new BridgeException($e->getStatusCode(), $e->getMessage());
        } catch (\Exception $e) {
            throw new BridgeException(500, $e->getMessage(), [], 'Internal Server Error');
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

    /**
     * The node aggregate id of a node reference ('' stays '').
     *
     * @param array<string, string> $dimensions
     */
    private function locateId(string $workspaceName, string $reference, array $dimensions): string
    {
        if (trim($reference) === '') {
            return '';
        }
        return $this->nodeLocator->locate($workspaceName, $reference, $dimensions)['nodeAggregateId'];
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
