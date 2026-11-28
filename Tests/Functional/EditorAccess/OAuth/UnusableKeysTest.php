<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use UpAssist\Neos\Mcp\EditorAccess\Diagnostics\EditorAccessChecker;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Settings that are present but unusable (key file readable by others, malformed PEM, swapped keys) make every
 * endpoint of Editor access answer 503 with the setting names, never a 500, and `mcp:checkEditorAccess` reports FAIL.
 */
class UnusableKeysTest extends OAuthFlowTestCase
{
    private const FIXTURES = __DIR__ . '/../../../Fixtures/Keys/';

    private ?string $tempDir = null;

    public function tearDown(): void
    {
        if ($this->tempDir !== null) {
            foreach (glob($this->tempDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function unusableKeys(): array
    {
        return [
            'private key file 0644' => ['file0644', ['oauth.privateKey']],
            'malformed PEM (literal \n from .env)' => ['literalNewlines', ['oauth.privateKey']],
            'swapped keys' => ['swapped', ['oauth.privateKey', 'oauth.publicKey']],
        ];
    }

    private function settingsFor(string $case): array
    {
        $settings = $this->originalSettings;
        switch ($case) {
            case 'file0644':
                $this->tempDir = sys_get_temp_dir() . '/mcp-unusable-' . bin2hex(random_bytes(6));
                mkdir($this->tempDir, 0700);
                $path = $this->tempDir . '/private.key';
                copy(self::FIXTURES . 'private.key', $path);
                chmod($path, 0644);
                $settings['oauth']['privateKey'] = $path;
                break;
            case 'literalNewlines':
                $settings['oauth']['privateKey'] = str_replace("\n", '\n', trim($settings['oauth']['privateKey']));
                break;
            case 'swapped':
                [$settings['oauth']['privateKey'], $settings['oauth']['publicKey']] = [$settings['oauth']['publicKey'], $settings['oauth']['privateKey']];
                break;
        }
        return $settings;
    }

    /**
     * @test
     * @dataProvider unusableKeys
     * @param list<string> $expectedMissing
     */
    public function everyEndpointAnswers503(string $case, array $expectedMissing): void
    {
        $this->useSettings($this->settingsFor($case));

        $requests = [
            ['GET', '.well-known/oauth-authorization-server', []],
            ['GET', '.well-known/oauth-protected-resource', []],
            ['GET', '.well-known/oauth-protected-resource/neos/mcp/server', []],
            ['GET', $this->authorizeUri(), []],
            ['POST', 'neos/mcp/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => self::CLIENT_ID]],
            ['POST', 'neos/mcp/oauth/revoke', ['token' => 'x']],
            ['POST', 'neos/mcp/server', ['jsonrpc' => '2.0']],
        ];
        foreach ($requests as [$method, $uri, $body]) {
            $response = $this->send($method, $uri, $body, false);
            $label = $case . ': ' . $method . ' ' . $uri . ' ' . substr((string)$response->getBody(), 0, 800);
            self::assertSame(503, $response->getStatusCode(), $label);
            self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), $label);
            self::assertSame(
                ['error' => 'editor_access_misconfigured', 'missing' => $expectedMissing],
                json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR),
                $label
            );
        }
    }

    /**
     * @test
     * @dataProvider unusableKeys
     * @param list<string> $expectedMissing
     */
    public function checkerReportsFail(string $case, array $expectedMissing): void
    {
        $settings = $this->settingsFor($case);
        $client = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(500);
            }
        };

        // the singleton with these settings: fromSettings() would replace the singleton in Flow (proxy constructor)
        $this->useSettings($settings);
        $report = (new EditorAccessChecker())->check($this->objectManager->get(EditorAccessConfiguration::class), $client);

        self::assertFalse($report['ok']);
        self::assertContains('FAIL Configuration: missing or invalid: ' . implode(', ', $expectedMissing), $report['lines'], implode("\n", $report['lines']));
        foreach ($expectedMissing as $key) {
            $matching = array_filter($report['lines'], static fn (string $line): bool => str_starts_with($line, 'FAIL   ' . $key . ': '));
            self::assertCount(1, $matching, implode("\n", $report['lines']));
        }
        // no key material in the report
        foreach ($report['lines'] as $line) {
            self::assertStringNotContainsString('MIIE', $line);
        }
    }
}
