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
    private const FIXTURES = __DIR__ . '/../../Fixtures/Keys/';

    private function configuration(array $override = []): EditorAccessConfiguration
    {
        return EditorAccessConfiguration::fromSettings(array_replace_recursive([
            'enabled' => true,
            'resourceUrl' => 'https://www.rwv.nl/neos/mcp/server',
            'oauth' => [
                'privateKey' => trim((string)file_get_contents(self::FIXTURES . 'private.key')),
                'publicKey' => trim((string)file_get_contents(self::FIXTURES . 'public.key')),
                'encryptionKey' => 'an-encryption-password-of-at-least-32-characters',
            ],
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
                $path = $request->getUri()->getPath();
                $userAgent = $request->getHeaderLine('User-Agent');
                // "<User-Agent prefix>|<path>" keys answer only requests with that user agent
                $response = null;
                foreach ($this->responses as $key => $candidate) {
                    if (str_contains($key, '|')) {
                        [$agent, $agentPath] = explode('|', $key, 2);
                        if ($agentPath === $path && str_starts_with($userAgent, $agent)) {
                            $response = $candidate;
                            break;
                        }
                    }
                }
                $response ??= $this->responses[$path] ?? new Response(404);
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

    public function testKeyFileInsideAReleaseDirectoryFails(): void
    {
        $configuration = $this->configuration(['oauth' => [
            // the public key file is not mode-checked, so this path stays "usable" until the next deploy
            'publicKey' => '/var/www/site/releases/42/Data/Persistent/UpAssist.Neos.Mcp/public.key',
        ]]);

        $report = (new EditorAccessChecker())->check($configuration, $this->client($this->greenResponses()));

        self::assertFalse($report['ok']);
        $lines = array_values(array_filter($report['lines'], static fn (string $line): bool => str_starts_with($line, 'FAIL oauth.publicKey: the key file is inside a release directory')));
        self::assertCount(1, $lines, implode("\n", $report['lines']));
        self::assertStringContainsString('shared', $lines[0]);
    }

    public function testInlineKeysAreNeverReportedAsReleasePaths(): void
    {
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($this->greenResponses()));

        foreach ($report['lines'] as $line) {
            self::assertStringNotContainsString('release directory', $line);
        }
    }

    public function testResourceUrlWithAnotherPathFails(): void
    {
        $report = (new EditorAccessChecker())->check(
            $this->configuration(['resourceUrl' => 'https://www.rwv.nl/neos/mcp/server?x=1']),
            $this->client($this->greenResponses())
        );

        self::assertFalse($report['ok']);
        self::assertContains('FAIL resourceUrl: must be https://<host>/neos/mcp/server (port 443, no user info, query or fragment), not https://www.rwv.nl/neos/mcp/server?x=1', $report['lines'], implode("\n", $report['lines']));
    }

    public function testShortEncryptionKeyFails(): void
    {
        $report = (new EditorAccessChecker())->check(
            $this->configuration(['oauth' => ['encryptionKey' => 'short']]),
            $this->client($this->greenResponses())
        );

        self::assertFalse($report['ok']);
        self::assertContains('FAIL Configuration: missing or invalid: oauth.encryptionKey', $report['lines'], implode("\n", $report['lines']));
    }

    public function testClaudeUserAgentsAreChecked(): void
    {
        $seen = [];
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($this->greenResponses(), $seen));

        $agents = array_map(static fn (RequestInterface $request): string => $request->getHeaderLine('User-Agent'), $seen);
        self::assertContains('Claude-User', $agents);
        self::assertNotEmpty(array_filter($agents, static fn (string $agent): bool => str_starts_with($agent, 'python-httpx')));
        self::assertContains('OK Claude user agents: requests as Claude-User and python-httpx reach Neos', $report['lines'], implode("\n", $report['lines']));
    }

    public function testClaudeUserBlockedBeforeNeosFails(): void
    {
        $responses = $this->greenResponses();
        $responses['Claude-User|/neos/mcp/server'] = new Response(403, [], 'Your request was blocked.');
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($responses));
        $output = implode("\n", $report['lines']);

        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Claude user agents: /neos/mcp/server answered HTTP 403 without a WWW-Authenticate challenge to User-Agent "Claude-User"', $output);
        self::assertStringContainsString('blocked before Neos', $output);
        self::assertStringContainsString('Cloudflare', $output);
    }

    public function testPythonHttpxBlockedOnMetadataFails(): void
    {
        $responses = $this->greenResponses();
        $responses['python-httpx|/.well-known/oauth-authorization-server'] = new Response(403);
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($responses));

        self::assertFalse($report['ok']);
        self::assertStringContainsString('FAIL Claude user agents: /.well-known/oauth-authorization-server answered HTTP 403 to User-Agent "python-httpx', implode("\n", $report['lines']));
    }

    public function testUserAgentCheckIsSkippedWhenTheEndpointFailsAnyway(): void
    {
        $responses = $this->greenResponses();
        $responses['/neos/mcp/server'] = new Response(403);
        $report = (new EditorAccessChecker())->check($this->configuration(), $this->client($responses));

        foreach ($report['lines'] as $line) {
            self::assertStringNotContainsString('Claude user agents', $line);
        }
    }
}
