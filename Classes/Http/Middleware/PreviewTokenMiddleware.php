<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Http\Middleware;

use Neos\Flow\Annotations as Flow;
use Neos\Cache\Frontend\StringFrontend;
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
        $data = is_string($payload) ? json_decode($payload, true) : null;
        if (
            !is_array($data)
            || !is_string($data['workspace'] ?? null)
            // also ignores links issued for other workspaces before 1.3.3
            || $data['workspace'] !== (string)$this->mcpWorkspaceName
            || !is_string($data['expiresAt'] ?? null)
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
