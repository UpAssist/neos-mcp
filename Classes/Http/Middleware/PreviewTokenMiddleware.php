<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Http\Middleware;

use Neos\Cache\Frontend\StringFrontend;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

class PreviewTokenMiddleware implements MiddlewareInterface
{
    /**
     * @Flow\Inject
     * @var PreviewTokenService
     */
    protected $previewTokenService;

    /**
     * Preview links are only issued, and only honoured, for this workspace.
     *
     * @Flow\InjectConfiguration(path="mcpWorkspaceName", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceName;

    /**
     * @Flow\Inject
     * @var StringFrontend
     */
    protected $previewTokensCache;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $token = $request->getQueryParams()['_mcpPreview'] ?? null;

        // A preview only ever reads: never activate it for a method that can change something.
        if (!is_string($token) || $token === '' || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $handler->handle($request);
        }

        $payload = $this->previewTokensCache->get($token);
        if ($payload === false) {
            return $handler->handle($request);
        }

        $data = json_decode($payload, true);
        if (
            !is_array($data)
            || !is_string($data['workspace'] ?? null)
            || WorkspaceName::tryFromString($data['workspace']) === null
            // also ignores links issued for other workspaces before 2.5.2
            || $data['workspace'] !== (string)$this->mcpWorkspaceName
            || !isset($data['expiresAt'])
        ) {
            return $handler->handle($request);
        }

        try {
            $expiresAt = new \DateTimeImmutable($data['expiresAt']);
        } catch (\Exception) {
            return $handler->handle($request);
        }

        if ($expiresAt <= new \DateTimeImmutable()) {
            return $handler->handle($request);
        }

        // Valid, unexpired token. Activate the preview workspace for THIS request only.
        // WorkspacePreviewAspect reads the active workspace from PreviewTokenService to short-circuit
        // NodeController::showAction and render the preview workspace, and PreviewAuthProvider grants
        // reading nodes from exactly that workspace. Every other authorization decision stays as it is:
        // the token is not a login and does not switch off policies, the firewall or CSRF protection.
        $this->previewTokenService->setActiveWorkspace($data['workspace']);
        try {
            // The token is in the URL: keep it out of Referer headers to other sites, and keep the
            // preview out of shared caches that may ignore the query string.
            return $handler->handle($request)
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withHeader('Cache-Control', 'private, no-store');
        } finally {
            $this->previewTokenService->clear();
        }
    }
}
