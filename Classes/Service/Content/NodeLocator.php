<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\ContentRepository\Domain\Service\ContentDimensionPresetSourceInterface;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\DimensionSelection;

/**
 * Creates content contexts and finds nodes in them. All inputs are explicit: the workspace name
 * and the requested dimensions (dimension name => preset name, an empty array meaning "not
 * requested, default dimensions apply"). Nothing is read from a request.
 *
 * @Flow\Scope("singleton")
 */
class NodeLocator
{
    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

    /**
     * @Flow\Inject
     * @var ContentDimensionPresetSourceInterface
     */
    protected $contentDimensionPresetSource;

    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    public function dimensionSelection(): DimensionSelection
    {
        return new DimensionSelection($this->contentDimensionPresetSource->getAllPresets());
    }

    /**
     * @param array<string, string> $dimensions requested dimensions, [] for the default dimensions
     */
    public function createContext(string $workspaceName = 'live', array $dimensions = []): Context
    {
        $configuration = [
            'workspaceName' => $workspaceName,
            'invisibleContentShown' => true,
            'removedContentShown' => false,
            'inaccessibleContentShown' => false,
        ];
        if ($dimensions !== []) {
            $configuration = array_merge($configuration, $this->dimensionSelection()->contextConfiguration($dimensions));
        }
        return $this->contextFactory->create($configuration);
    }

    /**
     * The workspace has to exist ("live" always does).
     *
     * @throws BridgeException 400
     */
    public function requireWorkspace(string $workspaceName): void
    {
        if ($workspaceName !== 'live' && $this->workspaceRepository->findByIdentifier($workspaceName) === null) {
            throw new BridgeException(
                400,
                "Workspace '{$workspaceName}' does not exist. Call setupWorkspace first.",
                [],
                'Workspace not found'
            );
        }
    }

    /**
     * Finds a node by node path (/sites/x/page), context path (/sites/x/page@mcp;language=nl,
     * as list_pages returns it) or node identifier. The node is looked up in the given context;
     * the workspace and dimensions of a context path are ignored. Returns null when nothing matches,
     * also for a reference that is not a valid path.
     */
    public function findNode(Context $context, string $reference): ?NodeInterface
    {
        $reference = trim((string) preg_replace('/@.*$/', '', $reference));
        if ($reference === '') {
            return null;
        }
        try {
            if ($reference[0] !== '/') {
                return $context->getNodeByIdentifier($reference);
            }
            return $context->getNode($reference);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
    }

    /**
     * Dimension values the node is actually stored in (dimension => first value) and whether
     * the node is only visible here through a dimension fallback.
     *
     * @return array{dimensions: array<string, string>, fallback: bool}
     */
    public function nodeDimensionInfo(NodeInterface $node): array
    {
        $stored = [];
        foreach ($node->getNodeData()->getDimensionValues() as $dimension => $values) {
            $stored[$dimension] = (string)(is_array($values) ? reset($values) : $values);
        }
        $fallback = false;
        $target = $node->getContext()->getTargetDimensions();
        foreach ($stored as $dimension => $value) {
            if (isset($target[$dimension]) && $target[$dimension] !== $value) {
                $fallback = true;
            }
        }
        return ['dimensions' => $stored, 'fallback' => $fallback];
    }

    /**
     * When dimensions were requested explicitly, write operations must act on a node that is
     * stored in that dimension. A node that is only visible through a fallback would otherwise
     * be copied implicitly (or, for removal, silently left alone). Nothing to check without
     * requested dimensions.
     *
     * @param array<string, string> $dimensions requested dimensions, [] when none
     * @throws BridgeException 409
     */
    public function requireNodeInRequestedDimensions(NodeInterface $node, array $dimensions, string $role = 'Node'): void
    {
        if ($dimensions === []) {
            return;
        }
        $info = $this->nodeDimensionInfo($node);
        if (!$info['fallback']) {
            return;
        }
        throw new BridgeException(409, sprintf(
            '%s %s only exists in %s and is visible in %s through a dimension fallback. '
            . 'Create a variant first with createNodeVariant.',
            $role,
            $node->getPath(),
            json_encode($info['dimensions']),
            json_encode($dimensions)
        ), [
            'dimensions' => $info['dimensions'],
            'requestedDimensions' => $dimensions,
        ], 'Conflict');
    }
}
