<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use Neos\Utility\ObjectAccess;
use Psr\Log\AbstractLogger;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\McpEndpoint;

/**
 * Every refused request to the MCP endpoint writes one INFO line "Editor access: …" with the reason category, and for
 * a Host or Origin refusal those two headers. Never the token. The same test on both lines (1.x and main).
 */
class McpEndpointRefusalLogTest extends McpTestCase
{
    private mixed $originalLogger = null;

    private object $log;

    public function setUp(): void
    {
        parent::setUp();
        $this->log = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string)$level, (string)$message . ' ' . json_encode($context)];
            }
        };
        $endpoint = $this->objectManager->get(McpEndpoint::class);
        $this->originalLogger = ObjectAccess::getProperty($endpoint, 'logger', true);
        ObjectAccess::setProperty($endpoint, 'logger', $this->log, true);
    }

    public function tearDown(): void
    {
        $endpoint = $this->objectManager->get(McpEndpoint::class);
        ObjectAccess::setProperty($endpoint, 'logger', $this->originalLogger, true);
        parent::tearDown();
    }

    /**
     * @test
     */
    public function hostRefusalIsLoggedWithHostAndOrigin(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        $response = $this->mcp($jwt, $this->initializeMessage(), ['Host' => 'evil.example', 'Origin' => 'https://evil.example']);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['Editor access: MCP request refused with 403, reason: invalid_host, Host: "evil.example", Origin: "https://evil.example"'],
            $this->refusalLines()
        );
        $this->assertNotLogged($jwt);
    }

    /**
     * @test
     */
    public function originRefusalIsLogged(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        self::assertSame(403, $this->mcp($jwt, $this->initializeMessage(), ['Origin' => 'https://evil.example'])->getStatusCode());

        self::assertSame(
            ['Editor access: MCP request refused with 403, reason: invalid_origin, Host: "neos.test", Origin: "https://evil.example"'],
            $this->refusalLines()
        );
        $this->assertNotLogged($jwt);
    }

    /**
     * @test
     */
    public function loggedHeaderValuesAreSanitizedAndCapped(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $origin = 'https://"quoted"\\' . str_repeat('a', 300) . '.example';

        self::assertSame(403, $this->mcp($jwt, $this->initializeMessage(), ['Origin' => $origin])->getStatusCode());

        $lines = $this->refusalLines();
        self::assertCount(1, $lines);
        $expected = substr('https://?quoted??' . str_repeat('a', 300), 0, McpEndpoint::LOG_VALUE_LENGTH) . '...';
        self::assertStringEndsWith('Origin: "' . $expected . '"', $lines[0]);
    }

    /**
     * @test
     */
    public function missingTokenIsLoggedAs401NoToken(): void
    {
        self::assertSame(401, $this->mcp(null, $this->initializeMessage())->getStatusCode());

        self::assertSame(['Editor access: MCP request refused with 401, reason: no_token'], $this->refusalLines());
    }

    /**
     * @test
     */
    public function invalidAndExpiredTokensAreLoggedWithTheVerifierReasonButNotTheToken(): void
    {
        $expired = $this->issueToken('editor', 'at-old', '-5 minutes');
        $this->persistAndForget();

        foreach (['garbage.token.value' => 'invalid', $expired => 'expired'] as $token => $reason) {
            $this->log->records = [];
            self::assertSame(401, $this->mcp($token, $this->initializeMessage())->getStatusCode(), $reason);
            self::assertSame(['Editor access: MCP request refused with 401, reason: invalid_token (' . $reason . ')'], $this->refusalLines(), $reason);
            $this->assertNotLogged($token);
        }
    }

    /**
     * @test
     */
    public function accountWithoutTheRoleIsLoggedAs403(): void
    {
        $jwt = $this->issueToken('plain');
        $this->persistAndForget();

        self::assertSame(403, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());

        self::assertSame(['Editor access: MCP request refused with 403, reason: insufficient_scope (no access)'], $this->refusalLines());
        $this->assertNotLogged($jwt);
    }

    /**
     * @test
     */
    public function anAcceptedRequestLogsNoRefusal(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        self::assertSame(200, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());

        self::assertSame([], $this->refusalLines());
        $this->assertNotLogged($jwt);
    }

    /**
     * @return list<string> the messages of the INFO lines starting with "Editor access:"
     */
    private function refusalLines(): array
    {
        $lines = [];
        foreach ($this->log->records as [$level, $line]) {
            if (str_starts_with($line, 'Editor access:')) {
                self::assertSame('info', $level, $line);
                $lines[] = substr($line, 0, (int)strrpos($line, ' '));
            }
        }
        return $lines;
    }

    private function assertNotLogged(string $token): void
    {
        foreach ($this->log->records as [, $line]) {
            self::assertStringNotContainsString($token, $line);
            // nor a recognisable part of it (a JWT's signature)
            self::assertStringNotContainsString(substr($token, -20), $line);
        }
    }
}
