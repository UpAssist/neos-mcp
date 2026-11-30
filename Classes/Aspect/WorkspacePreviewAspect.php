<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Aspect;

use Neos\Flow\Annotations as Flow;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\Flow\Aop\JoinPointInterface;
use Neos\Flow\Security\Context as SecurityContext;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * @Flow\Aspect
 */
class WorkspacePreviewAspect
{
    /**
     * @Flow\Inject
     * @var PreviewTokenService
     */
    protected $previewTokenService;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * Switch the workspace context to the preview workspace when a valid preview token is active.
     * Skips routing-phase calls (identified by the presence of currentSite in the input properties)
     * to avoid entity-privilege failures before the security framework is fully initialized.
     *
     * @Flow\Around("method(Neos\ContentRepository\Domain\Service\ContextFactory->create())")
     */
    public function applyWorkspacePreview(JoinPointInterface $joinPoint): mixed
    {
        if ($this->previewTokenService->hasActivePreview()) {
            $contextProperties = $joinPoint->getMethodArgument('contextProperties');
            // Skip during routing/error-page phases: those callers always pass currentSite explicitly.
            if (!isset($contextProperties['currentSite'])) {
                // Only override if not already targeting a specific non-live workspace
                if (!isset($contextProperties['workspaceName']) || $contextProperties['workspaceName'] === 'live') {
                    $contextProperties['workspaceName'] = $this->previewTokenService->getActiveWorkspace();
                    $joinPoint->setMethodArgument('contextProperties', $contextProperties);
                }
            }
        }
        return $joinPoint->getAdviceChain()->proceed($joinPoint);
    }

    /**
     * During an active preview, pretend the context is live so NodeController::showAction() passes
     * its isLive() guard. The node itself is already in the preview workspace (switched above),
     * so Fusion naturally renders content from that workspace via getChildNodes() etc.
     *
     * @Flow\Around("method(Neos\Neos\Domain\Service\ContentContext->isLive())")
     */
    public function fakeIsLiveForPreview(JoinPointInterface $joinPoint): bool
    {
        if ($this->previewTokenService->hasActivePreview()) {
            return true;
        }
        return $joinPoint->getAdviceChain()->proceed($joinPoint);
    }

    /**
     * Neos 8 only lets an anonymous visitor use the public (live) workspace: Context::getWorkspace() calls
     * Context::validateWorkspace(), which the Neos.Neos:OtherWorkspacesAccess privilege protects. During an active
     * preview, let that one call pass for a context of exactly the preview workspace (always the MCP workspace, see
     * PreviewTokenMiddleware). Authorization checks are off for the workspace lookup and validation only; reading
     * and rendering its nodes stays under the normal policy (hidden content, node privileges).
     *
     * @Flow\Around("within(Neos\ContentRepository\Domain\Service\Context) && method(.*->getWorkspace())")
     */
    public function allowPreviewWorkspace(JoinPointInterface $joinPoint): mixed
    {
        $previewWorkspace = $this->previewTokenService->getActiveWorkspace();
        $context = $joinPoint->getProxy();
        if ($previewWorkspace === null || !$context instanceof Context || $context->getWorkspaceName() !== $previewWorkspace) {
            return $joinPoint->getAdviceChain()->proceed($joinPoint);
        }

        // never create the preview workspace as a side effect of a preview request
        $joinPoint->setMethodArgument('createWorkspaceIfNecessary', false);
        // Flow 8's withoutAuthorizationChecks() does not return the callback's result
        $workspace = null;
        $this->securityContext->withoutAuthorizationChecks(function () use ($joinPoint, &$workspace): void {
            $workspace = $joinPoint->getAdviceChain()->proceed($joinPoint);
        });
        return $workspace;
    }
}
