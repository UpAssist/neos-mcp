<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;

/**
 * The array representation of nodes that the read operations (and the REST write actions) return.
 *
 * @Flow\Scope("singleton")
 */
class NodeSerializer
{
    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var NodeLocator
     */
    protected $nodeLocator;

    public function serializeNodeProperties(NodeInterface $node): array
    {
        $nodeType = $node->getNodeType();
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
            if ($type === 'references' && is_array($value)) {
                $refs = [];
                foreach ($value as $refNode) {
                    if ($refNode instanceof NodeInterface) {
                        $refs[] = $refNode->getIdentifier();
                    } elseif (is_string($refNode)) {
                        $refs[] = $refNode;
                    }
                }
                $result[$propertyName] = $refs;
            } elseif ($type === 'reference') {
                if ($value instanceof NodeInterface) {
                    $result[$propertyName] = $value->getIdentifier();
                } elseif (is_string($value)) {
                    $result[$propertyName] = $value;
                } else {
                    $result[$propertyName] = null;
                }
            } elseif (str_contains($type, 'Image') || str_contains($type, 'Asset') || str_contains($type, 'Media')) {
                $result[$propertyName] = is_object($value)
                    ? ['__type' => 'asset', 'identifier' => $this->persistenceManager->getIdentifierByObject($value)]
                    : null;
            } elseif ($value instanceof NodeInterface) {
                $result[$propertyName] = $value->getContextPath();
            } elseif (is_object($value)) {
                try {
                    $result[$propertyName] = ['__type' => get_class($value), 'identifier' => $this->persistenceManager->getIdentifierByObject($value)];
                } catch (\Exception $e) {
                    $result[$propertyName] = null;
                }
            } else {
                $result[$propertyName] = $value;
            }
        }
        return $result;
    }

    public function serializeNode(NodeInterface $node): array
    {
        return array_merge([
            'identifier' => $node->getIdentifier(),
            'contextPath' => $node->getContextPath(),
            'path' => $node->getPath(),
            'nodeType' => $node->getNodeType()->getName(),
            'name' => $node->getName(),
        ], $this->nodeLocator->nodeDimensionInfo($node));
    }

    public function collectDocumentNodes(NodeInterface $node, int $depth = 0): array
    {
        $pages = [];
        $pages[] = array_merge($this->serializeNode($node), [
            'title' => $node->getProperty('title') ?? $node->getName(),
            'hidden' => $node->isHidden(),
            'depth' => $depth,
            'properties' => $this->serializeNodeProperties($node),
        ]);
        foreach ($node->getChildNodes('Neos.Neos:Document') as $child) {
            foreach ($this->collectDocumentNodes($child, $depth + 1) as $page) {
                $pages[] = $page;
            }
        }
        return $pages;
    }

    public function collectContentNodes(NodeInterface $node): array
    {
        $nodes = [];
        foreach ($node->getChildNodes() as $child) {
            if ($child->getNodeType()->isOfType('Neos.Neos:Document')) {
                continue;
            }
            $nodes[] = array_merge($this->serializeNode($child), [
                'properties' => $this->serializeNodeProperties($child),
            ]);
            foreach ($this->collectContentNodes($child) as $nested) {
                $nodes[] = $nested;
            }
        }
        return $nodes;
    }
}
