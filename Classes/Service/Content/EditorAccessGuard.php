<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Neos 9, Editor access only (the contract methods of the content services): Neos' privileges as the shared tools
 * understand them.
 *
 * - run(): the content repository refuses a command or the read of a workspace with its own AccessDenied. The shared
 *   AbstractTool knows Flow's AccessDeniedException (Neos 8 throws it), answers it with its short privilege message and
 *   logs the details, so on the tool path AccessDenied becomes an AccessDeniedException (with the AccessDenied as
 *   previous exception). The REST bridge (the "…InSite" methods) does not use this and answers as before.
 * - requireEditPermission(): Neos' EditNodePrivilege for a node, checked before the first command of an operation
 *   whose later commands touch other nodes (variants of the content below a node) or that Neos itself does not check
 *   (the new parent of a move), so that such an operation is refused as a whole instead of halfway.
 *
 * @Flow\Scope("singleton")
 */
class EditorAccessGuard
{
    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * @Flow\Inject
     * @var ContentRepositoryAuthorizationService
     */
    protected $authorizationService;

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws AccessDeniedException when the content repository refused a command or a read
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (AccessDenied $exception) {
            throw self::accessDenied($exception->getMessage(), $exception);
        }
    }

    /**
     * @throws AccessDeniedException when the current user may not edit the node
     */
    public function requireEditPermission(Node $node): void
    {
        if ($this->securityContext->areAuthorizationChecksDisabled()) {
            return;
        }
        $permissions = $this->authorizationService->getNodePermissions($node, $this->securityContext->getRoles());
        if (!$permissions->edit) {
            throw self::accessDenied(sprintf('No edit permissions for node "%s" in workspace "%s": %s', $node->aggregateId->value, $node->workspaceName->value, $permissions->getReason()));
        }
    }

    private static function accessDenied(string $message, ?\Throwable $previous = null): AccessDeniedException
    {
        return new AccessDeniedException($message, 1795000801, $previous);
    }
}
