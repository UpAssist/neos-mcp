<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Http;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Neos\Cache\Frontend\StringFrontend;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Tests\UnitTestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use UpAssist\Neos\Mcp\Http\Middleware\PreviewTokenMiddleware;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * The preview token activates its workspace for one safe request, and switches off no authorization.
 */
class PreviewTokenMiddlewareTest extends UnitTestCase
{
    private PreviewTokenService $previewTokenService;

    private PreviewTokenMiddleware $middleware;

    protected function setUp(): void
    {
        $this->previewTokenService = new PreviewTokenService();
        $cache = $this->createMock(StringFrontend::class);
        $cache->method('get')->willReturnCallback(fn (string $token) => match ($token) {
            'valid' => json_encode(['workspace' => 'mcp', 'expiresAt' => (new \DateTimeImmutable('+1 hour'))->format(DATE_ATOM)]),
            'expired' => json_encode(['workspace' => 'mcp', 'expiresAt' => (new \DateTimeImmutable('-1 hour'))->format(DATE_ATOM)]),
            'otherWorkspace' => json_encode(['workspace' => 'user-admin', 'expiresAt' => (new \DateTimeImmutable('+1 hour'))->format(DATE_ATOM)]),
            'invalidName' => json_encode(['workspace' => 'Not A Workspace!', 'expiresAt' => (new \DateTimeImmutable('+1 hour'))->format(DATE_ATOM)]),
            'badWorkspace' => json_encode(['workspace' => ['mcp'], 'expiresAt' => (new \DateTimeImmutable('+1 hour'))->format(DATE_ATOM)]),
            default => false,
        });

        $this->middleware = new PreviewTokenMiddleware();
        $this->inject($this->middleware, 'previewTokenService', $this->previewTokenService);
        $this->inject($this->middleware, 'previewTokensCache', $cache);
        $this->inject($this->middleware, 'mcpWorkspaceName', 'mcp');
    }

    /**
     * @return array{0: ?string, 1: bool, 2: ResponseInterface}
     */
    private function handle(string $method, string $token): array
    {
        $seen = new \ArrayObject(['workspace' => null]);
        if (property_exists($this->middleware, 'securityContext')) {
            // the middleware must not switch off authorization for the request (it did up to 2.5.0)
            $securityContext = $this->createMock(SecurityContext::class);
            $securityContext->expects(self::never())->method('withoutAuthorizationChecks');
            $this->inject($this->middleware, 'securityContext', $securityContext);
        }

        $handler = new class ($this->previewTokenService, $seen) implements RequestHandlerInterface {
            public function __construct(private PreviewTokenService $service, private \ArrayObject $seen)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->seen['workspace'] = $this->service->getActiveWorkspace();
                return new Response(200);
            }
        };

        $request = (new ServerRequest($method, 'https://example.test/page?_mcpPreview=' . $token))->withQueryParams(['_mcpPreview' => $token]);
        $response = $this->middleware->process($request, $handler);

        return [$seen['workspace'], $this->previewTokenService->hasActivePreview(), $response];
    }

    /** @test */
    public function validTokenActivatesItsWorkspaceForThisRequestOnly(): void
    {
        [$workspaceDuringRequest, $activeAfterwards] = $this->handle('GET', 'valid');

        self::assertSame('mcp', $workspaceDuringRequest);
        self::assertFalse($activeAfterwards);
    }

    /** @test */
    public function previewResponsesKeepTheTokenOutOfReferersAndSharedCaches(): void
    {
        $response = $this->handle('GET', 'valid')[2];
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));

        self::assertSame('', $this->handle('GET', 'unknown')[2]->getHeaderLine('Referrer-Policy'));
    }

    /** @test */
    public function headRequestAlsoActivatesThePreview(): void
    {
        self::assertSame('mcp', $this->handle('HEAD', 'valid')[0]);
    }

    /**
     * @test
     * @dataProvider unsafeMethods
     */
    public function unsafeMethodsNeverActivateThePreview(string $method): void
    {
        self::assertNull($this->handle($method, 'valid')[0]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeMethods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    /** @test */
    public function unknownExpiredOrMalformedTokensDoNothing(): void
    {
        self::assertNull($this->handle('GET', 'unknown')[0]);
        self::assertNull($this->handle('GET', 'expired')[0]);
        self::assertNull($this->handle('GET', 'badWorkspace')[0]);
        self::assertNull($this->handle('GET', 'invalidName')[0]);
    }

    /** @test */
    public function tokensForAnotherWorkspaceThanTheMcpWorkspaceDoNothing(): void
    {
        self::assertNull($this->handle('GET', 'otherWorkspace')[0]);
    }
}
