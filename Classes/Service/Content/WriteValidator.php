<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\NodeType\ConstraintCheck;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\Link\Link;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * Neos 9, Editor access only: the checks a write of ContentWriteService makes before its first command. The content
 * repository commits every command at once, so whatever it would refuse is refused here first, with a clear message
 * and the status the Neos 8 line answers with: 400 invalid input, 404 a node, asset or reference target that does not
 * exist, 409 a node name that is taken, 422 a node type constraint (or a reference constraint) that is not met.
 *
 * The checks follow those of the content repository's command handlers (Neos 9.0 to 9.2): node types that exist and
 * are not abstract, the constraints of the parent and, for a tethered parent, of the grandparent, declared properties
 * whose values match the declared type, references whose targets exist in the subgraph, are no root node and meet the
 * reference's constraints, node names that are not covered yet.
 *
 * Works in the site, dimensions and workspace the caller selected (ContentRepositoryService).
 *
 * @Flow\Scope("singleton")
 */
class WriteValidator
{
    private const INTEGER_PATTERN = '/^[+-]?\d+$/';

    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $crService;

    /**
     * @Flow\Inject
     * @var AssetRepository
     */
    protected $assetRepository;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * A node type that can be created.
     *
     * @throws BridgeException 400 unknown, 422 abstract or a root node type
     */
    public function creatableNodeType(string $nodeTypeName): NodeType
    {
        $nodeType = null;
        try {
            $nodeType = $this->crService->getContentRepository()->getNodeTypeManager()->getNodeType($nodeTypeName);
        } catch (\InvalidArgumentException $e) {
            // not a valid node type name
        }
        if ($nodeType === null) {
            throw new BridgeException(400, 'Unknown node type: ' . $nodeTypeName, [], 'Bad Request');
        }
        if ($nodeType->isAbstract()) {
            throw self::unprocessable(sprintf('Node type %s is abstract and cannot be created.', $nodeType->name->value));
        }
        if ($nodeType->isOfType(NodeTypeName::ROOT_NODE_TYPE_NAME)) {
            throw self::unprocessable(sprintf('Node type %s is a root node type and cannot be created.', $nodeType->name->value));
        }
        return $nodeType;
    }

    /**
     * The node type constraints a node of $nodeType must meet below $parent: those of the parent's node type (unless
     * the parent is tethered) and, if the parent is a tethered child node, those its parent declares for it.
     *
     * @throws BridgeException 422
     */
    public function requireAllowedBelow(Node $parent, NodeType $nodeType, string $workspaceName): void
    {
        $contentRepository = $this->crService->getContentRepository();
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $notAllowed = fn (): BridgeException => self::unprocessable(sprintf(
            'Node type %s is not allowed in %s (%s), see the constraints of the node types.',
            $nodeType->name->value,
            $this->path($parent, $workspaceName),
            $parent->nodeTypeName->value
        ));
        if (!$parent->classification->isTethered()) {
            $parentNodeType = $nodeTypeManager->getNodeType($parent->nodeTypeName);
            if ($parentNodeType !== null && !$parentNodeType->allowsChildNodeType($nodeType)) {
                throw $notAllowed();
            }
        }
        if ($parent->name === null) {
            return;
        }
        $contentGraph = $contentRepository->getContentGraph(WorkspaceName::fromString($workspaceName));
        foreach ($contentGraph->findParentNodeAggregates($parent->aggregateId) as $grandParent) {
            $grandParentNodeType = $nodeTypeManager->getNodeType($grandParent->nodeTypeName);
            if (
                $grandParentNodeType !== null
                && $grandParentNodeType->tetheredNodeTypeDefinitions->contain($parent->name)
                && !$nodeTypeManager->isNodeTypeAllowedAsChildToTetheredNode($grandParentNodeType->name, $parent->name, $nodeType->name)
            ) {
                throw $notAllowed();
            }
        }
    }

    /**
     * A node name that no child of $parent has, in any dimension, and that is not the name of a tethered child of the
     * parent's node type. $except: the node that is moved (it may keep its own name).
     *
     * @throws BridgeException 409
     */
    public function requireNameFree(Node $parent, NodeName $nodeName, string $workspaceName, ?NodeAggregateId $except = null): void
    {
        $contentRepository = $this->crService->getContentRepository();
        $existing = $contentRepository->getContentGraph(WorkspaceName::fromString($workspaceName))->findChildNodeAggregateByName($parent->aggregateId, $nodeName);
        $parentNodeType = $contentRepository->getNodeTypeManager()->getNodeType($parent->nodeTypeName);
        $tethered = $parentNodeType !== null && $parentNodeType->tetheredNodeTypeDefinitions->contain($nodeName);
        if (($existing !== null && ($except === null || !$existing->nodeAggregateId->equals($except))) || $tethered) {
            throw new BridgeException(409, sprintf("A node named '%s' already exists below %s.", $nodeName->value, $this->path($parent, $workspaceName)), [], 'Conflict');
        }
    }

    /**
     * Resolves and checks the properties of a node to create or change: regular properties as the values to write,
     * references as the node aggregate ids of their targets.
     *
     * @param array<string, mixed> $rawProperties property name => value as the tool passed it
     * @return array{values: array<string, mixed>, references: array<string, list<string>>}
     * @throws BridgeException
     */
    public function properties(NodeType $nodeType, array $rawProperties, string $workspaceName): array
    {
        $values = [];
        $references = [];
        foreach ($rawProperties as $name => $rawValue) {
            $name = (string)$name;
            if ($this->crService->getReferenceKind($nodeType, $name) !== null) {
                $references[$name] = $this->referenceTargets($nodeType, $name, $rawValue, $workspaceName);
                continue;
            }
            $values[$name] = $this->value($nodeType, $name, $rawValue, $workspaceName);
        }
        return ['values' => $values, 'references' => $references];
    }

    /**
     * The value to write for a regular property, converted to the declared type: numbers for integer and float
     * properties (also when passed as a string), null to clear an image, asset, date, link or array property (an empty
     * string or "null").
     *
     * @throws BridgeException 400 invalid value or unknown property, 404 unknown asset or link target, 422 wrong kind of asset
     */
    public function value(NodeType $nodeType, string $propertyName, mixed $rawValue, string $workspaceName): mixed
    {
        if (!$nodeType->hasProperty($propertyName)) {
            throw self::badRequest(sprintf("%s has no property '%s'.", $nodeType->name->value, $propertyName));
        }
        $declaration = ltrim($nodeType->getPropertyType($propertyName), '\\');
        $expected = fn (string $what): BridgeException => self::badRequest(sprintf(
            "Property '%s' of %s expects %s, got %s.",
            $propertyName,
            $nodeType->name->value,
            $what,
            self::describe($rawValue)
        ));

        if ($declaration === 'string') {
            if (is_string($rawValue) || $rawValue === null) {
                return $rawValue;
            }
            if (is_int($rawValue) || is_float($rawValue)) {
                return (string)$rawValue;
            }
            throw $expected('a string');
        }
        if (self::isEmpty($rawValue)) {
            return null;
        }
        if ($declaration === 'integer' || $declaration === 'int') {
            if (is_int($rawValue)) {
                return $rawValue;
            }
            if (is_float($rawValue) && floor($rawValue) === $rawValue && abs($rawValue) < PHP_INT_MAX) {
                return (int)$rawValue;
            }
            if (is_string($rawValue) && preg_match(self::INTEGER_PATTERN, trim($rawValue)) === 1) {
                return (int)trim($rawValue);
            }
            throw $expected('an integer');
        }
        if ($declaration === 'float' || $declaration === 'double') {
            if (is_int($rawValue) || is_float($rawValue) || (is_string($rawValue) && is_numeric(trim($rawValue)))) {
                return (float)(is_string($rawValue) ? trim($rawValue) : $rawValue);
            }
            throw $expected('a number');
        }
        if ($declaration === 'boolean' || $declaration === 'bool') {
            if (is_bool($rawValue)) {
                return $rawValue;
            }
            $normalized = is_string($rawValue) || is_int($rawValue) ? strtolower(trim((string)$rawValue)) : null;
            if (in_array($normalized, ['true', '1', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['false', '0', 'no', 'off'], true)) {
                return false;
            }
            throw $expected('a boolean');
        }
        if (in_array($declaration, ['DateTime', 'DateTimeImmutable', 'DateTimeInterface'], true)) {
            if (!is_string($rawValue)) {
                throw $expected('a date');
            }
            $date = $this->resolved($nodeType, $propertyName, $rawValue, $workspaceName);
            if (!$date instanceof \DateTimeInterface) {
                throw $expected('a date');
            }
            return $date;
        }
        if ($declaration === 'array') {
            $value = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;
            if (!is_array($value)) {
                throw $expected('an array (a JSON array or object)');
            }
            return $value;
        }
        if (preg_match('/^array<(.+)>$/', $declaration, $matches) === 1) {
            return $this->arrayOf(ltrim($matches[1], '\\'), $propertyName, $nodeType, $rawValue, $expected);
        }
        if (self::isAssetType($declaration)) {
            $asset = $this->resolved($nodeType, $propertyName, $rawValue, $workspaceName);
            return $this->requireAssetOfType($asset, $declaration, $propertyName, $nodeType);
        }
        if ($declaration === Link::class) {
            return $this->resolved($nodeType, $propertyName, $rawValue, $workspaceName);
        }
        // other class types: whatever the property resolver makes of it, if it is of that class
        $value = $this->resolved($nodeType, $propertyName, $rawValue, $workspaceName);
        if ((class_exists($declaration) || interface_exists($declaration)) && !$value instanceof $declaration) {
            throw $expected('a ' . $declaration);
        }
        return $value;
    }

    /**
     * The targets of a reference: they exist in the selected subgraph of the workspace (so they cover its dimensions),
     * are no root node, are of a node type the reference accepts (its constraints and the node types the inspector
     * offers) and are at most as many as it takes.
     *
     * @return list<string>
     * @throws BridgeException 404 target not found, 422 a constraint of the reference
     */
    public function referenceTargets(NodeType $nodeType, string $referenceName, mixed $rawValue, string $workspaceName): array
    {
        $targetIds = $this->crService->parseReferenceIdentifiers($rawValue);
        foreach ($targetIds as $targetId) {
            try {
                NodeAggregateId::fromString($targetId);
            } catch (\InvalidArgumentException $e) {
                throw new BridgeException(404, 'Referenced node not found: ' . $targetId, [], 'Not Found');
            }
        }
        try {
            $targetIds = $this->crService->resolveReferenceTargets($nodeType, $referenceName, $targetIds, $workspaceName);
        } catch (\RuntimeException $e) {
            throw match ($e->getCode()) {
                1791540501 => new BridgeException(404, $e->getMessage(), [], 'Not Found'),
                default => self::unprocessable($e->getMessage()),
            };
        }

        $configuration = $nodeType->getReferences()[$referenceName] ?? [];
        $maxItems = $configuration['constraints']['maxItems'] ?? null;
        if (is_int($maxItems) && count($targetIds) > $maxItems) {
            throw self::unprocessable(sprintf("Reference '%s' accepts at most %d node(s), got %d.", $referenceName, $maxItems, count($targetIds)));
        }
        $constraints = $configuration['constraints']['nodeTypes'] ?? [];
        $nodeTypeManager = $this->crService->getContentRepository()->getNodeTypeManager();
        $subgraph = $this->crService->getSubgraph($workspaceName);
        foreach ($targetIds as $targetId) {
            $target = $subgraph->findNodeById(NodeAggregateId::fromString($targetId));
            if ($target === null) {
                throw new BridgeException(404, 'Referenced node not found: ' . $targetId, [], 'Not Found');
            }
            if ($target->classification->isRoot()) {
                throw self::unprocessable(sprintf("Reference '%s' cannot point to the root node %s.", $referenceName, $targetId));
            }
            $targetNodeType = $nodeTypeManager->getNodeType($target->nodeTypeName);
            if (is_array($constraints) && $constraints !== [] && ($targetNodeType === null || !ConstraintCheck::create($constraints)->isNodeTypeAllowed($targetNodeType))) {
                throw self::unprocessable(sprintf("Reference '%s' does not accept %s, which is a %s.", $referenceName, $targetId, $target->nodeTypeName->value));
            }
        }
        return array_values($targetIds);
    }

    /**
     * The node path as the results show it ("/<site>/<name>/…").
     */
    public function path(Node $node, string $workspaceName): string
    {
        return (string)($this->crService->serializeNode($node, $this->crService->getSubgraph($workspaceName))['path'] ?? $node->aggregateId->value);
    }

    // -------------------------------------------------------------------------

    /**
     * The value the property resolver of ContentRepositoryService makes of a raw value (assets, links, dates), with
     * its failures as BridgeException.
     *
     * @throws BridgeException
     */
    private function resolved(NodeType $nodeType, string $propertyName, mixed $rawValue, string $workspaceName): mixed
    {
        try {
            return $this->crService->resolvePropertyValueForNodeType($nodeType, $propertyName, $rawValue, $workspaceName);
        } catch (\RuntimeException $e) {
            throw match ($e->getCode()) {
                // asset not found, link target not found
                1712000004, 1791540104 => new BridgeException(404, $e->getMessage(), [], 'Not Found'),
                default => self::badRequest($e->getMessage()),
            };
        } catch (\InvalidArgumentException $e) {
            throw self::badRequest(sprintf("Invalid value for property '%s': %s", $propertyName, $e->getMessage()));
        }
    }

    /**
     * @param \Closure(string): BridgeException $expected
     * @return list<mixed>
     * @throws BridgeException
     */
    private function arrayOf(string $itemType, string $propertyName, NodeType $nodeType, mixed $rawValue, \Closure $expected): array
    {
        $items = is_string($rawValue) ? json_decode($rawValue, true) : $rawValue;
        if (is_string($rawValue) && !is_array($items)) {
            $items = array_values(array_filter(array_map('trim', explode(',', $rawValue)), static fn (string $item): bool => $item !== ''));
        }
        if (!is_array($items)) {
            throw $expected('a list');
        }
        if (!self::isAssetType($itemType)) {
            return array_values($items);
        }
        $assets = [];
        foreach ($items as $item) {
            $identifier = is_array($item) ? ($item['identifier'] ?? null) : $item;
            $asset = is_string($identifier) && $identifier !== '' ? $this->assetRepository->findByIdentifier($identifier) : null;
            if (!$asset instanceof AssetInterface) {
                throw new BridgeException(404, 'Asset not found: ' . (is_scalar($identifier) ? (string)$identifier : json_encode($identifier)), [], 'Not Found');
            }
            $assets[] = $this->requireAssetOfType($asset, $itemType, $propertyName, $nodeType);
        }
        return $assets;
    }

    /**
     * @throws BridgeException 422
     */
    private function requireAssetOfType(mixed $asset, string $declaration, string $propertyName, NodeType $nodeType): mixed
    {
        if ((class_exists($declaration) || interface_exists($declaration)) && !$asset instanceof $declaration) {
            throw self::unprocessable(sprintf(
                "Property '%s' of %s expects a %s; asset %s is a %s.",
                $propertyName,
                $nodeType->name->value,
                $declaration,
                $asset instanceof AssetInterface ? (string)$this->persistenceManager->getIdentifierByObject($asset) : self::describe($asset),
                is_object($asset) ? $asset::class : get_debug_type($asset)
            ));
        }
        return $asset;
    }

    private static function isAssetType(string $declaration): bool
    {
        return str_contains($declaration, 'Image') || str_contains($declaration, 'Asset');
    }

    private static function isEmpty(mixed $rawValue): bool
    {
        return $rawValue === null || (is_string($rawValue) && (trim($rawValue) === '' || strtolower(trim($rawValue)) === 'null')) || $rawValue === [];
    }

    private static function describe(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . (mb_strlen($value) > 60 ? mb_substr($value, 0, 60) . '…' : $value) . "'";
        }
        return get_debug_type($value);
    }

    private static function badRequest(string $message): BridgeException
    {
        return new BridgeException(400, $message, [], 'Bad Request');
    }

    private static function unprocessable(string $message): BridgeException
    {
        return new BridgeException(422, $message, [], 'Unprocessable Entity');
    }
}
