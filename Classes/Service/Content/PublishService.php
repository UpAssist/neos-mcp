<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Service\PublishingService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\SiteService;

/**
 * Publishes the changes of a workspace to the live workspace. Used by the REST bridge
 * ("Developer access") and by the MCP tools ("Editor access"). Only the given workspace is
 * published; the site is an explicit argument too. Unlike the write operations, an unknown
 * workspace is answered with a 404 (the workspace is looked up, not implicitly created).
 *
 * @Flow\Scope("singleton")
 */
class PublishService
{
    /**
     * @Flow\Inject
     * @var WorkspaceRepository
     */
    protected $workspaceRepository;

    /**
     * @Flow\Inject
     * @var SiteService
     */
    protected $siteService;

    /**
     * @Flow\Inject
     * @var ContentReadService
     */
    protected $contentReadService;

    /**
     * @Flow\Inject
     * @var PublishingService
     */
    protected $publishingService;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * Publishes the unpublished nodes of $workspaceName. With a $site (site node name) only that
     * site's changes are published; the changes of other sites stay in the workspace. Without it
     * the changes of all sites are published. $dimensions (dimension => preset, [] = all) limits
     * the nodes to those stored in these dimensions.
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, publishedNodes: int, workspace: string, site: ?string, dimensions: ?array<string, string>, targetWorkspace: string}
     * @throws BridgeException 404 for an unknown workspace or site
     */
    public function publish(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        $workspace = $this->workspaceRepository->findByIdentifier($workspaceName);
        if ($workspace === null) {
            throw new BridgeException(404, 'Workspace not found: ' . $workspaceName, [], 'Not Found');
        }

        // The site selection is per call: select the given site, or reset to "none".
        try {
            $this->siteService->selectSite($site);
        } catch (\RuntimeException $e) {
            throw new BridgeException(404, $e->getMessage(), [], 'Not Found');
        }
        $siteObject = $this->siteService->hasSelectedSite() ? $this->siteService->getCurrentSite() : null;

        $unpublished = $this->contentReadService->unpublishedNodesOfSite($workspace, $siteObject, $dimensions);
        $count = count($unpublished);

        if ($count > 0) {
            $this->publishingService->publishNodes($unpublished);
            $this->persistenceManager->persistAll();
        }

        return [
            'success' => true,
            'publishedNodes' => $count,
            'workspace' => $workspaceName,
            'site' => $siteObject?->getNodeName(),
            'dimensions' => $dimensions === [] ? null : $dimensions,
            'targetWorkspace' => 'live',
        ];
    }

    /**
     * Whether syncWorkspace() works on this Neos line: not in Neos 8 (the Workspaces module rebases there), yes in
     * Neos 9.
     */
    public function supportsSync(): bool
    {
        return false;
    }

    /**
     * Brings $workspaceName up to date with its base workspace. Not available on this Neos line.
     *
     * @return array<string, mixed>
     * @throws BridgeException 501 when supportsSync() is false
     */
    public function syncWorkspace(string $workspaceName, bool $force): array
    {
        throw new BridgeException(501, 'Synchronising a workspace is not supported on this Neos version.', [], 'Not Implemented');
    }
}
