<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\NodeTemplate;
use Neos\ContentRepository\Domain\Model\NodeType;
use Neos\ContentRepository\Domain\Service\NodeTypeManager;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;
use UpAssist\Neos\Mcp\Service\NodePropertyResolutionException;
use UpAssist\Neos\Mcp\Service\NodePropertyResolver;

/**
 * Write operations on content nodes. Used by the REST bridge ("Developer access") and by the
 * MCP tools ("Editor access"). Every input is an explicit argument: the workspace name and the
 * requested dimensions (dimension name => preset name, [] = default dimensions). Callers must pass
 * an existing workspace: this service does not check it, and an unknown name is created implicitly
 * by Neos 8's ContextFactory (as the REST bridge always behaved). Failures are thrown as BridgeException, carrying
 * the HTTP status code of the REST bridge.
 *
 * Each mutation emits the "nodeMutated" signal, which marks the page for review.
 *
 * @Flow\Scope("singleton")
 */
class ContentWriteService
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
     * @var NodeTypeManager
     */
    protected $nodeTypeManager;

    /**
     * @Flow\Inject
     * @var NodePropertyResolver
     */
    protected $nodePropertyResolver;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @param array<string, string> $dimensions
     * @return array{success: bool, contextPath: string, property: string, newValue: string}
     * @throws BridgeException
     */
    public function updateNodeProperty(string $workspaceName, string $contextPath, string $property, string $value, array $dimensions = []): array
    {
        if ($contextPath === '' || $property === '') {
            throw new BridgeException(400, 'contextPath and property are required', [], 'Bad Request');
        }

        // Extract node path from context path (strip @workspace)
        $nodePath = preg_replace('/@.*$/', '', $contextPath);
        $context = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $node = $this->nodeLocator->findNode($context, $contextPath);

        if ($node === null) {
            throw new BridgeException(404, 'Node not found: ' . $nodePath, [], 'Not Found');
        }

        $this->nodeLocator->requireNodeInRequestedDimensions($node, $dimensions);

        $propertyType = $node->getNodeType()->getPropertyType($property);
        $resolvedValue = $this->resolveProperty($context, $propertyType, $value);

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

        return [
            'success' => true,
            'contextPath' => $node->getContextPath(),
            'property' => $property,
            'newValue' => $displayValue,
        ];
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @return array{success: bool, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createContentNode(string $workspaceName, string $parentPath, string $nodeType, array $properties = [], array $dimensions = []): array
    {
        if ($parentPath === '' || $nodeType === '') {
            throw new BridgeException(400, 'parentPath and nodeType are required', [], 'Bad Request');
        }

        $context = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $parentNode = $this->nodeLocator->findNode($context, $parentPath);

        if ($parentNode === null) {
            throw new BridgeException(404, 'Parent node not found: ' . $parentPath, [], 'Not Found');
        }
        $this->nodeLocator->requireNodeInRequestedDimensions($parentNode, $dimensions, 'Parent node');

        $nodeTypeObject = $this->nodeTypeManager->getNodeType($nodeType);
        $this->requireNodeTypeAllowedIn($parentNode, $nodeTypeObject);
        $template = new NodeTemplate();
        $template->setNodeType($nodeTypeObject);

        $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
        $nodeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $template->setName($nodeName);

        foreach ($properties as $key => $value) {
            $propertyType = $nodeTypeObject->getPropertyType($key);
            $template->setProperty($key, $this->resolveProperty($context, $propertyType, $value));
        }

        $newNode = $parentNode->createNodeFromTemplate($template);
        $this->persistenceManager->persistAll();

        return [
            'success' => true,
            'node' => $this->nodeSerializer->serializeNode($newNode),
        ];
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, string> $dimensions
     * @return array{success: bool, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createDocumentNode(
        string $workspaceName,
        string $parentPath,
        string $nodeType,
        array $properties = [],
        string $nodeName = '',
        string $insertBefore = '',
        string $insertAfter = '',
        array $dimensions = []
    ): array {
        if ($parentPath === '' || $nodeType === '') {
            throw new BridgeException(400, 'parentPath and nodeType are required', [], 'Bad Request');
        }

        $context = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $parentNode = $this->nodeLocator->findNode($context, $parentPath);

        if ($parentNode === null) {
            throw new BridgeException(404, 'Parent node not found: ' . $parentPath, [], 'Not Found');
        }
        $this->nodeLocator->requireNodeInRequestedDimensions($parentNode, $dimensions, 'Parent node');

        // The sibling decides where the new node ends up, so it is resolved before anything is created
        $sibling = null;
        if ($insertBefore !== '' || $insertAfter !== '') {
            $siblingParameter = $insertBefore !== '' ? 'insertBefore' : 'insertAfter';
            $siblingContextPath = $insertBefore !== '' ? $insertBefore : $insertAfter;
            $sibling = $this->nodeLocator->findNode($context, $siblingContextPath);
            if ($sibling === null) {
                throw new BridgeException(404, $siblingParameter . ' node not found: ' . $siblingContextPath, [], 'Not Found');
            }
            $this->nodeLocator->requireNodeInRequestedDimensions($sibling, $dimensions, 'Sibling node');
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
            $template->setProperty($key, $this->resolveProperty($context, $propertyType, $value));
        }

        $newNode = $parentNode->createNodeFromTemplate($template);

        if ($sibling !== null && $insertBefore !== '') {
            $newNode->moveBefore($sibling);
        } elseif ($sibling !== null) {
            $newNode->moveAfter($sibling);
        }

        $this->emitNodeMutated($newNode, 'New element added');
        $this->persistenceManager->persistAll();

        return [
            'success' => true,
            'node' => $this->nodeSerializer->serializeNode($newNode),
        ];
    }

    /**
     * @param array<string, string> $dimensions
     * @return array{success: bool, contextPath: string}
     * @throws BridgeException
     */
    public function moveNode(
        string $workspaceName,
        string $contextPath,
        string $insertBefore = '',
        string $insertAfter = '',
        string $newParentPath = '',
        array $dimensions = []
    ): array {
        if ($contextPath === '') {
            throw new BridgeException(400, 'contextPath is required', [], 'Bad Request');
        }
        $provided = array_filter([$insertBefore, $insertAfter, $newParentPath], fn($v) => $v !== '');
        if (count($provided) !== 1) {
            throw new BridgeException(400, 'Provide exactly one of insertBefore, insertAfter, or newParentPath', [], 'Bad Request');
        }

        $nodePath = preg_replace('/@.*$/', '', $contextPath);
        $context = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $node = $this->nodeLocator->findNode($context, $contextPath);

        if ($node === null) {
            throw new BridgeException(404, 'Node not found: ' . $nodePath, [], 'Not Found');
        }
        $this->nodeLocator->requireNodeInRequestedDimensions($node, $dimensions);

        if ($insertBefore !== '') {
            $ref = $this->nodeLocator->findNode($context, $insertBefore);
            if ($ref === null) {
                throw new BridgeException(404, 'insertBefore node not found: ' . $insertBefore, [], 'Not Found');
            }
            $this->nodeLocator->requireNodeInRequestedDimensions($ref, $dimensions, 'Reference node');
            $this->requireNodeTypeAllowedInNewParent($node, $ref->getParent());
            $node->moveBefore($ref);
        } elseif ($insertAfter !== '') {
            $ref = $this->nodeLocator->findNode($context, $insertAfter);
            if ($ref === null) {
                throw new BridgeException(404, 'insertAfter node not found: ' . $insertAfter, [], 'Not Found');
            }
            $this->nodeLocator->requireNodeInRequestedDimensions($ref, $dimensions, 'Reference node');
            $this->requireNodeTypeAllowedInNewParent($node, $ref->getParent());
            $node->moveAfter($ref);
        } else {
            $ref = $this->nodeLocator->findNode($context, $newParentPath);
            if ($ref === null) {
                throw new BridgeException(404, 'newParentPath node not found: ' . $newParentPath, [], 'Not Found');
            }
            $this->nodeLocator->requireNodeInRequestedDimensions($ref, $dimensions, 'Target parent');
            $this->requireNodeTypeAllowedInNewParent($node, $ref);
            $node->moveInto($ref);
        }

        $this->emitNodeMutated($node, 'Element moved');
        $this->persistenceManager->persistAll();

        return [
            'success' => true,
            'contextPath' => $node->getContextPath(),
        ];
    }

    /**
     * @param array<string, string> $dimensions
     * @return array{success: bool, removedContextPath: string}
     * @throws BridgeException
     */
    public function deleteNode(string $workspaceName, string $contextPath, array $dimensions = []): array
    {
        if ($contextPath === '') {
            throw new BridgeException(400, 'contextPath is required', [], 'Bad Request');
        }

        $nodePath = preg_replace('/@.*$/', '', $contextPath);
        $context = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $node = $this->nodeLocator->findNode($context, $contextPath);

        if ($node === null) {
            throw new BridgeException(404, 'Node not found: ' . $nodePath, [], 'Not Found');
        }

        $this->nodeLocator->requireNodeInRequestedDimensions($node, $dimensions);

        $this->emitNodeMutated($node, 'Element removed');
        $node->remove();
        $this->persistenceManager->persistAll();

        return [
            'success' => true,
            'removedContextPath' => $contextPath,
        ];
    }

    /**
     * Creates a variant of a node in $dimensions (required), starting from the node as it exists
     * in $sourceDimensions (a JSON object string or empty for the default dimensions).
     * mode "copy" copies properties and content; mode "empty" creates the variant without
     * properties and content (auto-created child nodes are kept, empty).
     *
     * @param array<string, string> $dimensions the dimensions to create the variant in
     * @return array{success: bool, mode: string, sourceDimensions: array<string, string>, node: array<string, mixed>}
     * @throws BridgeException
     */
    public function createNodeVariant(
        string $workspaceName,
        string $contextPath,
        string $sourceDimensions = '',
        string $mode = 'copy',
        array $dimensions = []
    ): array {
        if ($contextPath === '') {
            throw new BridgeException(400, 'contextPath is required', [], 'Bad Request');
        }
        if ($dimensions === []) {
            throw new BridgeException(400, 'dimensions is required: the dimensions to create the variant in', [], 'Bad Request');
        }
        if (!in_array($mode, ['copy', 'empty'], true)) {
            throw new BridgeException(400, 'mode must be "copy" or "empty"', [], 'Bad Request');
        }

        $selection = $this->nodeLocator->dimensionSelection();
        try {
            $source = $selection->parse($sourceDimensions) ?? $selection->defaults();
        } catch (InvalidDimensionsException $e) {
            throw new BridgeException(400, $e->getMessage(), [], 'Bad Request');
        }
        $nodePath = preg_replace('/@.*$/', '', $contextPath);

        $sourceNode = $this->nodeLocator->findNode($this->nodeLocator->createContext($workspaceName, $source), $contextPath);
        if ($sourceNode === null) {
            throw new BridgeException(404, sprintf('Node %s not found in %s', $nodePath, json_encode($source)), [], 'Not Found');
        }
        $nodePath = $sourceNode->getPath();

        $targetContext = $this->nodeLocator->createContext($workspaceName, $dimensions);
        $existing = $targetContext->getNode($nodePath);
        if ($existing !== null && !$this->nodeLocator->nodeDimensionInfo($existing)['fallback']) {
            throw new BridgeException(409, sprintf('Node %s already exists in %s', $nodePath, json_encode($dimensions)), [], 'Conflict');
        }
        $parent = $sourceNode->getParent();
        if ($parent !== null && $targetContext->getNode($parent->getPath()) === null) {
            throw new BridgeException(409, sprintf(
                'Parent %s does not exist in %s. Create the variant of the parent first.',
                $parent->getPath(),
                json_encode($dimensions)
            ), [], 'Conflict');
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

        return [
            'success' => true,
            'mode' => $mode,
            'sourceDimensions' => $source,
            'node' => $this->nodeSerializer->serializeNode($newNode),
        ];
    }

    /**
     * @throws BridgeException
     */
    private function resolveProperty(\Neos\ContentRepository\Domain\Service\Context $context, ?string $propertyType, mixed $value): mixed
    {
        try {
            return $this->nodePropertyResolver->resolve($context, $propertyType, $value);
        } catch (NodePropertyResolutionException $e) {
            throw new BridgeException($e->getStatusCode(), $e->getMessage());
        }
    }

    /**
     * Neos 8 does not check the node type constraints in createNodeFromTemplate() and the
     * move methods, the Neos UI does it before. The bridge has to do the same, otherwise
     * nodes end up where an editor could never put them (e.g. a page type that is only
     * allowed inside of a certain collection).
     *
     * @throws BridgeException 422
     */
    private function requireNodeTypeAllowedIn(NodeInterface $parentNode, NodeType $nodeType): void
    {
        if ($parentNode->isNodeTypeAllowedAsChildNode($nodeType)) {
            return;
        }
        throw new BridgeException(422, sprintf(
            'Node type %s is not allowed in %s (%s), see the constraints of the node types.',
            $nodeType->getName(),
            $parentNode->getPath(),
            $parentNode->getNodeType()->getName()
        ), [], 'Unprocessable Entity');
    }

    /**
     * Reordering inside of the same parent stays possible, even for nodes that were created
     * before a constraint was added.
     *
     * @throws BridgeException 422
     */
    private function requireNodeTypeAllowedInNewParent(NodeInterface $node, NodeInterface $newParentNode): void
    {
        if ($newParentNode->getPath() === $node->getParentPath()) {
            return;
        }
        $this->requireNodeTypeAllowedIn($newParentNode, $node->getNodeType());
    }

    /**
     * Signal emitted after a content node is mutated via MCP.
     *
     * @Flow\Signal
     */
    protected function emitNodeMutated(NodeInterface $node, string $changeDescription): void
    {
    }
}
