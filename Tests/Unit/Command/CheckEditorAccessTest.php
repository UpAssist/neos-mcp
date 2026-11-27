<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Command;

use GuzzleHttp\Psr7\Response;
use Neos\Flow\Tests\UnitTestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\EditorAccess\Diagnostics\EditorAccessChecker;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataFetchFailed;

class CheckEditorAccessTest extends UnitTestCase
{
    private function configuration(array $override = []): EditorAccessConfiguration
    {
        return EditorAccessConfiguration::fromSettings(array_replace_recursive([
            'enabled' => true,
            'resourceUrl' => 'https://www.rwv.nl/neos/mcp/server',
            'oauth' => ['privateKey' => 'p', 'publicKey' => 'q', 'encryptionKey' => 'e'],
        ], $override));
    }

    /**
     * @param array<string, ResponseInterface|\Throwable> $responses keyed by path
     */
    private function client(array $responses, array &$seen = []): ClientInterface
    {
        return new class ($responses, $seen) implements ClientInterface {
            public function __construct(private array $responses, private array &$seen)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->seen[] = $request;
                $response = $this->responses[$request->getUri()->getPath()] ?? new Response(404);
                if ($response instanceof \Throwable) {
                    throw $response;
                }
                return $response;
            }
        };
    }

    private function greenResponses(bool $headerReceived = true): array
    {
        return [
            '/.well-known/oauth-authorization-server' => new Response(200, [], '{}'),
            '/.well-known/oauth-protected-resource' => new Response(200, [], '{}'),
            '/.well-known/oauth-protected-resource/neos/mcp/server' => new Response(200, [], '{}'),
            '/neos/mcp/server' => new Response(401, ['WWW-Authenticate' => 'Bearer resource_metadata="https://www.rwv.nl/.well-known/oauth-protected-resource"']),
            '/neos/mcp/diagnostics/echo-auth' => new Response(200, [], json_encode(['authorizationHeaderReceived' => $headerReceived])),
        ];
    }

    public function testAllGreenExitsZero(): void
    {
        $seen = [];
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($this->greenResponses(), $seen));
        $output = implode("\n", $report['lines']);

        self::assertTrue($report['ok'], $output);
        self::assertStringNotContainsString('FAIL', $output);
        self::assertStringContainsString('160.79.104.0/21', $output);
        self::assertStringContainsString('153.61.208.0/20', $output);
        self::assertStringContainsString('4 MiB', $output);
        // never a real token, and the Host of the resource URL on every request
        $echo = array_values(array_filter($seen, fn ($r) => str_ends_with($r->getUri()->getPath(), 'echo-auth')))[0];
        self::assertSame('Bearer test', $echo->getHeaderLine('Authorization'));
        foreach ($seen as $request) {
            self::assertSame('www.rwv.nl', $request->getHeaderLine('Host'));
        }
    }

    public function testReportsMissingAuthorizationHeader(): void
    {
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($this->greenResponses(false)));
        $output = implode("\n", $report['lines']);

        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Authorization header', $output);
        self::assertStringContainsString('fastcgi_param HTTP_AUTHORIZATION $http_authorization;', $output);
        self::assertStringContainsString('CGIPassAuth On', $output);
    }

    public function testNoHintWhenHeaderArrives(): void
    {
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($this->greenResponses()));
        self::assertStringNotContainsString('CGIPassAuth', implode("\n", $report['lines']));
    }

    public function testReportsNon443Port(): void
    {
        $report = (new EditorAccessChecker())->check(
            $this->configuration(['resourceUrl' => 'https://www.rwv.nl:8443/neos/mcp/server']),
            $this->client($this->greenResponses())
        );
        $output = implode("\n", $report['lines']);

        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Port', $output);
    }

    public function testReportsDisabledCleanlyWithoutRequests(): void
    {
        $seen = [];
        $report = (new EditorAccessChecker())->check(
            EditorAccessConfiguration::fromSettings(['enabled' => false, 'resourceUrl' => '']),
            $this->client([], $seen)
        );

        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Configuration: editor access is disabled', implode("\n", $report['lines']));
        self::assertSame([], $seen);
    }

    public function testReportsMissingConfigurationKeys(): void
    {
        $report = (new EditorAccessChecker())->check(
            EditorAccessConfiguration::fromSettings(['enabled' => true, 'resourceUrl' => 'https://www.rwv.nl/neos/mcp/server']),
            $this->client([])
        );
        self::assertFalse($report['ok']);
        self::assertStringContainsString('oauth.privateKey', implode("\n", $report['lines']));
    }

    public function testReportsMetadataNotFound(): void
    {
        $responses = $this->greenResponses();
        $responses['/.well-known/oauth-authorization-server'] = new Response(404);
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($responses));
        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Metadata /.well-known/oauth-authorization-server: HTTP 404', implode("\n", $report['lines']));
    }

    public function testServerWithoutChallengeFails(): void
    {
        $responses = $this->greenResponses();
        $responses['/neos/mcp/server'] = new Response(403);
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($responses));
        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL MCP server', implode("\n", $report['lines']));
    }

    public function testConnectionErrorIsReportedAsFail(): void
    {
        $responses = $this->greenResponses();
        $responses['/neos/mcp/diagnostics/echo-auth'] = new ClientMetadataFetchFailed('timeout');
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($responses));
        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Authorization header: request failed: timeout', implode("\n", $report['lines']));
    }

    public function testExplicitUrlIsRequestedWithTheResourceHostHeader(): void
    {
        $seen = [];
        (new EditorAccessChecker())->check($this->configuration(), $this->client($this->greenResponses(), $seen), 'https://staging.example.com');
        self::assertSame('staging.example.com', $seen[0]->getUri()->getHost());
        self::assertSame('www.rwv.nl', $seen[0]->getHeaderLine('Host'));
    }
}
