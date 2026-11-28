<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

/**
 * Real OAuth clients send `Accept: application/json` (or a list) to the JSON endpoints; a controller without a matching
 * `$supportedMediaTypes` answers 406 and the connection never comes up. Every JSON endpoint has to answer with its
 * normal status for any Accept header, the HTML pages have to keep rendering.
 */
class AcceptNegotiationTest extends OAuthFlowTestCase
{
    private const BROWSER_ACCEPT = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    /**
     * @return array<string, array{string|null}>
     */
    public static function acceptHeaders(): array
    {
        return [
            'application/json' => ['application/json'],
            'any' => ['*/*'],
            'json, text/plain, any' => ['application/json, text/plain, */*'],
            'json, event-stream' => ['application/json, text/event-stream'],
            'no Accept header' => [null],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function accept(?string $accept): array
    {
        return $accept === null ? [] : ['Accept' => $accept];
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function metadataAnswersJson(?string $accept): void
    {
        $response = $this->send('GET', '.well-known/oauth-authorization-server', [], true, $this->accept($accept));

        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function tokenEndpointAnswersJson(?string $accept): void
    {
        $response = $this->send('POST', 'neos/mcp/oauth/token', ['grant_type' => 'authorization_code', 'code' => 'garbage'], false, $this->accept($accept));

        // an OAuth error (400), not 406
        self::assertSame(400, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertArrayHasKey('error', json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function revokeEndpointAnswers(?string $accept): void
    {
        $response = $this->send('POST', 'neos/mcp/oauth/revoke', ['token' => 'garbage'], false, $this->accept($accept));

        // RFC 7009: an unknown token is not an error
        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertNotSame(406, $response->getStatusCode());
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function echoAuthAnswersJson(?string $accept): void
    {
        $response = $this->send('GET', 'neos/mcp/diagnostics/echo-auth', [], false, $this->accept($accept) + ['Authorization' => 'Bearer test']);

        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['authorizationHeaderReceived' => true], json_decode((string)$response->getBody(), true));
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function protectedResourceMetadataAnswersJson(?string $accept): void
    {
        foreach (['.well-known/oauth-protected-resource', '.well-known/oauth-protected-resource/neos/mcp/server'] as $path) {
            $response = $this->send('GET', $path, [], false, $this->accept($accept));

            self::assertSame(200, $response->getStatusCode(), $path . ': ' . substr((string)$response->getBody(), 0, 500));
            self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), $path);
        }
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function mcpEndpointWithoutTokenChallengesInsteadOf406(?string $accept): void
    {
        $response = $this->send('POST', 'neos/mcp/server', [], false, $this->accept($accept) + ['Content-Type' => 'application/json']);

        self::assertSame(401, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertStringContainsString('resource_metadata', $response->getHeaderLine('WWW-Authenticate'));
    }

    /**
     * @test
     */
    public function authorizeStillRendersForABrowser(): void
    {
        $this->login('editor');
        $response = $this->send('GET', $this->authorizeUri(), [], true, ['Accept' => self::BROWSER_ACCEPT]);

        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('<form', (string)$response->getBody());
    }

    /**
     * @test
     * @dataProvider acceptHeaders
     */
    public function authorizeIsNeverA406(?string $accept): void
    {
        $this->login('editor');
        $response = $this->send('GET', $this->authorizeUri(), [], true, $this->accept($accept));

        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
    }

    /**
     * @test
     */
    public function authorizeErrorPageIsStill400ForAJsonClient(): void
    {
        $this->login('editor');
        $response = $this->send('GET', $this->authorizeUri(['redirect_uri' => 'https://evil.example/cb']), [], true, ['Accept' => 'application/json']);

        self::assertSame(400, $response->getStatusCode(), substr((string)$response->getBody(), 0, 500));
        self::assertFalse($response->hasHeader('Location'));
    }

    /**
     * @test
     */
    public function consentStillWorksForABrowser(): void
    {
        [, $form] = $this->openConsent();
        $response = $this->send('POST', $form['__action'], $this->parsedBody($form + ['decision' => 'deny']), true, ['Accept' => self::BROWSER_ACCEPT]);

        $query = $this->redirectQuery($response, self::REDIRECT);
        self::assertSame('access_denied', $query['error'] ?? null);
    }

    /**
     * The HTML pages (consent, error, no access) are text/html for every Accept header: without an explicit content
     * type Flow labels them application/json for Accept: *\/* or no Accept header.
     *
     * @test
     * @testWith ["*\/*"]
     *           [null]
     *           ["text/html,application/xhtml+xml,application/xml;q=0.9,*\/*;q=0.8"]
     */
    public function htmlPagesAreLabelledTextHtml(?string $accept): void
    {
        $this->login('editor');
        $consent = $this->send('GET', $this->authorizeUri(), [], true, $this->accept($accept));
        self::assertSame(200, $consent->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $consent->getHeaderLine('Content-Type'), 'consent page');

        $error = $this->send('GET', $this->authorizeUri(['redirect_uri' => 'https://evil.example/cb']), [], true, $this->accept($accept));
        self::assertSame(400, $error->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $error->getHeaderLine('Content-Type'), 'error page');
    }

    /**
     * @test
     * @testWith ["*\/*"]
     *           [null]
     *           ["text/html,application/xhtml+xml,application/xml;q=0.9,*\/*;q=0.8"]
     */
    public function noAccessPageIsLabelledTextHtml(?string $accept): void
    {
        $this->login('plain');
        $response = $this->send('GET', $this->authorizeUri(), [], true, $this->accept($accept));

        self::assertSame(403, $response->getStatusCode(), substr((string)$response->getBody(), 0, 300));
        self::assertSame('text/html; charset=UTF-8', $response->getHeaderLine('Content-Type'));
    }

    /**
     * The backend module is an HTML page for browsers like every Neos module; it keeps Flow's text/html default and
     * does not answer JSON clients (Accept: application/json gets 406 there, as in all of Neos).
     *
     * @test
     * @testWith ["text/html,application/xhtml+xml,application/xml;q=0.9,*\/*;q=0.8"]
     *           ["*\/*"]
     *           [null]
     */
    public function backendModuleRendersForBrowsers(?string $accept): void
    {
        $this->login('editor');
        $response = $this->send('GET', 'neos/management/aiassistant', [], true, $this->accept($accept));

        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 300));
    }
}
