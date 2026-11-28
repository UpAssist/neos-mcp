<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Feature\WorkspaceCommandSkipped;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * Publishes the changes of a workspace to its base workspace. Used by the REST bridge ("Developer access") and by the
 * MCP tools ("Editor access"). Only the given workspace is published; site and dimensions are explicit arguments too,
 * and every call selects them itself, so that nothing depends on an earlier call.
 *
 * The commands go to the content repository of the site with the security context of the current request: the
 * workspace privileges of Neos apply (write on the workspace and on its base).
 *
 * @Flow\Scope("singleton")
 */
class PublishService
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
     * Publishes the pending changes of $workspaceName to its base workspace. With a $site (site node name) only the
     * changes of that site are published; the changes of other sites stay in the workspace. Without it the changes of
     * all sites are published (the content repository of the default site). $dimensions (completed with the defaults
     * of the site, [] = all dimensions) limits the publishing to the changes made in those dimensions; a node that
     * also has pending changes in other dimensions is skipped and reported in "skippedNodes".
     *
     * Editor access (this contract method): a workspace without anything to publish is 0 published nodes, as on
     * Neos 8. A publish Neos refuses (no write permission on the workspace or its base, e.g. a RestrictedEditor and
     * live) is Flow's AccessDeniedException (EditorAccessGuard). Other failures of the content repository are let
     * through.
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, publishedNodes: int, workspace: string, site: ?string, targetWorkspace: string, dimensions?: array<string, string>, skippedNodes?: array<int, array<string, mixed>>}
     * @throws BridgeException 404 unknown workspace or site, 400 invalid dimensions
     */
    public function publish(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        $this->nodeLocator->requireEditorAccessSite($site);
        try {
            return $this->guard->run(fn (): array => $this->publishInSite($site, $workspaceName, $dimensions));
        } catch (WorkspaceCommandSkipped $exception) {
            // Neos 9 refuses to publish a workspace without changes (only reached without site and dimensions: with
            // either of them nothing to publish is 0 already)
            if ($exception->getCode() !== 1730463156) {
                throw $exception;
            }
            return [
                'success' => true,
                'publishedNodes' => 0,
                'workspace' => $workspaceName,
                'site' => null,
                'targetWorkspace' => 'live',
            ];
        }
    }

    /**
     * publish() as the REST bridge answers: failures of the content repository (e.g. nothing to publish without a
     * site) are let through, as the REST bridge always did.
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, publishedNodes: int, workspace: string, site: ?string, targetWorkspace: string, dimensions?: array<string, string>, skippedNodes?: array<int, array<string, mixed>>}
     * @throws BridgeException 404 unknown workspace or site, 400 invalid dimensions
     */
    public function publishInSite(?string $site, string $workspaceName, array $dimensions = []): array
    {
        $this->nodeLocator->select($site, $dimensions);
        if (!$this->crService->workspaceExists($workspaceName)) {
            throw new BridgeException(404, 'Workspace not found: ' . $workspaceName, [], 'Not Found');
        }

        $selectedSite = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $skipped = [];
        if ($this->crService->hasRequestedDimensions()) {
            $result = $this->crService->publishRequestedDimensions($workspaceName, $selectedSite);
            $count = $result['published'];
            $skipped = $result['skipped'];
        } else {
            $count = $this->crService->publishWorkspace($workspaceName, $selectedSite);
        }

        $value = [
            'success' => true,
            'publishedNodes' => $count,
            'workspace' => $workspaceName,
            'site' => $selectedSite?->getNodeName()->value,
            'targetWorkspace' => 'live',
        ];
        if ($this->crService->hasRequestedDimensions()) {
            $value['dimensions'] = $this->crService->getDefaultDimensionSpacePoint()->coordinates;
            $value['skippedNodes'] = $skipped;
        }
        return $value;
    }

    /**
     * Whether syncWorkspace() works on this Neos line: yes in Neos 9 (rebasing a workspace is a content repository
     * command).
     */
    public function supportsSync(): bool
    {
        return true;
    }

    /**
     * Brings $workspaceName up to date with its base workspace.
     *
     * @return array<string, mixed>
     * @throws BridgeException 501 until it is implemented
     */
    public function syncWorkspace(string $workspaceName, bool $force): array
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
