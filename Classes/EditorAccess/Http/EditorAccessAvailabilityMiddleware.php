<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Http;

use GuzzleHttp\Psr7\Response;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Http\ServerRequestAttributes;
use Neos\Flow\Log\Utility\LogEnvironment;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;

/**
 * Every route of Editor access (controllers in the subpackage EditorAccess) answers 404 while the feature is off and
 * 503 with the missing settings while it is misconfigured or its keys are unusable (EditorAccessConfiguration::assertReady()). Runs right after routing, so before the session login,
 * the CSRF check and the policy: a disabled feature never shows a login or an access-denied page.
 */
class EditorAccessAvailabilityMiddleware implements MiddlewareInterface
{
    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger")
     * @var LoggerInterface
     */
    protected $logger;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!self::isEditorAccessRoute($request)) {
            return $handler->handle($request);
        }
        if (!$this->configuration->isEnabled()) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
        }
        try {
            $this->configuration->assertReady();
        } catch (EditorAccessMisconfigured $exception) {
            // the answer only names the settings; the log says what is wrong with them (never key material)
            $this->logger->warning($exception->getMessage(), LogEnvironment::fromMethodName(__METHOD__));
            return new Response(503, ['Content-Type' => 'application/json'], json_encode([
                'error' => 'editor_access_misconfigured',
                'missing' => $exception->getMissingKeys(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        return $handler->handle($request);
    }

    public static function isEditorAccessRoute(ServerRequestInterface $request): bool
    {
        $routingResults = $request->getAttribute(ServerRequestAttributes::ROUTING_RESULTS);
        if (!is_array($routingResults)) {
            return false;
        }
        return strtolower((string)($routingResults['@package'] ?? '')) === 'upassist.neos.mcp'
            && strtolower((string)($routingResults['@subpackage'] ?? '')) === 'editoraccess';
    }
}
